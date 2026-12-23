<?php

declare(strict_types=1);

use ItsJustVita\WpMigrator\Verify\Head;

it('reads the title and the description', function (string $html, string $title, string $description) {
    $head = Head::of($html);

    expect($head->title)->toBe($title)->and($head->description)->toBe($description);
})->with([
    'plain' => ['<head><title>Hello</title><meta name="description" content="World"></head>', 'Hello', 'World'],
    'entities and spaces' => ["<TITLE data-x>\n  A &amp; B&nbsp;&#8211;  C\n</TITLE><META CONTENT='It&#039;s \"x\" > y' NAME=Description />", 'A & B – C', 'It\'s "x" > y'],
    'no quotes' => ['<title>x</title><meta name=description content=word>', 'x', 'word'],
    'other metas' => ['<meta property="og:description" content="no"><meta data-name="description" content="no"><meta name="description-x" content="no"><meta name="twitter:description" content="no">', '', ''],
    'the first description' => ['<meta name="description" content="one"><meta name="description" content="two">', '', 'one'],
    'comments and scripts' => ['<!-- <title>no</title> --><script>var a = "<title>no</title>";</script><title>yes</title>', 'yes', ''],
    'only the head' => ['<html><head></head><body><svg><title>Icon</title></svg></body></html>', '', ''],
    'no closing head' => ['<html><body class="x"><title>Icon</title>', '', ''],
    'invalid characters' => ["<title>a\xffb</title>", 'a?b', ''],
    'nothing' => ['', '', ''],
]);
