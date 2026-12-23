<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use ItsJustVita\WpMigrator\Verify\NewSite;
use ItsJustVita\WpMigrator\Verify\Visit;

/**
 * @param  array<string, string|int>  $answers  by URL, a string is where it redirects to
 */
function newSite(array $answers, string $url = 'https://new.example.com', ?string $app = null): NewSite
{
    Http::fake(function (Request $request) use ($answers) {
        $answer = $answers[$request->url()] ?? throw new RuntimeException('Requested '.$request->url());

        return is_int($answer) ? Http::response('<title>x</title>', $answer, ['Content-Type' => 'text/html']) : Http::response('', 302, ['Location' => $answer]);
    });

    return new NewSite(app(Factory::class), $url, $app);
}

it('follows redirects on the site itself', function (string $location, string $url) {
    $site = newSite(['https://new.example.com/old' => $location, 'https://new.example.com/new' => 200, 'https://new.example.com/new?a=1' => 200, 'http://new.example.com/new' => 200, 'https://new.example.com/' => 200]);

    expect($site->visit(['/old'])['/old'])->toEqual(new Visit($url, 200));
})->with([
    ['/new', '/new'],
    ['new', '/new'],
    ['https://new.example.com/new#part', '/new'],
    ['https://NEW.example.com:443/new?a=1', '/new?a=1'],
    ['//new.example.com/new', '/new'],
    ['http://new.example.com/new', '/new'],
    ['https://new.example.com', '/'],
    ['https://user:secret@new.example.com/new', '/new'],
]);

it('only follows redirects', function (int $status, array $headers) {
    Http::fake(['*' => Http::response('', $status, $headers)]);

    expect((new NewSite(app(Factory::class), 'https://new.example.com'))->visit(['/a'])['/a'])->toEqual(new Visit('/a', $status));
    Http::assertSentCount(1);
})->with([
    'a created page' => [201, ['Location' => '/new']],
    'an error with a location' => [404, ['Location' => '/new']],
    'a redirect to nowhere' => [302, []],
]);

it('does not request other sites', function (string $location) {
    $site = newSite(['https://new.example.com/old' => $location]);
    $visit = $site->visit(['/old'])['/old'];

    expect($visit->external)->toBeTrue()->and($visit->status)->toBeNull()->and($visit->found())->toBeTrue();
    Http::assertSentCount(1);
})->with([
    'https://other.example/',
    '//other.example/x',
    'https://new.example.com@other.example/',
    'https://new.example.com:8443/',
    'https://new.example.com.other.example/',
    'ftp://new.example.org/',
]);

it('stops at redirects in a circle and at invalid ones', function () {
    $site = newSite(['https://new.example.com/a' => '/b', 'https://new.example.com/b' => '/a', 'https://new.example.com/c' => 'https://:0:x/']);

    $visits = $site->visit(['/a', '/c']);

    expect($visits['/a']->problem())->toBe('redirects in a circle')
        ->and($visits['/a']->found())->toBeFalse()
        ->and($visits['/c']->problem())->toBe('redirects to an invalid address')
        ->and($visits['/c']->found())->toBeFalse();
    Http::assertSentCount(3);
});

it('asks for every address once', function () {
    $site = newSite(['https://new.example.com/a' => '/c', 'https://new.example.com/b' => '/c', 'https://new.example.com/c' => 404]);

    $site->visit(['/a', '/b', '/c']);

    expect($site->visit(['/c'])['/c'])->toEqual(new Visit('/c', 404));
    Http::assertSentCount(3);
});

it('reads the address of the application as the one of the site', function () {
    $site = newSite(
        ['http://localhost:8000/sub/old' => 'https://new.example.com/app/new?x=1', 'http://localhost:8000/sub/new?x=1' => 200],
        'http://localhost:8000/sub/',
        'https://new.example.com/app/',
    );

    expect($site->url())->toBe('http://localhost:8000/sub')
        ->and($site->visit(['/old'])['/old'])->toEqual(new Visit('/new?x=1', 200))
        // Next to the folder of the application another site may live.
        ->and($site->visit(['https://new.example.com/apple'])['https://new.example.com/apple']->external)->toBeTrue();
});

it('sends the login of the address, but never in the clear when it was given for https', function () {
    $site = newSite(['https://new.example.com/a' => 'http://new.example.com/a', 'http://new.example.com/a' => 200], 'https://us%40er:pa:ss@new.example.com');
    $site->visit(['/a']);

    expect($site->url())->toBe('https://new.example.com');
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://new.example.com/a' && $request->header('Authorization') === ['Basic '.base64_encode('us@er:pa:ss')]);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'http://new.example.com/a' && ! $request->hasHeader('Authorization'));
});

it('sends no login without one', function () {
    newSite(['http://new.example.com/a' => 200], 'http://new.example.com')->visit(['/a']);

    Http::assertSent(fn (Request $request): bool => ! $request->hasHeader('Authorization') && $request->header('User-Agent') === [NewSite::USER_AGENT]);
});

it('sends the login over http when it was given for http', function () {
    newSite(['http://new.example.com/a' => 200], 'http://a:b@new.example.com')->visit(['/a']);

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization'));
});

it('returns the html of pages that answer', function () {
    $site = newSite(['https://new.example.com/a' => 200, 'https://new.example.com/b' => 404]);

    expect($site->html(['/a', '/b']))->toBe(['/a' => '<title>x</title>']);

    Http::swap(new Factory);
    Http::fake(['*' => Http::response('{}', 200, ['Content-Type' => 'application/json'])]);

    expect((new NewSite(app(Factory::class), 'https://new.example.com'))->html(['/a']))->toBe([]);
});

it('knows whether two visits end on the same page', function (string $url, string $target, bool $same) {
    expect((new Visit($url, 200))->isAt(new Visit($target, 200)))->toBe($same);
})->with([
    ['/a', '/a/', true],
    ['/Gr%C3%BC%c3%9fe', '/grüße', true],
    ['/', '/', true],
    ['/a?x=1', '/a', true],
    ['/a', '/a?x=1', false],
    ['/a?x=2', '/a?x=1', false],
    ['/a?x=1', '/a?x=1', true],
    ['/a', '/b', false],
]);

it('tells a page of the site from the same url elsewhere', function () {
    expect((new Visit('https://a.example/x', null, external: true))->isAt(new Visit('https://a.example/x', null, external: true)))->toBeTrue()
        ->and((new Visit('https://a.example/x', null, external: true))->isAt(new Visit('https://b.example/x', null, external: true)))->toBeFalse()
        ->and((new Visit('/x', 200))->isAt(new Visit('/x', null, external: true)))->toBeFalse();
});

it('needs a web address', function (string $url) {
    new NewSite(app(Factory::class), $url);
})->with(['', 'new.example.com', '/x', 'ftp://new.example.com', 'https://', 'https://:80:x'])->throws(InvalidArgumentException::class);
