<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\PowerShellLexer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run the PowerShell lexer writes for $code, plain ones included, as [kind, text].
 *
 * @return list<array{TokenKind, string}>
 */
function powershell_runs(string $code): array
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
    new PowerShellLexer()->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ". */
function powershell_tokens(string $code): string
{
    $out = [];
    foreach (powershell_runs($code) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

test('powershell tokenizes', function (string $code, string $expected) {
    expect(powershell_tokens($code))->toBe($expected);
})->with([
    'keywords are case-insensitive' => [
        'IF ($a -EQ 1) { Return } ELSEIF ($b) { } Else { }',
        'keyword:IF | punctuation:( | variable:$a | operator:-EQ | number:1 | punctuation:) | punctuation:{ | keyword:Return | punctuation:} | keyword:ELSEIF | punctuation:( | variable:$b | punctuation:) | punctuation:{ | punctuation:} | keyword:Else | punctuation:{ | punctuation:}',
    ],
    'all the statement keywords' => [
        'function f { param() begin {} process {} end {} } foreach ($i in 1) {} for (;;) {} while (1) {} do {} until (1) switch (1) { default {} } try {} catch {} finally {} throw break continue exit',
        'keyword:function | function-definition:f | punctuation:{ | keyword:param | punctuation:( | punctuation:) | keyword:begin | punctuation:{ | punctuation:} | keyword:process | punctuation:{ | punctuation:} | keyword:end | punctuation:{ | punctuation:} | punctuation:} | keyword:foreach | punctuation:( | variable:$i | keyword:in | number:1 | punctuation:) | punctuation:{ | punctuation:} | keyword:for | punctuation:( | punctuation:; | punctuation:; | punctuation:) | punctuation:{ | punctuation:} | keyword:while | punctuation:( | number:1 | punctuation:) | punctuation:{ | punctuation:} | keyword:do | punctuation:{ | punctuation:} | keyword:until | punctuation:( | number:1 | punctuation:) | keyword:switch | punctuation:( | number:1 | punctuation:) | punctuation:{ | keyword:default | punctuation:{ | punctuation:} | punctuation:} | keyword:try | punctuation:{ | punctuation:} | keyword:catch | punctuation:{ | punctuation:} | keyword:finally | punctuation:{ | punctuation:} | keyword:throw | keyword:break | keyword:continue | keyword:exit',
    ],
    'variables: scoped, drive, braced, automatic and constants' => [
        '$env:PATH ${braced name} $script:x $_ $? $true $False $NULL',
        'variable:$env:PATH | variable:${braced name} | variable:$script:x | variable:$_ | variable:$? | constant:$true | constant:$False | constant:$NULL',
    ],
    'a lone dollar and an unclosed brace are not variables' => [
        '$ ${unclosed $(',
        'punctuation:{ | punctuation:$(',
    ],
    'cmdlets need an approved verb' => [
        'Get-ChildItem | ForEach-Object | some-file my-thing Foo-Bar Get-1',
        'function:Get-ChildItem | operator:| | function:ForEach-Object | operator:|',
    ],
    'comparison operators and parameters' => [
        '$a -eq 1 -And $b -notlike \'x\' -Path -x',
        'variable:$a | operator:-eq | number:1 | operator:-And | variable:$b | operator:-notlike | string:\'x\' | operator:-Path | operator:-x',
    ],
    'a hyphen after a value is minus, not a parameter' => [
        '$a-1 $b - 1 x-eq',
        'variable:$a | operator:- | number:1 | variable:$b | operator:- | number:1',
    ],
    'type accelerators and generics' => [
        '[int] [string[]]$x [System.IO.File]::Exists(\'a\') [List[int]] [Dictionary[string,int]]',
        'punctuation:[ | type:int | punctuation:] | punctuation:[ | type:string[] | punctuation:] | variable:$x | punctuation:[ | type:System.IO.File | punctuation:] | punctuation::: | function:Exists | punctuation:( | string:\'a\' | punctuation:) | punctuation:[ | type:List[int] | punctuation:] | punctuation:[ | type:Dictionary[string,int] | punctuation:]',
    ],
    'brackets after a value index; others open types' => [
        '$a[0] $a[$i][1] @(1,2)[0] [0]',
        'variable:$a | punctuation:[ | number:0 | punctuation:] | variable:$a | punctuation:[ | variable:$i | punctuation:] | punctuation:[ | number:1 | punctuation:] | punctuation:@( | number:1 | punctuation:, | number:2 | punctuation:) | punctuation:[ | number:0 | punctuation:] | punctuation:[ | number:0 | punctuation:]',
    ],
    'attributes' => [
        '[CmdletBinding()] [Parameter(Mandatory)] [ValidateSet(\'a\',\'b\')]',
        'punctuation:[ | annotation:CmdletBinding | punctuation:( | punctuation:) | punctuation:] | punctuation:[ | annotation:Parameter | punctuation:( | punctuation:) | punctuation:] | punctuation:[ | annotation:ValidateSet | punctuation:( | string:\'a\' | punctuation:, | string:\'b\' | punctuation:) | punctuation:]',
    ],
    'a type after an attribute is a type, not an index' => [
        '[Parameter()][string]$p',
        'punctuation:[ | annotation:Parameter | punctuation:( | punctuation:) | punctuation:] | punctuation:[ | type:string | punctuation:] | variable:$p',
    ],
    'line and block comments' => [
        '# c' . "\n" . '<# b' . "\n" . 'c #> x <# open',
        'comment:# c | comment:<# b' . "\n" . 'c #> | comment:<# open',
    ],
    'a hash inside a word is not a comment' => [
        'a#b $a #c',
        'variable:$a | comment:#c',
    ],
    'double-quoted strings interpolate and escape' => [
        '"a $x b $(Get-Date -f \'y\') $env:HOME ${v} `n `" "" $ $5"',
        'string:"a  | variable:$x | string: b  | punctuation:$( | function:Get-Date | operator:-f | string:\'y\' | punctuation:) | string:  | variable:$env:HOME | string:  | variable:${v} | string:  | string-escape:`n | string:  | string-escape:`" | string:  | string-escape:"" | string: $  | variable:$5 | string:"',
    ],
    'single-quoted strings are raw except for doubled quotes' => [
        '\'it\'\'s\' \'raw $x `n\' \'open',
        'string:\'it | string-escape:\'\' | string:s\' | string:\'raw $x `n\' | string:\'open',
    ],
    'here-strings: interpolated and raw' => [
        '@"' . "\n" . 'Hi $x `t $(1+2)' . "\n" . '"@ after' . "\n" . '@\'' . "\n" . 'raw $x' . "\n" . '\'@',
        'string:@"'
            . "\n"
            . 'Hi  | variable:$x | string:  | string-escape:`t | string:  | punctuation:$( | number:1 | operator:+ | number:2 | punctuation:) | string:'
            . "\n"
            . ' | string:"@ | string:@\''
            . "\n"
            . 'raw $x'
            . "\n"
            . '\'@',
    ],
    'a here-string opener needs a line break' => [
        '@"abc"@ @\' x',
        'string:"abc" | string:\' x',
    ],
    'numbers with suffixes' => [
        '10kb 1.5GB 0x1F 1e3 .5 3d 7zip 1..5 2MB. 12abc',
        'number:10kb | number:1.5GB | number:0x1F | number:1e3 | number:.5 | number:3d | number:1 | operator:.. | number:5 | number:2MB',
    ],
    'splatting and collection openers' => [
        '@args @{a=1} @(1) @ Foo @$x',
        'variable:@args | punctuation:@{ | property:a | operator:= | number:1 | punctuation:} | punctuation:@( | number:1 | punctuation:) | variable:$x',
    ],
    'members after a value are properties and methods; barewords are not' => [
        '$obj.Prop.Method() $obj.Prop[0] script.ps1 ./a/b.txt C:\\x\\2024\\y',
        'variable:$obj | punctuation:. | property:Prop | punctuation:. | function:Method | punctuation:( | punctuation:) | variable:$obj | punctuation:. | property:Prop | punctuation:[ | number:0 | punctuation:]',
    ],
    'hashtable keys and attribute arguments' => [
        '@{ Name = \'x\'; Age = 3; a == b }',
        'punctuation:@{ | property:Name | operator:= | string:\'x\' | punctuation:; | property:Age | operator:= | number:3 | punctuation:; | operator:== | punctuation:}',
    ],
    'class, enum and using' => [
        'class Foo : Bar, Baz { } enum E : int { A } using namespace System.IO using module X',
        'keyword:class | type:Foo | punctuation:: | type:Bar | punctuation:, | punctuation:{ | punctuation:} | keyword:enum | type:E | punctuation:: | type:int | punctuation:{ | punctuation:} | keyword:using | keyword:namespace | type:System.IO | keyword:using | keyword:module',
    ],
    'function names' => [
        'function Do-It { } function foo { } filter Bar { }',
        'keyword:function | function-definition:Do-It | punctuation:{ | punctuation:} | keyword:function | function-definition:foo | punctuation:{ | punctuation:} | keyword:filter | function-definition:Bar | punctuation:{ | punctuation:}',
    ],
    'a bareword directly before a parenthesis is a definition or call' => [
        'foo(1) bar (1) if(1) $x.y(2)',
        'function:foo | punctuation:( | number:1 | punctuation:) | punctuation:( | number:1 | punctuation:) | keyword:if | punctuation:( | number:1 | punctuation:) | variable:$x | punctuation:. | function:y | punctuation:( | number:2 | punctuation:)',
    ],
    'arithmetic operators versus globs and paths' => [
        '1 * 2 $a*$b *.txt ./x/y 10 % 3 | % { $_ } a/b',
        'number:1 | operator:* | number:2 | variable:$a | operator:* | variable:$b | number:10 | operator:% | number:3 | operator:| | operator:% | punctuation:{ | variable:$_ | punctuation:}',
    ],
    'assignment, redirection and logical operators' => [
        '$a += 1; $b = -not $c; $d++ ; x && y || z > out.txt 2>&1',
        'variable:$a | operator:+= | number:1 | punctuation:; | variable:$b | operator:= | operator:-not | variable:$c | punctuation:; | variable:$d | operator:++ | punctuation:; | operator:&& | operator:|| | operator:> | number:2 | operator:>& | number:1',
    ],
    'a backtick outside a string escapes the next byte without colour' => [
        'x `' . "\n" . ' y `é',
        '',
    ],
    'nested sub-expressions in strings' => [
        '"a $("b $(1)") c"',
        'string:"a  | punctuation:$( | string:"b  | punctuation:$( | number:1 | punctuation:) | string:" | punctuation:) | string: c"',
    ],
]);

test('powershell definitions and their parameters', function (string $code, string $expected) {
    expect(powershell_tokens($code))->toBe($expected);
})->with([
    'a param block declares parameters; types, attributes and defaults are not parameters' => [
        'function Get-Thing { param($a, [int]$b = 1, [Parameter(Mandatory=$true)][string]$c = $env:X) $a }',
        'keyword:function | function-definition:Get-Thing | punctuation:{ | keyword:param | punctuation:( | parameter:$a | punctuation:, | punctuation:[ | type:int | punctuation:] | parameter:$b | operator:= | number:1 | punctuation:, | punctuation:[ | annotation:Parameter | punctuation:( | property:Mandatory | operator:= | constant:$true | punctuation:) | punctuation:] | punctuation:[ | type:string | punctuation:] | parameter:$c | operator:= | variable:$env:X | punctuation:) | variable:$a | punctuation:}',
    ],
    'a function may list its parameters after its name' => [
        'function f ($x, $y = $z) { $x }',
        'keyword:function | function-definition:f | punctuation:( | parameter:$x | punctuation:, | parameter:$y | operator:= | variable:$z | punctuation:) | punctuation:{ | variable:$x | punctuation:}',
    ],
    'a default in parentheses binds nothing, and the list goes on after it' => [
        'param ( $a = (Get-Date), [switch]$Force )',
        'keyword:param | punctuation:( | parameter:$a | operator:= | punctuation:( | function:Get-Date | punctuation:) | punctuation:, | punctuation:[ | type:switch | punctuation:] | parameter:$Force | punctuation:)',
    ],
    'filter and workflow define too' => [
        'filter Only-Odd { $_ } workflow Run-It {}',
        'keyword:filter | function-definition:Only-Odd | punctuation:{ | variable:$_ | punctuation:} | keyword:workflow | function-definition:Run-It | punctuation:{ | punctuation:}',
    ],
    'a call is not a definition and its arguments are not parameters' => [
        'Get-Thing -Name $a; f($b)',
        'function:Get-Thing | operator:-Name | variable:$a | punctuation:; | function:f | punctuation:( | variable:$b | punctuation:)',
    ],
    'parentheses that do not follow the name or param open no list' => [
        'function f { ($a) }',
        'keyword:function | function-definition:f | punctuation:{ | punctuation:( | variable:$a | punctuation:) | punctuation:}',
    ],
]);

test('powershell highlights its own sample losslessly with no empty runs', function () {
    $sample = file_get_contents(__DIR__ . '/../../../examples/sample.ps1');
    $runs = powershell_runs($sample);

    expect(implode('', array_map(static fn (array $run): string => $run[1], $runs)))->toBe($sample);
    foreach ($runs as [, $text]) {
        expect($text)->not->toBe('');
    }
});

test('powershell is lossless on hostile input', function (string $code) {
    $runs = powershell_runs($code);

    expect(implode('', array_map(static fn (array $run): string => $run[1], $runs)))->toBe($code);
    foreach ($runs as [, $text]) {
        expect($text)->not->toBe('');
    }
})->with([
    'empty' => [''],
    'unclosed double quote with escape' => ['"a `'],
    'unclosed sub-expression in a string' => ['"$(1 + (2'],
    'unclosed here-string' => ["@\"\nabc \$(x"],
    'unclosed block comment' => ['<# a'],
    'trailing backtick' => ['a `'],
    'backtick before a multibyte character' => ['"`é" `é'],
    'multibyte text everywhere' => ["\$ä = 'é' # ö\n\"å \$ø\" Åse-Ål [ü] 3é"],
    'binary bytes' => ["\x00\xff\xfe\$\x80{\x01\"\x02'@\"\n"],
    'brackets and braces that never close' => ['${[[[(((@{@(${$('],
    'a here-string closer that is not at a line start' => ["@\"\n x \"@ y"],
    'a here-string with a nested sub-expression that swallows its closer' => ["@\"\n\$(\n\"@\nx"],
]);

test('powershell scales linearly', function (string $unit) {
    $grammar = new PowerShellLexer();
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
    'unclosed double quotes' => ['"'],
    'unclosed single quotes' => ["'"],
    'unclosed block comments' => ['<#'],
    'unclosed here-string openers' => ["@\"\n"],
    'unclosed raw here-string openers' => ["@'\n"],
    'unclosed braced names' => ['${'],
    'unclosed sub-expressions' => ['$('],
    'sub-expressions in strings' => ['"$('],
    'nested strings in sub-expressions' => ['"$("'],
    'opening brackets' => ['['],
    'attribute openers' => ['[A('],
    'generic type openers' => ['[A[b'],
    'array openers' => ['@('],
    'backticks' => ['`'],
    'long numbers followed by letters' => ['1234567890x'],
    'hyphenated words' => ['a-b-'],
    'words before an equals sign' => ['a      '],
    'comments' => ['#'],
    'unclosed param blocks' => ['param($a, '],
    'unclosed parameter lists with defaults' => ['function f($a = '],
    'function names' => ['function f '],
]);
