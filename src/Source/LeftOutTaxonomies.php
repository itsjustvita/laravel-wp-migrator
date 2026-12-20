<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Source;

use Illuminate\Config\Repository;
use Illuminate\Database\Query\Builder;

/**
 * The taxonomies the import leaves out: those in import.excluded_taxonomies,
 * and those whose terms are attached only to posts of post types it leaves
 * out, such as the product categories of a shop whose products are left out.
 * Terms on nothing yet, or on objects that are not posts, count as used.
 */
class LeftOutTaxonomies
{
    /** @var list<string>|null */
    private ?array $onlyOnLeftOutTypes = null;

    public function __construct(
        private readonly WpDatabase $db,
        private readonly Repository $config,
    ) {}

    /**
     * @return list<string>
     */
    public function all(): array
    {
        return array_values(array_unique([...$this->configured(), ...$this->onlyOnLeftOutTypes()]));
    }

    /**
     * @return list<string>
     */
    public function configured(): array
    {
        return array_values(array_map(strval(...), $this->config->array('wp-migrator.import.excluded_taxonomies')));
    }

    /**
     * The taxonomies not excluded by name whose terms are attached only to
     * posts of left-out post types. Read once per instance, since the term
     * reader asks for every batch.
     *
     * @return list<string>
     */
    public function onlyOnLeftOutTypes(): array
    {
        if ($this->onlyOnLeftOutTypes !== null) {
            return $this->onlyOnLeftOutTypes;
        }

        $types = array_values(array_map(strval(...), $this->config->array('wp-migrator.import.excluded_post_types')));

        if ($types === []) {
            return $this->onlyOnLeftOutTypes = [];
        }

        $posts = $this->db->tableName('posts');

        // Attached to something, and to nothing but posts of left-out types.
        $attached = $this->taxonomies(fn (Builder $query) => $query);
        $elsewhere = $this->taxonomies(fn (Builder $query) => $query->where(
            fn (Builder $query) => $query->whereNull($posts.'.ID')->orWhereNotIn($posts.'.post_type', $types),
        ));

        return $this->onlyOnLeftOutTypes = array_values(array_diff($attached, $elsewhere));
    }

    /**
     * The taxonomies with a term attached to an object the condition selects.
     *
     * @param  callable(Builder): mixed  $objects
     * @return list<string>
     */
    private function taxonomies(callable $objects): array
    {
        $taxonomies = $this->db->tableName('term_taxonomy');
        $relationships = $this->db->tableName('term_relationships');
        $posts = $this->db->tableName('posts');

        $query = $this->db->table('term_taxonomy')
            ->join($relationships, $relationships.'.term_taxonomy_id', '=', $taxonomies.'.term_taxonomy_id')
            ->leftJoin($posts, $posts.'.ID', '=', $relationships.'.object_id')
            ->whereNotIn($taxonomies.'.taxonomy', $this->configured());

        $objects($query);

        return array_values(array_map(strval(...), $query->distinct()->pluck($taxonomies.'.taxonomy')->all()));
    }
}
