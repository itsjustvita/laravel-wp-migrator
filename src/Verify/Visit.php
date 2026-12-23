<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Verify;

/**
 * Where a visitor ends up who follows all redirects from an address.
 */
final readonly class Visit
{
    /**
     * @param  string  $url  the last address, from the front page of the new site on, or the URL on another site
     * @param  int|null  $status  null when nothing answered or the last address was not requested
     * @param  string|null  $error  why nothing answered
     * @param  bool  $external  it leads to another site, which is not requested
     */
    public function __construct(
        public string $url,
        public ?int $status,
        public ?string $error = null,
        public bool $external = false,
    ) {}

    public function found(): bool
    {
        return $this->external || ($this->status !== null && $this->status < 400);
    }

    public function problem(): string
    {
        return $this->error ?? (string) $this->status;
    }

    /**
     * Whether both ended up on the same page. A query string only counts when
     * the target has one.
     */
    public function isAt(self $target): bool
    {
        [$path, $query] = [...explode('?', $this->url, 2), ''];
        [$targetPath, $targetQuery] = [...explode('?', $target->url, 2), ''];

        return $this->external === $target->external
            && $this->normalise($path) === $this->normalise($targetPath)
            && ($targetQuery === '' || $query === $targetQuery);
    }

    private function normalise(string $path): string
    {
        return rtrim(mb_strtolower(rawurldecode($path)), '/');
    }
}
