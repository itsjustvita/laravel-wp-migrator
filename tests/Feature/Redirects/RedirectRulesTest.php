<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use ItsJustVita\WpMigrator\Import\ImportOptions;
use ItsJustVita\WpMigrator\Import\ImportReport;
use ItsJustVita\WpMigrator\Import\ImportRunner;
use ItsJustVita\WpMigrator\Models\Media;
use ItsJustVita\WpMigrator\Models\Post;
use ItsJustVita\WpMigrator\Models\Redirect;
use ItsJustVita\WpMigrator\Redirects\Rules\RedirectRules;

function importRules(ImportOptions $options = new ImportOptions(only: ['redirects'])): ImportReport
{
    return app(ImportRunner::class)->run($options);
}

/**
 * The redirect stored for an old address: its target, with the status code
 * in front when it is not 301.
 */
function redirectOf(string $from): ?string
{
    $redirect = Redirect::query()->where('from_path', $from)->first();

    return $redirect === null ? null : ($redirect->status_code === 301 ? '' : $redirect->status_code.' ').$redirect->to_path;
}

/**
 * @return list<string>
 */
function leftOut(ImportReport $report): array
{
    return array_column($report->skippedItems(), 'reason');
}

beforeEach(function () {
    Storage::fake('public');
    config()->set('wp-migrator.media.download_missing', false);

    $site = $this->site = $this->source();
    $site->option('home', 'https://old.example.com');
    $site->option('permalink_structure', '/%year%/%postname%/');
    $this->hello = $site->post(['post_name' => 'hello', 'post_date' => '2026-03-04 10:00:00']);
    $this->contact = $site->page(['post_name' => 'contact']);
});

it('carries over the rules of each plugin', function (Closure $rule) {
    $rule($this->site);

    $report = importRules();

    expect(redirectOf('/promo'))->toBe('/blog/hello')
        ->and(redirectOf('/shop'))->toBe('302 https://shop.example.org/start?a=1')
        ->and(leftOut($report))->toBe([])
        ->and($report->unresolvedReferences())->toBe([]);
})->with([
    'Redirection' => [function ($site): void {
        $site->redirectionRule('/promo', '/2026/hello/');
        $site->redirectionRule('/shop/', 'https://shop.example.org/start?a=1', ['action_code' => 302]);
    }],
    'Rank Math' => [function ($site): void {
        $site->option('rank_math_modules', serialize(['link-counter', 'redirections']));
        $site->rankMathRule('promo', 'https://old.example.com/2026/hello/');
        $site->rankMathRule('shop/', 'https://shop.example.org/start?a=1', ['header_code' => 302]);
    }],
    'Yoast SEO Premium' => [function ($site): void {
        $site->yoastRedirects([
            ['origin' => 'promo', 'url' => '2026/hello', 'type' => 301, 'format' => 'plain'],
            ['origin' => '/shop', 'url' => 'https://shop.example.org/start?a=1', 'type' => '302', 'format' => 'plain'],
        ]);
    }],
    'Safe Redirect Manager' => [function ($site): void {
        $site->safeRedirectRule('/promo', '/2026/hello');
        $site->safeRedirectRule('/shop/', 'https://shop.example.org/start?a=1', 302);
    }],
]);

it('leaves out rules that are switched off', function () {
    $this->site->redirectionRule('/a', '/contact', ['status' => 'disabled']);
    $this->site->rankMathRule('b', '/contact', ['status' => 'inactive']);
    $this->site->rankMathRule('c', '/contact', ['status' => 'trashed']);
    $this->site->safeRedirectRule('/d', '/contact', attributes: ['post_status' => 'draft']);

    expect(leftOut(importRules()))->toBe([])
        ->and(Redirect::query()->whereIn('from_path', ['/a', '/b', '/c', '/d'])->count())->toBe(0);
});

