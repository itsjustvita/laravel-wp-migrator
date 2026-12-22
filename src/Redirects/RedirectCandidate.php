<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Redirects;

/**
 * The old URLs of one post, archive or attachment, or the source of one
 * redirect rule, and where they go now.
 */
final readonly class RedirectCandidate
{
    /**
     * @param  list<string>  $from
     * @param  string  $label  what the URLs belong to, for the report: "category news"
     * @param  bool  $public  visitors of the new site find something at the new URL, so not a draft
     * @param  int|null  $status  the status code of a redirect rule; null for the default
     * @param  string|null  $obstacle  why there is no new URL, for the report
     * @param  string|null  $unknown  the target of a rule as written, when it is no known content of the old site
     */
    public function __construct(
        public array $from,
        public ?string $to,
        public int $sourceId,
        public string $label,
        public bool $public = true,
        public ?int $status = null,
        public ?string $obstacle = null,
        public ?string $unknown = null,
    ) {}
}
