<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Redirects;

/**
 * The addresses the content of the old site had, and where it lives now.
 */
final class ContentAddresses
{
    /** @var array<string, string> old address => new URL */
    private array $newUrls = [];

    /** @var array<string, true> */
    private array $taken = [];

    /**
     * @param  iterable<RedirectCandidate>  $candidates  in order of precedence
     */
    public function __construct(iterable $candidates)
    {
        foreach ($candidates as $candidate) {
            if ($candidate->to === null) {
                continue;
            }

            foreach ($candidate->from as $from) {
                $this->newUrls[RedirectPath::normalise($from)] ??= $candidate->to;
            }

            if ($candidate->public) {
                $this->taken[RedirectPath::normalise($candidate->to)] = true;
            }
        }
    }

    /**
     * Where the content of an address of the old site lives now.
     */
    public function newUrl(string $address): ?string
    {
        return $this->newUrls[RedirectPath::normalise($address)] ?? null;
    }

    /**
     * Whether the new site shows content at this address, so a redirect must
     * not lead away from it.
     */
    public function isTaken(string $address): bool
    {
        return isset($this->taken[RedirectPath::normalise($address)]);
    }
}