it('reads no Rank Math rules while its redirections are switched off', function () {
    $this->site->option('rank_math_modules', serialize(['link-counter']));
    $this->site->rankMathRule('promo', '/contact');

    importRules();

    expect(redirectOf('/promo'))->toBeNull();
});

it('imports no plugin rules when the configuration says so', function () {
    config()->set('wp-migrator.redirects.plugin_rules', false);
    $this->site->redirectionRule('/promo', '/contact');

    importRules();

    expect(redirectOf('/promo'))->toBeNull()
        ->and(redirectOf('/2026/hello'))->toBe('/blog/hello')
        ->and(app(RedirectRules::class)->all())->toBe([]);
});

it('reports rules the redirects table cannot hold', function () {
    $regex = $this->site->redirectionRule('^/shop/(.*)', '/x/$1', ['regex' => 1]);
    $this->site->redirectionRule('/members', serialize(['logged_in' => '/a', 'logged_out' => '/b']), ['match_type' => 'login']);
    $this->site->redirectionRule('/proxy', '/contact', ['action_type' => 'pass', 'action_code' => 0]);
    $this->site->redirectionRule('/gone', '', ['action_type' => 'error', 'action_code' => 410]);
    $this->site->rankMathRule([
        ['pattern' => 'one', 'comparison' => 'exact'],
        ['pattern' => 'two', 'comparison' => 'contains'],
        ['pattern' => 'three/(.*)', 'comparison' => 'regex'],
    ], '/contact');
    $this->site->yoastRedirects([['origin' => 'old/(.*)', 'url' => 'new/$1', 'type' => 301, 'format' => 'regex']]);
    $this->site->safeRedirectRule('/wild/*', '/contact');
    $this->site->safeRedirectRule('/news-[0-9]+', '/contact', regex: true);
    $this->site->safeRedirectRule('/secret', '', 403);

    $report = importRules();

    expect(leftOut($report))->toBe([
        'Redirection rule "^/shop/(.*)" to "/x/$1": it uses a regular expression',
        'Redirection rule "/members": it depends on more than the address (login)',
        'Redirection rule "/proxy" to "/contact": it does something else than redirect (pass)',
        'Redirection rule "/gone": it answers with status 410 instead of redirecting',
        'Rank Math rule "two" to "/contact": it matches only a part of the address',
        'Rank Math rule "three/(.*)" to "/contact": it uses a regular expression',
        'Yoast SEO Premium rule "old/(.*)" to "new/$1": it uses a regular expression',
        'Safe Redirect Manager rule "/wild/*" to "/contact": it uses a wildcard',
        'Safe Redirect Manager rule "/news-[0-9]+" to "/contact": it uses a regular expression',
        'Safe Redirect Manager rule "/secret": it answers with status 403 instead of redirecting',
    ])->and($report->skippedItems()[0]['source_id'])->toBe($regex)
        ->and(redirectOf('/one'))->toBe('/contact')
        ->and($report->counts()['redirects']['skipped'])->toBe(10);
});

it('reports rules without a usable source or target', function () {
    $this->site->redirectionRule('/', '/contact');
    $this->site->redirectionRule('/empty', '');
    $this->site->redirectionRule('/app', 'intent://open');
    $this->site->redirectionRule('/'.str_repeat('a', 500), '/contact');
    $this->site->redirectionRule('/long', 'https://x.example/'.str_repeat('a', 2048));
    $this->site->yoastRedirects([
        ['origin' => 'https://other.example/x', 'url' => '/contact', 'type' => 301],
        ['origin' => 'contact#form', 'url' => '/x', 'type' => 301],
    ]);

    expect(array_map(fn (string $reason): string => substr($reason, (int) strrpos($reason, ': it ') + 5), leftOut(importRules())))->toBe([
        'starts at the front page',
        'has no target',
        'has a target that is no web address',
        'has a source that is too long',
        'has no address of the old site as its source',
        'has no address of the old site as its source',
        'has a target that is too long',
    ]);
});

