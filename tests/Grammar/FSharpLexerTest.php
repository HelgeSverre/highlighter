<?php

declare(strict_types=1);

/*
 * The cases a keyword/quote table gets wrong, and which a real lexer must get right.
 */
test('fsharp tokenizes', function (string $code, string $expected) {
    expect(tokens('fsharp', $code))->toBe($expected);
})->with([
    'char literals, including escaped ones' => ["let c = 'a' in '\\n', '\\''", "keyword:let | operator:= | string:'a' | keyword:in | string:'\\n' | punctuation:, | string:'\\''"],
    'a type variable is a type and does not open a string' => [
        "let id (x: 'a) : 'TKey = x + 1",
        "keyword:let | punctuation:( | operator:: | type:'a | punctuation:) | operator:: | type:'TKey | operator:= | operator:+ | number:1",
    ],
    'block comments nest' => ['(* outer (* inner *) still *) let x = 1', 'comment:(* outer (* inner *) still *) | keyword:let | operator:= | number:1'],
    '(*) is an operator, not a comment that swallows the file' => [
        "List.fold (*) 1 xs // note\nlet y = 2",
        'type:List | operator:. | punctuation:( | operator:* | punctuation:) | number:1 | comment:// note | keyword:let | operator:= | number:2',
    ],
    'pipes and arrows are operators' => ['x |> f >> g -> h <- i :: j', 'operator:|> | operator:>> | operator:-> | operator:<- | operator:::'],
    'attributes and directives are annotations' => [
        "[<Literal>]\nlet Pi = 3.14\n#if DEBUG",
        'annotation:[<Literal>] | keyword:let | type:Pi | operator:= | number:3.14 | annotation:#if | type:DEBUG',
    ],
    'verbatim, interpolated and triple-quoted strings' => [
        'let p = @"C:\\temp\\" + $"v {x}" + """a "q" b"""',
        'keyword:let | operator:= | string:@"C:\\temp\\" | operator:+ | string:$"v {x}" | operator:+ | string:"""a "q" b"""',
    ],
    'an interpolated triple-quoted string spans lines and ends' => [
        "let s = \$\"\"\"a {x}\n\"\"\"\nlet z = 1I",
        "keyword:let | operator:= | string:\$\"\"\"a {x}\n\"\"\" | keyword:let | operator:= | number:1I",
    ],
    'escapes are split out of a string' => ['let s = "a\\nb"', 'keyword:let | operator:= | string:"a | string-escape:\\n | string:b"'],
    'keywords, constants, primitive types and suffixed numbers' => [
        "let mutable b = true\nlet x: int = 0xFFuy",
        'keyword:let | keyword:mutable | operator:= | constant:true | keyword:let | operator:: | type:int | operator:= | number:0xFFuy',
    ],
    'an operator run stops where a comment starts' => ['let x =// note', 'keyword:let | operator:= | comment:// note'],
    'shebang, glued string prefixes, unicode and multi-byte chars, escaped quotes' => [
        "#!/usr/bin/env fsx\nlet p =@\"a\"\"b\" + \$@\"c\" + '\\u0041' + 'é' + \$\"a\\\"b\"\nlet q = '\nx",
        "comment:#!/usr/bin/env fsx | keyword:let | operator:= | string:@\"a\"\"b\" | operator:+ | string:\$@\"c\" | operator:+ | string:'\\u0041' | operator:+ | string:'é' | operator:+ | string:\$\"a\\\"b\" | keyword:let | operator:= | punctuation:'",
    ],
    'directives with a bang; a lone quote before a line break is not a char literal' => [
        "#light\n#!x\nlet c = '\nlet d = 'a'",
        "annotation:#light | annotation:#!x | keyword:let | operator:= | punctuation:' | keyword:let | operator:= | string:'a'",
    ],
    'a string inside a comment hides a comment closer; a quote around a line break is no char literal' => [
        "(* a \"*)\" b *) let x = '\n'",
        "comment:(* a \"*)\" b *) | keyword:let | operator:= | punctuation:' | punctuation:'",
    ],
    'non-ASCII identifiers and backtick names are plain' => ['let café = ``a b``', 'keyword:let | operator:='],
    'a quote directly before a line break is punctuation, not an open literal' => [
        "let c = '\nlet d = 'a",
        "keyword:let | operator:= | punctuation:' | keyword:let | operator:= | type:'a",
    ],
]);

test('a backtick identifier is one plain run, spaces included', function () {
    expect(runs('fsharp', '``a b``'))->toBe(['plain:``a b``']);
});
