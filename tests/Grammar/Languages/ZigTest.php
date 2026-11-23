<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\KeywordGrammar;
use HelgeSverre\Highlighter\Language\Configs;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run the Zig grammar writes for $code, plain ones included, as [kind, text].
 *
 * @return list<array{TokenKind, string}>
 */
function zig_runs(string $code): array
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
    new KeywordGrammar(Configs::zig())->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ". */
function zig_tokens(string $code): string
{
    $out = [];
    foreach (zig_runs($code) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

test('zig tokenizes', function (string $code, string $expected) {
    expect(zig_tokens($code))->toBe($expected);
})->with([
    'declarations: keywords, function names, parameter and field names, types' => [
        'pub fn add(a: u8, b: u8) u8 { return a + b; }',
        'keyword:pub | keyword:fn | function-definition:add | punctuation:( | parameter:a | operator:: | type:u8 | punctuation:, | parameter:b | operator:: | type:u8 | punctuation:) | type:u8 | punctuation:{ | keyword:return | operator:+ | punctuation:; | punctuation:}',
    ],
    'control flow and error keywords' => [
        'defer x.deinit(); errdefer y(); const v = try f() catch 0 orelse 1;',
        'keyword:defer | punctuation:. | function:deinit | punctuation:( | punctuation:) | punctuation:; | keyword:errdefer | function:y | punctuation:( | punctuation:) | punctuation:; | keyword:const | operator:= | keyword:try | function:f | punctuation:( | punctuation:) | keyword:catch | number:0 | keyword:orelse | number:1 | punctuation:;',
    ],
    'builtin calls are functions, with or without a call' => [
        'const n = @import("std"); const m = @intCast(x); @as(u8, 1)',
        'keyword:const | operator:= | function:@import | punctuation:( | string:"std" | punctuation:) | punctuation:; | keyword:const | operator:= | function:@intCast | punctuation:( | punctuation:) | punctuation:; | function:@as | punctuation:( | type:u8 | punctuation:, | number:1 | punctuation:)',
    ],
    'primitive types, arbitrary-width integers and anytype' => [
        'var a: u8 = 0; var e: bool = true; fn g(x: anytype) u21 { return @as(i7, 0); }',
        'keyword:var | property:a | operator:: | type:u8 | operator:= | number:0 | punctuation:; | keyword:var | property:e | operator:: | type:bool | operator:= | constant:true | punctuation:; | keyword:fn | function-definition:g | punctuation:( | parameter:x | operator:: | type:anytype | punctuation:) | type:u21 | punctuation:{ | keyword:return | function:@as | punctuation:( | type:i7 | punctuation:, | number:0 | punctuation:) | punctuation:; | punctuation:}',
    ],
    'integer types up to 128 bits; wider widths and look-alike names are not types' => [
        'var a: u128 = 0; var b: i0 = 0; var c: u129 = 0; const u8x = 1; const my_u8 = 2;',
        'keyword:var | property:a | operator:: | type:u128 | operator:= | number:0 | punctuation:; | keyword:var | property:b | operator:: | type:i0 | operator:= | number:0 | punctuation:; | keyword:var | property:c | operator:: | operator:= | number:0 | punctuation:; | keyword:const | operator:= | number:1 | punctuation:; | keyword:const | operator:= | number:2 | punctuation:;',
    ],
    'line comments, doc comments and top-level doc comments' => [
        '// plain
/// doc
//! top
//// four slashes
x // tail',
        'comment:// plain | doc-comment:/// doc | doc-comment://! top | comment://// four slashes | comment:// tail',
    ],
    'string escapes, including unicode and an escaped quote or backslash' => [
        'const s = "a\\n\\t\\x41\\u{1F600}\\"b\\\\";',
        'keyword:const | operator:= | string:"a | string-escape:\\n | string-escape:\\t | string-escape:\\x41 | string-escape:\\u{1F600} | string-escape:\\" | string:b | string-escape:\\\\ | string:" | punctuation:;',
    ],
    'character literals, with escapes' => [
        'const c = \'a\'; const d = \'\\n\'; const e = \'\\\'\'; const f = \'\\u{1F600}\';',
        'keyword:const | operator:= | string:\'a\' | punctuation:; | keyword:const | operator:= | string:\' | string-escape:\\n | string:\' | punctuation:; | keyword:const | operator:= | string:\' | string-escape:\\\' | string:\' | punctuation:; | keyword:const | operator:= | string:\' | string-escape:\\u{1F600} | string:\' | punctuation:;',
    ],
    'multiline strings: each line starts with two backslashes and has no escapes' => [
        'const s =
    \\\\one "q" \\n
    \\\\two
;
x',
        'keyword:const | operator:= | string:\\\\one "q" \\n
 | string:\\\\two
 | punctuation:;',
    ],
    'two backslashes inside an ordinary string are one escape, not a multiline string' => [
        'const s = "a \\\\ b";',
        'keyword:const | operator:= | string:"a  | string-escape:\\\\ | string: b" | punctuation:;',
    ],
    'a comment marker inside a string is text' => [
        'const s = "// not a comment"; // is one',
        'keyword:const | operator:= | string:"// not a comment" | punctuation:; | comment:// is one',
    ],
    'numbers: hex, octal, binary, underscores, floats and exponents' => [
        'x = 0xFF + 0o17 + 0b1010 + 1_000 + 3.14 + 1e-3 + 0x1F_AB;',
        'operator:= | number:0xFF | operator:+ | number:0o17 | operator:+ | number:0b1010 | operator:+ | number:1_000 | operator:+ | number:3.14 | operator:+ | number:1e-3 | operator:+ | number:0x1F_AB | punctuation:;',
    ],
    'member access: a call is a function, a field is a property' => [
        'a.b = 1; foo.bar(); x.y.z;',
        'punctuation:. | property:b | operator:= | number:1 | punctuation:; | punctuation:. | function:bar | punctuation:( | punctuation:) | punctuation:; | punctuation:. | property:y | punctuation:. | property:z | punctuation:;',
    ],
    'anonymous struct literals and enum literals' => [
        'const p = .{ .x = 1, .y = 2 }; const q = .{}; f(.red);',
        'keyword:const | operator:= | punctuation:. | punctuation:{ | punctuation:. | property:x | operator:= | number:1 | punctuation:, | punctuation:. | property:y | operator:= | number:2 | punctuation:} | punctuation:; | keyword:const | operator:= | punctuation:. | punctuation:{ | punctuation:} | punctuation:; | function:f | punctuation:( | punctuation:. | property:red | punctuation:) | punctuation:;',
    ],
    'a label is an annotation where it is defined and where break or continue names it' => [
        'const found = blk: { break :blk 1; }; outer: while (a) { continue :outer; }',
        'keyword:const | operator:= | annotation:blk | operator:: | punctuation:{ | keyword:break | operator:: | annotation:blk | number:1 | punctuation:; | punctuation:} | punctuation:; | annotation:outer | operator:: | keyword:while | punctuation:( | punctuation:) | punctuation:{ | keyword:continue | operator:: | annotation:outer | punctuation:; | punctuation:}',
    ],
    'a field name before a type is a property, not a label' => [
        'const S = struct { x: i32, y: struct { a: u8 } };',
        'keyword:const | type:S | operator:= | keyword:struct | punctuation:{ | property:x | operator:: | type:i32 | punctuation:, | property:y | operator:: | keyword:struct | punctuation:{ | property:a | operator:: | type:u8 | punctuation:} | punctuation:} | punctuation:;',
    ],
    'a quoted identifier is one variable token, not a builtin, operator or string' => [
        'const @"weird name" = 1; x.@"a b"; @"open',
        'keyword:const | variable:@"weird name" | operator:= | number:1 | punctuation:; | punctuation:. | variable:@"a b" | punctuation:; | operator:@ | string:"open',
    ],
    'error sets, error values and error unions' => [
        'const E = error{ A, B }; return error.A; fn f() E!void {} fn g() !void {}',
        'keyword:const | type:E | operator:= | keyword:error | punctuation:{ | type:A | punctuation:, | type:B | punctuation:} | punctuation:; | keyword:return | keyword:error | punctuation:. | type:A | punctuation:; | keyword:fn | function-definition:f | punctuation:( | punctuation:) | type:E | operator:! | type:void | punctuation:{ | punctuation:} | keyword:fn | function-definition:g | punctuation:( | punctuation:) | operator:! | type:void | punctuation:{ | punctuation:}',
    ],
    'capitalized names are types, including short and all-capital ones; snake case names are not' => [
        'const Point = struct { x: i32 }; const T2 = packed struct(u32) { a: u16 }; const UUID = 1; const IO = 2; const max_n = 3;',
        'keyword:const | type:Point | operator:= | keyword:struct | punctuation:{ | property:x | operator:: | type:i32 | punctuation:} | punctuation:; | keyword:const | type:T2 | operator:= | keyword:packed | keyword:struct | punctuation:( | type:u32 | punctuation:) | punctuation:{ | property:a | operator:: | type:u16 | punctuation:} | punctuation:; | keyword:const | type:UUID | operator:= | number:1 | punctuation:; | keyword:const | type:IO | operator:= | number:2 | punctuation:; | keyword:const | operator:= | number:3 | punctuation:;',
    ],
    'switch prongs with enum literals' => [
        'switch (x) { .a => 1, else => 2 }',
        'keyword:switch | punctuation:( | punctuation:) | punctuation:{ | punctuation:. | property:a | operator:=> | number:1 | punctuation:, | keyword:else | operator:=> | number:2 | punctuation:}',
    ],
    'pointer dereference and optional unwrap' => [
        'const x = foo.?; const y = ptr.*; const z = &w;',
        'keyword:const | operator:= | punctuation:. | operator:? | punctuation:; | keyword:const | operator:= | punctuation:. | operator:* | punctuation:; | keyword:const | operator:= | operator:& | punctuation:;',
    ],
    'constants' => [
        'const a = true; const b = null; const c = undefined;',
        'keyword:const | operator:= | constant:true | punctuation:; | keyword:const | operator:= | constant:null | punctuation:; | keyword:const | operator:= | constant:undefined | punctuation:;',
    ],
    'an unterminated string ends at the line break' => [
        'const s = "abc
const t = 1;',
        'keyword:const | operator:= | string:"abc | keyword:const | operator:= | number:1 | punctuation:;',
    ],
    'an unterminated multiline string runs to the end of the input' => [
        '\\\\open',
        'string:\\\\open',
    ],
]);

test('definitions, calls and parameters are told apart', function (string $code, string $expected) {
    expect(zig_tokens($code))->toBe($expected);
})->with([
    'comptime and typed parameters, and a call' => [
        'pub fn add(comptime T: type, a: T, b: T) T { return add(T, a, b); }',
        'keyword:pub | keyword:fn | function-definition:add | punctuation:( | keyword:comptime | parameter:T | operator:: | type:type | punctuation:, | parameter:a | operator:: | type:T | punctuation:, | parameter:b | operator:: | type:T | punctuation:) | type:T | punctuation:{ | keyword:return | function:add | punctuation:( | type:T | punctuation:, | punctuation:, | punctuation:) | punctuation:; | punctuation:}',
    ],
    'a function type names no parameters' => [
        'const F = *const fn (i32) void;',
        'keyword:const | type:F | operator:= | operator:* | keyword:const | keyword:fn | punctuation:( | type:i32 | punctuation:) | type:void | punctuation:;',
    ],
]);

test('a range is a number, two dots and a number', function () {
    expect(zig_tokens('for (0..n) |i|'))->toBe('keyword:for | punctuation:( | number:0 | punctuation:. | punctuation:. | punctuation:) | operator:| | operator:|');
});

test('ranges keep both dots and the number after them', function (string $code, string $expected) {
    expect(zig_tokens($code))->toBe($expected);
})->with([
    'exclusive range in a loop' => [
        'for (0..10) |i|',
        'keyword:for | punctuation:( | number:0 | punctuation:. | punctuation:. | number:10 | punctuation:) | operator:| | operator:|',
    ],
    'inclusive range in a switch prong' => ['0...9 => 1', 'number:0 | punctuation:. | punctuation:. | punctuation:. | number:9 | operator:=> | number:1'],
    'a lone leading dot is still part of a float' => ['x = .5;', 'operator:= | number:.5 | punctuation:;'],
]);

test('the sample is reproduced byte for byte and has no empty runs', function () {
    $sample = (string) file_get_contents(__DIR__ . '/../../../examples/sample.zig');
    $runs = zig_runs($sample);

    expect(implode('', array_column($runs, 1)))->toBe($sample);
    expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);

    $kinds = array_unique(array_map(static fn (array $run): string => $run[0]->value, $runs));
    foreach (['keyword', 'type', 'function', 'string', 'string-escape', 'number', 'comment', 'doc-comment', 'annotation', 'constant', 'property'] as $kind) {
        expect($kinds)->toContain($kind);
    }
});

test('broken and hostile input is reproduced byte for byte', function () {
    $sample = (string) file_get_contents(__DIR__ . '/../../../examples/sample.zig');
    $inputs = [
        '',
        '"',
        "'",
        '\\\\',
        "\\\\a\n\\\\",
        '//',
        '///',
        '@',
        '@"',
        '0x',
        '0b2',
        '.',
        '..',
        '.{',
        "\"\\",
        "'\\",
        "\"\\u{",
        "caf\xC3\xA9 = \"\xC3\xA9\\\xC3\xA9\" // \xE2\x9C\x93",
        "\xFF\xFE\x00\x01 const \x80",
        "const s =\r\n    \\\\a\r\n    \\\\b\r\n;\r\n",
        substr($sample, 0, 777),
        substr($sample, 333),
        str_repeat($sample, 3),
        str_repeat('{', 500) . str_repeat('"', 500) . str_repeat("'", 500),
    ];
    foreach ($inputs as $input) {
        $runs = zig_runs($input);

        expect(implode('', array_column($runs, 1)))->toBe($input);
        expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
    }
});

test('adversarial input scales linearly', function (string $unit) {
    $grammar = new KeywordGrammar(Configs::zig());
    $discard = new class implements Renderer {
        public function open(): void {}

        public function write(TokenKind $kind, string $text): void {}

        public function flush(): string
        {
            return '';
        }
    };

    // Best of three, so a busy machine does not turn into a false alarm.
    $time = static function (string $input) use ($grammar, $discard): float {
        $best = INF;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $start = hrtime(true);
            $grammar->tokenize($input, $discard);
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    };

    // 4x the input: linear work takes ~4x the time, quadratic ~16x.
    $small = $time(str_repeat($unit, (int) (8_192 / strlen($unit))));
    $large = $time(str_repeat($unit, (int) (32_768 / strlen($unit))));

    expect($large)->toBeLessThan(max(1.0, $small * 10), "{$small} ms at 8 KB, {$large} ms at 32 KB");
})->with([
    'unclosed strings' => ['"'],
    'unclosed characters' => ["'"],
    'multiline string openers' => ['\\\\'],
    'unclosed strings with escapes' => ['"\\'],
    'line comments' => ['//'],
    'doc comments' => ['///'],
    'builtin sigils' => ['@'],
    'quoted identifiers' => ['@"'],
    'enum literals' => ['.{'],
    'numbers' => ['0x1.'],
    'labels' => ['a: '],
    'braces' => ['{'],
]);
