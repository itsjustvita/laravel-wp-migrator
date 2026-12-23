<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use ItsJustVita\WpMigrator\Models\Redirect;

beforeEach(function () {
    Redirect::create(['from_path' => '/2026/hello', 'to_path' => '/blog/hello', 'hits' => 3]);
    Redirect::create(['from_path' => '/?p=12', 'to_path' => '/blog/hello']);
    Redirect::create(['from_path' => '/grüße welt', 'to_path' => 'https://new.example.com/greet', 'status_code' => 302]);
});

function export(array $options): string
{
    Artisan::call('wp:redirects:export', $options);

    return Artisan::output();
}

it('exports csv', function () {
    expect(export(['--format' => 'csv']))->toBe(
        "from_path,to_path,status_code,hits\n"
        ."/2026/hello,/blog/hello,301,3\n"
        ."/?p=12,/blog/hello,301,0\n"
        ."\"/grüße welt\",https://new.example.com/greet,302,0\n"
    );
});

it('exports nginx maps that ask for the query, an ID in it and the path in turn', function () {
    Redirect::create(['from_path' => '/?site=3', 'to_path' => '/sites/3']);
    Redirect::create(['from_path' => '/?cat=4', 'to_path' => '/blog/category/news']);
    Redirect::query()->where('from_path', '/2026/hello')->update(['id' => 100]);

    expect(export(['--format' => 'nginx']))->toEndWith(<<<'NGINX'
        map "$uri?$args" $wp_migrator_redirect {
            default $wp_migrator_redirect_by_p;
            "/?site=3" "301 /sites/3";
        }

        map "$uri?p=$arg_p" $wp_migrator_redirect_by_p {
            default $wp_migrator_redirect_by_cat;
            "/?p=12" "301 /blog/hello$wp_migrator_query_without_p";
        }

        map "$uri?cat=$arg_cat" $wp_migrator_redirect_by_cat {
            default $wp_migrator_redirect_by_path;
            "/?cat=4" "301 /blog/category/news$wp_migrator_query_without_cat";
        }

        map $uri $wp_migrator_redirect_by_path {
            default "";
            "/grüße welt" "302 https://new.example.com/greet$is_args$args";
            "/grüße welt/" "302 https://new.example.com/greet$is_args$args";
            "/2026/hello" "301 /blog/hello$is_args$args";
            "/2026/hello/" "301 /blog/hello$is_args$args";
        }

        map $args $wp_migrator_query_without_p {
            default "";
            "~*^p=[^&]*&(?<wp_migrator_rest>.+)$" "?$wp_migrator_rest";
            "~*^(?<wp_migrator_head>.+?)&p=[^&]*(?<wp_migrator_tail>(?:&.*)?)$" "?$wp_migrator_head$wp_migrator_tail";
        }

        map $args $wp_migrator_query_without_cat {
            default "";
            "~*^cat=[^&]*&(?<wp_migrator_rest>.+)$" "?$wp_migrator_rest";
            "~*^(?<wp_migrator_head>.+?)&cat=[^&]*(?<wp_migrator_tail>(?:&.*)?)$" "?$wp_migrator_head$wp_migrator_tail";
        }

        map $wp_migrator_redirect $wp_migrator_redirect_301 {
            default "";
            "~^301 (?<wp_migrator_target>.+)$" $wp_migrator_target;
        }

        map $wp_migrator_redirect $wp_migrator_redirect_302 {
            default "";
            "~^302 (?<wp_migrator_target>.+)$" $wp_migrator_target;
        }

        if ($wp_migrator_redirect_301) { return 301 $wp_migrator_redirect_301; }
        if ($wp_migrator_redirect_302) { return 302 $wp_migrator_redirect_302; }

        NGINX);
});

it('exports only the nginx maps it needs', function () {
    Redirect::query()->where('from_path', '!=', '/2026/hello')->delete();

    expect(export(['--format' => 'nginx']))->toContain("map \$uri \$wp_migrator_redirect {\n    default \"\";\n    \"/2026/hello\" ")
        ->not->toContain('_by_')->not->toContain('_without_')->not->toContain('302');

    Redirect::query()->delete();

    expect(export(['--format' => 'nginx']))->not->toContain('map $');
});

