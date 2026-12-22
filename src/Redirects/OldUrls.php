<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Redirects;

use Generator;
use Illuminate\Config\Repository;
use ItsJustVita\WpMigrator\Content\Urls\AuthorReference;
use ItsJustVita\WpMigrator\Content\Urls\MediaUrls;
use ItsJustVita\WpMigrator\Content\Urls\PostUrlIndex;
use ItsJustVita\WpMigrator\Content\Urls\SiteUrls;
use ItsJustVita\WpMigrator\Content\Urls\TermIndex;
use ItsJustVita\WpMigrator\Content\Urls\UrlResolver;
use ItsJustVita\WpMigrator\Import\ImportMap;
use ItsJustVita\WpMigrator\Import\SourceType;
use ItsJustVita\WpMigrator\Models\Media;
use ItsJustVita\WpMigrator\Source\SourceStats;
use ItsJustVita\WpMigrator\Source\WpDatabase;

/**
 * Works out the URLs the old site answered to: the permalinks of posts,
 * pages and custom post types, category, tag and author archives, attachment
 * pages, the permalinks posts had before their slug or date was changed, and
 * the ?p=, ?page_id=, ?cat=, ?tag=, ?author= and ?attachment_id= forms that
 * work regardless of the permalink structure. A site that lived in a folder
 * has the folder in front of all of them.
 */
class OldUrls
{
    public function __construct(
        private readonly WpDatabase $db,
        private readonly PostUrlIndex $posts,
        private readonly TermIndex $terms,
        private readonly UrlResolver $resolver,
        private readonly ImportMap $map,
        private readonly MediaUrls $media,
        private readonly Repository $config,
        private readonly SourceStats $stats,
        private readonly SiteUrls $site,
    ) {}

    /**
     * The old addresses as the new application gets requests for them.
     *
     * @return Generator<int, RedirectCandidate>
     */
    public function candidates(): Generator
    {
        $front = RedirectPath::normalise($this->site->requestPath('/'));
        $targets = [];

        foreach ($this->addresses() as $candidate) {
            if ($candidate->public && $candidate->to !== null) {
                $targets[RedirectPath::normalise($candidate->to)] = true;
            }

            yield new RedirectCandidate(
                array_map($this->site->requestPath(...), $candidate->from),
                $candidate->to,
                $candidate->sourceId,
                $candidate->label,
                $candidate->public,
            );
        }

        if ($front !== '/' && ! isset($targets[$front])) {
            yield $this->frontPage($front, array_keys($targets));
        }
    }

    /**
     * The front page of a site that lived in a folder. Content of the new
     * site below its address speaks for an overview there, which a redirect
     * in the web server would hide.
     *
     * @param  list<array-key>  $targets
     */
    private function frontPage(string $front, array $targets): RedirectCandidate
    {
        foreach ($targets as $target) {
            if (str_starts_with((string) $target, $front.'/')) {
                return new RedirectCandidate([], null, 0, 'front page', obstacle: sprintf(
                    'The old front page %s has no redirect: the new site has content below this address, so its overview may be there. Add a redirect if nothing answers.',
                    $front,
                ));
            }
        }

        return new RedirectCandidate([$front], '/', 0, 'front page');
    }

    /**
     * From the front page of the old site on, in the order WP decides whose
     * address it is: public content first, then former permalinks. Drafts and
     * the like come last, since WP showed nothing there.
     *
     * @return Generator<int, RedirectCandidate>
     */
    private function addresses(): Generator
    {
        $structure = (string) $this->db->option('permalink_structure');
        $pretty = $structure !== '';

        yield from $this->posts(true);
        yield from $this->attachments($structure);

        // The archives of a blog list posts. Without posts they showed nothing, and the new site has no such archives.
        if ($this->posts->hasType('post')) {
            yield from $this->terms('category', $pretty ? $this->base('category_base', 'category') : null, 'cat');
            yield from $this->terms('post_tag', $pretty ? $this->base('tag_base', 'tag') : null, 'tag');
            yield from $this->authors($pretty);
        }

        yield from $this->formerPosts();
        yield from $this->posts(false);
    }

