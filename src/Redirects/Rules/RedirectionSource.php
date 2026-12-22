<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Redirects\Rules;

use ItsJustVita\WpMigrator\Source\WpDatabase;
use ItsJustVita\WpMigrator\Support\MalformedSerializedValue;
use ItsJustVita\WpMigrator\Support\Serialized;

/**
 * The Redirection plugin keeps its rules in the table redirection_items.
 * Switching a group off switches off each of its rules. Addresses are stored
 * as the server gets them, with the folder a site lives in.
 */
final readonly class RedirectionSource implements RuleSource
{
    public function __construct(private WpDatabase $db) {}

    public function plugin(): string
    {
        return 'Redirection';
    }

    public function directories(): array
    {
        return ['redirection'];
    }

    public function rules(): array
    {
        if (! $this->db->hasTable('redirection_items')) {
            return [];
        }

        $rows = $this->db->table('redirection_items')
            ->where('status', 'enabled')
            ->orderBy('position')
            ->orderBy('id')
            ->get(['id', 'url', 'regex', 'match_type', 'action_type', 'action_code', 'action_data']);

        $rules = [];

        foreach ($rows as $row) {
            $rules[] = RedirectRule::make(
                $this->plugin(),
                (int) $row->id,
                (string) $row->url,
                $this->target((string) $row->action_data),
                (int) $row->action_code,
                match (true) {
                    (int) $row->regex === 1 => 'uses a regular expression',
                    (string) $row->match_type !== 'url' => sprintf('depends on more than the address (%s)', $row->match_type),
                    ! in_array((string) $row->action_type, ['url', 'error'], true) => sprintf('does something else than redirect (%s)', $row->action_type),
                    default => null,
                },
            );
        }

        return $rules;
    }

    /**
     * A plain URL. Rules with conditions hold an array with a target for
     * each outcome.
     */
    private function target(string $data): string
    {
        try {
            $target = Serialized::decode($data);
        } catch (MalformedSerializedValue) {
            return '';
        }

        if (is_array($target)) {
            $target = $target['url'] ?? $target['url_from'] ?? '';
        }

        return is_string($target) ? $target : '';
    }
}
