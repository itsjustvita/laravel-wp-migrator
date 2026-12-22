<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Redirects\Rules;

use ItsJustVita\WpMigrator\Source\WpDatabase;

/**
 * Safe Redirect Manager stores each rule as a post of the type redirect_rule
 * with its settings in post meta. The address counts from the front page of
 * the site, while the target goes to the browser as it is.
 */
final readonly class SafeRedirectManagerSource implements RuleSource
{
    private const int CHUNK = 500;

    public function __construct(private WpDatabase $db) {}

    public function plugin(): string
    {
        return 'Safe Redirect Manager';
    }

    public function directories(): array
    {
        return ['safe-redirect-manager'];
    }

    public function rules(): array
    {
        $ids = $this->db->table('posts')
            ->where('post_type', 'redirect_rule')
            ->where('post_status', 'publish')
            ->orderBy('menu_order')
            ->orderBy('ID')
            ->pluck('ID')
            ->map(fn (mixed $id): int => (int) $id);

        $rules = [];

        foreach ($ids->chunk(self::CHUNK) as $chunk) {
            $meta = [];

            $rows = $this->db->table('postmeta')
                ->whereIn('post_id', $chunk->all())
                ->whereIn('meta_key', ['_redirect_rule_from', '_redirect_rule_to', '_redirect_rule_status_code', '_redirect_rule_from_regex'])
                ->orderByDesc('meta_id')
                ->get(['post_id', 'meta_key', 'meta_value']);

            foreach ($rows as $row) {
                $meta[(int) $row->post_id][(string) $row->meta_key] = (string) $row->meta_value;
            }

            foreach ($chunk as $id) {
                $rules[] = $this->rule($id, $meta[$id] ?? []);
            }
        }

        return $rules;
    }

    /**
     * @param  array<string, string>  $meta
     */
    private function rule(int $id, array $meta): RedirectRule
    {
        $from = $meta['_redirect_rule_from'] ?? '';
        $status = (int) ($meta['_redirect_rule_status_code'] ?? 0);

        return RedirectRule::make(
            $this->plugin(),
            $id,
            $from,
            $meta['_redirect_rule_to'] ?? '',
            // What the plugin falls back to for a rule without a status code.
            $status === 0 ? 302 : $status,
            match (true) {
                (bool) ($meta['_redirect_rule_from_regex'] ?? false) => 'uses a regular expression',
                str_ends_with($from, '*') => 'uses a wildcard',
                default => null,
            },
            sourceFromFrontPage: true,
        );
    }
}
