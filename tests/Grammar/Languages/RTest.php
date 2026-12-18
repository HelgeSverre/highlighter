<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\RLexer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run the lexer writes for $code, plain ones included, as [kind, text].
 *
 * @return list<array{TokenKind, string}>
 */
function r_runs(string $code): array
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
    new RLexer()->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ". */
function r_tokens(string $code): string
{
    $out = [];
    foreach (r_runs($code) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

test('r tokenizes', function (string $code, string $expected) {
    expect(r_tokens($code))->toBe($expected);
})->with([
    'keywords' => [
        'for (i in 1:3) { next; break }',
        'keyword:for | punctuation:( | keyword:in | number:1 | operator:: | number:3 | punctuation:) | punctuation:{ | keyword:next | punctuation:; | keyword:break | punctuation:}',
    ],
    'if and else are keywords, not calls' => [
        'function(x) if (x) y else z',
        'keyword:function | punctuation:( | parameter:x | punctuation:) | keyword:if | punctuation:( | punctuation:) | keyword:else',
    ],
    'while and repeat' => [
        'while (TRUE) repeat NULL',
        'keyword:while | punctuation:( | constant:TRUE | punctuation:) | keyword:repeat | constant:NULL',
    ],
    'constants' => [
        'NA NA_integer_ NA_real_ NA_character_ Inf NaN FALSE',
        'constant:NA | constant:NA_integer_ | constant:NA_real_ | constant:NA_character_ | constant:Inf | constant:NaN | constant:FALSE',
    ],
    'assignment operators' => [
        'x <- 1; y <<- 2; 3 -> z; 4 ->> w',
        'operator:<- | number:1 | punctuation:; | operator:<<- | number:2 | punctuation:; | number:3 | operator:-> | punctuation:; | number:4 | operator:->>',
    ],
    'a negative number after an assignment' => [
        'a <- -1',
        'operator:<- | operator:- | number:1',
    ],
    'the native pipe' => [
        'a |> f()',
        'operator:|> | function:f | punctuation:( | punctuation:)',
    ],
    'percent operators are one token' => [
        'x %in% y %>% g() %o% h %% 2 %/% 3',
        'operator:%in% | operator:%>% | function:g | punctuation:( | punctuation:) | operator:%o% | operator:%% | number:2 | operator:%/% | number:3',
    ],
    'a lone percent sign is an operator by itself' => [
        '50 % 3',
        'number:50 | operator:% | number:3',
    ],
    'an unclosed percent operator stops at the percent sign' => [
        "%unclosed and more\nx % y",
        'operator:% | operator:%',
    ],
    'names with dots and underscores are plain' => [
        'data.frame is.na .hidden my_var x.y_z naïve',
        '',
    ],
    'calls are functions, also with dots and a space before the parenthesis' => [
        'is.na(x) data.frame (1)',
        'function:is.na | punctuation:( | punctuation:) | function:data.frame | punctuation:( | number:1 | punctuation:)',
    ],
    'comments, also after code, and roxygen lines' => [
        "# note\nx # tail\n#' doc",
        'comment:# note | comment:# tail | doc-comment:#\' doc',
    ],
    'strings with escapes in both quotes' => [
        '"a\n\x41\u00e9\u{1F600}\\\\" \'it\'\'s\'',
        'string:"a | string-escape:\n | string-escape:\x41 | string-escape:\u00e9 | string-escape:\u{1F600} | string-escape:\\\\ | string:" | string:\'it\' | string:\'s\'',
    ],
    'a string spans lines' => [
        "\"multi\nline\"",
        "string:\"multi\nline\"",
    ],
    'raw strings with brackets and dashes' => [
        'r"(a \ " b)" R\'[x]\' r"--{a)"}--"',
        'string:r"(a \ " b)" | string:R\'[x]\' | string:r"--{a)"}--"',
    ],
    'an unclosed raw string runs to the end' => [
        'r"(open',
        'string:r"(open',
    ],
    'the letter r before a quote without a bracket is a name and a string' => [
        'r"x" for"y"',
        'string:"x" | keyword:for | string:"y"',
    ],
    'numbers with suffixes, hex, fractions and exponents' => [
        '0x1F 0xFFL 12L 3i 1.5e-3 1e5L .5 1.',
        'number:0x1F | number:0xFFL | number:12L | number:3i | number:1.5e-3 | number:1e5L | number:.5 | number:1.',
    ],
    'an exponent without digits is not part of the number' => [
        '1e 0x',
        'number:1 | number:0x',
    ],
    'hex floats with a binary exponent are one number' => [
        'x <- 0x1.8p3; 0x1p3 0x1p-2 0X1P+4L 0x.8p1 0x10i',
        'operator:<- | number:0x1.8p3 | punctuation:; | number:0x1p3 | number:0x1p-2 | number:0X1P+4L | number:0x.8p1 | number:0x10i',
    ],
    'a hex fraction without an exponent, or an exponent without digits, ends the number' => [
        '0x1.8 0x1p',
        'number:0x1 | number:.8 | number:0x1',
    ],
    'members after dollar and at' => [
        'obj$name obj@slot obj$fn() x$if',
        'operator:$ | property:name | operator:@ | property:slot | operator:$ | function:fn | punctuation:( | punctuation:) | operator:$ | property:if',
    ],
    'chained members' => [
        'x$y$z()',
        'operator:$ | property:y | operator:$ | function:z | punctuation:( | punctuation:)',
    ],
    'backtick names' => [
        '`my var` `a\`b` a$`b c` `open',
        'variable:`my var` | variable:`a\`b` | operator:$ | property:`b c` | variable:`open',
    ],
    'a backtick name stops at the line break' => [
        "`open\nx <- 1",
        'variable:`open | operator:<- | number:1',
    ],
    'a backtick name that is called is a function' => [
        '`+`(1, 2)',
        'function:`+` | punctuation:( | number:1 | punctuation:, | number:2 | punctuation:)',
    ],
    'named arguments' => [
        'f(a = 1, b=2, ...)',
        'function:f | punctuation:( | property:a | operator:= | number:1 | punctuation:, | property:b | operator:= | number:2 | punctuation:, | variable:... | punctuation:)',
    ],
    'default parameters and lambdas' => [
        'function(a = 1, b) a; \(k = 2) k',
        'keyword:function | punctuation:( | parameter:a | operator:= | number:1 | punctuation:, | parameter:b | punctuation:) | punctuation:; | keyword:\ | punctuation:( | parameter:k | operator:= | number:2 | punctuation:)',
    ],
    'a comparison is not a named argument' => [
        'f(a == 1)',
        'function:f | punctuation:( | operator:== | number:1 | punctuation:)',
    ],
    'an assignment in braces or a grouping is not a named argument' => [
        '{ a = 1 } (b = 2) if (c = 3) d',
        'punctuation:{ | operator:= | number:1 | punctuation:} | punctuation:( | operator:= | number:2 | punctuation:) | keyword:if | punctuation:( | operator:= | number:3 | punctuation:)',
    ],
    'a named argument inside a grouping inside a call is still an argument of the inner call' => [
        'list(x = (y = 2), g(z = 1))',
        'function:list | punctuation:( | property:x | operator:= | punctuation:( | operator:= | number:2 | punctuation:) | punctuation:, | function:g | punctuation:( | property:z | operator:= | number:1 | punctuation:) | punctuation:)',
    ],
    'an immediately invoked function' => [
        '(function(a = 1) a)()',
        'punctuation:( | keyword:function | punctuation:( | parameter:a | operator:= | number:1 | punctuation:) | punctuation:) | punctuation:( | punctuation:)',
    ],
    'formulas' => [
        'y ~ x + z; ~ w',
        'operator:~ | operator:+ | punctuation:; | operator:~',
    ],
    'namespaces' => [
        'pkg::fn(1) pkg:::hid',
        'operator::: | function:fn | punctuation:( | number:1 | punctuation:) | operator::::',
    ],
    'the variadic names' => [
        'f(...) ..1',
        'function:f | punctuation:( | variable:... | punctuation:) | variable:..1',
    ],
    'double brackets' => [
        'c(1, 2)[[1]]',
        'function:c | punctuation:( | number:1 | punctuation:, | number:2 | punctuation:) | punctuation:[ | punctuation:[ | number:1 | punctuation:] | punctuation:]',
    ],
]);

test('function definitions and their parameters', function (string $code, string $expected) {
    expect(r_tokens($code))->toBe($expected);
})->with([
    'a name bound to a function is a definition, its formals are parameters and a default is not' => [
        'add <- function(a, b = 1, ...) a + b',
        'function-definition:add | operator:<- | keyword:function | punctuation:( | parameter:a | punctuation:, | parameter:b | operator:= | number:1 | punctuation:, | parameter:... | punctuation:) | operator:+',
    ],
    'a default that is a call or a name binds nothing' => [
        'f <<- function(x = list(a = 1), y = z) NULL',
        'function-definition:f | operator:<<- | keyword:function | punctuation:( | parameter:x | operator:= | function:list | punctuation:( | property:a | operator:= | number:1 | punctuation:) | punctuation:, | parameter:y | operator:= | punctuation:) | constant:NULL',
    ],
    'an equals sign or a line break after the arrow defines too' => [
        "sq = \\(x) x^2\ng <-\n  function(z) z",
        'function-definition:sq | operator:= | keyword:\\ | punctuation:( | parameter:x | punctuation:) | operator:^ | number:2 | function-definition:g | operator:<- | keyword:function | punctuation:( | parameter:z | punctuation:)',
    ],
    'a backticked name may be defined' => [
        '`my fn` <- function(a) a',
        'function-definition:`my fn` | operator:<- | keyword:function | punctuation:( | parameter:a | punctuation:)',
    ],
    'dotted names are parameters too' => [
        'h <- function(.x, ..1) .x',
        'function-definition:h | operator:<- | keyword:function | punctuation:( | parameter:.x | punctuation:, | parameter:..1 | punctuation:)',
    ],
    'an anonymous function passed to a call has parameters but no definition' => [
        'lapply(xs, function(x, y) x)',
        'function:lapply | punctuation:( | punctuation:, | keyword:function | punctuation:( | parameter:x | punctuation:, | parameter:y | punctuation:) | punctuation:)',
    ],
    'a call is not a definition and its named arguments are not parameters' => [
        'add(a, b = 2)',
        'function:add | punctuation:( | punctuation:, | property:b | operator:= | number:2 | punctuation:)',
    ],
    'a member bound to a function stays a member' => [
        'obj$f <- function(self) 1',
        'operator:$ | property:f | operator:<- | keyword:function | punctuation:( | parameter:self | punctuation:) | number:1',
    ],
    'a value, a comparison and a longer name are not functions' => [
        'x <- 5; y == function; f <- functional(x)',
        'operator:<- | number:5 | punctuation:; | operator:== | keyword:function | punctuation:; | operator:<- | function:functional | punctuation:( | punctuation:)',
    ],
]);

test('r reads the sample line by line', function () {
    $sample = (string) file_get_contents(__DIR__ . '/../../../examples/sample.R');
    $tokens = r_tokens($sample);

    expect($tokens)
        ->toContain('doc-comment:#\' Replace impossible ages with NA.')
        ->toContain('function-definition:clean_age | operator:<- | keyword:function | punctuation:( | parameter:x | punctuation:, | parameter:max_age | operator:= | punctuation:)')
        ->toContain('function-definition:describe | operator:<- | keyword:function | punctuation:( | parameter:df | punctuation:, | parameter:... | punctuation:)')
        ->toContain('function-definition:square | operator:<- | keyword:\ | punctuation:( | parameter:v | punctuation:)')
        ->toContain('function:data.frame | punctuation:( | property:id | operator:= | number:1 | operator:: | number:6')
        ->toContain('operator:<<- | operator:!')
        ->toContain('operator:%in%')
        ->toContain('operator:%>%')
        ->toContain('operator:|>')
        ->toContain('operator:->')
        ->toContain('keyword:\ | punctuation:(')
        ->toContain('string:r"(\d{2}-\d{2}\s"quoted")"')
        ->toContain('variable:`odd name`')
        ->toContain('number:0x1FL')
        ->toContain('number:3i')
        ->toContain('number:.25')
        ->toContain('operator:~')
        ->toContain('operator:@ | property:call')
        ->toContain('constant:NA_integer_');
});

test('every byte is emitted exactly once and no run is empty', function () {
    $sample = (string) file_get_contents(__DIR__ . '/../../../examples/sample.R');
    $openers = [
        '"',
        "'",
        '`',
        '\\',
        '"\\',
        'r"(',
        'R\'[',
        'r"--{',
        'r"',
        '%',
        '%%',
        '#',
        "#'",
        '(',
        ')',
        '[',
        '{',
        '}',
        '$',
        '@',
        '0x',
        '1e',
        '.',
        '..',
        '...',
        '<',
        '<<',
        '-',
        '->',
        ':',
        '::',
        ':::',
        '\\u{',
        '\\x',
        '\\U',
        '"\\u{1F6',
        "\r",
        "\r\n",
        'f(a',
        'f(a =',
        'function(',
        'if',
        'else',
        'x$',
    ];
    $inputs = ['', ' ', "\n", "\xff\xfe", 'a "\xff\\', "\x00", "a\x00 \x00", '日本語 "café" <- 1', 'x$日本', $sample, substr($sample, 0, 777), strrev($sample)];
    foreach ($openers as $opener) {
        $inputs[] = $opener;
        $inputs[] = $opener . "\n";
        $inputs[] = str_repeat($opener, 50);
        $inputs[] = str_repeat($opener . "\n", 50);
        $inputs[] = 'x <- ' . str_repeat($opener, 50);
    }

    foreach ($inputs as $input) {
        $runs = r_runs($input);

        expect(implode('', array_column($runs, 1)))->toBe($input);
        expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
    }
});

test('adversarial input scales linearly', function (string $unit, string $prefix = '') {
    $lexer = new RLexer();
    $discard = new class implements Renderer {
        public function open(): void {}

        public function write(TokenKind $kind, string $text): void {}

        public function flush(): string
        {
            return '';
        }
    };
    $time = static function (string $input) use ($lexer, $discard): float {
        $best = INF;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $start = hrtime(true);
            $lexer->tokenize($input, $discard);
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    };

    $small = $time($prefix . str_repeat($unit, (int) (8_192 / strlen($unit))));
    $large = $time($prefix . str_repeat($unit, (int) (32_768 / strlen($unit))));

    expect($large)->toBeLessThan(max(1.0, $small * 10), "{$small} ms at 8 KB, {$large} ms at 32 KB");
})->with([
    'unclosed double quotes' => ['"'],
    'unclosed single quotes, a line each' => ["'\n"],
    'unclosed single quotes with no line break' => ["'"],
    'unclosed raw strings with no line break' => ["R'{"],
    'unclosed backticks with no line break' => ['`a '],
    'escapes without end' => ['\\'],
    'unicode escapes' => ['"\\u{'],
    'unclosed raw strings' => ['r"('],
    'unclosed raw strings with dashes' => ['r"--['],
    'unclosed raw strings, a line each' => ["R'{\n"],
    'unclosed backticks' => ['`'],
    'unclosed backticks, a line each' => ["`a\n"],
    'percent signs' => ['%'],
    'percent signs with text between' => ['% a '],
    'open parentheses' => ['f('],
    'open brackets' => ['[{'],
    'close brackets' => [')}]'],
    'dollar signs' => ['$'],
    'member chains' => ['a$'],
    'dots' => ['.'],
    'exponents' => ['1e'],
    'hex prefixes' => ['0x'],
    'hex floats without exponent digits' => ['0x1.8p'],
    'named arguments' => ['f(a = ', ''],
    'comments' => ['#'],
    'long runs of blanks between names' => ['a    ', ''],
    'unclosed parameter lists' => ['function(a, '],
    'unclosed lambdas' => ['\\(x, '],
    'assignments that never reach a function' => ['a <- '],
    'definitions' => ['f <- function(x) '],
]);
