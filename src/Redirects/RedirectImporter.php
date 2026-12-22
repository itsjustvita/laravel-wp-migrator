<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Redirects;

use ItsJustVita\WpMigrator\Import\ImportContext;
use ItsJustVita\WpMigrator\Import\Importers\Importer;
use ItsJustVita\WpMigrator\Import\ImportOptions;
use ItsJustVita\WpMigrator\Import\ImportProgress;
use ItsJustVita\WpMigrator\Models\Redirect;
use ItsJustVita\WpMigrator\Redirects\Rules\RuleCandidates;
use Throwable;

/**
 * Writes a redirect for every old URL whose new URL differs, and for the
 * redirect rules the old site had. A rule wins over the content that lived at
 * its address, as it did there. Runs last, so redirects can point to the
 * imported files. Hit counts survive.
 */
final class RedirectImporter implements Importer
{
    /** @var list<RedirectCandidate>|null */
    private ?array $candidates = null;

    private ?ContentAddresses $content = null;

    public function __construct(
        private readonly OldUrls $urls,
        private readonly RuleCandidates $rules,
    ) {}

    public function name(): string
    {
        return 'redirects';
    }

    public function shouldRun(ImportOptions $options): bool
    {
        return $options->includes('redirects');
    }

    public function count(ImportOptions $options): int
    {
        return count($this->candidates());
    }

    public function run(ImportOptions $options, ImportContext $context, ImportProgress $progress): void
    {
        $report = $context->report;
        $report->begin($this->name());
        $seen = [];

        foreach ($this->candidates() as $candidate) {
            $progress->advance();

            if ($candidate->to === null) {
                $report->skipped($this->name(), $candidate->sourceId, $candidate->obstacle ?? 'No new URL for '.$candidate->label);

                continue;
            }

            if ($candidate->unknown !== null) {
                $report->unresolved($this->name(), $candidate->sourceId, 'target of', $candidate->unknown);
            }

            $target = RedirectPath::normalise($candidate->to);

            foreach ($candidate->from as $from) {
                $from = RedirectPath::normalise($from);

                // A redirect must not lead away from content of the new site.
                if ($from === $target || isset($seen[$from]) || $this->content()->isTaken($from)) {
                    continue;
                }

                $seen[$from] = true;

                try {
                    $this->write($from, $candidate->to, $candidate->status, $context);
                } catch (Throwable $exception) {
                    $report->failed($this->name(), $candidate->sourceId, $exception);
                }
            }
        }
    }

    /**
     * @param  int|null  $status  null leaves the status code of an existing redirect alone
     */
    private function write(string $from, string $to, ?int $status, ImportContext $context): void
    {
        $values = ['to_path' => $to, ...($status === null ? [] : ['status_code' => $status])];
        $redirect = Redirect::query()->where('from_path', $from)->first();

        if ($redirect === null) {
            Redirect::query()->create(['from_path' => $from, ...$values]);
            $context->report->created($this->name());

            return;
        }

        if (! $redirect->fill($values)->isDirty()) {
            $context->report->unchanged($this->name());

            return;
        }

        $redirect->save();
        $context->report->updated($this->name());
    }

    /**
     * Rules first: plugins act before WP looks for the content.
     *
     * @return list<RedirectCandidate>
     */
    private function candidates(): array
    {
        if ($this->candidates !== null) {
            return $this->candidates;
        }

        $content = iterator_to_array($this->urls->candidates(), false);
        $this->content = new ContentAddresses($content);

        return $this->candidates = [...$this->rules->candidates($this->content), ...$content];
    }

    private function content(): ContentAddresses
    {
        $this->candidates();

        return $this->content ?? new ContentAddresses([]);
    }
}
