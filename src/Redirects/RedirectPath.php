<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Redirects;

/**
 * The form old paths are stored and looked up in: decoded, lowercase, with
 * a leading and without a trailing slash. Query URLs keep their query:
 * "/?p=12".
 */
final class RedirectPath
{
    /** The parameters that name content of the old site, in the order they are looked up. */
    public const array ID_KEYS = ['p', 'page_id', 'attachment_id', 'cat', 'tag', 'author'];

    /**
     * The parameter a query string consists of when it names content by its
     * ID: "p" for "p=12".
     */
    public static function idKey(string $query): ?string
    {
        return preg_match('/^('.implode('|', self::ID_KEYS).')=[^&]+$/', $query, $matches) === 1 ? $matches[1] : null;
    }

    /**
     * The query string of a stored path as browsers send it. An ID or slug is
     * stored decoded, any other query as it was written, where browsers only
     * encode what is not ASCII.
     */
    public static function encodeQuery(string $query): string
    {
        $key = self::idKey($query);

        if ($key !== null) {
            return $key.'='.rawurlencode(substr($query, strlen($key) + 1));
        }

        return (string) preg_replace_callback('/[^\x21-\x7e]/', fn (array $matches): string => rawurlencode($matches[0]), $query);
    }

    /**
     * A stored path as browsers request it: "/gr%C3%BC%C3%9Fe" for "/grüße".
     */
    public static function encode(string $path): string
    {
        $parts = explode('?', $path, 2);

        return implode('/', array_map(rawurlencode(...), explode('/', $parts[0])))
            .(isset($parts[1]) ? '?'.self::encodeQuery($parts[1]) : '');
    }

    public static function normalise(string $path): string
    {
        $query = '';
        $mark = strpos($path, '?');

        if ($mark !== false) {
            $query = substr($path, $mark);
            $path = substr($path, 0, $mark);
        }

        return '/'.trim(mb_strtolower(rawurldecode($path)), '/').mb_strtolower($query);
    }
}
