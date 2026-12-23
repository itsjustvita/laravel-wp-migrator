<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Verify;

use Generator;
use ItsJustVita\WpMigrator\Content\Urls\PostUrlIndex;
use ItsJustVita\WpMigrator\Content\Urls\UrlResolver;
use ItsJustVita\WpMigrator\Import\ImportMap;
use ItsJustVita\WpMigrator\Import\SourceType;
use ItsJustVita\WpMigrator\Models\SeoMeta;

/**
 * The titles and descriptions the import stored for published posts, by the
 * address each post has now.
 */
class ImportedSeo
{
    public function __construct(
        private readonly PostUrlIndex $posts,
        private readonly UrlResolver $resolver,
        private readonly ImportMap $map,
    ) {}

    /**
     * @return Generator<string, SeoMeta|null>
     */
    public function all(): Generator
    {
        $seen = [];

        foreach ($this->posts->all() as $post) {
            $to = $post->status === 'publish' ? $this->resolver->forPost($post) : null;
            $entry = $to === null || isset($seen[$to]) ? null : $this->map->find(SourceType::Post, $post->id);

            if ($to === null || $entry === null) {
                continue;
            }

            $seen[$to] = true;

            yield $to => SeoMeta::query()
                ->where('seoable_type', $entry->target_type)
                ->where('seoable_id', $entry->target_id)
                ->first();
        }
    }
}
