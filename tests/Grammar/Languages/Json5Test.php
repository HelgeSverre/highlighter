<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\JsonLexer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run the relaxed lexer writes for $code, plain ones included, as [kind, text].
 *
 * @return list<array{TokenKind, string}>
 */
function json5_runs(string $code): array
{
    $collector = new class implements Renderer {
        /** @var list<array{TokenKind, string}> */
        public array $runs = [];

        public function open(): void {}

        public function write(TokenKind $kind, string $text): void
        {
            $this->runs[] = [$kind, $text];
        }

        public function flush(): string
        {
            return '';
        }
    };
    new JsonLexer(relaxed: true)->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ". */
function json5_tokens(string $code): string
{
    $out = [];
    foreach (json5_runs($code) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

test('json5 tokenizes', function (string $code, string $expected) {
    expect(json5_tokens($code))->toBe($expected);
})->with([
    'line and block comments, also between a key and its value' => [
        "// top\n{/* a */\"k\" /* b */ : 1 // c\n}",
        'comment:// top | punctuation:{ | comment:/* a */ | property:"k" | comment:/* b */ | operator:: | number:1 | comment:// c | punctuation:}',
    ],
    'a comment does not change whether a key is expected' => [
        "{a: 1, // x\n b: 2, /* y */ c: 3}",
        'punctuation:{ | property:a | operator:: | number:1 | punctuation:, | comment:// x | property:b | operator:: | number:2 | punctuation:, | comment:/* y */ | property:c | operator:: | number:3 | punctuation:}',
    ],
    'comment markers inside strings are text' => [
        '{"u": "http://x/*y*/", \'v\': \'// no\'}',
        'punctuation:{ | property:"u" | operator:: | string:"http://x/*y*/" | punctuation:, | property:\'v\' | operator:: | string:\'// no\' | punctuation:}',
    ],
    'an unterminated block comment runs to the end; a lone slash is plain' => [
        "[1 / 2] /* open\n[3]",
        'punctuation:[ | number:1 | number:2 | punctuation:] | comment:/* open' . "\n" . '[3]',
    ],
    'a line comment stops at the line break' => [
        "[1, // one\r\n2]",
        'punctuation:[ | number:1 | punctuation:, | comment:// one | number:2 | punctuation:]',
    ],
    'bare identifier keys are properties, including $, _, digits and non-ASCII' => [
        '{a: 1, $b: 2, _c1: 3, ключ: 4, naïve: 5}',
        'punctuation:{ | property:a | operator:: | number:1 | punctuation:, | property:$b | operator:: | number:2 | punctuation:, | property:_c1 | operator:: | number:3 | punctuation:, | property:ключ | operator:: | number:4 | punctuation:, | property:naïve | operator:: | number:5 | punctuation:}',
    ],
    'a key that spells a constant is still a key' => [
        '{null: 1, true: 2, NaN: 3, Infinity: 4}',
        'punctuation:{ | property:null | operator:: | number:1 | punctuation:, | property:true | operator:: | number:2 | punctuation:, | property:NaN | operator:: | number:3 | punctuation:, | property:Infinity | operator:: | number:4 | punctuation:}',
    ],
    'a bare word in value position is plain, and the comma after it expects a key again' => [
        '{a: undefined, b: nullish, c: truely}',
        'punctuation:{ | property:a | operator:: | punctuation:, | property:b | operator:: | punctuation:, | property:c | operator:: | punctuation:}',
    ],
    'single-quoted strings and keys; the other quote is plain text inside' => [
        '{\'k\': \'say "hi"\', "j": "it\'s"}',
        'punctuation:{ | property:\'k\' | operator:: | string:\'say "hi"\' | punctuation:, | property:"j" | operator:: | string:"it\'s" | punctuation:}',
    ],
    'escapes: quote, hex, unicode, null and unknown letters each once' => [
        '[\'a\\\'b\\x41\\u00e9\\0\\q\']',
        'punctuation:[ | string:\'a | string-escape:\\\' | string:b | string-escape:\\x41 | string-escape:\\u00e9 | string-escape:\\0 | string-escape:\\q | string:\''
            . ' | punctuation:]',
    ],
    'a short hex or unicode escape is two bytes' => [
        '"\\x4 \\u12"',
        'string:" | string-escape:\\x | string:4  | string-escape:\\u | string:12"',
    ],
    'a backslash before a line break is a continuation, also CRLF' => [
        "['a\\\nb', \"c\\\r\nd\", 'e\\\rf']",
        "punctuation:[ | string:'a | string-escape:\\\n | string:b' | punctuation:, | string:\"c | string-escape:\\\r\n | string:d\" | punctuation:, | string:'e | string-escape:\\\r | string:f' | punctuation:]",
    ],
    'a backslash before a multi-byte character stays text' => [
        '"\\é"',
        'string:"\\é"',
    ],
    'an unterminated string stops at the line break, and the word after it is plain' => [
        "{a: 'open\nb: 1}",
        'punctuation:{ | property:a | operator:: | string:\'open | operator:: | number:1 | punctuation:}',
    ],
    'hex numbers, any case, signed' => [
        '[0xFF, 0Xab, -0x10, +0x1]',
        'punctuation:[ | number:0xFF | punctuation:, | number:0Xab | punctuation:, | number:-0x10 | punctuation:, | number:+0x1 | punctuation:]',
    ],
    'a hex prefix without digits is the number 0 and the rest is plain' => [
        '[0x, 0xg]',
        'punctuation:[ | number:0 | punctuation:, | number:0 | punctuation:]',
    ],
    'leading and trailing decimal points, signs and exponents' => [
        '[.5, 5., -.5, +.5e2, 5.e-3, 1e+9, +1, -1.5E3]',
        'punctuation:[ | number:.5 | punctuation:, | number:5. | punctuation:, | number:-.5 | punctuation:, | number:+.5e2 | punctuation:, | number:5.e-3 | punctuation:, | number:1e+9 | punctuation:, | number:+1 | punctuation:, | number:-1.5E3 | punctuation:]',
    ],
    'a lone dot, sign or dangling exponent is not a number' => [
        '[., +, -, 1e, 2e+]',
        'punctuation:[ | punctuation:, | punctuation:, | punctuation:, | number:1 | punctuation:, | number:2 | punctuation:]',
    ],
    'Infinity and NaN, with and without a sign, are constants' => [
        '[Infinity, -Infinity, +Infinity, NaN, +NaN, -NaN, true, false, null]',
        'punctuation:[ | constant:Infinity | punctuation:, | constant:-Infinity | punctuation:, | constant:+Infinity | punctuation:, | constant:NaN | punctuation:, | constant:+NaN | punctuation:, | constant:-NaN | punctuation:, | constant:true | punctuation:, | constant:false | punctuation:, | constant:null | punctuation:]',
    ],
    'a signed word that is not Infinity or NaN is not a constant' => [
        '[-Infinityx, +Nan, -infinity]',
        'punctuation:[ | punctuation:, | punctuation:, | punctuation:]',
    ],
    'trailing commas leave the nesting intact' => [
        '{a: [1, 2,], b: {c: 3,},}',
        'punctuation:{ | property:a | operator:: | punctuation:[ | number:1 | punctuation:, | number:2 | punctuation:, | punctuation:] | punctuation:, | property:b | operator:: | punctuation:{ | property:c | operator:: | number:3 | punctuation:, | punctuation:} | punctuation:, | punctuation:}',
    ],
    'words in an array are values, not keys, even after an object closed' => [
        '[{a: 1}, b, {c: 2}]',
        'punctuation:[ | punctuation:{ | property:a | operator:: | number:1 | punctuation:} | punctuation:, | punctuation:, | punctuation:{ | property:c | operator:: | number:2 | punctuation:} | punctuation:]',
    ],
    'a mismatched closer does not pop the nesting' => [
        '{a: [1}, b: 2}',
        'punctuation:{ | property:a | operator:: | punctuation:[ | number:1 | punctuation:} | punctuation:, | operator:: | number:2 | punctuation:}',
    ],
]);

test('json5 leaves strict json untouched and keeps strict rules out of the default lexer', function () {
    $strict = tokens('json', "{a: 1, 'b': 2} // c");

    expect($strict)->not->toContain('comment:')->not->toContain('property:a');
    expect(tokens('json', '{"a": [1, true, null]}'))
        ->toBe(
            'punctuation:{ | property:"a" | operator:: | punctuation:[ | number:1 | punctuation:, | constant:true | punctuation:, | constant:null | punctuation:] | punctuation:}',
        );
});

test('the json5 and jsonc samples tokenize without losing a byte or leaving stray plain text', function (string $file) {
    $code = (string) file_get_contents(__DIR__ . '/../../../examples/' . $file);
    $runs = json5_runs($code);

    expect(implode('', array_column($runs, 1)))->toBe($code);
    expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);

    // Whatever is plain in a valid sample is whitespace; nothing else may go uncoloured.
    $plain = array_filter($runs, static fn (array $run): bool => $run[0] === TokenKind::Plain);

    expect(trim(implode('', array_column($plain, 1))))->toBe('');
})->with(['sample.json5', 'sample.jsonc']);

test('hostile and broken input comes back byte for byte with no empty runs', function () {
    $openers = ['"', "'", '/*', '//', '/', '{', '[', '\\', '"\\', "'\\", '"\\u', "'\\x", '0x', '.', '+', '-', '+Inf', '-NaN', '1e', '$', "\xc3", "\xff", "\x00", "\r", "\\\r"];
    $inputs = ['', ' ', "\n", "\xff\xfe", '日本語: "café"', "{'a': \"\xff\\", "{a\x00: 1}", "/*\xc3", "'\\\r\n", "a\r\nb"];
    foreach ($openers as $opener) {
        $inputs[] = $opener;
        $inputs[] = $opener . "\n";
        $inputs[] = str_repeat($opener, 50);
        $inputs[] = str_repeat($opener . "\n", 50);
        $inputs[] = '{a: ' . str_repeat($opener, 50);
        $inputs[] = '[' . str_repeat($opener . ',', 50);
    }

    foreach ($inputs as $input) {
        $runs = json5_runs($input);

        expect(implode('', array_column($runs, 1)))->toBe($input);
        expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
    }
});

test('adversarial input scales linearly', function (string $unit, string $prefix = '') {
    $lexer = new JsonLexer(relaxed: true);
    $discard = new class implements Renderer {
        public function open(): void {}

        public function write(TokenKind $kind, string $text): void {}

        public function flush(): string
        {
            return '';
        }
    };

    // Best of three, so a busy machine does not turn into a false alarm.
    $time = static function (string $input) use ($lexer, $discard): float {
        $best = INF;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $start = hrtime(true);
            $lexer->tokenize($input, $discard);
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    };

    // 4x the input: linear work takes ~4x the time, quadratic ~16x.
    $small = $time($prefix . str_repeat($unit, (int) (8_192 / strlen($unit))));
    $large = $time($prefix . str_repeat($unit, (int) (32_768 / strlen($unit))));

    expect($large)->toBeLessThan(max(1.0, $small * 10), "{$small} ms at 8 KB, {$large} ms at 32 KB");
})->with([
    'double quotes' => ['"'],
    'single quotes' => ["'"],
    'unterminated strings, a line each' => ["'x\n"],
    'backslashes in a string' => ['\\', "'"],
    'backslash line continuations' => ["\\\n", "'"],
    'escape openers' => ['\\u', '"'],
    'hex escape openers' => ['\\x', "'"],
    'block comment openers' => ['/*'],
    'block comment openers, a line each' => ["/*\n"],
    'block comment closers without an opener' => ['*/'],
    'line comment openers' => ['//'],
    'lone slashes' => ['/'],
    'open braces' => ['{'],
    'open brackets' => ['['],
    'commas in an object' => [',', '{'],
    'identifiers as keys' => ['a: ', '{'],
    'one long identifier' => ['a'],
    'hex prefixes' => ['0x'],
    'dots' => ['.'],
    'signs' => ['+-'],
    'signed words' => ['-Infinity'],
    'dangling exponents' => ['1e'],
    'non-ASCII bytes' => ["\xc3"],
]);
