<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Verify;

use GuzzleHttp\Psr7\Exception\MalformedUriException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;
use Psr\Http\Message\UriInterface;
use Throwable;

/**
 * Requests pages of the new site, and of no other: redirects are followed by
 * hand, since a rule of a hacked site may lead anywhere.
 */
final class NewSite
{
    public const string USER_AGENT = 'wp-migrator-verify';

    private const int PARALLEL_REQUESTS = 8;

    private const int MAX_REDIRECTS = 10;

    private const int TIMEOUT = 30;

    private readonly UriInterface $base;

    private readonly ?UriInterface $app;

    /** @var list<string> user and password */
    private readonly array $login;

    /** @var array<string, array{status: int, location: string, link: string}|string> by URL; a string says why nothing answered */
    private array $answers = [];

    /**
     * @param  string  $url  may hold a login for basic authentication
     * @param  string|null  $appUrl  the address the application writes into its links, which may differ from the one it is requested at
     */
    public function __construct(private readonly HttpFactory $http, string $url, ?string $appUrl = null)
    {
        $base = $this->parse($url) ?? throw new InvalidArgumentException(sprintf('"%s" is no web address.', $url));

        $this->login = $base->getUserInfo() === '' ? [] : array_map(rawurldecode(...), [...explode(':', $base->getUserInfo(), 2), '']);
        $this->base = $this->withoutTrailingSlash($base);

        $app = $appUrl === null ? null : $this->parse($appUrl);
        $this->app = $app === null ? null : $this->withoutTrailingSlash($app);
    }

    public function url(): string
    {
        return (string) $this->base;
    }

    public function host(): string
    {
        return $this->base->getHost();
    }

    /**
     * Why the site cannot be checked, or null when it can.
     */
    public function obstacle(): ?string
    {
        $visit = $this->visit(['/'])['/'];

        if ($visit->external) {
            return sprintf('%s sends its visitors to %s. Pass the address the new site answers at as --url.', $this->url(), $visit->url);
        }

        if ($visit->status === null) {
            return sprintf('%s does not answer: %s', $this->url(), $visit->problem());
        }

        if ($visit->status === 401) {
            return sprintf('%s asks for a login. Pass it with the address, as in --url=https://user:password@staging.example.com.', $this->url());
        }

        if ($visit->status === 503) {
            return sprintf('%s answers with 503. Is it in maintenance mode?', $this->url());
        }

        foreach ($this->answers as $answer) {
            if (is_array($answer) && str_contains($answer['link'], 'https://api.w.org/')) {
                return sprintf('WP answers at %s, so this is still the old site. Pass the address of the new one as --url.', $this->url());
            }
        }

        return null;
    }

    /**
     * Follows the redirects from each address.
     *
     * @param  list<string>  $addresses  paths from the front page on, or full URLs
     * @return array<string, Visit> by address
     */
    public function visit(array $addresses): array
    {
        $visits = [];
        $current = [];

        foreach ($addresses as $address) {
            $uri = $this->parse($address) ?? $this->parse($this->base.$address);
            $own = $uri === null ? null : $this->own($uri);

            if ($own === null) {
                $visits[$address] = new Visit($address, null, external: true);
            } else {
                $current[$address] = $own;
            }
        }

        for ($redirects = 0; $current !== []; $redirects++) {
            $this->request(array_values(array_unique(array_map(strval(...), $current))));

            foreach ($current as $address => $uri) {
                $next = $redirects === self::MAX_REDIRECTS
                    ? new Visit($this->display($uri), null, 'redirects in a circle')
                    : $this->follow($uri);

                if ($next instanceof Visit) {
                    $visits[$address] = $next;
                    unset($current[$address]);
                } else {
                    $current[$address] = $next;
                }
            }
        }

        return $visits;
    }

    /**
     * The HTML of pages that were visited, by their address. Anything else is left out.
     *
     * @param  list<string>  $addresses  as Visit::$url gives them
     * @return array<string, string>
     */
    public function html(array $addresses): array
    {
        $urls = [];

        foreach ($addresses as $address) {
            $urls[$address] = $this->base.$address;
        }

        $pages = [];

        foreach ($this->send('GET', array_values($urls)) as $url => $answer) {
            if ($answer instanceof Response && $answer->ok() && str_contains(strtolower($answer->header('Content-Type')), 'html')) {
                $pages[(string) array_search($url, $urls, true)] = $answer->body();
            }
        }

        return $pages;
    }

