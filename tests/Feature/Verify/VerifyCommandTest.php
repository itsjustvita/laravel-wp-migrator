<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use ItsJustVita\WpMigrator\Http\Middleware\RedirectMissingPages;
use ItsJustVita\WpMigrator\Import\ImportOptions;
use ItsJustVita\WpMigrator\Import\ImportRunner;
use ItsJustVita\WpMigrator\Models\Post;
use ItsJustVita\WpMigrator\Models\Redirect;

/**
 * Lets the HTTP client talk to the application of the test. Any other host fails the test.
 * The client turns exceptions into answers, so the hosts are compared at the end.
 */
function answerWithTheApplication(string $origin = 'https://new.example.com'): void
{
    Http::fake(function (ClientRequest $request) use ($origin) {
        test()->requested = [...test()->requested, $request->method().' '.$request->url()];
        test()->foreign = [...test()->foreign, ...(str_starts_with($request->url(), $origin.'/') ? [] : [$request->url()])];

        $response = app(Kernel::class)->handle(Request::create($request->url(), $request->method(), server: [
            'HTTP_USER_AGENT' => $request->header('User-Agent')[0] ?? '',
        ]));

        return Http::response((string) $response->getContent(), $response->getStatusCode(), $response->headers->all());
    });
}

/**
 * @return array{int, string, string} exit code, console output and report
 */
function verify(array $options = []): array
{
    $directory = sys_get_temp_dir().'/wp-migrator-verify-'.uniqid();
    config()->set('wp-migrator.report.directory', $directory);

    $code = Artisan::call('wp:verify', $options);
    $output = Artisan::output();
    $reports = glob($directory.'/wp-verify-*.md') ?: [];
    $report = $reports === [] ? '' : (string) file_get_contents($reports[0]);

    array_map(unlink(...), $reports);
    is_dir($directory) && rmdir($directory);

    return [$code, $output, $report];
}

function page(string $type, string $slug): string
{
    $post = Post::query()->where('type', $type)->where('slug', $slug)->where('status', 'publish')->first() ?? abort(404);

    return Blade::render('<html><head><x-wp-seo :model="$post" /></head><body>{{ $post->slug }}</body></html>', ['post' => $post]);
}

afterEach(function () {
    expect($this->foreign)->toBe([]);
});

beforeEach(function () {
    $this->requested = [];
    $this->foreign = [];

    config()->set('app.url', 'https://new.example.com');
    config()->set('filesystems.disks.public.url', 'https://new.example.com/storage');
    Storage::fake('public', ['url' => 'https://new.example.com/storage']);

    $site = $this->site = $this->source();
    $site->option('home', 'https://old.example.com');
    $site->option('siteurl', 'https://old.example.com');
    $site->option('blogname', 'Example');
    $site->option('permalink_structure', '/%year%/%postname%/');
    $this->author = $site->user(['user_login' => 'alice', 'user_nicename' => 'alice']);
    $this->hello = $site->post(['post_name' => 'hello', 'post_title' => 'Hello', 'post_date' => '2026-03-04 10:00:00', 'post_author' => $this->author]);
    $this->contact = $site->page(['post_name' => 'contact', 'post_title' => 'Contact', 'post_author' => $this->author]);
    $this->news = $site->term('category', 'News');

    Route::get('/', fn () => '<title>Example</title>');
    Route::get('/blog/category/{slug}', fn (string $slug) => $slug);
    Route::get('/blog/author/{slug}', fn (string $slug) => $slug);
    Route::get('/blog/{slug}', fn (string $slug) => page('post', $slug));
    $this->pages = fn () => Route::get('/{slug}', fn (string $slug) => page('page', $slug));

    $this->import = fn () => app(ImportRunner::class)->run(new ImportOptions);
    $this->middleware = fn () => app(Kernel::class)->pushMiddleware(RedirectMissingPages::class);
});

