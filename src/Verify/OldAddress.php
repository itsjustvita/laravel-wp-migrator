<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Verify;

/**
 * An address visitors of the old site used, and where it should lead now.
 */
final readonly class OldAddress
{
    /**
     * @param  string  $path  as browsers request it: "/2026/gr%C3%BC%C3%9Fe/"
     * @param  string|null  $target  null when any answer will do
     * @param  string  $label  what lived there: "post hello"
     * @param  bool  $redirected  whether there is a redirect for it
     * @param  bool  $planned  whether the new site is meant to have an answer
     */
    public function __construct(
        public string $path,
        public ?string $target,
        public string $label,
        public bool $redirected = false,
        public bool $planned = true,
    ) {}
}
