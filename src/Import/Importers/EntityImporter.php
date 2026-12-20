<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Import\Importers;

use Illuminate\Database\Eloquent\Model;
use ItsJustVita\WpMigrator\Import\ImportContext;
use ItsJustVita\WpMigrator\Import\ImportMap;
use ItsJustVita\WpMigrator\Import\ImportOptions;
use ItsJustVita\WpMigrator\Import\ImportProgress;
use ItsJustVita\WpMigrator\Import\SourceType;
use ItsJustVita\WpMigrator\Models\ImportMapEntry;
use ItsJustVita\WpMigrator\WpMigrator;
use LogicException;
use Throwable;

/**
 * Runs source records through their mapper, one transaction per record.
 *
 * A record is skipped when the checksum of its source data and mapper class
 * matches the last import. Records that failed, or whose references could not
 * all be resolved, are stored without a checksum and mapped again next time.
 * Such a record counts as updated only when that changes its row or
 * completes it, so a file that is still missing is not reported on every run.
 *
 * @template TRecord of object
 */
abstract class EntityImporter implements Importer
{
    public function __construct(
        protected readonly WpMigrator $mappers,
        protected readonly ImportMap $map,
    ) {}

    abstract protected function sourceType(): SourceType;

    /**
     * @return iterable<list<TRecord>>
     */
    abstract protected function batches(ImportOptions $options): iterable;

    /**
     * @param  TRecord  $record
     */
    abstract protected function sourceId(object $record): int;

    /**
     * @param  TRecord  $record
     * @return array<string, mixed>
     */
    abstract protected function sourceData(object $record): array;

    /**
     * @param  TRecord  $record
     * @return class-string
     */
    abstract protected function mapperClass(object $record): string;

    /**
     * @param  TRecord  $record
     */
    abstract protected function map(object $record, ImportContext $context): ?Model;

    /**
     * Whether rows with unresolved references are mapped once more at the end
     * of the run, when the rows they refer to may have been imported.
     */
    protected function retriesIncompleteRows(): bool
    {
        return false;
    }

    /**
     * The records with these source IDs, read again for the second pass.
     *
     * @param  list<int>  $ids
     * @return iterable<list<TRecord>>
     */
    protected function reload(array $ids): iterable
    {
        throw new LogicException(static::class.' must implement reload() to retry incomplete rows.');
    }

    public function run(ImportOptions $options, ImportContext $context, ImportProgress $progress): void
    {
        $report = $context->report;
        $report->begin($this->name());
        $retry = $this->retriesIncompleteRows();

        /** @var array<int, 'created'|'updated'|'unchanged'> $deferred */
        $deferred = [];

        foreach ($this->batches($options) as $batch) {
            foreach ($batch as $record) {
                $checkpoint = $retry ? $report->checkpoint() : null;
                $outcome = $this->import($record, $options, $context);

                if ($checkpoint !== null && $outcome !== null && $context->rowIncomplete()) {
                    // Its findings are forgotten; the second pass reports what is still open.
                    $report->rollbackTo($checkpoint);
                    $deferred[$this->sourceId($record)] = $outcome;
                } elseif ($outcome !== null) {
                    $this->recordOutcome($outcome, $context);
                }

                $progress->advance();
            }
        }

        if ($deferred === []) {
            return;
        }

        foreach ($this->reload(array_keys($deferred)) as $batch) {
            foreach ($batch as $record) {
                $second = $this->import($record, $options, $context);

                if ($second !== null) {
                    $first = $deferred[$this->sourceId($record)];

                    // Created or updated in the first pass stays so; otherwise the second pass decides.
                    $this->recordOutcome($first === 'unchanged' ? $second : $first, $context);
                }
            }
        }
    }

    /**
     * @param  'created'|'updated'|'unchanged'  $outcome
     */
    private function recordOutcome(string $outcome, ImportContext $context): void
    {
        match ($outcome) {
            'created' => $context->report->created($this->name()),
            'updated' => $context->report->updated($this->name()),
            'unchanged' => $context->report->unchanged($this->name()),
        };
    }

    /**
     * The stored row of a record, to tell whether mapping it again changed
     * anything. Read from the database both times, so a server that orders
     * the keys of JSON columns itself compares equal. The time of the last
     * change does not count.
     *
     * @return array<string, mixed>|null its attributes, the key included
     */
    private function snapshot(?Model $model): ?array
    {
        $stored = $model?->fresh();

        if ($stored === null) {
            return null;
        }

        $attributes = $stored->getAttributes();

        if ($stored->usesTimestamps() && $stored->getUpdatedAtColumn() !== null) {
            unset($attributes[$stored->getUpdatedAtColumn()]);
        }

        return $attributes;
    }

    /**
     * Maps one record. Records skipped as unchanged, skipped and failed
     * records are reported here; for a mapped record the caller learns
     * whether it was new, changed, or mapped again without a change.
     *
     * @param  TRecord  $record
     * @return 'created'|'updated'|'unchanged'|null
     */
    private function import(object $record, ImportOptions $options, ImportContext $context): ?string
    {
        $id = $this->sourceId($record);

        try {
            $checksum = ImportMap::checksum([
                'mapper' => $this->mapperClass($record),
                'source' => $this->sourceData($record),
            ]);

            $entry = $this->map->find($this->sourceType(), $id);

            if (! $options->force && $entry !== null && $entry->checksum === $checksum) {
                $context->report->unchanged($this->name());

                return null;
            }

            // Left incomplete by an earlier run and mapped again to resolve the rest.
            $before = ! $options->force && $entry !== null && $entry->checksum === ''
                ? $this->snapshot($this->map->target($entry))
                : null;

            $context->startRow();

            $model = (new ImportMapEntry)->getConnection()->transaction(function () use ($record, $context, $id, $checksum, $entry): ?Model {
                $model = $this->map($record, $context);

                if ($model !== null) {
                    $this->map->record(
                        $this->sourceType(),
                        $id,
                        $model,
                        $context->rowIncomplete() ? '' : $checksum,
                        $context->rowLinked() || $entry?->linked === true,
                    );
                } elseif ($entry !== null && $this->map->target($entry) === null) {
                    // The mapper deleted what the row had become. Other rows must not resolve to a record that is gone.
                    $entry->delete();
                }

                return $model;
            });
        } catch (Throwable $exception) {
            $context->report->failed($this->name(), $id, $exception);

            return null;
        }

        if ($model === null) {
            $context->report->skipped($this->name(), $id, $context->skipReason() ?? sprintf('%s returned no model', class_basename($this->mapperClass($record))));

            return null;
        }

        if ($entry === null) {
            return 'created';
        }

        return $before !== null && $context->rowIncomplete() && $before === $this->snapshot($model) ? 'unchanged' : 'updated';
    }
}
