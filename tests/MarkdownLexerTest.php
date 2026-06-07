<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\MarkdownLexer;
use HelgeSverre\Highlighter\Language\LanguageRegistry;

test('headings, emphasis and inline code', function () {
    $runs = collect(new MarkdownLexer(), "## Title\nsome **bold** and _italic_ and `code` here");

    expect(has_token($runs, 'punctuation', '##'))
        ->toBeTrue()
        ->and(has_token($runs, 'keyword', ' Title'))
        ->toBeTrue()
        ->and(has_token($runs, 'type', '**bold**'))
        ->toBeTrue()
        ->and(has_token($runs, 'constant', '_italic_'))
        ->toBeTrue()
        ->and(has_token($runs, 'string', '`code`'))
        ->toBeTrue();
});

test('links split into punctuation and a string url', function () {
    $runs = collect(new MarkdownLexer(), 'see [the site](https://example.com) now');

    expect(has_token($runs, 'punctuation', '['))
        ->toBeTrue()
        ->and(has_token($runs, 'punctuation', ']('))
        ->toBeTrue()
        ->and(has_token($runs, 'string', 'https://example.com'))
        ->toBeTrue();
});

test('blockquotes, list markers and thematic breaks', function () {
    $quote = collect(new MarkdownLexer(), '> quoted text');
    expect(has_token($quote, 'punctuation', '> '))->toBeTrue();

    $list = collect(new MarkdownLexer(), "- one\n2. two");
    expect(has_token($list, 'punctuation', '-'))
        ->toBeTrue()
        ->and(has_token($list, 'punctuation', '2.'))
        ->toBeTrue();

    $hr = collect(new MarkdownLexer(), '---');
    expect(has_token($hr, 'punctuation', '---'))->toBeTrue();
});

test('autolinks are strings', function () {
    $runs = collect(new MarkdownLexer(), 'visit <https://example.com> today');

    expect(has_token($runs, 'string', '<https://example.com>'))->toBeTrue();
});

test('a fenced code block without a known language is a single string', function () {
    $runs = collect(new MarkdownLexer(), "```\nraw text\nmore\n```");

    expect(has_token($runs, 'punctuation', '```'))
        ->toBeTrue()
        ->and(has_token($runs, 'string', "raw text\nmore\n"))
        ->toBeTrue();
});

test('a fenced code block delegates to the named language', function () {
    // Wired with a registry, the php fence is tokenized by the PHP lexer.
    $lexer = new MarkdownLexer(new LanguageRegistry());
    $runs = collect($lexer, "```php\nfunction f() {}\n```");

    expect(has_token($runs, 'type', 'php'))
        ->toBeTrue() // info string
        ->and(has_token($runs, 'keyword', 'function'))
        ->toBeTrue() // highlighted *inside* the fence
        ->and(has_token($runs, 'string', "function f() {}\n"))
        ->toBeFalse(); // not a raw blob
});

test('escaped punctuation is not treated as emphasis', function () {
    $runs = collect(new MarkdownLexer(), 'a \\*not bold\\* b');

    expect(has_token($runs, 'type', '*not bold*'))
        ->toBeFalse()
        ->and(has_token($runs, 'constant', '*not'))
        ->toBeFalse();
});
