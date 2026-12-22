<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Content\Urls;

use Illuminate\Config\Repository;
use ItsJustVita\WpMigrator\Source\Uploads;
use ItsJustVita\WpMigrator\Source\WpDatabase;

/**
 * Knows what links to the old site look like: its hosts, with or without
 * "www.", and the paths the site and its uploads live under.
 */
class SiteUrls
{
    /** @var list<string>|null */
    private ?array $hosts = null;

    private ?string $homePath = null;

    private ?string $folder = null;

    /** @var list<string>|null */
    private ?array $uploadPaths = null;

    public function __construct(
        private readonly Repository $config,
        private readonly WpDatabase $db,
        private readonly Uploads $uploads,
    ) {}

    public function isOldHost(string $host): bool
    {
        return in_array($this->normaliseHost($host), $this->hosts(), true);
    }

    /**
     * The host a web address leads to, as browsers read it: what follows the
     * last "@", without the port. "https://a@old.example:b@other.example/"
     * leads to other.example. Null when the URL names no host.
     */
    public static function host(string $url): ?string
    {
        if (preg_match('~^(?:https?:)?//([^/?#]*)~i', $url, $matches) !== 1) {
            return null;
        }

        return strtolower((string) preg_replace('~^.*@|:[^:\]]*$~s', '', $matches[1]));
    }

    /**
     * An address of the old site from its front page on, with its query and
     * fragment: "/2026/hello?x=1". Null when the URL leads to another site,
     * out of the folder the site lived in, or is no web address. A path may
     * lack its leading slash.
     */
    public function local(string $url): ?string
    {
        $host = self::host($url);

        if ($host !== null) {
            if (! $this->isOldHost($host)) {
                return null;
            }

            $url = (string) preg_replace('~^(?:https?:)?//[^/?#]*~i', '', $url);
        } elseif (preg_match('~^[a-z][a-z0-9+.-]*:~i', $url) === 1) {
            return null;
        }

        $path = '/'.ltrim($url, '/');
        $home = $this->homePath();

        if ($home === '') {
            return $path;
        }

        return preg_match('~^'.preg_quote($home, '~').'(?=[/?#]|$)~i', $path) === 1
            ? '/'.ltrim(substr($path, strlen($home)), '/')
            : null;
    }

    /**
     * A path that counts from the front page of the old site, as some plugins
     * store it, with the folder the site lived in. One that has it already
     * and full URLs stay as they are.
     */
    public function fromFrontPage(string $url): string
    {
        if (self::host($url) !== null || preg_match('~^[a-z][a-z0-9+.-]*:~i', $url) === 1) {
            return $url;
        }

        $path = '/'.ltrim($url, '/');
        $home = $this->homePath();

        return stripos($path, $home.'/') === 0 ? $path : $home.$path;
    }

    /**
     * The path the new application gets requests for an address of the old
     * site at: "/blog/hello" for "/hello" of a site that lived in /blog. The
     * folder the application lives in itself is not part of it, as in the
     * paths of its routes.
     */
    public function requestPath(string $local): string
    {
        return $this->folder().$local;
    }

    /**
     * The folder the addresses of the old site start with for the new
     * application, without a trailing slash: "" or "/blog".
     */
    public function folder(): string
    {
        if ($this->folder !== null) {
            return $this->folder;
        }

        $home = $this->homePath();

        // The database of a copy at http://localhost/copy names a folder visitors never saw.
        if ($home === '' || $this->isLocalCopy()) {
            return $this->folder = '';
        }

        $app = $this->config->get('app.url');
        $app = is_string($app) ? rtrim((string) parse_url($app, PHP_URL_PATH), '/') : '';

        return $this->folder = stripos($home.'/', $app.'/') === 0 ? substr($home, strlen($app)) : $home;
    }

    private function isLocalCopy(): bool
    {
        $host = trim((string) self::host($this->withHost((string) $this->homeUrl())), '[]');

        return filter_var($host, FILTER_VALIDATE_IP) !== false
            || preg_match('/(?:^|\.)(?:localhost|test|local)$/', $host) === 1;
    }

    /**
     * A site address that may lack its scheme, in a form that names the host.
     */
    private function withHost(string $url): string
    {
        return str_contains($url, '//') ? $url : '//'.$url;
    }

    /**
     * The path the site lives under, without a trailing slash: "" or "/blog".
     */
    public function homePath(): string
    {
        if ($this->homePath !== null) {
            return $this->homePath;
        }

        $path = parse_url($this->withHost((string) $this->homeUrl()), PHP_URL_PATH);

        return $this->homePath = is_string($path) ? rtrim($path, '/') : '';
    }

    /**
     * The paths uploads live under, without a trailing slash.
     *
     * @return list<string>
     */
    public function uploadPaths(): array
    {
        if ($this->uploadPaths !== null) {
            return $this->uploadPaths;
        }

        $paths = [$this->homePath().'/wp-content/uploads'];

        $base = $this->uploads->baseUrl();
        $path = $base === null ? null : parse_url($base, PHP_URL_PATH);

        if (is_string($path) && rtrim($path, '/') !== '') {
            array_unshift($paths, rtrim($path, '/'));
        }

        return $this->uploadPaths = array_values(array_unique($paths));
    }

    private function homeUrl(): ?string
    {
        $configured = $this->config->get('wp-migrator.source.site_url');

        return is_string($configured) && $configured !== '' ? $configured : $this->db->optionOrNull('home');
    }

    /**
     * @return list<string>
     */
    private function hosts(): array
    {
        if ($this->hosts !== null) {
            return $this->hosts;
        }

        $extra = $this->config->get('wp-migrator.urls.old_hosts', []);

        $urls = [
            $this->homeUrl(),
            $this->db->optionOrNull('siteurl'),
            $this->uploads->baseUrl(),
            ...(is_array($extra) ? $extra : []),
        ];

        $hosts = [];

        foreach ($urls as $url) {
            if (! is_string($url) || $url === '') {
                continue;
            }

            $host = parse_url($this->withHost($url), PHP_URL_HOST);

            if (is_string($host) && $host !== '') {
                $hosts[] = $this->normaliseHost($host);
            }
        }

        return $this->hosts = array_values(array_unique($hosts));
    }

    private function normaliseHost(string $host): string
    {
        $host = strtolower($host);

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
