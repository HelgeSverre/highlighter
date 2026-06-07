<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\JsonLexer;

test('json: object keys are highlighted as properties', function () {
    $lexer = new JsonLexer();
    $code = '{"name": "value"}';
    $runs = collect($lexer, $code);

    expect(has_token($runs, 'property', '"name"'))->toBeTrue();
});

test('json: string values are highlighted as strings', function () {
    $lexer = new JsonLexer();
    $code = '{"key": "value"}';
    $runs = collect($lexer, $code);

    expect(has_token($runs, 'string', '"value"'))->toBeTrue();
});

test('json: booleans are highlighted as constants', function () {
    $lexer = new JsonLexer();
    $code = '{"a": true, "b": false}';
    $runs = collect($lexer, $code);

    expect(has_token($runs, 'constant', 'true'))->toBeTrue();
    expect(has_token($runs, 'constant', 'false'))->toBeTrue();
});

test('json: null is highlighted as constant', function () {
    $lexer = new JsonLexer();
    $code = '{"key": null}';
    $runs = collect($lexer, $code);

    expect(has_token($runs, 'constant', 'null'))->toBeTrue();
});

test('json: numbers are highlighted as numbers', function () {
    $lexer = new JsonLexer();
    $code = '{"int": 42, "float": 3.14, "negative": -10, "scientific": 1e5}';
    $runs = collect($lexer, $code);

    expect(has_token($runs, 'number', '42'))->toBeTrue();
    expect(has_token($runs, 'number', '3.14'))->toBeTrue();
    expect(has_token($runs, 'number', '-10'))->toBeTrue();
    expect(has_token($runs, 'number', '1e5'))->toBeTrue();
});

test('json: punctuation is highlighted correctly', function () {
    $lexer = new JsonLexer();
    $code = '{"key": "value"}';
    $runs = collect($lexer, $code);

    expect(has_token($runs, 'punctuation', '{'))->toBeTrue();
    expect(has_token($runs, 'punctuation', '}'))->toBeTrue();
});

test('json: colon is highlighted as operator', function () {
    $lexer = new JsonLexer();
    $code = '{"key": "value"}';
    $runs = collect($lexer, $code);

    expect(has_token($runs, 'operator', ':'))->toBeTrue();
});

test('json: arrays work correctly', function () {
    $lexer = new JsonLexer();
    $code = '{"items": [1, 2, 3]}';
    $runs = collect($lexer, $code);

    expect(has_token($runs, 'punctuation', '['))->toBeTrue();
    expect(has_token($runs, 'punctuation', ']'))->toBeTrue();
});

test('json: nested objects work correctly', function () {
    $lexer = new JsonLexer();
    $code = '{"outer": {"inner": "value"}}';
    $runs = collect($lexer, $code);

    expect(has_token($runs, 'property', '"outer"'))->toBeTrue();
    expect(has_token($runs, 'property', '"inner"'))->toBeTrue();
});

test('json: escaped characters in strings', function () {
    $lexer = new JsonLexer();
    $code = '{"key": "He said \\"Hello\\""}';
    $runs = collect($lexer, $code);

    // Check that we have string-escape tokens
    $sig = significant($runs);
    expect(in_array('string-escape:\\"', $sig, true))->toBeTrue();
});

test('json: unicode escapes in strings', function () {
    $lexer = new JsonLexer();
    $code = '{"key": "\\u0041\\u0042"}';
    $runs = collect($lexer, $code);

    // Check that we have string-escape tokens for unicode
    $sig = significant($runs);
    expect(in_array('string-escape:\\u0041', $sig, true))->toBeTrue();
    expect(in_array('string-escape:\\u0042', $sig, true))->toBeTrue();
});

test('json: array values can be any type', function () {
    $lexer = new JsonLexer();
    $code = '{"mixed": [42, "text", true, null, {"nested": "object"}]}';
    $runs = collect($lexer, $code);

    expect(has_token($runs, 'number', '42'))->toBeTrue();
    expect(has_token($runs, 'string', '"text"'))->toBeTrue();
    expect(has_token($runs, 'constant', 'true'))->toBeTrue();
    expect(has_token($runs, 'constant', 'null'))->toBeTrue();
    expect(has_token($runs, 'property', '"nested"'))->toBeTrue();
});