it('exports apache rewrite rules', function () {
    $output = export(['--format' => 'apache']);

    expect($output)->toContain('RewriteEngine On')
        ->toContain('RewriteRule "^/?2026/hello/?$" "/blog/hello" [R=301,L,NE,NC]')
        ->toContain("RewriteCond %{QUERY_STRING} \"^(.*&)?p=12(?:&(.*))?$\" [NC]\nRewriteRule \"^/?$\" \"/blog/hello?%1%2\" [R=301,L,NE,NC]")
        ->toContain('RewriteRule "^/?grüße welt/?$" "https://new.example.com/greet" [R=302,L,NE,NC]');
});

it('escapes characters with a meaning in rewrite patterns', function () {
    Redirect::create(['from_path' => '/a.b+c(d)[e]', 'to_path' => '/x']);

    expect(export(['--format' => 'apache']))->toContain('RewriteRule "^/?a\.b\+c\(d\)\[e\]/?$" "/x" [R=301,L,NE,NC]');
});

it('writes to a file', function () {
    $file = sys_get_temp_dir().'/wp-migrator-redirects-'.uniqid().'.csv';

    $this->artisan('wp:redirects:export', ['--format' => 'csv', '--output' => $file])
        ->expectsOutputToContain('3 redirects written to')
        ->assertSuccessful();

    expect(file_get_contents($file))->toStartWith("from_path,to_path,status_code,hits\n");

    unlink($file);
});

it('rejects an unknown format', function () {
    $this->artisan('wp:redirects:export', ['--format' => 'iis'])
        ->expectsOutputToContain('Unknown format "iis"')
        ->assertFailed();
});

it('leaves out redirects that would break out of the server configuration', function (string $format) {
    Redirect::create(['from_path' => "/evil\nRewriteRule .* http://attacker.test [R]", 'to_path' => '/x']);
    Redirect::create(['from_path' => '/evil-target', 'to_path' => "/x\"\nreturn 200 \"owned"]);
    Redirect::create(['from_path' => '/back\\slash', 'to_path' => '/x']);

    $this->artisan('wp:redirects:export', ['--format' => $format])
        ->expectsOutputToContain('3 redirects left out')
        ->assertSuccessful();

    $output = export(['--format' => $format]);

    expect($output)->not->toContain('attacker.test')
        ->not->toContain('owned')
        ->not->toContain('/back')
        ->toContain('/blog/hello');
})->with(['nginx', 'apache']);

it('keeps percent signs in apache targets literal', function () {
    Redirect::create(['from_path' => '/strasse', 'to_path' => '/stra%C3%9Fe%20neu']);

    expect(export(['--format' => 'apache']))->toContain('RewriteRule "^/?strasse/?$" "/stra\\%C3\\%9Fe\\%20neu" [R=301,L,NE,NC]');
});

it('orders apache rules from the whole query to the path', function () {
    Redirect::create(['from_path' => '/hello', 'to_path' => '/a']);
    Redirect::create(['from_path' => '/?cat=1', 'to_path' => '/b']);
    Redirect::create(['from_path' => '/?p=3', 'to_path' => '/c']);
    Redirect::create(['from_path' => '/hello?x=1', 'to_path' => '/d']);

    preg_match_all('/RewriteRule "[^"]*" "([^"]*)"/', export(['--format' => 'apache']), $targets);

    expect($targets[1])->toBe(['/d?', '/blog/hello?%1%2', '/c?%1%2', '/b?%1%2', '/blog/hello', 'https://new.example.com/greet', '/a']);
});

it('encodes the query of a source as browsers send it', function () {
    Redirect::create(['from_path' => '/?tag=c++ und größer', 'to_path' => '/x']);
    Redirect::create(['from_path' => '/find?q=a+b%20c/d über', 'to_path' => '/y']);

    expect(export(['--format' => 'nginx']))
        ->toContain('    "/?tag=c%2B%2B%20und%20gr%C3%B6%C3%9Fer" "301 /x$wp_migrator_query_without_tag";')
        ->toContain('    "/find?q=a+b%20c/d%20%C3%BCber" "301 /y";')
        ->and(export(['--format' => 'apache']))
        ->toContain('"^(.*&)?tag=c%2B%2B%20und%20gr%C3%B6%C3%9Fer(?:&(.*))?$" [NC]')
        ->toContain('"^q=a\+b%20c/d%20%C3%BCber$" [NC]');
});

