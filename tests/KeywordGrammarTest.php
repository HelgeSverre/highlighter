<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\GrammarConfig;
use HelgeSverre\Highlighter\Grammar\KeywordGrammar;
use HelgeSverre\Highlighter\Language\Configs;

test('javascript: keywords, strings, comments, numbers and function calls', function () {
    $code = "const x = 0xFF; // c\nfunction foo(a) { return `t`; } /* b */";
    $runs = collect(new KeywordGrammar(Configs::javascript()), $code);
    $sig = significant($runs);

    expect($sig)
        ->toContain('keyword:const')
        ->and($sig)
        ->toContain('number:0xFF')
        ->and($sig)
        ->toContain('comment:// c')
        ->and($sig)
        ->toContain('keyword:function')
        ->and($sig)
        ->toContain('function:foo')
        ->and($sig)
        ->toContain('comment:/* b */');
});

test('capitalized identifiers become types', function () {
    $runs = collect(new KeywordGrammar(Configs::javascript()), 'new Widget()');

    expect(has_token($runs, 'type', 'Widget'))->toBeTrue();
});

test('typescript adds type-system keywords and primitive types', function () {
    $runs = collect(new KeywordGrammar(Configs::typescript()), 'interface P { x: number; }');
    $sig = significant($runs);

    expect($sig)->toContain('keyword:interface')->and($sig)->toContain('type:number');
});

test('css highlights properties, constants and at-rules', function () {
    $runs = collect(new KeywordGrammar(Configs::css()), '@media{ .a{ color: red; margin-top: 8px; } }');
    $sig = significant($runs);

    expect($sig)
        ->toContain('keyword:@media')
        ->and($sig)
        ->toContain('property:color')
        ->and($sig)
        ->toContain('constant:red')
        ->and($sig)
        ->toContain('property:margin-top')
        ->and($sig)
        ->toContain('number:8');
});

test('a config can be built from a plain array — no code needed', function () {
    $config = GrammarConfig::fromArray([
        'keywords' => ['fn', 'let'],
        'lineComments' => ['#'],
        'stringDelimiters' => ['"'],
    ]);
    $runs = collect(new KeywordGrammar($config), 'fn main "s" # note');
    $sig = significant($runs);

    expect($sig)
        ->toContain('keyword:fn')
        ->and($sig)
        ->toContain('comment:# note')
        ->and(has_token($runs, 'string', '"s"'))
        ->toBeTrue();
});

test('a single-quoted string does not run away across lines', function () {
    $runs = collect(new KeywordGrammar(Configs::javascript()), "x = 'open\nlet y = 1");

    // The unterminated string stops at the newline; code after stays highlightable.
    expect(has_token($runs, 'keyword', 'let'))->toBeTrue();
});
