<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Redirects\Rules;

use ItsJustVita\WpMigrator\Source\WpDatabase;
use ItsJustVita\WpMigrator\Support\MalformedSerializedValue;
use ItsJustVita\WpMigrator\Support\Serialized;

/**
 * Yoast SEO Premium keeps its redirects in one option, as a list of origin,
 * url, type (the status code) and format (plain or regex). Both addresses
 * count from the front page of the site.
 */
final readonly class YoastSource implements RuleSource
{
    public function __construct(private WpDatabase $db) {}

    public function plugin(): string
    {
        return 'Yoast SEO Premium';
    }

    public function directories(): array
    {
        return ['wordpress-seo-premium'];
    }

    public function rules(): array
    {
        try {
            $redirects = Serialized::decode((string) $this->db->option('wpseo-premium-redirects-base'));
        } catch (MalformedSerializedValue) {
            return [];
        }

        $rules = [];

        foreach (array_values(is_array($redirects) ? $redirects : []) as $index => $redirect) {
            if (! is_array($redirect) || ! is_string($redirect['origin'] ?? null)) {
                continue;
            }

            $target = $redirect['url'] ?? '';
            $status = $redirect['type'] ?? 301;

            $rules[] = RedirectRule::make(
                $this->plugin(),
                $index + 1,
                $redirect['origin'],
                is_string($target) ? $target : '',
                is_numeric($status) ? (int) $status : 301,
                ($redirect['format'] ?? 'plain') === 'regex' ? 'uses a regular expression' : null,
                sourceFromFrontPage: true,
                targetFromFrontPage: true,
            );
        }

        return $rules;
    }
}
