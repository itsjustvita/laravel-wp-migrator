<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Redirects\Rules;

use ItsJustVita\WpMigrator\Content\Urls\SiteUrls;

/**
 * Cleans the target of a rule the way WP does before it redirects, so
 * browsers and the package read the same address.
 */
final class RuleTarget
{
    public static function clean(string $target): string
    {
        $target = str_replace(' ', '%20', trim($target));
        $target = (string) preg_replace_callback('/[\x80-\xff]+/', fn (array $matches): string => rawurlencode($matches[0]), $target);

        // Drops backslashes, quotes and control characters: browsers read "/\host" as another site.
        return (string) preg_replace('~[^a-z0-9\-\~+_.?#=&;,/:%!*\[\]()@]~i', '', $target);
    }

    /**
     * The host of a target that names one, in lowercase.
     */
    public static function host(string $target): ?string
    {
        $host = SiteUrls::host(self::clean($target));

        return $host === '' ? null : $host;
    }
}
