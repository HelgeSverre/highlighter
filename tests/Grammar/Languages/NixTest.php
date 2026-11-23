<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\NixLexer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run the lexer writes for $code, plain ones included, as [kind, text].
 *
 * @return list<array{TokenKind, string}>
 */
function nix_runs(string $code): array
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
    new NixLexer()->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ". */
function nix_tokens(string $code): string
{
    $out = [];
    foreach (nix_runs($code) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

test('nix tokenizes', function (string $code, string $expected) {
    expect(nix_tokens($code))->toBe($expected);
})->with([
    'keywords and constants' => [
        'let a = 1; in with b; rec { inherit c; } assert true; if false then null else import ./x',
        'keyword:let | property:a | operator:= | number:1 | punctuation:; | keyword:in | keyword:with | punctuation:; | keyword:rec | punctuation:{ | keyword:inherit | punctuation:; | punctuation:} | keyword:assert | constant:true | punctuation:; | keyword:if | constant:false | keyword:then | constant:null | keyword:else | keyword:import | string:./x',
    ],
    'keyword lookalikes stay plain' => [
        'letter inside withal truely nullish',
        '',
    ],
    'attribute names before = are properties, dotted ones too' => [
        '{ a = 1; b.c.d = 2; e-f = 3; }',
        'punctuation:{ | property:a | operator:= | number:1 | punctuation:; | property:b | punctuation:. | property:c | punctuation:. | property:d | operator:= | number:2 | punctuation:; | property:e-f | operator:= | number:3 | punctuation:; | punctuation:}',
    ],
    'a quoted segment in an attribute path is a string, the rest properties' => [
        'environment.etc."a.conf".text = 1;',
        'property:environment | punctuation:. | property:etc | punctuation:. | string:"a.conf" | punctuation:. | property:text | operator:= | number:1 | punctuation:;',
    ],
    'names compared with == are not properties' => [
        'a == b',
        'operator:==',
    ],
    'a lambda parameter before a colon is a variable' => [
        'x: y: x',
        'parameter:x | punctuation:: | parameter:y | punctuation::',
    ],
    'a colon glued to text is a URI, not a parameter' => [
        'x:y',
        'string:x:y',
    ],
    'a pattern names its parameters, defaults and the ellipsis' => [
        '{ a, b ? 1, ... }: a',
        'punctuation:{ | parameter:a | punctuation:, | parameter:b | operator:? | number:1 | punctuation:, | punctuation:... | punctuation:} | punctuation::',
    ],
    'a default may hold a braced set and a call' => [
        '{ pkgs ? import <nixpkgs> { }, lib }: lib',
        'punctuation:{ | parameter:pkgs | operator:? | keyword:import | string:<nixpkgs> | punctuation:{ | punctuation:} | punctuation:, | parameter:lib | punctuation:} | punctuation::',
    ],
    'an argument binding on either side of a pattern' => [
        '{ a }@args: 1 ; all@{ b, ... }: 2',
        'punctuation:{ | parameter:a | punctuation:} | operator:@ | parameter:args | punctuation:: | number:1 | punctuation:; | parameter:all | operator:@ | punctuation:{ | parameter:b | punctuation:, | punctuation:... | punctuation:} | punctuation:: | number:2',
    ],
    'an attribute set that is not a pattern keeps its names as properties' => [
        '{ a = 1; }',
        'punctuation:{ | property:a | operator:= | number:1 | punctuation:; | punctuation:}',
    ],
    'strings with escapes and interpolation tokenized as code' => [
        '"a\\n${x + 1}\\"b"',
        'string:"a | string-escape:\\n | punctuation:${ | operator:+ | number:1 | punctuation:} | string-escape:\\" | string:b"',
    ],
    'a dollar not followed by a brace is plain string text' => [
        '"cost $5 and $"',
        'string:"cost $5 and $"',
    ],
    'strings nest through interpolation' => [
        '"a ${f "b ${c}"} d"',
        'string:"a  | punctuation:${ | string:"b  | punctuation:${ | punctuation:} | string:" | punctuation:} | string: d"',
    ],
    'braces inside an interpolation do not end it' => [
        '"${ { a = 1; }.a }"',
        'string:" | punctuation:${ | punctuation:{ | property:a | operator:= | number:1 | punctuation:; | punctuation:} | punctuation:. | punctuation:} | string:"',
    ],
    'indented strings escape dollar, quote and backslash sequences' => [
        "''a ''\${b} ''' ''\\n \${c} '' x",
        "string:''a  | string-escape:''\$ | string:{b}  | string-escape:''' | string:  | string-escape:''\\n | string:  | punctuation:\${ | punctuation:} | string: ''",
    ],
    'a single quote inside an indented string does not close it' => [
        "''it's here''",
        "string:''it's here''",
    ],
    'paths and search paths are strings' => [
        'a = [ ./foo ../bar /abs/path ~/x <nixpkgs> <nixpkgs/lib> foo/bar ];',
        'property:a | operator:= | punctuation:[ | string:./foo | string:../bar | string:/abs/path | string:~/x | string:<nixpkgs> | string:<nixpkgs/lib> | string:foo/bar | punctuation:] | punctuation:;',
    ],
    'update, division and comparison are operators, not paths' => [
        'a // b / c < d',
        'operator:// | operator:/ | operator:<',
    ],
    'URIs are strings' => [
        'url = https://example.org/a?b=1&c=2;',
        'property:url | operator:= | string:https://example.org/a?b=1&c=2 | punctuation:;',
    ],
    'comments' => [
        "# line\na /* block\n * still */ b # tail",
        'comment:# line | comment:/* block' . "\n" . ' * still */ | comment:# tail',
    ],
    'builtins and lib calls are functions, lib.types are types' => [
        'builtins.map f xs; lib.mkIf c x; lib.types.str; toString 1; pkgs.lib.mkOption {}',
        'function:builtins.map | punctuation:; | function:lib.mkIf | punctuation:; | type:lib.types.str | punctuation:; | function:toString | number:1 | punctuation:; | function:pkgs.lib.mkOption | punctuation:{ | punctuation:}',
    ],
    'values among the builtins are not calls and lib values stay plain' => [
        'builtins.currentSystem lib.licenses.mit lib.fakeHash somebuiltins.map',
        'constant:builtins.currentSystem',
    ],
    'comments between pattern entries do not hide the parameters' => [
        "{ lib\n, stdenv\n, fetchFromGitHub # source\n, cmake ? null\n}:\nx",
        'punctuation:{ | parameter:lib | punctuation:, | parameter:stdenv | punctuation:, | parameter:fetchFromGitHub | comment:# source | punctuation:, | parameter:cmake | operator:? | constant:null | punctuation:} | punctuation::',
    ],
    'block comments between pattern entries do not hide the parameters' => [
        '{ a /* one, two */, b }: a',
        'punctuation:{ | parameter:a | comment:/* one, two */ | punctuation:, | parameter:b | punctuation:} | punctuation::',
    ],
    'a default string holding commas and braces keeps the pattern' => [
        '{ pkgs, name ? "a,b", ... }: pkgs',
        'punctuation:{ | parameter:pkgs | punctuation:, | parameter:name | operator:? | string:"a,b" | punctuation:, | punctuation:... | punctuation:} | punctuation::',
    ],
    'dollar dollar brace is literal text in strings' => [
        'z = "$${notInterp}";',
        'property:z | operator:= | string:"$${notInterp}" | punctuation:;',
    ],
    'a function name used as an attribute name is a property' => [
        'map = 1;',
        'property:map | operator:= | number:1 | punctuation:;',
    ],
    'numbers' => [
        '1 22 3.5 1e3 2.5E-2 4.',
        'number:1 | number:22 | number:3.5 | number:1e3 | number:2.5E-2 | number:4.',
    ],
    'operators' => [
        'a ++ b -> c && d || !e ? f',
        'operator:++ | operator:-> | operator:&& | operator:|| | operator:! | operator:?',
    ],
    'or after an attribute selection is an operator' => [
        'a.b or 1',
        'operator:or | number:1',
    ],
    'an interpolated segment in a binding path leaves the names around it properties' => [
        'a.${b}.c = 1;',
        'property:a | punctuation:. | punctuation:${ | punctuation:} | punctuation:. | property:c | operator:= | number:1 | punctuation:;',
    ],
    'a path with an interpolated segment and no = stays plain' => [
        'a.${b}.c + 1',
        'punctuation:. | punctuation:${ | punctuation:} | punctuation:. | operator:+ | number:1',
    ],
    'a quoted segment in a selection without = keeps its names plain' => [
        'a."b".c d',
        'punctuation:. | string:"b" | punctuation:.',
    ],
    'a lambda parameter may be followed by a spaced colon' => [
        'f = x : x;',
        'property:f | operator:= | parameter:x | punctuation:: | punctuation:;',
    ],
    'a spaced colon before text is a lambda, not a URI' => [
        'x :y',
        'parameter:x | punctuation::',
    ],
    'an argument binding may be spaced from its pattern' => [
        'a @ { b }: b',
        'parameter:a | operator:@ | punctuation:{ | parameter:b | punctuation:} | punctuation::',
    ],
    'a default and the body use names but bind none' => [
        '{ a ? b, b }: a: c: a + b',
        'punctuation:{ | parameter:a | operator:? | punctuation:, | parameter:b | punctuation:} | punctuation:: | parameter:a | punctuation:: | parameter:c | punctuation:: | operator:+',
    ],
    'a let binding is a property, not a parameter, and its use is plain' => [
        'let x = 1; in map (y: y) [ x ]',
        'keyword:let | property:x | operator:= | number:1 | punctuation:; | keyword:in | function:map | punctuation:( | parameter:y | punctuation:: | punctuation:) | punctuation:[ | punctuation:]',
    ],
    'a float may start with a dot' => [
        'r = .5 + .25e2;',
        'property:r | operator:= | number:.5 | operator:+ | number:.25e2 | punctuation:;',
    ],
    'a dot after a value is a selection, not a float' => [
        'x.5 (y).5',
        'punctuation:. | number:5 | punctuation:( | punctuation:) | punctuation:. | number:5',
    ],
    'a default may hold braces nested two deep' => [
        '{ extra ? { a = { b = 1; }; }, c }: c',
        'punctuation:{ | parameter:extra | operator:? | punctuation:{ | property:a | operator:= | punctuation:{ | property:b | operator:= | number:1 | punctuation:; | punctuation:} | punctuation:; | punctuation:} | punctuation:, | parameter:c | punctuation:} | punctuation::',
    ],
    'a default may be an indented string holding a comma' => [
        "{ a ? ''x, y'', b }: b",
        "punctuation:{ | parameter:a | operator:? | string:''x, y'' | punctuation:, | parameter:b | punctuation:} | punctuation::",
    ],
    'a default may end in a primed name' => [
        "{ a ? x', b }: b",
        'punctuation:{ | parameter:a | operator:? | punctuation:, | parameter:b | punctuation:} | punctuation::',
    ],
    'a doubled dollar is literal, so a third dollar may still interpolate' => [
        '"$$${x}" + "$$" + "$${y}"',
        'string:"$$ | punctuation:${ | punctuation:} | string:" | operator:+ | string:"$$" | operator:+ | string:"$${y}"',
    ],
    'a doubled dollar is literal in indented strings too' => [
        "''\$\$\${x} \$\${y}''",
        "string:''\$\$ | punctuation:\${ | punctuation:} | string: \$\${y}''",
    ],
]);

test('nix reads the sample line by line without losing a byte', function () {
    $code = (string) file_get_contents(__DIR__ . '/../../../examples/sample.nix');
    $runs = nix_runs($code);

    expect(implode('', array_map(static fn (array $run): string => $run[1], $runs)))->toBe($code);
    expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);

    $tokens = nix_tokens($code);
    expect($tokens)
        ->toContain('keyword:rec')
        ->toContain('property:meta | punctuation:. | property:license')
        ->toContain('string-escape:\\"')
        ->toContain("string-escape:''\$")
        ->toContain('string:<nixpkgs>')
        ->toContain('type:lib.types.port')
        ->toContain('function:builtins.toJSON')
        ->toContain('operator:->')
        ->toContain('property:services | punctuation:. | punctuation:${')
        ->toContain('punctuation:} | punctuation:. | property:wantedBy');
});

test('nix never loses or splits bytes on hostile input', function (string $code) {
    $runs = nix_runs($code);

    expect(implode('', array_map(static fn (array $run): string => $run[1], $runs)))->toBe($code);
    expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
})->with([
    'empty' => [''],
    'unterminated string' => ['"abc ${x'],
    'unterminated indented string' => ["''abc ''\$"],
    'a lone backslash' => ['"\\'],
    'a backslash before a multibyte character' => ["\"\\é\""],
    'indented escape before a multibyte character' => ["''''\\é''"],
    'unterminated comment' => ['/* never closed'],
    'stray closers' => ['}}}])) ${ }'],
    'a pattern cut off' => ['{ a, b ? '],
    'binary bytes' => ["\x00\xff\xfe\xc3 a = 1; \xc3"],
    'multibyte in code' => ['let é = "ü"; in é'],
    'lone at and tilde' => ['@ ~ @@ ~/ <> < >'],
    'carriage returns' => ["a = 1;\r\n# c\r\nb = 2;"],
]);

test('nix scales linearly for every opener', function (string $unit) {
    $time = static function (int $kb) use ($unit): float {
        $code = str_repeat($unit, intdiv($kb * 1024, strlen($unit)));
        $best = INF;
        for ($i = 0; $i < 3; $i++) {
            $start = hrtime(true);
            nix_runs($code);
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    };

    expect($time(32))->toBeLessThan(max(1.0, $time(8) * 10));
})->with([
    'double quote' => ['"'],
    'interpolation' => ['"${'],
    'nested string in interpolation' => ['"${"'],
    'indented string' => ["''"],
    'indented interpolation' => ["''\${"],
    'block comment' => ['/*'],
    'pattern open' => ['{a,'],
    'pattern with default' => ['{a?{'],
    'pattern with braced default' => ['{a?{b'],
    'brace' => ['{'],
    'search path' => ['<a/'],
    'path' => ['./a'],
    'uri' => ['a:b'],
    'at' => ['@'],
    'attribute path' => ['a."b'],
    'quoted segments in a selection' => ['a."b".'],
    'a quoted segment after a dotted name' => ['a.b."c".'],
    'interpolated segments in a selection' => ['a.${b}.'],
    'names joined by plus' => ['a+'],
    'spaced colons' => ['x : '],
    'nested braced default' => ['{a?{b{'],
    'indented string default' => ["{a?''"],
    'backslash' => ['"\\'],
    'curried lambdas' => ['x: '],
    'argument bindings' => ['a@'],
]);
