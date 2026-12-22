<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Redirects\Rules;

use ItsJustVita\WpMigrator\Content\Urls\MediaUrls;
use ItsJustVita\WpMigrator\Content\Urls\PostUrlIndex;
use ItsJustVita\WpMigrator\Content\Urls\SiteUrls;
use ItsJustVita\WpMigrator\Content\Urls\UrlResolver;
use ItsJustVita\WpMigrator\Redirects\ContentAddresses;
use ItsJustVita\WpMigrator\Redirects\RedirectCandidate;
use ItsJustVita\WpMigrator\Redirects\RedirectPath;

/**
 * Turns the redirect rules of the old site into redirects for the new one.
 * Their targets are addresses of the old site, so each is followed through
 * further rules to the content it leads to and gets the URL that has now.
 *
 * Sources and the content are compared by the path the new application gets
 * the request at, which has the folder of a site that lived in one.
 */
class RuleCandidates
{
    private const int MAX_SOURCE = 500;

    private const int MAX_TARGET = 2048;

    public function __construct(
        private readonly RedirectRules $rules,
        private readonly SiteUrls $site,
        private readonly MediaUrls $media,
        private readonly PostUrlIndex $posts,
        private readonly UrlResolver $resolver,
    ) {}

    /**
     * @return list<RedirectCandidate>
     */
    public function candidates(ContentAddresses $content): array
    {
        $candidates = [];
        $rules = [];

        foreach ($this->rules->all() as $rule) {
            $source = $this->source($rule);
            $obstacle = $rule->obstacle ?? $this->obstacle($rule, $source);

            if ($source === null || $obstacle !== null) {
                $candidates[] = $this->leftOut($rule, (string) $obstacle);

                continue;
            }

            // Such a rule only adds a slash or changes the case; the content keeps its own redirect.
            if ($this->address($this->target($rule)) === $source) {
                continue;
            }

            // Plugins stop at the first rule that matches.
            $rules[$source] ??= $rule;
        }

        foreach ($rules as $source => $rule) {
            $candidate = $this->candidate($source, $rule, $rules, $content);

            if ($candidate !== null) {
                $candidates[] = $candidate;
            }
        }

        return $candidates;
    }

    /**
     * @param  array<string, RedirectRule>  $rules  by source
     */
    private function candidate(string $source, RedirectRule $rule, array $rules, ContentAddresses $content): ?RedirectCandidate
    {
        $status = $rule->status;
        $target = $this->target($rule);
        $visited = [$source => true];

        while (($address = $this->address($target)) !== null) {
            $address = isset($rules[$address]) ? $address : explode('?', $address)[0];

            if (! isset($rules[$address])) {
                break;
            }

            if (isset($visited[$address])) {
                return $this->leftOut($rule, 'leads back to itself');
            }

            $visited[$address] = true;
            $target = $this->target($rules[$address]);
            // One temporary step makes the whole way temporary.
            $status = $rules[$address]->isPermanent() ? $status : $rules[$address]->status;
        }

        $local = $this->site->local($target);
        $to = $local === null ? $this->external($target) : $this->newUrl($local, $content);
        $written = $to ?? $this->unknown($target, $local);

        if (RedirectPath::normalise($written) === $source) {
            // An address the site had before, which the content has again now.
            return null;
        }

        if ($content->isTaken($source)) {
            return $this->leftOut($rule, 'starts at an address the new site uses for its content');
        }

        if (strlen($written) > self::MAX_TARGET) {
            return $this->leftOut($rule, 'has a target that is too long');
        }

        return new RedirectCandidate(
            from: [$source],
            to: $written,
            sourceId: $rule->id,
            label: $rule->label(),
            status: $status,
            unknown: $to === null ? $rule->label() : null,
        );
    }

    /**
     * The new URL of an address of the old site: of a file, or of the
     * content that lived there. Null when nothing is known there.
     */
    private function newUrl(string $local, ContentAddresses $content): ?string
    {
        preg_match('~^([^?#]*)(\?[^#]*)?(#.*)?$~s', $local, $matches);
        $path = $matches[1] ?? '';
        $query = $matches[2] ?? '';
        $fragment = $matches[3] ?? '';

        foreach ($this->site->uploadPaths() as $uploads) {
            $full = $this->site->homePath().$path;

            if (str_starts_with($full, $uploads.'/')) {
                return $this->media->find(substr($full, strlen($uploads) + 1));
            }
        }

        $url = $query === '' ? null : $content->newUrl($this->site->requestPath($path.$query));

        if ($url !== null) {
            return $url.$fragment;
        }

        if ($path === '/') {
            return $path.$query.$fragment;
        }

        $url = $content->newUrl($this->site->requestPath($path));

        if ($url === null) {
            $post = $this->posts->find($path);
            $url = $post === null ? null : $this->resolver->forPost($post);
        }

        return $url === null ? null : $url.$query.$fragment;
    }

    /**
     * The address a rule starts at, in the form redirects are stored and
     * looked up in.
     */
    private function source(RedirectRule $rule): ?string
    {
        // What follows a "#" never reaches the server.
        if ($rule->from === '' || str_contains($rule->from, '#')) {
            return null;
        }

        $local = $this->site->local($rule->sourceFromFrontPage ? $this->site->fromFrontPage($rule->from) : $rule->from);

        return $local === null ? null : RedirectPath::normalise($this->site->requestPath($local));
    }

    /**
     * The target of a rule as browsers read it.
     */
    private function target(RedirectRule $rule): string
    {
        $target = RuleTarget::clean($rule->to);

        return $rule->targetFromFrontPage ? $this->site->fromFrontPage($target) : $target;
    }

    /**
     * The address of the old site a target leads to, in the same form. Null
     * for other sites.
     */
    private function address(string $target): ?string
    {
        $local = $this->site->local($target);

        return $local === null ? null : RedirectPath::normalise($this->site->requestPath(explode('#', $local)[0]));
    }

    private function obstacle(RedirectRule $rule, ?string $source): ?string
    {
        return match (true) {
            $source === null => 'has no address of the old site as its source',
            $source === RedirectPath::normalise($this->site->requestPath('/')) => 'starts at the front page',
            mb_strlen($source) > self::MAX_SOURCE => 'has a source that is too long',
            RuleTarget::clean($rule->to) === '' => 'has no target',
            ! RuleTarget::isWebAddress($rule->to) => 'has a target that is no web address',
            default => null,
        };
    }

    /**
     * The address of another site. Null for one of the old domain outside of
     * the folder the site lived in, of which nothing is known.
     */
    private function external(string $target): ?string
    {
        $host = RuleTarget::host($target);

        if ($host === null || $this->site->isOldHost($host)) {
            return null;
        }

        return $this->withScheme($target);
    }

    /**
     * What is written for a target that is no known content: its path, or the
     * full URL when it leads out of the folder the site lived in.
     */
    private function unknown(string $target, ?string $local): string
    {
        if ($local === null && RuleTarget::host($target) !== null) {
            return $this->withScheme($target);
        }

        $path = $local === null ? '/'.ltrim($target, '/') : $this->site->requestPath($local);

        return (string) preg_replace('~(?<=[^/])/+(?=[?#]|$)~', '', $path, 1);
    }

    private function withScheme(string $url): string
    {
        return str_starts_with($url, '//') ? 'https:'.$url : $url;
    }

    private function leftOut(RedirectRule $rule, string $obstacle): RedirectCandidate
    {
        return new RedirectCandidate([], null, $rule->id, $rule->label(), obstacle: sprintf('%s: it %s', $rule->label(), $obstacle));
    }
}
