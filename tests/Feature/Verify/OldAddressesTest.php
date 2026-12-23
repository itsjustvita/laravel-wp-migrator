<?php

declare(strict_types=1);

use ItsJustVita\WpMigrator\Import\ImportOptions;
use ItsJustVita\WpMigrator\Import\ImportRunner;
use ItsJustVita\WpMigrator\Models\Redirect;
use ItsJustVita\WpMigrator\Verify\ImportedSeo;
use ItsJustVita\WpMigrator\Verify\OldAddress;
use ItsJustVita\WpMigrator\Verify\OldAddresses;

/**
 * @return array<string, OldAddress> by path
 */
function oldAddresses(): array
{
    app(ImportRunner::class)->run(new ImportOptions);

    return array_column(array_map(fn (OldAddress $address): array => [$address->path, $address], app(OldAddresses::class)->all()), 1, 0);
}

beforeEach(function () {
    config()->set('app.url', 'https://new.example.com');

    $this->site = $this->source();
    $this->site->option('home', 'https://old.example.com');
    $this->site->option('siteurl', 'https://old.example.com');
    $this->site->option('permalink_structure', '/%year%/%postname%/');
    $this->hello = $this->site->post(['post_name' => 'hello', 'post_date' => '2026-03-04 10:00:00']);
});

it('ends addresses like the permalinks of the old site', function (string $structure, string $path) {
    $this->site->option('permalink_structure', $structure);

    expect(oldAddresses())->toHaveKeys(['/', $path, '/?p='.$this->hello])->not->toHaveKey('/?p='.$this->hello.'/');
})->with([
    'with a slash' => ['/%year%/%postname%/', '/2026/hello/'],
    'without' => ['/%year%/%postname%', '/2026/hello'],
]);

it('knows where an address should lead', function () {
    expect(oldAddresses()['/2026/hello/'])->toEqual(new OldAddress('/2026/hello/', '/blog/hello', 'post hello', redirected: true))
        ->and(oldAddresses()['/'])->toEqual(new OldAddress('/', null, 'front page'));
});

it('starts at the folder the old site lived in', function () {
    $this->site->option('home', 'https://old.example.com/site');

    expect(oldAddresses())->toHaveKeys(['/site', '/site/2026/hello/', '/site?p='.$this->hello])
        ->not->toHaveKey('/')
        ->and(oldAddresses()['/site']->target)->toBe('/');
});

it('accepts the content that has an address now', function () {
    config()->set('wp-migrator.urls.patterns', ['post' => '/{slug}', 'page' => '/pages/{path}']);
    $this->site->post(['post_name' => 'contact', 'post_date' => '2026-03-05 10:00:00']);
    $this->site->page(['post_name' => 'contact']);

    $addresses = oldAddresses();

    // The post took the address of the page, so there is no redirect from it.
    expect($addresses['/contact/'])->toEqual(new OldAddress('/contact/', '/contact', 'page contact'))
        ->and($addresses['/2026/contact/']->target)->toBe('/contact');
});

it('checks rules at the address of a draft, but not the draft', function () {
    $draft = $this->site->post(['post_name' => 'sale', 'post_status' => 'draft', 'post_date' => '2026-03-05 10:00:00']);
    $this->site->redirectionRule('/2026/sale', 'https://shop.example.net/');

    $addresses = oldAddresses();

    expect($addresses['/2026/sale']->target)->toBe('https://shop.example.net/')
        ->and(Redirect::query()->where('from_path', '/?p='.$draft)->exists())->toBeTrue()
        ->and($addresses)->not->toHaveKey('/?p='.$draft);
});

it('checks an address a draft shares with a published post', function () {
    $this->site->post(['post_name' => 'hello', 'post_status' => 'draft', 'post_date' => '2026-05-05 10:00:00']);

    expect(oldAddresses()['/2026/hello/'])->toEqual(new OldAddress('/2026/hello/', '/blog/hello', 'post hello', redirected: true));
});

it('names the content that lives at an address rather than what lived there before', function () {
    $other = $this->site->post(['post_name' => 'other', 'post_date' => '2026-03-05 10:00:00']);
    $this->site->postMeta($other, '_wp_old_slug', 'hello');

    expect(oldAddresses()['/2026/hello/'])->toEqual(new OldAddress('/2026/hello/', '/blog/hello', 'post hello', redirected: true));
});

it('gives each page of the new site once', function () {
    config()->set('wp-migrator.urls.patterns', ['*' => '/{slug}']);
    $this->site->page(['post_name' => 'hello', 'post_title' => 'The page']);
    app(ImportRunner::class)->run(new ImportOptions);

    $pages = [];

    foreach (app(ImportedSeo::class)->all() as $address => $seo) {
        $pages[] = [$address, $seo?->title];
    }

    expect($pages)->toHaveCount(1)->and($pages[0][0])->toBe('/hello')->and($pages[0][1])->not->toContain('The page');
});