    /**
     * @return Generator<int, RedirectCandidate>
     */
    private function posts(bool $public): Generator
    {
        foreach ($this->posts->all() as $post) {
            if (($post->status === 'publish') !== $public) {
                continue;
            }

            $from = [];
            $path = $this->posts->oldPath($post->id);

            if ($path !== null) {
                $from[] = $path;
            }

            $from[] = '/?p='.$post->id;

            if ($post->type === 'page') {
                $from[] = '/?page_id='.$post->id;
            }

            yield new RedirectCandidate($from, $this->resolver->forPost($post), $post->id, $post->type.' '.$post->slug, $public);
        }
    }

    /**
     * @return Generator<int, RedirectCandidate>
     */
    private function formerPosts(): Generator
    {
        foreach ($this->posts->all() as $post) {
            $from = $this->posts->formerPaths($post->id);
            $to = $from === [] ? null : $this->resolver->forPost($post);

            if ($to !== null) {
                yield new RedirectCandidate($from, $to, $post->id, $post->type.' '.$post->slug);
            }
        }
    }

    /**
     * Attachment pages go to the file. An attachment's page lived below the
     * post it was uploaded to, or at the top level when it had none.
     *
     * @return Generator<int, RedirectCandidate>
     */
    private function attachments(string $structure): Generator
    {
        $rows = $this->db->table('posts')->where('post_type', 'attachment')->orderBy('ID')->get(['ID', 'post_name', 'post_parent']);

        foreach ($rows as $row) {
            $id = (int) $row->ID;
            $slug = rawurldecode((string) $row->post_name);
            $entry = $this->map->find(SourceType::Post, $id);

            if ($entry === null || $entry->target_type !== (new Media)->getMorphClass()) {
                continue;
            }

            $media = Media::query()->find($entry->target_id);

            if ($media === null || $media->path === '') {
                continue;
            }

            $from = [];

            if ($structure !== '' && $slug !== '') {
                $parentPath = $this->posts->oldPath((int) $row->post_parent);

                if ($parentPath !== null) {
                    $separator = ctype_digit($slug) || str_contains($structure, '%category%') ? '/attachment/' : '/';
                    $from[] = $parentPath.$separator.$slug;
                } else {
                    $from[] = '/'.$slug;
                }
            }

            $from[] = '/?attachment_id='.$id;

            yield new RedirectCandidate($from, $this->media->of($media), $id, 'attachment '.$slug);
        }
    }

    /**
     * @return Generator<int, RedirectCandidate>
     */
    private function terms(string $taxonomy, ?string $base, string $queryVar): Generator
    {
        foreach ($this->terms->taxonomy($taxonomy) as $term) {
            $from = [];

            if ($base !== null) {
                $from[] = '/'.$base.'/'.($taxonomy === 'category' ? $term->path : $term->slug);
            }

            $from[] = '/?'.$queryVar.'='.($queryVar === 'cat' ? $term->id : $term->slug);

            yield new RedirectCandidate($from, $this->resolver->forTerm($term), $term->id, $taxonomy.' '.$term->slug);
        }
    }

    /**
     * Authors with at least one post; WP has no archive for the others.
     *
     * @return Generator<int, RedirectCandidate>
     */
    private function authors(bool $pretty): Generator
    {
        $authors = $this->stats->authors(
            $this->config->array('wp-migrator.import.excluded_post_types'),
            $this->config->array('wp-migrator.import.post_statuses'),
        );

        foreach ($authors as $row) {
            $author = new AuthorReference($row['id'], $row['slug'], $row['name']);
            $from = $pretty ? ['/author/'.$author->nicename] : [];
            $from[] = '/?author='.$author->id;

            yield new RedirectCandidate($from, $this->resolver->forAuthor($author), $author->id, 'author '.$author->nicename);
        }
    }

    private function base(string $option, string $default): string
    {
        $base = trim((string) $this->db->option($option), '/');

        return $base === '' ? $default : $base;
    }
}
