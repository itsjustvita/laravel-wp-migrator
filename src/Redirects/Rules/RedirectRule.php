<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Redirects\Rules;

/**
 * One redirect an administrator or a plugin of the old site set up.
 */
final readonly class RedirectRule
{
    /** What a browser follows to another address. */
    private const array REDIRECTS = [301, 302, 303, 307, 308];

    /**
     * @param  string  $plugin  "Rank Math"
     * @param  string  $from  the address or pattern as the plugin stores it
     * @param  string  $to  the target as the plugin stores it
     * @param  string|null  $obstacle  why the redirects table cannot hold it: "uses a regular expression"
     * @param  bool  $sourceFromFrontPage  the address counts from the front page of the site, not of the domain
     * @param  bool  $targetFromFrontPage  so does a target without a host
     */
    private function __construct(
        public string $plugin,
        public int $id,
        public string $from,
        public string $to,
        public int $status,
        public ?string $obstacle,
        public bool $sourceFromFrontPage,
        public bool $targetFromFrontPage,
    ) {}

    public static function make(
        string $plugin,
        int $id,
        string $from,
        string $to,
        int $status,
        ?string $obstacle = null,
        bool $sourceFromFrontPage = false,
        bool $targetFromFrontPage = false,
    ): self {
        if ($obstacle === null && ! in_array($status, self::REDIRECTS, true)) {
            $obstacle = sprintf('answers with status %d instead of redirecting', $status);
        }

        return new self($plugin, $id, trim($from), trim($to), $status, $obstacle, $sourceFromFrontPage, $targetFromFrontPage);
    }

    /**
     * Whether browsers may remember the redirect for good.
     */
    public function isPermanent(): bool
    {
        return $this->status === 301 || $this->status === 308;
    }

    public function label(): string
    {
        return sprintf('%s rule "%s"%s', $this->plugin, $this->from, $this->to === '' ? '' : ' to "'.$this->to.'"');
    }
}
