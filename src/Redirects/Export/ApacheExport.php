<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Redirects\Export;

use ItsJustVita\WpMigrator\Redirects\RedirectPath;

/**
 * mod_rewrite rules in the order the middleware looks an address up: with its
 * whole query string, by an ID in it, by its path alone. RewriteRule matches
 * the decoded path without its leading slash in .htaccess and with it in the
 * server configuration.
 */
final class ApacheExport
{
    /**
     * @param  list<ExportedRedirect>  $redirects
     */
    public function render(array $redirects): string
    {
        $lines = [
            '# Redirects exported by wp:redirects:export, for the server configuration or .htaccess.',
            'RewriteEngine On',
        ];

        usort($redirects, fn (ExportedRedirect $a, ExportedRedirect $b): int => $this->rank($a) <=> $this->rank($b));

        foreach ($redirects as $redirect) {
            array_push($lines, ...$this->rules($redirect));
        }

        return implode("\n", $lines)."\n";
    }

    private function rank(ExportedRedirect $redirect): int
    {
        return match (true) {
            $redirect->idKey !== null => 1 + (int) array_search($redirect->idKey, RedirectPath::ID_KEYS, true),
            $redirect->query !== null => 0,
            default => 1 + count(RedirectPath::ID_KEYS),
        };
    }

    /**
     * @return list<string>
     */
    private function rules(ExportedRedirect $redirect): array
    {
        $to = $this->escape($redirect->to);
        $fragment = $this->escape($redirect->fragment);
        $query = $this->escapeRegex((string) $redirect->query);

        if ($redirect->idKey !== null) {
            return [
                'RewriteCond %{QUERY_STRING} "^(.*&)?'.$query.'(?:&(.*))?$" [NC]',
                $this->rule($redirect, ($redirect->passesQuery() ? $to.'?%1%2' : $to).$fragment),
            ];
        }

        if ($redirect->query !== null) {
            return [
                'RewriteCond %{QUERY_STRING} "^'.$query.'$" [NC]',
                // An empty query keeps mod_rewrite from adding the one of the request.
                $this->rule($redirect, (str_contains($to, '?') ? $to : $to.'?').$fragment),
            ];
        }

        $rule = $this->rule($redirect, $to.$fragment);

        // mod_rewrite adds the query of the request itself, but behind a fragment.
        return $fragment === '' || ! $redirect->passesQuery() ? [$rule] : [
            'RewriteCond %{QUERY_STRING} .',
            $this->rule($redirect, $to.'?%{QUERY_STRING}'.$fragment),
            $rule,
        ];
    }

    private function rule(ExportedRedirect $redirect, string $target): string
    {
        $path = $this->escapeRegex(trim($redirect->path, '/'));

        return 'RewriteRule "^/?'.$path.($path === '' ? '' : '/?').'$" "'.$target.'" [R='.$redirect->status.',L,NE,NC]';
    }

    /**
     * mod_rewrite reads $N and %N in the target as back-references; escaped
     * they stay literal.
     */
    private function escape(string $url): string
    {
        return str_replace(['$', '%'], ['\\$', '\\%'], $url);
    }

    private function escapeRegex(string $text): string
    {
        return (string) preg_replace('/[.\\\\+*?\[\]^$(){}|]/', '\\\\$0', $text);
    }
}
