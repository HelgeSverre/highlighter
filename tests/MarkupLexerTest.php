<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\MarkupLexer;

test('tags, attributes and quoted values', function () {
    $runs = collect(new MarkupLexer(), '<a href="https://x.test" data-id="1">hi</a>');
    $sig = significant($runs);

    expect($sig)
        ->toContain('tag:a')
        ->and($sig)
        ->toContain('attr-name:href')
        ->and($sig)
        ->toContain('attr-value:"https://x.test"')
        ->and($sig)
        ->toContain('tag:a'); // closing tag name too
});

test('unquoted attribute values are values, not names', function () {
    $runs = collect(new MarkupLexer(), '<img width=120>');

    expect(has_token($runs, 'attr-name', 'width'))
        ->toBeTrue()
        ->and(has_token($runs, 'attr-value', '120'))
        ->toBeTrue();
});

test('comments, entities, doctype and CDATA', function () {
    $runs = collect(new MarkupLexer(), '<!DOCTYPE html><!-- c -->&amp;<![CDATA[<raw>]]>');

    expect(has_token($runs, 'annotation', '<!DOCTYPE html>'))
        ->toBeTrue()
        ->and(has_token($runs, 'comment', '<!-- c -->'))
        ->toBeTrue()
        ->and(has_token($runs, 'constant', '&amp;'))
        ->toBeTrue()
        ->and(has_token($runs, 'string', '<![CDATA[<raw>]]>'))
        ->toBeTrue();
});

test('namespaced tag names are kept whole', function () {
    $runs = collect(new MarkupLexer(), '<book:item id="1"/>');

    expect(has_token($runs, 'tag', 'book:item'))->toBeTrue();
});
