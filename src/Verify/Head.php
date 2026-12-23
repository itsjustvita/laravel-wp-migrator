<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Verify;

/**
 * The title and the description in the head of a page, as search engines read them.
 */
final readonly class Head
{
    private function __construct(
        public string $title,
        public string $description,
    ) {}

    public static function of(string $html): self
    {
        $html = mb_scrub($html, 'UTF-8');
        // An SVG in the body may have a title as well.
        $head = preg_split('~</head\s*>|<body[\s>]~i', $html, 2)[0] ?? '';
        $head = (string) preg_replace('~<!--.*?-->|<(script|style|noscript|template)\b.*?</\1\s*>~is', '', $head);

        $title = preg_match('~<title\b[^>]*>(.*?)</title\s*>~is', $head, $matches) === 1 ? $matches[1] : '';
        $description = '';

        preg_match_all('~<meta\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>~i', $head, $tags);

        foreach ($tags[1] as $attributes) {
            if (strtolower(self::attribute($attributes, 'name')) === 'description') {
                $description = self::attribute($attributes, 'content');

                break;
            }
        }

        return new self(self::text($title), self::text($description));
    }

    /**
     * HTML as readers see it: decoded, with single spaces.
     */
    public static function text(string $html): string
    {
        return trim((string) preg_replace('/[\s\x{a0}]+/u', ' ', html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    private static function attribute(string $attributes, string $name): string
    {
        return preg_match('~(?:^|[\s"\'/])'.$name.'\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~i', $attributes, $matches) === 1
            ? $matches[count($matches) - 1]
            : '';
    }
}
