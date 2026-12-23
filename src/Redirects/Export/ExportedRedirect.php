<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Redirects\Export;

use Illuminate\Support\Str;
use ItsJustVita\WpMigrator\Models\Redirect;
use ItsJustVita\WpMigrator\Redirects\RedirectPath;

/**
 * A redirect, taken apart for the configuration of a web server. What else is
 * in the query string goes along to the target, as in the middleware.
 */
final readonly class ExportedRedirect
{
    /**
     * @param  string  $path  decoded, without a trailing slash: "/grüße"
     * @param  string|null  $query  as servers see it, percent-encoded: "id=12"
     * @param  string|null  $idKey  the parameter the query consists of when it names content by its ID: "p" for "p=12"
     * @param  string  $to  the target up to its fragment
     * @param  string  $fragment  with its "#", or empty
     */
    private function __construct(
        public string $path,
        public ?string $query,
        public ?string $idKey,
        public string $to,
        public string $fragment,
        public int $status,
    ) {}

    public static function from(Redirect $redirect): self
    {
        $path = Str::before($redirect->from_path, '?');
        $query = $path === $redirect->from_path ? null : substr($redirect->from_path, strlen($path) + 1);

        $to = Str::before($redirect->to_path, '#');

        return new self(
            '/'.trim($path, '/'),
            $query === null ? null : RedirectPath::encodeQuery($query),
            $query === null ? null : RedirectPath::idKey($query),
            $to,
            substr($redirect->to_path, strlen($to)),
            $redirect->status_code,
        );
    }

    /**
     * Whether the rest of the query string goes along. It does not when the
     * target has a query of its own or the whole query was looked up.
     */
    public function passesQuery(): bool
    {
        return ($this->query === null || $this->idKey !== null) && ! str_contains($this->to, '?');
    }
}
