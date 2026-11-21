<?php

declare(strict_types=1);

test('json tokenizes', function (string $code, string $expected) {
    expect(tokens('json', $code))->toBe($expected);
})->with([
    'keys are properties, values are not' => [
        '{"a": [1, true], "b": null}',
        'punctuation:{ | property:"a" | operator:: | punctuation:[ | number:1 | punctuation:, | constant:true | punctuation:] | punctuation:, | property:"b" | operator:: | constant:null | punctuation:}',
    ],
    'a key is expected again after a nested object closes' => [
        '{"o": {"k": "v"}, "after": -1.5e3}',
        'punctuation:{ | property:"o" | operator:: | punctuation:{ | property:"k" | operator:: | string:"v" | punctuation:} | punctuation:, | property:"after" | operator:: | number:-1.5e3 | punctuation:}',
    ],
    'strings in an array are values, also after a nested object' => [
        '["x", {"k": false}, "y"]',
        'punctuation:[ | string:"x" | punctuation:, | punctuation:{ | property:"k" | operator:: | constant:false | punctuation:} | punctuation:, | string:"y" | punctuation:]',
    ],
    'escapes are split out, each exactly once' => [
        '{"s": "a\\"b\\u00e9c\\n"}',
        'punctuation:{ | property:"s" | operator:: | string:"a | string-escape:\\" | string:b | string-escape:\\u00e9 | string:c | string-escape:\\n | string:" | punctuation:}',
    ],
    'a trailing backslash stays in the string' => ['"abc\\', 'string:"abc\\'],
    'an unterminated string stops at the line break' => [
        "{\"k\": \"open\n\"n\": 1}",
        'punctuation:{ | property:"k" | operator:: | string:"open | string:"n" | operator:: | number:1 | punctuation:}',
    ],
    'a number never swallows a dangling dot or exponent' => ['[1., 2e, .5]', 'punctuation:[ | number:1 | punctuation:, | number:2 | punctuation:, | number:.5 | punctuation:]'],
    'a string after stray text, a mismatched closer, a lone minus, signed exponents, upper-case hex' => [
        'x"s" [1} -, 1e-3 "\\u00E9" "k"',
        'string:"s" | punctuation:[ | number:1 | punctuation:} | punctuation:, | number:1e-3 | string:" | string-escape:\\u00E9 | string:" | string:"k"',
    ],
    'a mismatched closer does not pop the nesting; a value clears the key expectation' => [
        '{"a": [1}, "b": 2} {"k": 1 "v"}',
        'punctuation:{ | property:"a" | operator:: | punctuation:[ | number:1 | punctuation:} | punctuation:, | string:"b" | operator:: | number:2 | punctuation:} | punctuation:{ | property:"k" | operator:: | number:1 | string:"v" | punctuation:}',
    ],
    'a second string without a colon between is a value, not another key' => ['{"k" "v"}', 'punctuation:{ | property:"k" | string:"v" | punctuation:}'],
    'text that is not JSON passes through as plain' => ['[1, é // note', 'punctuation:[ | number:1 | punctuation:,'],
    'a string where a colon was expected is a value, and the next string is a key again' => [
        '{"a" "b": 1, "c"',
        'punctuation:{ | property:"a" | string:"b" | operator:: | number:1 | punctuation:, | property:"c"',
    ],
]);

test('json terminates on whitespace-like bytes that are not JSON whitespace', function (string $byte) {
    expect(tokens('json', "{\"a\":{$byte}1}"))->toBe('punctuation:{ | property:"a" | operator:: | number:1 | punctuation:}');
})->with(['form feed' => "\f", 'vertical tab' => "\v", 'no-break space byte' => "\xA0"]);