it('gives a target the URL its content has now', function (string $target, string $expected) {
    $news = $this->site->term('category', 'News');
    $renamed = $this->site->post(['post_name' => 'new-name', 'post_date' => '2026-03-04 10:00:00']);
    $this->site->postMeta($renamed, '_wp_old_slug', 'old-name');
    $this->site->redirectionRule('/promo', str_replace(['{hello}', '{news}'], [(string) $this->hello, (string) $news], $target));

    $report = importRules();

    expect(redirectOf('/promo'))->toBe($expected)
        ->and($report->unresolvedReferences())->toBe([]);
})->with([
    'a path' => ['/2026/hello', '/blog/hello'],
    'another case and a slash' => ['/2026/Hello/', '/blog/hello'],
    'the full address' => ['http://www.old.example.com/2026/hello/', '/blog/hello'],
    'without a scheme' => ['//old.example.com/2026/hello', '/blog/hello'],
    'the full address with a port' => ['https://old.example.com:443/2026/hello', '/blog/hello'],
    'the full address with a login' => ['https://user:secret@old.example.com/2026/hello', '/blog/hello'],
    'the front page with a login' => ['https://user:secret@old.example.com/', '/'],
    'an at sign in the path' => ['https://old.example.com/2026/hello?mail=a@evil.example', '/blog/hello?mail=a@evil.example'],
    'a query and a fragment' => ['/contact/?subject=x#form', '/contact?subject=x#form'],
    'the ID of a post' => ['/?p={hello}', '/blog/hello'],
    'the ID of a post with a fragment' => ['https://old.example.com/?p={hello}#more', '/blog/hello#more'],
    'an archive' => ['/category/news/', '/blog/category/news'],
    'an archive by ID' => ['/?cat={news}', '/blog/category/news'],
    'an earlier slug' => ['/2026/old-name/', '/blog/new-name'],
    'an earlier permalink structure' => ['/2019/05/hello/', '/blog/hello'],
    'the front page' => ['https://old.example.com', '/'],
    'the front page with a fragment' => ['/#contact', '/#contact'],
    'a search' => ['/?s=shoes', '/?s=shoes'],
]);

it('leads to the imported file', function () {
    $uploads = sys_get_temp_dir().'/wp-migrator-uploads-'.uniqid();
    File::ensureDirectoryExists($uploads.'/2026/01');
    file_put_contents($uploads.'/2026/01/prices.pdf', 'pdf');
    config()->set('wp-migrator.source.uploads_path', $uploads);
    $file = $this->site->attachment(['post_name' => 'prices', 'post_mime_type' => 'application/pdf']);
    $this->site->postMeta($file, '_wp_attached_file', '2026/01/prices.pdf');
    $this->site->redirectionRule('/prices.pdf', 'https://old.example.com/wp-content/uploads/2026/01/prices.pdf');
    $missing = $this->site->redirectionRule('/old.pdf', '/wp-content/uploads/2019/old.pdf');

    $report = importRules(new ImportOptions);
    File::deleteDirectory($uploads);

    expect(redirectOf('/prices.pdf'))->toBe('/storage/wp-uploads/2026/01/prices.pdf')
        ->and(redirectOf('/old.pdf'))->toBe('/wp-content/uploads/2019/old.pdf')
        ->and(array_column(array_filter($report->unresolvedReferences(), fn (array $reference): bool => $reference['importer'] === 'redirects'), 'source_id'))->toBe([$missing]);
});

it('leads to the imported file of a site in a subdirectory', function () {
    $this->site->option('home', 'https://old.example.com/site');
    Media::create(['disk' => 'public', 'path' => 'wp-uploads/2026/01/prices.pdf']);
    $this->site->redirectionRule('/site/prices.pdf', '/site/wp-content/uploads/2026/01/prices.pdf');

    importRules();

    expect(redirectOf('/site/prices.pdf'))->toBe('/storage/wp-uploads/2026/01/prices.pdf');
});