    private function follow(UriInterface $uri): UriInterface|Visit
    {
        $answer = $this->answers[(string) $uri];

        if (is_string($answer)) {
            return new Visit($this->display($uri), null, $answer);
        }

        if ($answer['status'] < 300 || $answer['status'] >= 400 || $answer['location'] === '') {
            return new Visit($this->display($uri), $answer['status']);
        }

        try {
            $next = UriResolver::resolve($uri, new Uri($answer['location']));
        } catch (MalformedUriException) {
            return new Visit($this->display($uri), null, 'redirects to an invalid address');
        }

        return $this->own($next) ?? new Visit((string) $next, null, external: true);
    }

    /**
     * Asks for the status only, so files are not downloaded.
     *
     * @param  list<string>  $urls
     */
    private function request(array $urls): void
    {
        $urls = array_values(array_filter($urls, fn (string $url): bool => ! isset($this->answers[$url])));

        foreach ($this->send('HEAD', $urls) as $url => $answer) {
            $this->answers[$url] = is_string($answer) ? $answer : [
                'status' => $answer->status(),
                'location' => $answer->header('Location'),
                'link' => $answer->header('Link'),
            ];
        }
    }

    /**
     * @param  list<string>  $urls
     * @return array<string, Response|string>
     */
    private function send(string $method, array $urls): array
    {
        $answers = [];

        foreach (array_chunk($urls, self::PARALLEL_REQUESTS) as $chunk) {
            $responses = $this->http->pool(function (Pool $pool) use ($method, $chunk): void {
                foreach ($chunk as $url) {
                    $this->prepare($pool->as($url), $url)->send($method, $url);
                }
            });

            foreach ($chunk as $url) {
                $response = $responses[$url] ?? null;
                $answers[$url] = match (true) {
                    $response instanceof Response => $response,
                    $response instanceof Throwable => $response->getMessage(),
                    default => 'no answer',
                };
            }
        }

        return $answers;
    }

    private function prepare(PendingRequest $request, string $url): PendingRequest
    {
        $request->withUserAgent(self::USER_AGENT)->withoutRedirecting()->timeout(self::TIMEOUT);

        // A login that was given for https never goes out in the clear.
        if ($this->login !== [] && ($this->base->getScheme() === 'http' || str_starts_with($url, 'https:'))) {
            $request->withBasicAuth($this->login[0], $this->login[1]);
        }

        return $request;
    }

    /**
     * The URL as it is requested, or null when it leads to another site. Links
     * with the address of the application lead to the site that is checked.
     */
    private function own(UriInterface $uri): ?UriInterface
    {
        $uri = $uri->withFragment('')->withUserInfo('');
        $uri = $uri->getPath() === '' ? $uri->withPath('/') : $uri;

        if ($this->isBelow($this->base, $uri)) {
            return $uri;
        }

        if ($this->app === null || ! $this->isBelow($this->app, $uri)) {
            return null;
        }

        return $this->base->withPath($this->base->getPath().substr($uri->getPath(), strlen($this->app->getPath())))->withQuery($uri->getQuery());
    }

    /**
     * On the same host and port, whether over http or https.
     */
    private function isBelow(UriInterface $site, UriInterface $uri): bool
    {
        return $uri->getHost() === $site->getHost()
            && $uri->getPort() === $site->getPort()
            && str_starts_with($uri->getPath().'/', $site->getPath().'/');
    }

    private function display(UriInterface $uri): string
    {
        $path = substr($uri->getPath(), strlen($this->base->getPath()));

        return ($path === '' ? '/' : $path).($uri->getQuery() === '' ? '' : '?'.$uri->getQuery());
    }

    private function parse(string $url): ?UriInterface
    {
        if (preg_match('~^https?://[^/?#]~i', $url) !== 1) {
            return null;
        }

        try {
            return new Uri($url);
        } catch (MalformedUriException) {
            return null;
        }
    }

    private function withoutTrailingSlash(UriInterface $uri): UriInterface
    {
        return $uri->withUserInfo('')->withPath(rtrim($uri->getPath(), '/'))->withQuery('')->withFragment('');
    }
}
