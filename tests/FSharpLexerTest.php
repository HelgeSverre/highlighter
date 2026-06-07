<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\FSharpLexer;

/*
 * The crown jewel: the cases a keyword/quote table gets wrong, and which a real
 * lexer must get right.
 */

test('a char literal is a string', function () {
    $runs = collect(new FSharpLexer(), "let c = 'a'");

    expect(has_token($runs, 'string', "'a'"))->toBeTrue();
});

test('an escaped char literal is a string', function () {
    $runs = collect(new FSharpLexer(), "let nl = '\\n'");

    expect(has_token($runs, 'string', "'\\n'"))->toBeTrue();
});

test("a generic type variable 'a is a type, not a string", function () {
    $runs = collect(new FSharpLexer(), "let id (x: 'a) : 'a = x");

    expect(has_token($runs, 'type', "'a"))
        ->toBeTrue()
        ->and(has_token($runs, 'string', "'a"))
        ->toBeFalse();
});

test("multi-letter type variable 'TKey is a type", function () {
    $runs = collect(new FSharpLexer(), "type D<'TKey> = 'TKey");

    expect(has_token($runs, 'type', "'TKey"))->toBeTrue();
});

test('a type variable does not run away and swallow the rest of the file', function () {
    // The naive-scanner bug: treat 'a as an open string and color the rest of the file.
    $runs = collect(new FSharpLexer(), "let id (x: 'a) = x + 1\nlet ok = 2");
    $sig = significant($runs);

    // Tokens *after* the 'a must still be classified correctly.
    expect($sig)
        ->toContain('operator:+')
        ->and($sig)
        ->toContain('number:1')
        ->and($sig)
        ->toContain('keyword:let')
        ->and($sig)
        ->toContain('number:2');
});

test('block comments nest', function () {
    $code = '(* outer (* inner *) still outer *) let x = 1';
    $runs = collect(new FSharpLexer(), $code);

    expect(has_token($runs, 'comment', '(* outer (* inner *) still outer *)'))
        ->toBeTrue()
        ->and(has_token($runs, 'keyword', 'let'))
        ->toBeTrue();
});

test('pipe and arrow are operators', function () {
    $runs = collect(new FSharpLexer(), 'x |> f >> g -> h <- i');
    $sig = significant($runs);

    expect($sig)
        ->toContain('operator:|>')
        ->and($sig)
        ->toContain('operator:>>')
        ->and($sig)
        ->toContain('operator:->')
        ->and($sig)
        ->toContain('operator:<-');
});

test('attributes are annotations', function () {
    $runs = collect(new FSharpLexer(), "[<Literal>]\nlet Pi = 3.14");

    expect(has_token($runs, 'annotation', '[<Literal>]'))
        ->toBeTrue()
        ->and(has_token($runs, 'number', '3.14'))
        ->toBeTrue();
});

test('verbatim, triple-quoted and interpolated strings', function () {
    $verbatim = collect(new FSharpLexer(), 'let p = @"C:\temp\no"');
    expect(has_token($verbatim, 'string', '@"C:\temp\no"'))->toBeTrue();

    $triple = collect(new FSharpLexer(), 'let t = """She said "hi""""');
    expect(has_token($triple, 'string', '"""She said "hi"""'))->toBeTrue();

    $interp = collect(new FSharpLexer(), 'let s = $"value {x}"');
    expect(has_token($interp, 'string', '$"value {x}"'))->toBeTrue();
});

test('keywords, constants and capitalized names', function () {
    $runs = collect(new FSharpLexer(), "let mutable b = true\nopen System");
    $sig = significant($runs);

    expect($sig)
        ->toContain('keyword:let')
        ->and($sig)
        ->toContain('keyword:mutable')
        ->and($sig)
        ->toContain('constant:true')
        ->and($sig)
        ->toContain('keyword:open')
        ->and($sig)
        ->toContain('type:System');
});

test('a string escape is split out from the string body', function () {
    $runs = collect(new FSharpLexer(), 'let s = "a\nb"');

    expect(has_token($runs, 'string-escape', '\n'))->toBeTrue();
});
