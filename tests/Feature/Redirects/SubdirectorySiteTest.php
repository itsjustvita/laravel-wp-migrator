<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use ItsJustVita\WpMigrator\Http\Middleware\RedirectMissingPages;
use ItsJustVita\WpMigrator\Import\ImportOptions;
use ItsJustVita\WpMigrator\Import\ImportReport;
use ItsJustVita\WpMigrator\Import\ImportRunner;
use ItsJustVita\WpMigrator\Models\Media;
use ItsJustVita\WpMigrator\Models\Redirect;
use ItsJustVita\WpMigrator\Redirects\OldUrls;
use ItsJustVita\WpMigrator\Redirects\RedirectCandidate;

/*
 * A site that lived in a folder: https://old.example.com/site/. Requests for
 * its addresses carry the folder, so the redirects have to start with it.
 */

function importSubdirectory(): ImportReport
{
    return app(ImportRunner::class)->run(new ImportOptions(only: ['redirects']));
}

/**
 * @return array<string, string> old address => new URL
 */
function subdirectoryRedirects(): array
{
    return Redirect::query()->orderBy('id')->pluck('to_path', 'from_path')->all();
}

/**
 * @return list<string>
 */
function subdirectorySkipped(ImportReport $report): array
{
    return array_column($report->skippedItems(), 'reason');
}

beforeEach(function () {
    config()->set('app.url', 'https://new.example.com');
    config()->set('filesystems.disks.public.url', 'https://new.example.com/storage');
    Storage::forgetDisk('public');

    $site = $this->site = $this->source();
    $site->option('home', 'https://old.example.com/site');
    $site->option('siteurl', 'https://old.example.com/site');
    $site->option('permalink_structure', '/%year%/%postname%/');
    $this->author = $site->user(['user_login' => 'alice', 'user_nicename' => 'alice']);
    $this->hello = $site->post(['post_name' => 'hello', 'post_date' => '2026-03-04 10:00:00', 'post_author' => $this->author]);
    $this->contact = $site->page(['post_name' => 'contact', 'post_author' => $this->author]);
    $this->news = $site->term('category', 'News');
});

it('redirects the addresses of a site in a folder with the folder', function () {
    $this->site->postMeta($this->hello, '_wp_old_slug', 'hallo');

    $report = importSubdirectory();

    expect(subdirectoryRedirects())->toBe([
        '/site/2026/hello' => '/blog/hello',
        '/site?p='.$this->hello => '/blog/hello',
        '/site/contact' => '/contact',
        '/site?p='.$this->contact => '/contact',
        '/site?page_id='.$this->contact => '/contact',
        '/site/category/news' => '/blog/category/news',
        '/site?cat='.$this->news => '/blog/category/news',
        '/site/author/alice' => '/blog/author/alice',
        '/site?author='.$this->author => '/blog/author/alice',
        '/site/2026/hallo' => '/blog/hello',
        '/site' => '/',
    ])->and(subdirectorySkipped($report))->toBe([]);
});

it('answers the old addresses of a site in a folder', function () {
    importSubdirectory();
    app(Kernel::class)->pushMiddleware(RedirectMissingPages::class);

    foreach ([
        '/site/2026/hello/' => '/blog/hello',
        '/Site/2026/Hello' => '/blog/hello',
        '/site/?p='.$this->hello => '/blog/hello',
        '/site/?page_id='.$this->contact.'&utm_source=x' => '/contact?utm_source=x',
        '/site/' => '/',
        '/site?utm_source=x' => '/?utm_source=x',
    ] as $old => $new) {
        expect(rtrim((string) $this->get($old)->assertStatus(301)->headers->get('Location'), '/'))->toBe(rtrim(url($new), '/'), $old);
    }

    // Without the folder nothing ever lived there.
    $this->get('/2026/hello')->assertNotFound();
});

it('answers addresses with an ID also where the new site has a page', function () {
    Route::get('/site', fn (): string => 'overview');
    app(Kernel::class)->pushMiddleware(RedirectMissingPages::class);
    importSubdirectory();

    $this->get('/site')->assertOk()->assertSee('overview');
    $this->get('/site?page=2')->assertOk();
    $this->get('/site?p=999')->assertOk();
    $this->get('/site/?p='.$this->hello)->assertRedirect('/blog/hello');
});