it('finds everything on a complete site', function () {
    ($this->pages)();
    ($this->import)();
    ($this->middleware)();
    answerWithTheApplication();

    [$code, $output, $report] = verify();

    // "/", the post, the page, the category and the author, each with its address and its ID, the page with two.
    expect($output)->toContain('Checking https://new.example.com')
        ->not->toContain('None of the redirects works')
        ->and($report)->toContain('- New site: `https://new.example.com`')
        ->toContain("- Old addresses: 10\n- Lead to their content: 10\n- Lead nowhere: 0\n- Pages checked for title and description: 2\n- Pages where they differ: 0\n")
        ->not->toContain('##')
        ->and($code)->toBe(0);

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://new.example.com/2026/hello/' && $request->method() === 'HEAD');
});

it('does not count as a visitor', function () {
    ($this->pages)();
    ($this->import)();
    ($this->middleware)();
    answerWithTheApplication();
    verify();

    expect(Redirect::query()->sum('hits'))->toEqual(0)
        ->and(Redirect::query()->whereNotNull('last_hit_at')->exists())->toBeFalse();
});

it('names addresses that lead nowhere', function () {
    ($this->import)();
    ($this->middleware)();
    answerWithTheApplication();

    [$code, $output, $report] = verify();

    expect($report)->toContain("## Old addresses that lead nowhere\n\n- `/contact/` (page contact): 404\n- `/?p={$this->contact}` (page contact) leads to `/contact`: 404\n- `/?page_id={$this->contact}` (page contact) leads to `/contact`: 404\n")
        ->toContain("- Lead nowhere: 3\n- Pages checked for title and description: 1\n")
        ->and($this->requested)->toContain('GET https://new.example.com/blog/hello')
        ->not->toContain('GET https://new.example.com/contact')
        ->and($output)->toContain('/contact/ (page contact): 404')
        ->toContain('Some old addresses do not lead to their content.')
        ->not->toContain('None of the redirects works')
        ->and($code)->toBe(1);
});

it('notices when the redirects do not work', function () {
    ($this->pages)();
    ($this->import)();
    answerWithTheApplication();

    [$code, $output, $report] = verify();

    // The front page answers these, which is not where the content is.
    expect($report)->toContain("- `/?p={$this->hello}` (post hello), should lead to `/blog/hello`")
        ->toContain('- `/2026/hello/` (post hello): 404, should lead to `/blog/hello`')
        ->and($output)->toContain('None of the redirects works. Register the RedirectMissingPages middleware')
        ->and($code)->toBe(1);
});

it('accepts pages that moved on together with their old addresses', function () {
    Route::redirect('/contact', '/en/contact');
    Route::get('/en/contact', fn () => page('page', 'contact'));
    ($this->import)();
    ($this->middleware)();
    answerWithTheApplication();

    expect(verify()[0])->toBe(0);
});

it('names addresses that end on another page', function () {
    ($this->pages)();
    ($this->import)();
    ($this->middleware)();
    Redirect::query()->where('from_path', '/2026/hello')->delete();
    Route::redirect('/2026/hello', '/contact');
    Post::query()->where('slug', 'hello')->delete();
    answerWithTheApplication();

    [$code, , $report] = verify();

    expect($report)->toContain("## Old addresses that lead to another page\n\n- `/2026/hello/` (post hello) leads to `/contact`, should lead to `/blog/hello`, which does not answer either: 404\n")
        ->and($code)->toBe(1);
});

it('fails for addresses that end on another page alone', function () {
    ($this->pages)();
    ($this->import)();
    ($this->middleware)();
    Route::redirect('/2026/hello', '/contact');
    answerWithTheApplication();

    [$code, , $report] = verify();

    expect($report)->toContain("- Lead nowhere: 0\n- Lead to another page: 1\n")
        ->toContain('- `/2026/hello/` (post hello) leads to `/contact`, should lead to `/blog/hello`'."\n")
        ->and($code)->toBe(1);
});

it('says nothing about redirects when there are none', function () {
    ($this->pages)();
    ($this->import)();
    Redirect::query()->delete();
    answerWithTheApplication();

    [$code, $output] = verify();

    expect($output)->not->toContain('None of the redirects works')->and($code)->toBe(1);
});