it('leads to the published post when a draft has its earlier address now', function () {
    $this->site->postMeta($this->hello, '_wp_old_slug', 'hallo');
    $this->site->post(['post_name' => 'hallo', 'post_status' => 'draft', 'post_date' => '2026-03-04 10:00:00']);
    $this->site->redirectionRule('/promo', '/2026/hallo');

    importRules();

    expect(redirectOf('/promo'))->toBe('/blog/hello');
});

it('keeps a target it does not know and reports it', function () {
    $id = $this->site->redirectionRule('/promo', 'https://old.example.com/shop/?ref=a#top');

    $report = importRules();

    expect(redirectOf('/promo'))->toBe('/shop?ref=a#top')
        ->and($report->unresolvedReferences())->toBe([[
            'importer' => 'redirects',
            'source_id' => $id,
            'kind' => 'target of',
            'reference' => 'Redirection rule "/promo" to "https://old.example.com/shop/?ref=a#top"',
        ]]);
});

it('follows rules that lead to further rules', function () {
    $this->site->redirectionRule('/2019', '/2020/');
    $this->site->redirectionRule('/2020', '/2021?x=1');
    $this->site->redirectionRule('/2021', '/2026/hello');
    $this->site->redirectionRule('/now', '/later');
    $this->site->redirectionRule('/later', '/contact', ['action_code' => 307]);

    importRules();

    expect(redirectOf('/2019'))->toBe('/blog/hello')
        ->and(redirectOf('/2020'))->toBe('/blog/hello')
        ->and(redirectOf('/2021'))->toBe('/blog/hello')
        ->and(redirectOf('/now'))->toBe('307 /contact')
        ->and(redirectOf('/later'))->toBe('307 /contact');
});

it('leaves out rules that lead in a circle', function () {
    $this->site->redirectionRule('/a', '/b');
    $this->site->redirectionRule('/b', '/a/');
    $this->site->redirectionRule('/into', '/a');

    $report = importRules();

    expect(leftOut($report))->toBe([
        'Redirection rule "/a" to "/b": it leads back to itself',
        'Redirection rule "/b" to "/a/": it leads back to itself',
        'Redirection rule "/into" to "/a": it leads back to itself',
    ])->and(redirectOf('/a'))->toBeNull();
});

it('lets a rule win over the content at its address, as the plugins do', function () {
    $this->site->redirectionRule('/2026/hello', '/contact');

    importRules();

    expect(redirectOf('/2026/hello'))->toBe('/contact')
        ->and(redirectOf('/?p='.$this->hello))->toBe('/blog/hello');
});

it('does not redirect away from an address the new site uses', function () {
    $this->site->redirectionRule('/contact', '/2026/hello');

    $report = importRules();

    expect(redirectOf('/contact'))->toBeNull()
        ->and(leftOut($report))->toBe(['Redirection rule "/contact" to "/2026/hello": it starts at an address the new site uses for its content']);
});

it('drops rules that change nothing without a word', function () {
    // The slash or the case, and an address the new site brings back.
    $this->site->redirectionRule('/2026/hello', 'https://old.example.com/2026/hello/');
    $this->site->redirectionRule('/blog/hello', '/2026/hello');

    $report = importRules();

    expect(redirectOf('/2026/hello'))->toBe('/blog/hello')
        ->and(redirectOf('/blog/hello'))->toBeNull()
        ->and(leftOut($report))->toBe([]);
});

it('takes the rule the plugin would have used when several match', function () {
    $this->site->redirectionRule('/promo', '/later', ['position' => 2]);
    $this->site->redirectionRule('/Promo/', '/contact', ['position' => 1]);
    $this->site->rankMathRule('sale', '/older', ['updated' => '2025-01-01 10:00:00']);
    $this->site->rankMathRule('sale', '/contact', ['updated' => '2026-01-01 10:00:00']);
    $this->site->safeRedirectRule('/offer', '/later', attributes: ['menu_order' => 5]);
    $this->site->safeRedirectRule('/offer', '/contact', attributes: ['menu_order' => 1]);

    importRules();

    expect(redirectOf('/promo'))->toBe('/contact')
        ->and(redirectOf('/sale'))->toBe('/contact')
        ->and(redirectOf('/offer'))->toBe('/contact');
});

