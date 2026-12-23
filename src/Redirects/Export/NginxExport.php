<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Redirects\Export;

use ItsJustVita\WpMigrator\Redirects\RedirectPath;

/**
 * Maps for nginx that look an address up like the middleware: with its whole
 * query string, then by an ID in it, then by its path alone. Each map hands
 * over to the next one through its default. The result holds the status code
 * and the target, since "return" takes no variable as the code.
 */
final class NginxExport
{
    /** On most processors. Without a larger one nginx does not start with a longer address in a map. */
    private const int DEFAULT_BUCKET_SIZE = 64;

    /**
     * @param  list<ExportedRedirect>  $redirects
     */
    public function render(array $redirects): string
    {
        $lines = [
            '# Redirects exported by wp:redirects:export. Put the map blocks in the',
            '# http context and the if lines at the end of them in the server block.',
        ];

        $size = $this->bucketSize($redirects);

        if ($size > self::DEFAULT_BUCKET_SIZE) {
            $lines[] = sprintf('# The longest address needs "map_hash_bucket_size %d;" in the http context.', $size);
        }

        $lines[] = '';

        $groups = $this->groups($redirects);
        $names = array_keys($groups);

        foreach ($names as $index => $name) {
            $variable = '$wp_migrator_redirect'.($index === 0 ? '' : '_by_'.$name);
            $next = isset($names[$index + 1]) ? '$wp_migrator_redirect_by_'.$names[$index + 1] : '""';

            array_push($lines, ...$this->map($this->source($name), $variable, $next, $groups[$name]));
        }

        foreach (RedirectPath::ID_KEYS as $key) {
            if (isset($groups[$key])) {
                array_push($lines, ...$this->remainingQuery($key));
            }
        }

        $statuses = array_values(array_unique(array_map(fn (ExportedRedirect $redirect): int => $redirect->status, $redirects)));
        sort($statuses);

        foreach ($statuses as $status) {
            array_push(
                $lines,
                'map $wp_migrator_redirect $wp_migrator_redirect_'.$status.' {',
                '    default "";',
                '    "~^'.$status.' (?<wp_migrator_target>.+)$" $wp_migrator_target;',
                '}',
                '',
            );
        }

        foreach ($statuses as $status) {
            $lines[] = 'if ($wp_migrator_redirect_'.$status.') { return '.$status.' $wp_migrator_redirect_'.$status.'; }';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  list<ExportedRedirect>  $redirects
     * @return array<string, non-empty-list<ExportedRedirect>> by the name of the map, in the order they are asked
     */
    private function groups(array $redirects): array
    {
        $groups = [];

        foreach ($redirects as $redirect) {
            $groups[$redirect->idKey ?? ($redirect->query === null ? 'path' : 'query')][] = $redirect;
        }

        $order = array_flip(['query', ...RedirectPath::ID_KEYS, 'path']);
        uksort($groups, fn (string $a, string $b): int => $order[$a] <=> $order[$b]);

        return $groups;
    }

    /**
     * What the keys of a map are compared with. $uri is decoded and has no query.
     */
    private function source(string $group): string
    {
        return match ($group) {
            'query' => '"$uri?$args"',
            'path' => '$uri',
            default => '"$uri?'.$group.'=$arg_'.$group.'"',
        };
    }

    /**
     * @param  list<ExportedRedirect>  $redirects
     * @return list<string>
     */
    private function map(string $source, string $variable, string $next, array $redirects): array
    {
        $lines = ['map '.$source.' '.$variable.' {', '    default '.$next.';'];

        foreach ($redirects as $redirect) {
            $query = $redirect->query === null ? '' : '?'.$redirect->query;
            $to = ' "'.$redirect->status.' '.$this->target($redirect).'";';
            $lines[] = '    "'.$redirect->path.$query.'"'.$to;

            if ($redirect->path !== '/') {
                $lines[] = '    "'.$redirect->path.'/'.$query.'"'.$to;
            }
        }

        return [...$lines, '}', ''];
    }

    /**
     * A bucket holds the address with a slash more, its length in two bytes,
     * and two pointers, aligned to eight bytes.
     *
     * @param  list<ExportedRedirect>  $redirects
     */
    private function bucketSize(array $redirects): int
    {
        $size = self::DEFAULT_BUCKET_SIZE;

        foreach ($redirects as $redirect) {
            $length = strlen($redirect->path.'/'.($redirect->query === null ? '' : '?'.$redirect->query));

            while ($size < (int) ceil(($length + 2) / 8) * 8 + 16) {
                $size *= 2;
            }
        }

        return $size;
    }

    /**
     * The query string without the ID that was looked up.
     *
     * @return list<string>
     */
    private function remainingQuery(string $key): array
    {
        return [
            'map $args $wp_migrator_query_without_'.$key.' {',
            '    default "";',
            '    "~*^'.$key.'=[^&]*&(?<wp_migrator_rest>.+)$" "?$wp_migrator_rest";',
            '    "~*^(?<wp_migrator_head>.+?)&'.$key.'=[^&]*(?<wp_migrator_tail>(?:&.*)?)$" "?$wp_migrator_head$wp_migrator_tail";',
            '}',
            '',
        ];
    }

    private function target(ExportedRedirect $redirect): string
    {
        $query = match (true) {
            ! $redirect->passesQuery() => '',
            $redirect->idKey !== null => '$wp_migrator_query_without_'.$redirect->idKey,
            default => '$is_args$args',
        };

        return $this->escape($redirect->to).$query.$this->escape($redirect->fragment);
    }

    /**
     * Characters with a meaning in an nginx string become percent escapes.
     */
    private function escape(string $url): string
    {
        return str_replace(['"', ' ', '$', '\\'], ['%22', '%20', '%24', '%5C'], $url);
    }
}