it('shows the first problems and leaves the others to the report', function () {
    ($this->pages)();
    ($this->import)();
    ($this->middleware)();

    foreach (range(1, 13) as $number) {
        Redirect::create(['from_path' => '/flyer-'.$number, 'to_path' => '/missing']);
    }

    answerWithTheApplication();
    [, $output, $report] = verify();

    expect($output)->toContain('/flyer-10 (redirect)')
        ->not->toContain('/flyer-11')
        ->toContain('… and 3 more in the report')
        ->and($report)->toContain('/flyer-13');

    Redirect::query()->where('from_path', 'like', '/flyer-1_')->delete();

    expect(verify()[1])->not->toContain('more in the report');
});

it('prints texts of the old site as text', function () {
    $title = "Hi <error>x</error> `code`\n## Owned \e[31m";
    Route::get('/contact', fn () => '<title>'.e($title).'</title>');
    ($this->import)();
    ($this->middleware)();
    answerWithTheApplication();

    [, $output, $report] = verify();

    expect($output)->toContain('title Hi <error>x</error> code ## Owned [31m, should be')
        ->not->toContain("\e[31m,")
        ->and($report)->toContain('- `/contact`: title `Hi <error>x</error> code ## Owned [31m`, should be');
});

it('never requests another site', function () {
    $this->site->redirectionRule('/shop', 'https://shop.example.net/start');
    $this->site->redirectionRule('/win', 'http://new.example.com.evil.example/');
    ($this->pages)();
    ($this->import)();
    ($this->middleware)();
    answerWithTheApplication();

    [$code, , $report] = verify();

    expect($report)->toContain('- Lead to other sites: 2')
        ->toContain('- To `shop.example.net`: 1')
        ->toContain('- To `new.example.com.evil.example`: 1')
        ->and($code)->toBe(0);
});

it('compares no title when a page moved to another site', function () {
    Route::redirect('/contact', 'https://elsewhere.example.net/contact');
    ($this->import)();
    ($this->middleware)();
    answerWithTheApplication();

    [$code, , $report] = verify();

    // The address of the page and its two IDs.
    expect($report)->toContain('- To `elsewhere.example.net`: 3')
        ->toContain('- Pages checked for title and description: 1')
        ->and($code)->toBe(0);
});

it('leaves out drafts, which nobody saw', function () {
    $this->site->post(['post_name' => 'draft', 'post_status' => 'draft', 'post_date' => '2026-03-05 10:00:00', 'post_author' => $this->author]);
    ($this->pages)();
    ($this->import)();
    ($this->middleware)();
    answerWithTheApplication();

    [$code, , $report] = verify();

    expect(Redirect::query()->where('to_path', '/blog/draft')->exists())->toBeTrue()
        ->and($report)->not->toContain('draft')
        ->and($code)->toBe(0)
        ->and(implode("\n", $this->requested))->not->toContain('draft');
});

it('lists archives without a new address, but does not fail for them', function () {
    config()->set('wp-migrator.urls.author_pattern', null);
    ($this->pages)();
    ($this->import)();
    ($this->middleware)();
    answerWithTheApplication();

    [$code, , $report] = verify();

    expect($report)->toContain("## Old addresses that were left out\n\n- `/author/alice/` (author alice): 404\n")
        ->toContain('- Left out, without a new address: 1')
        ->and($code)->toBe(0);
});

it('checks redirects that were added by hand and former addresses', function () {
    $this->site->postMeta($this->hello, '_wp_old_slug', 'hallo');
    ($this->pages)();
    ($this->import)();
    ($this->middleware)();
    Redirect::create(['from_path' => '/flyer größe', 'to_path' => '/missing']);
    answerWithTheApplication();

    [, , $report] = verify();

    expect($report)->toContain('- `/flyer%20gr%C3%B6%C3%9Fe` (redirect) leads to `/missing`: 404')
        ->toContain("- Old addresses: 12\n- Lead to their content: 11\n");
    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://new.example.com/2026/hallo/');
});