it('puts the query of the request in front of the fragment of a target', function () {
    Redirect::create(['from_path' => '/form', 'to_path' => '/contact#form']);
    Redirect::create(['from_path' => '/ask', 'to_path' => '/contact?subject=x#form']);
    Redirect::create(['from_path' => '/?p=7', 'to_path' => '/contact#form']);
    Redirect::create(['from_path' => '/?p=8', 'to_path' => '/contact?subject=x#form']);
    Redirect::create(['from_path' => '/product.php?id=12', 'to_path' => '/contact#form']);
    Redirect::create(['from_path' => '/?site=3', 'to_path' => '/contact?subject=x#form']);

    expect(export(['--format' => 'nginx']))
        ->toContain('    "/form" "301 /contact$is_args$args#form";')
        ->toContain('    "/ask" "301 /contact?subject=x#form";')
        ->toContain('    "/?p=7" "301 /contact$wp_migrator_query_without_p#form";')
        ->toContain('    "/?p=8" "301 /contact?subject=x#form";')
        ->toContain('    "/product.php?id=12" "301 /contact#form";')
        ->toContain('    "/?site=3" "301 /contact?subject=x#form";')
        ->and(export(['--format' => 'apache']))
        ->toContain("RewriteCond %{QUERY_STRING} .\nRewriteRule \"^/?form/?$\" \"/contact?%{QUERY_STRING}#form\" [R=301,L,NE,NC]\nRewriteRule \"^/?form/?$\" \"/contact#form\" [R=301,L,NE,NC]")
        ->toContain('RewriteRule "^/?ask/?$" "/contact?subject=x#form" [R=301,L,NE,NC]')
        ->toContain('RewriteRule "^/?$" "/contact?%1%2#form" [R=301,L,NE,NC]')
        ->toContain("RewriteCond %{QUERY_STRING} \"^id=12$\" [NC]\nRewriteRule \"^/?product\\.php/?$\" \"/contact?#form\" [R=301,L,NE,NC]")
        ->toContain("RewriteCond %{QUERY_STRING} \"^site=3$\" [NC]\nRewriteRule \"^/?$\" \"/contact?subject=x#form\" [R=301,L,NE,NC]")
        ->not->toContain('subject=x?');
});

it('looks up an ID with a second parameter in the source as a whole', function () {
    Redirect::create(['from_path' => '/?p=12&preview=1', 'to_path' => '/preview']);

    expect(export(['--format' => 'nginx']))->toContain("map \"\$uri?\$args\" \$wp_migrator_redirect {\n    default \$wp_migrator_redirect_by_p;\n    \"/?p=12&preview=1\" \"301 /preview\";")
        ->and(export(['--format' => 'apache']))->toContain('RewriteCond %{QUERY_STRING} "^p=12&preview=1$" [NC]');
});

it('exports the query addresses of a site in a folder with and without the slash', function () {
    Redirect::create(['from_path' => '/site?p=12', 'to_path' => '/blog/hello']);
    Redirect::create(['from_path' => '/?p=13', 'to_path' => '/blog/world']);

    expect(export(['--format' => 'nginx']))
        ->toContain('    "/site?p=12" "301 /blog/hello$wp_migrator_query_without_p";'."\n".'    "/site/?p=12" "301 /blog/hello$wp_migrator_query_without_p";'."\n".'    "/?p=13" "301 /blog/world')
        ->and(export(['--format' => 'apache']))
        ->toContain('RewriteRule "^/?site/?$" "/blog/hello?%1%2"');
});

it('names the bucket size nginx needs for long addresses', function (int $length, ?int $size) {
    Redirect::create(['from_path' => '/'.str_repeat('a', $length - 1), 'to_path' => '/x']);

    $output = export(['--format' => 'nginx']);

    $size === null
        ? expect($output)->not->toContain('map_hash_bucket_size')
        : expect($output)->toContain('# The longest address needs "map_hash_bucket_size '.$size.';" in the http context.');
})->with([
    'the longest one by default' => [45, null],
    'one more' => [46, 128],
    'the longest for twice the size' => [109, 128],
    'as long as an address can be' => [500, 1024],
]);

it('keeps dollar signs in targets literal', function () {
    Redirect::create(['from_path' => '/price', 'to_path' => '/for$args/$1']);

    expect(export(['--format' => 'nginx']))->toContain('"301 /for%24args/%241$is_args$args"')
        ->and(export(['--format' => 'apache']))->toContain('"/for\$args/\$1"');
});