it('writes no redirect where old and new address are the same', function () {
    $this->site->option('home', 'https://old.example.com/blog');
    $this->site->option('permalink_structure', '/%postname%/');

    $report = importSubdirectory();
    $redirects = subdirectoryRedirects();

    expect($redirects)->not->toHaveKeys(['/blog/hello'])
        ->and($redirects)->not->toHaveKeys(['/hello'])
        ->and($redirects)->not->toHaveKeys(['/blog/category/news'])
        ->and($redirects['/blog/contact'])->toBe('/contact')
        ->and($redirects['/blog?p='.$this->hello])->toBe('/blog/hello')
        // The new site has its posts below /blog, so an overview belongs there.
        ->and($redirects)->not->toHaveKeys(['/blog'])
        ->and(subdirectorySkipped($report))->toBe(['The old front page /blog has no redirect: the new site has content below this address, so its overview may be there. Add a redirect if nothing answers.']);
});

it('redirects the old front page although a draft or a page with a similar name is there', function () {
    $this->site->page(['post_name' => 'site', 'post_status' => 'draft', 'post_author' => $this->author]);
    $this->site->page(['post_name' => 'sitemap', 'post_author' => $this->author]);

    $report = importSubdirectory();

    expect(subdirectoryRedirects()['/site'])->toBe('/')
        ->and(subdirectorySkipped($report))->toBe([]);
});

it('has no address for the front page of a site without a folder', function () {
    $this->site->option('home', 'https://old.example.com');

    $labels = array_map(fn (RedirectCandidate $candidate): string => $candidate->label, iterator_to_array(app(OldUrls::class)->candidates(), false));

    expect($labels)->toContain('page contact')->not->toContain('front page');
});

it('says nothing about the old front page when a page of the new site is there', function () {
    $this->site->option('home', 'https://old.example.com/blog');
    $this->site->page(['post_name' => 'blog', 'post_author' => $this->author]);

    $report = importSubdirectory();

    expect(subdirectoryRedirects())->not->toHaveKeys(['/blog'])
        ->and(subdirectoryRedirects()['/blog/blog'])->toBe('/blog')
        ->and(subdirectorySkipped($report))->toBe([]);
});

it('leaves out the folder the new application lives in itself', function (string $home, string $app, string $expected) {
    $this->site->option('home', $home);
    config()->set('app.url', $app);
    config()->set('wp-migrator.urls.patterns.page', '/pages/{path}');

    importSubdirectory();

    expect(array_search('/pages/contact', subdirectoryRedirects(), true))->toBe($expected);
})->with([
    'the same folder' => ['https://old.example.com/site', 'https://old.example.com/site/', '/contact'],
    'the same folder in another case' => ['https://old.example.com/Site', 'https://old.example.com/site', '/contact'],
    'a folder above' => ['https://old.example.com/a/site', 'https://old.example.com/a', '/site/contact'],
    'a folder with a similar name' => ['https://old.example.com/site', 'https://old.example.com/si', '/site/contact'],
    'a host that only ends like a local one' => ['https://old.latest/site', 'https://new.example.com', '/site/contact'],
    'no folder' => ['https://old.example.com', 'https://old.example.com/site', '/contact'],
]);

it('ignores the folder of a local copy, which visitors never saw', function (string $home) {
    $this->site->option('home', $home);

    importSubdirectory();

    expect(subdirectoryRedirects())->toHaveKey('/2026/hello')->not->toHaveKeys(['/site/2026/hello']);
})->with([
    'http://localhost/site',
    'http://localhost:8888/site',
    'http://127.0.0.1/site',
    'http://[::1]/site',
    'https://client.test/site',
    'https://client.local/site',
    'https://client.localhost/site',
]);

it('takes the folder from the configured address of the old site', function (string $configured, string $expected) {
    $this->site->option('home', 'https://staging.example.net/client');
    config()->set('wp-migrator.source.site_url', $configured);

    importSubdirectory();

    expect(array_search('/contact', subdirectoryRedirects(), true) ?: null)->toBe($expected);
})->with([
    'without a folder' => ['https://old.example.com', '/?p=2'],
    'with a folder' => ['https://old.example.com/site/', '/site/contact'],
    'without a scheme' => ['old.example.com/site', '/site/contact'],
]);

it('reads the rules of each plugin the way it stores them', function (Closure $rules) {
    config()->set('wp-migrator.urls.patterns.page', '/pages/{path}');
    $rules($this->site);

    $report = importSubdirectory();
    $redirects = subdirectoryRedirects();

    expect($redirects['/site/promo'])->toBe('/blog/hello')
        ->and($redirects['/site/enquiry'])->toBe('/pages/contact')
        ->and($redirects)->not->toHaveKeys(['/promo'])
        ->and($report->unresolvedReferences())->toBe([])
        ->and(subdirectorySkipped($report))->toBe([]);
})->with([
    // The address as the server sees it.
    'Redirection' => [function ($site): void {
        $site->redirectionRule('/site/promo', '/site/2026/hello/');
        $site->redirectionRule('/site/enquiry/', 'https://old.example.com/site/contact');
    }],
    // From the front page of the site on.
    'Rank Math' => [function ($site): void {
        $site->rankMathRule('promo', 'https://old.example.com/site/2026/hello/');
        $site->rankMathRule('site/enquiry', '/contact');
    }],
    'Yoast SEO Premium' => [function ($site): void {
        $site->yoastRedirects([
            ['origin' => 'promo', 'url' => '2026/hello', 'type' => 301, 'format' => 'plain'],
            ['origin' => 'enquiry', 'url' => '/site/contact', 'type' => 301, 'format' => 'plain'],
        ]);
    }],
    // Sources from the front page on, targets as the browser reads them.
    'Safe Redirect Manager' => [function ($site): void {
        $site->safeRedirectRule('/promo', '/site/2026/hello');
        $site->safeRedirectRule('/enquiry', 'https://old.example.com/site/contact');
    }],
]);