it('prefers the rules of the plugin that is active', function () {
    $this->site->option('active_plugins', serialize(['akismet/akismet.php', 'seo-by-rank-math/rank-math.php']));
    $this->site->redirectionRule('/promo', '/left-over');
    $this->site->redirectionRule('/only-here', '/contact');
    $this->site->rankMathRule('promo', '/contact');

    importRules();

    expect(redirectOf('/promo'))->toBe('/contact')
        ->and(redirectOf('/only-here'))->toBe('/contact');
});

it('cleans targets like WP, so nothing hides another site', function (string $target, string $expected) {
    $this->site->redirectionRule('/promo', $target);

    importRules();

    expect(redirectOf('/promo'))->toBe($expected)
        ->and(array_keys(app(RedirectRules::class)->externalHosts()))->toBe(['evil.example']);
})->with([
    'a backslash' => ['/\\/evil.example/x', 'https://evil.example/x'],
    'no scheme' => ['//Evil.example/x', 'https://Evil.example/x'],
    'the old site as the user name' => ['https://old.example.com@evil.example/', 'https://old.example.com@evil.example/'],
    'the old site between two at signs' => ['https://a@old.example.com:b@evil.example/x', 'https://a@old.example.com:b@evil.example/x'],
    'the old site between two at signs without a scheme' => ['//a@old.example.com:b@evil.example/x', 'https://a@old.example.com:b@evil.example/x'],
    'several at signs' => ['https://a@old.example.com@evil.example/x', 'https://a@old.example.com@evil.example/x'],
    'the old site and a port as the login' => ['https://old.example.com:80@evil.example/', 'https://old.example.com:80@evil.example/'],
    'the old site and a password' => ['https://old.example.com:b@evil.example:8080/x', 'https://old.example.com:b@evil.example:8080/x'],
    'a line break' => ["https://evil.example/\r\nSet-Cookie: a", 'https://evil.example/Set-Cookie:%20a'],
]);

it('reads a target with a backslash after the slash as a path, as WP does', function () {
    $this->site->redirectionRule('/promo', '/\\evil.example/x');

    importRules();

    expect(redirectOf('/promo'))->toBe('/evil.example/x')
        ->and(app(RedirectRules::class)->externalHosts())->toBe([]);
});

it('leaves out a target that names no host, which browsers read as another site', function (string $target) {
    $this->site->redirectionRule('/promo', $target);

    $report = importRules();

    expect(redirectOf('/promo'))->toBeNull()
        ->and(leftOut($report))->toBe(['Redirection rule "/promo" to "'.$target.'": it has a target that is no web address']);
})->with(['https:///evil.example/x', '///evil.example/x', 'https:/evil.example', 'https:evil.example', 'https://a@/x']);

it('encodes a target with letters outside ASCII', function () {
    $this->site->redirectionRule('/a', 'https://shop.example.org/über uns');

    importRules();

    expect(redirectOf('/a'))->toBe('https://shop.example.org/%C3%BCber%20uns');
});

it('keeps the query of a source', function () {
    $this->site->redirectionRule(' /product.php?ID=12 ', '/contact');
    $this->site->rankMathRule('product.php?a=1&amp;b=2', '/contact');

    importRules();

    expect(redirectOf('/product.php?id=12'))->toBe('/contact')
        ->and(redirectOf('/product.php?a=1&b=2'))->toBe('/contact');
});