it('compares titles and descriptions with the imported ones', function () {
    $this->site->option('active_plugins', serialize(['wordpress-seo/wp-seo.php']));
    $this->site->postMeta($this->hello, '_yoast_wpseo_title', 'Hello & welcome');
    $this->site->postMeta($this->hello, '_yoast_wpseo_metadesc', 'A "warm" welcome');
    $this->site->postMeta($this->contact, '_yoast_wpseo_metadesc', 'Write to us');
    Route::get('/contact', fn () => '<head><title>Contact us</title></head><svg><title>Icon</title></svg>');
    ($this->import)();
    ($this->middleware)();
    answerWithTheApplication();

    [$code, $output, $report] = verify();

    expect($report)->toContain('- Pages where they differ: 1')
        ->toContain("## Titles and descriptions that differ\n\n- `/contact`: title `Contact us`, should be `")
        ->toContain('- `/contact`: no description, should be `Write to us`')
        ->not->toContain('welcome')
        ->and($output)->toContain('/contact: no description, should be Write to us')
        // A page without its old title is still the right page.
        ->and($code)->toBe(0);
});

it('checks a site at another address than app.url', function () {
    ($this->pages)();
    $uploads = sys_get_temp_dir().'/wp-migrator-verify-uploads-'.uniqid();
    mkdir($uploads);
    file_put_contents($uploads.'/photo.jpg', 'photo');
    config()->set('wp-migrator.source.uploads_path', $uploads);
    $photo = $this->site->attachment(['post_name' => 'photo']);
    $this->site->postMeta($photo, '_wp_attached_file', 'photo.jpg');
    Route::get('/storage/{path}', fn (string $path) => Storage::disk('public')->exists($path) ? 'photo' : abort(404))->where('path', '.*');
    ($this->import)();
    unlink($uploads.'/photo.jpg');
    rmdir($uploads);
    ($this->middleware)();
    answerWithTheApplication('http://127.0.0.1:8000');

    [$code, $output, $report] = verify(['--url' => 'http://127.0.0.1:8000/']);

    // The page of the file leads to the file.
    expect($report)->toContain("- Old addresses: 12\n- Lead to their content: 12\n")
        ->and($output)->toContain('Checking http://127.0.0.1:8000')
        ->and($code)->toBe(0);
});

it('warns when the address is the one of the old site', function () {
    config()->set('app.url', 'https://www.old.example.com');
    ($this->pages)();
    ($this->import)();
    ($this->middleware)();
    answerWithTheApplication('https://www.old.example.com');

    [$code, $output] = verify();

    expect($output)->toContain('This is also the address of the old site.')->and($code)->toBe(0);
});

it('stops when it cannot check the site', function (Closure $answer, string $message) {
    ($this->import)();
    Http::fake($answer);

    [$code, $output, $report] = verify();

    expect(preg_replace('/\s+/', ' ', $output))->toContain($message)
        ->and($report)->toBe('')
        ->and($code)->toBe(1);
    Http::assertSentCount(1);
})->with([
    'the old site answers' => [fn () => Http::response('', 200, ['Link' => '<https://old.example.com/wp-json/>; rel="https://api.w.org/"']), 'WP answers at https://new.example.com, so this is still the old site.'],
    'a login' => [fn () => Http::response('', 401), 'https://new.example.com asks for a login. Pass it with the address'],
    'maintenance mode' => [fn () => Http::response('', 503), 'answers with 503. Is it in maintenance mode?'],
    'another host' => [fn () => Http::response('', 301, ['Location' => 'https://www.new.example.com/']), 'https://new.example.com sends its visitors to https://www.new.example.com/.'],
]);

it('stops when nothing answers', function () {
    ($this->import)();
    Http::fake(fn () => throw new ConnectionException('Connection refused'));

    [$code, $output] = verify();

    expect($output)->toContain('https://new.example.com does not answer: Connection refused')->and($code)->toBe(1);
});

it('needs an import and an address', function () {
    expect(verify())->sequence(
        fn ($code) => $code->toBe(1),
        fn ($output) => $output->toContain('Nothing is imported yet. Run php artisan wp:import first.'),
        fn ($report) => $report->toBe(''),
    );

    ($this->import)();

    expect(verify(['--url' => 'new.example.com'])[1])->toContain('"new.example.com" is no web address.');

    Schema::drop('wp_import_map');

    expect(verify()[1])->toContain('Nothing is imported yet.');
});