it('reads a page called like the folder', function () {
    $this->site->rankMathRule('site', '/contact');
    $this->site->redirectionRule('/sitemap', '/site/contact');

    $report = importSubdirectory();

    expect(subdirectoryRedirects()['/site/site'])->toBe('/contact')
        // WP in the folder never saw this address.
        ->and(subdirectorySkipped($report))->toBe(['Redirection rule "/sitemap" to "/site/contact": it has no address of the old site as its source']);
});

it('keeps targets outside of the folder and reports them', function () {
    $this->site->post(['post_name' => 'shop', 'post_date' => '2026-03-04 10:00:00', 'post_author' => $this->author]);
    $path = $this->site->redirectionRule('/site/a', '/shop/');
    $url = $this->site->redirectionRule('/site/b', 'https://old.example.com/shop/');
    $unknown = $this->site->redirectionRule('/site/c', '/site/gone/?x=1');
    $this->site->redirectionRule('/site/d', 'https://shop.example.org/');
    $bare = $this->site->redirectionRule('/site/e', 'shop');

    $report = importSubdirectory();
    $redirects = subdirectoryRedirects();

    expect($redirects['/site/a'])->toBe('/shop')
        ->and($redirects['/site/b'])->toBe('https://old.example.com/shop/')
        ->and($redirects['/site/c'])->toBe('/site/gone?x=1')
        ->and($redirects['/site/d'])->toBe('https://shop.example.org/')
        ->and($redirects['/site/e'])->toBe('/shop')
        ->and(array_column($report->unresolvedReferences(), 'source_id'))->toBe([$path, $url, $unknown, $bare])
        ->and(subdirectorySkipped($report))->toBe([]);
});

it('follows chains and leaves the front page and files of the folder alone', function () {
    Media::create(['disk' => 'public', 'path' => 'wp-uploads/2026/01/prices.pdf']);
    $this->site->redirectionRule('/site/one', '/site/two');
    $this->site->redirectionRule('/site/two', '/site/2026/hello');
    $this->site->redirectionRule('/site/archive', '/site/category/news/');
    $this->site->redirectionRule('/site/by-id', '/site/?cat='.$this->news);
    $this->site->redirectionRule('/site/', '/site/contact');
    $this->site->redirectionRule('/site/home', 'https://old.example.com/site');
    $this->site->redirectionRule('/site/prices.pdf', '/site/wp-content/uploads/2026/01/prices.pdf');
    $this->site->redirectionRule('/site/2026/hello', '/site/2026/hello/');

    $report = importSubdirectory();
    $redirects = subdirectoryRedirects();

    expect($redirects['/site/one'])->toBe('/blog/hello')
        ->and($redirects['/site/two'])->toBe('/blog/hello')
        ->and($redirects['/site/archive'])->toBe('/blog/category/news')
        ->and($redirects['/site/by-id'])->toBe('/blog/category/news')
        ->and($redirects['/site/home'])->toBe('/')
        ->and($redirects['/site/prices.pdf'])->toBe('/storage/wp-uploads/2026/01/prices.pdf')
        ->and($redirects['/site/2026/hello'])->toBe('/blog/hello')
        ->and($redirects['/site'])->toBe('/')
        ->and(subdirectorySkipped($report))->toBe(['Redirection rule "/site/" to "/site/contact": it starts at the front page']);
});

it('changes nothing on a second run', function () {
    $created = importSubdirectory()->counts()['redirects']['created'];

    expect(importSubdirectory()->counts()['redirects'])->toMatchArray(['created' => 0, 'updated' => 0, 'unchanged' => $created]);
});

it('shows the folder in wp:check', function () {
    Artisan::call('wp:check');
    expect(Artisan::output())->toMatch('/Old addresses \.+ start with \/site\s*$/m');

    $this->site->option('home', 'https://old.example.com');
    Artisan::call('wp:check');
    expect(Artisan::output())->not->toContain('Old addresses');
});
