<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Source\Readers;

final readonly class TermFilter
{
    /**
     * @param  list<string>|null  $taxonomies  null means every taxonomy the import does not leave out
     */
    public function __construct(
        public ?array $taxonomies = null,
    ) {}
}
