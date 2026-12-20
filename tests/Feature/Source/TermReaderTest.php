<?php

declare(strict_types=1);

use ItsJustVita\WpMigrator\Source\Dto\SourceTerm;
use ItsJustVita\WpMigrator\Source\Readers\TermFilter;
use ItsJustVita\WpMigrator\Source\Readers\TermReader;

it('reads terms parents first with their meta', function () {
    $site = $this->source();
    $parent = $site->term('category', 'Parent', ['description' => 'Top level']);
    $child = $site->term('category', 'Child', ['parent' => $parent]);
    $grandchild = $site->term('category', 'Grandchild', ['parent' => $child]);
    $tag = $site->term('post_tag', 'php');
    $site->termMeta($child, 'color', 'red');

    $terms = app(TermReader::class)->all(new TermFilter);

    expect(array_map(fn (SourceTerm $term) => $term->id, $terms))->toBe([$parent, $tag, $child, $grandchild]);

    $childTerm = $terms[2];

    expect($childTerm->taxonomy)->toBe('category')
        ->and($childTerm->name)->toBe('Child')
        ->and($childTerm->slug)->toBe('child')
        ->and($childTerm->parentId)->toBe($parent)
        ->and($childTerm->taxonomyId)->toBeInt()
        ->and($childTerm->meta->get('color'))->toBe('red')
        ->and($terms[0]->description)->toBe('Top level')
        ->and($terms[0]->parentId)->toBeNull();
});

it('skips menu and other internal taxonomies and filters by taxonomy', function () {
    $site = $this->source();
    $category = $site->term('category', 'News');
    $tag = $site->term('post_tag', 'php');
    $site->term('nav_menu', 'Main');
    $site->term('link_category', 'Links');
    $site->term('wp_theme', 'twentytwentyfour');
    // What plugins keep as terms without it being content: the type and visibility of products, the groups of a cookie banner.
    $site->term('product_type', 'simple');
    $site->term('product_visibility', 'featured');
    $site->term('product_shipping_class', 'bulky');
    $site->term('rcb-cookie-group', 'Essential');

    $reader = app(TermReader::class);
    $ids = fn (TermFilter $filter) => array_map(fn (SourceTerm $term) => $term->id, $reader->all($filter));

    expect($ids(new TermFilter))->toBe([$category, $tag])
        ->and($ids(new TermFilter(taxonomies: ['post_tag'])))->toBe([$tag])
        ->and($reader->count(new TermFilter))->toBe(2);
});

it('leaves out the taxonomies whose terms belong only to post types the import leaves out', function () {
    config()->set('wp-migrator.import.excluded_post_types', [...config('wp-migrator.import.excluded_post_types'), 'product']);
    $site = $this->source();
    $product = $site->post(['post_type' => 'product', 'post_title' => 'Boot']);
    $post = $site->post(['post_title' => 'Hello']);
    $shoes = $site->term('product_cat', 'Shoes');
    $site->attachTerm($product, $shoes);
    // On a product and on a post: kept.
    $sale = $site->term('label', 'Sale');
    $site->attachTerm($product, $sale);
    $site->attachTerm($post, $sale);
    // On nothing yet: kept.
    $jazz = $site->term('genre', 'Jazz');
    // On something that is not a post, as with the taxonomies some plugins give users: kept.
    $team = $site->term('user_group', 'Team');
    $site->attachTerm(9999, $team);
    $site->attachTerm($product, $team);

    $reader = app(TermReader::class);
    $ids = fn (TermFilter $filter) => array_map(fn (SourceTerm $term) => $term->id, $reader->all($filter));

    expect($ids(new TermFilter))->toBe([$sale, $jazz, $team])
        ->and($reader->count(new TermFilter))->toBe(3)
        ->and($reader->existing([$shoes, $sale], new TermFilter))->toBe([$sale])
        // Asked for by name, a taxonomy is read anyway.
        ->and($ids(new TermFilter(taxonomies: ['product_cat'])))->toBe([$shoes]);

    // Once products are imported, so are their categories.
    config()->set('wp-migrator.import.excluded_post_types', array_values(array_diff(config('wp-migrator.import.excluded_post_types'), ['product'])));

    expect(array_map(fn (SourceTerm $term) => $term->id, app(TermReader::class)->all(new TermFilter)))->toBe([$shoes, $sale, $jazz, $team]);
});
