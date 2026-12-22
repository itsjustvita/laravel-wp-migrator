<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Redirects\Rules;

use ItsJustVita\WpMigrator\Source\WpDatabase;
use ItsJustVita\WpMigrator\Support\MalformedSerializedValue;
use ItsJustVita\WpMigrator\Support\Serialized;

/**
 * Rank Math keeps its redirections in a table of its own, each with one or
 * more sources. The rule changed last is tried first. Sources count from the
 * front page of the site, and so did the targets before the plugin completed
 * them.
 */
final readonly class RankMathSource implements RuleSource
{
    public function __construct(private WpDatabase $db) {}

    public function plugin(): string
    {
        return 'Rank Math';
    }

    public function directories(): array
    {
        return ['seo-by-rank-math', 'seo-by-rank-math-pro'];
    }

    public function rules(): array
    {
        if (! $this->isSwitchedOn() || ! $this->db->hasTable('rank_math_redirections')) {
            return [];
        }

        $rows = $this->db->table('rank_math_redirections')
            ->where('status', 'active')
            ->orderByDesc('updated')
            ->orderBy('id')
            ->get(['id', 'sources', 'url_to', 'header_code']);

        $rules = [];

        foreach ($rows as $row) {
            foreach ($this->list((string) $row->sources) as $source) {
                if (! is_array($source) || ! is_string($source['pattern'] ?? null)) {
                    continue;
                }

                $rules[] = RedirectRule::make(
                    $this->plugin(),
                    (int) $row->id,
                    str_replace('&amp;', '&', $source['pattern']),
                    (string) $row->url_to,
                    (int) $row->header_code,
                    match ($source['comparison'] ?? 'exact') {
                        'exact' => null,
                        'regex' => 'uses a regular expression',
                        default => 'matches only a part of the address',
                    },
                    sourceFromFrontPage: true,
                    targetFromFrontPage: true,
                );
            }
        }

        return $rules;
    }

    /**
     * Redirections are a module of the plugin that can be off while its
     * table is still there.
     */
    private function isSwitchedOn(): bool
    {
        $modules = $this->db->option('rank_math_modules');

        return $modules === null || in_array('redirections', $this->list($modules), true);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function list(string $value): array
    {
        try {
            $list = Serialized::decode($value);
        } catch (MalformedSerializedValue) {
            return [];
        }

        return is_array($list) ? $list : [];
    }
}