it('reads rules of a site in a subdirectory from its front page on', function () {
    $this->site->option('home', 'https://old.example.com/site');
    $this->site->redirectionRule('/site/promo', '/site/2026/hello');
    $this->site->redirectionRule('/site/home', 'https://old.example.com/site');
    $this->site->redirectionRule('/site/other', '/sitemap');

    importRules();

    expect(redirectOf('/site/promo'))->toBe('/blog/hello')
        ->and(redirectOf('/site/home'))->toBe('/')
        ->and(redirectOf('/site/other'))->toBe('/sitemap');
});

it('changes nothing on a second run and follows changes of a rule', function () {
    $rule = $this->site->redirectionRule('/promo', '/2026/hello', ['action_code' => 302]);
    $first = importRules();
    Redirect::query()->where('from_path', '/promo')->update(['hits' => 4]);
    Redirect::query()->where('from_path', '/2026/hello')->update(['status_code' => 308]);

    $second = importRules();

    expect($second->counts()['redirects'])->toMatchArray(['created' => 0, 'updated' => 0, 'unchanged' => $first->counts()['redirects']['created']])
        ->and(redirectOf('/2026/hello'))->toBe('308 /blog/hello');

    $this->site->table('redirection_items')->where('id', $rule)->update(['action_code' => 301]);

    expect(importRules()->counts()['redirects']['updated'])->toBe(1)
        ->and(redirectOf('/promo'))->toBe('/blog/hello')
        ->and(Redirect::query()->where('from_path', '/promo')->value('hits'))->toBe(4);
});

it('survives rules it cannot read', function () {
    $this->site->rankMathRule('promo', '/contact');
    $this->site->table('rank_math_redirections')->insert(['sources' => 'a:1:{broken', 'url_to' => '/x', 'header_code' => 301, 'updated' => '2026-01-01 10:00:00']);
    $this->site->table('rank_math_redirections')->insert(['sources' => serialize(['x', ['comparison' => 'exact']]), 'url_to' => '/x', 'header_code' => 301, 'updated' => '2026-01-01 10:00:00']);
    $this->site->option('wpseo-premium-redirects-base', 'a:1:{broken');
    $this->site->option('active_plugins', 'a:1:{broken');
    $this->site->redirectionRule('/broken', 'a:1:{broken');

    $report = importRules();

    expect(redirectOf('/promo'))->toBe('/contact')
        ->and(leftOut($report))->toBe(['Redirection rule "/broken": it has no target'])
        ->and($report->errors())->toBe([]);
});

it('imports the rules of Safe Redirect Manager as redirects only', function () {
    $promo = $this->site->safeRedirectRule('/promo', '/contact');
    // WP reads the first of several values.
    $this->site->postMeta($promo, '_redirect_rule_to', '/2026/hello');
    $status = $this->site->safeRedirectRule('/default', '/contact');
    $this->site->table('postmeta')->where('post_id', $status)->where('meta_key', '_redirect_rule_status_code')->delete();

    importRules(new ImportOptions);

    expect(Post::query()->pluck('type')->sort()->values()->all())->toBe(['page', 'post'])
        ->and(redirectOf('/promo'))->toBe('/contact')
        ->and(redirectOf('/default'))->toBe('302 /contact');
});

it('counts the rules and the sites they lead to', function () {
    $this->site->redirectionRule('/a', 'https://shop.example.org/');
    $this->site->redirectionRule('/b', 'https://casino.example/x');
    $this->site->redirectionRule('/c', 'https://casino.example/y');
    $this->site->redirectionRule('^/d', '//casino.example/$1', ['regex' => 1]);
    $this->site->redirectionRule('/e', 'https://www.old.example.com/contact');
    $this->site->safeRedirectRule('/f', '/contact');

    $rules = app(RedirectRules::class);

    expect($rules->counts())->toBe([
        'Redirection' => ['rules' => 5, 'left_out' => 1],
        'Safe Redirect Manager' => ['rules' => 1, 'left_out' => 0],
    ])->and($rules->externalHosts())->toBe(['casino.example' => 3, 'shop.example.org' => 1]);
});
