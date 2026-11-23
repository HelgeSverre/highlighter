<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\ElixirLexer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run the lexer writes for $code, plain ones included, as [kind, text].
 *
 * @return list<array{TokenKind, string}>
 */
function elixir_runs(string $code): array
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
    new ElixirLexer()->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ". */
function elixir_tokens(string $code): string
{
    $out = [];
    foreach (elixir_runs($code) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

test('elixir tokenizes', function (string $code, string $expected) {
    expect(elixir_tokens($code))->toBe($expected);
})->with([
    'a module with a function' => [
        "defmodule App.Greeter do\n  def hello(name), do: name\nend",
        'keyword:defmodule | type:App | punctuation:. | type:Greeter | keyword:do | keyword:def | function:hello | punctuation:( | punctuation:) | punctuation:, | property:do | punctuation:: | keyword:end',
    ],
    'a function is declared by def and defp even without parentheses' => [
        'def run do defp helper, do: 1 end',
        'keyword:def | function:run | keyword:do | keyword:defp | function:helper | punctuation:, | property:do | punctuation:: | number:1 | keyword:end',
    ],
    'fn, the arrow and true, false and nil' => [
        'fn x -> x end; true; false; nil',
        'keyword:fn | operator:-> | keyword:end | punctuation:; | constant:true | punctuation:; | constant:false | punctuation:; | constant:nil',
    ],
    'atoms, with a question mark or a bang, and the module atoms of Erlang' => [
        ':ok :done? :save! :erlang',
        'constant::ok | constant::done? | constant::save! | constant::erlang',
    ],
    'a quoted atom may interpolate' => [
        ':"a b" :"x#{y}"',
        'constant::" | constant:a b | constant:" | constant::" | constant:x | punctuation:#{ | punctuation:} | constant:"',
    ],
    'a key in a keyword list or map is a property, with its colon punctuation' => [
        '[a: 1, b?: 2] %{c: 3}',
        'punctuation:[ | property:a | punctuation:: | number:1 | punctuation:, | property:b? | punctuation:: | number:2 | punctuation:] | punctuation:% | punctuation:{ | property:c | punctuation:: | number:3 | punctuation:}',
    ],
    'a double colon is an operator, not an atom or a key' => [
        'a::b x :: y',
        'operator::: | operator:::',
    ],
    'module names are types, also in a chain' => [
        'Enum.map(x) Foo.Bar.baz',
        'type:Enum | punctuation:. | function:map | punctuation:( | punctuation:) | type:Foo | punctuation:. | type:Bar | punctuation:. | function:baz',
    ],
    'after a module a name is a function; after a value it is a property unless called' => [
        'Mod.run user.name user.name() Mod.CONST',
        'type:Mod | punctuation:. | function:run | punctuation:. | property:name | punctuation:. | function:name | punctuation:( | punctuation:) | type:Mod | punctuation:. | type:CONST',
    ],
    'a name directly followed by a parenthesis is a call' => [
        'foo(1) foo (1) bar',
        'function:foo | punctuation:( | number:1 | punctuation:) | punctuation:( | number:1 | punctuation:)',
    ],
    'module attributes are annotations' => [
        '@tax_rate 0.2 @doc false',
        'annotation:@tax_rate | number:0.2 | annotation:@doc | constant:false',
    ],
    'an at sign that starts no name is an operator' => [
        '@ 1 @1',
        'operator:@ | number:1 | operator:@ | number:1',
    ],
    'a string, with escapes' => [
        '"a\\tb \\x41 \\u{1F600} \\" c"',
        'string:" | string:a | string-escape:\\t | string:b  | string-escape:\\x41 | string:  | string-escape:\\u{1F600} | string:  | string-escape:\\" | string: c | string:"',
    ],
    'a string spans lines' => [
        "\"a\nb\"",
        "string:\" | string:a\nb | string:\"",
    ],
    'interpolation holds code, which can hold strings with interpolation' => [
        '"a #{f("b #{c}")} d"',
        'string:" | string:a  | punctuation:#{ | function:f | punctuation:( | string:" | string:b  | punctuation:#{ | punctuation:} | string:" | punctuation:) | punctuation:} | string: d | string:"',
    ],
    'braces inside an interpolation do not end it' => [
        '"#{%{a: 1}}"',
        'string:" | punctuation:#{ | punctuation:% | punctuation:{ | property:a | punctuation:: | number:1 | punctuation:} | punctuation:} | string:"',
    ],
    'a hash without a brace is string text' => [
        '"# a #b #"',
        'string:" | string:# a #b # | string:"',
    ],
    'a charlist interpolates too' => [
        "'a#{b}'",
        "string:' | string:a | punctuation:#{ | punctuation:} | string:'",
    ],
    'a heredoc ends at a closing line, indented or not, and a quote inside is text' => [
        "x = \"\"\"\n  a \"quoted\" #{b}\n  \"\"\"\ny",
        "operator:= | string:\"\"\" | string:\n  a \"quoted\"  | punctuation:#{ | punctuation:} | string:\n   | string:\"\"\"",
    ],
    'a heredoc does not end at triple quotes in the middle of a line' => [
        "\"\"\"\nsay \"\"\" hi\n\"\"\"",
        "string:\"\"\" | string:\nsay \"\"\" hi\n | string:\"\"\"",
    ],
    'a charlist heredoc' => [
        "'''\na\n'''",
        "string:''' | string:\na\n | string:'''",
    ],
    'the string after @doc and @moduledoc is documentation, also a heredoc' => [
        "@doc \"one\"\n@moduledoc \"\"\"\ntwo\n\"\"\"\n@typedoc ~S(three)",
        "annotation:@doc | doc-comment:\" | doc-comment:one | doc-comment:\" | annotation:@moduledoc | doc-comment:\"\"\" | doc-comment:\ntwo\n | doc-comment:\"\"\" | annotation:@typedoc | doc-comment:~S( | doc-comment:three | doc-comment:)",
    ],
    'a string after any other attribute is an ordinary string' => [
        '@vsn "1" @doc false "x"',
        'annotation:@vsn | string:" | string:1 | string:" | annotation:@doc | constant:false | string:" | string:x | string:"',
    ],
    'sigils with every delimiter, and their modifiers' => [
        '~r/a+/i ~s(b) ~w[c d]a ~c{e} ~r<f> ~s|g| ~s"h" ~s\'i\'',
        'string:~r/ | string:a+ | string:/i | string:~s( | string:b | string:) | string:~w[ | string:c d | string:]a | string:~c{ | string:e | string:} | string:~r< | string:f | string:> | string:~s| | string:g | string:| | string:~s" | string:h | string:" | string:~s\' | string:i | string:\'',
    ],
    'a lowercase sigil escapes and interpolates, a capital one does not' => [
        '~s(a\\n#{b}) ~S(a\\n#{b})',
        'string:~s( | string:a | string-escape:\\n | punctuation:#{ | punctuation:} | string:) | string:~S( | string:a\\n#{b} | string:)',
    ],
    'a capital sigil can still escape its closing delimiter' => [
        '~S(a\\)b) c',
        'string:~S( | string:a\\)b | string:)',
    ],
    'a sigil heredoc' => [
        "~S\"\"\"\na \"\"\"\n\"\"\"i",
        "string:~S\"\"\" | string:\na \"\"\"\n | string:\"\"\"i",
    ],
    'a sigil name of several capital letters' => [
        '~HTML(x)',
        'string:~HTML( | string:x | string:)',
    ],
    'a tilde that opens no sigil is an operator' => [
        '~~~a ~1 ~r',
        'operator:~~~ | operator:~ | number:1 | operator:~',
    ],
    'a character literal' => [
        '?a ?\\n ?é x ?',
        'string:?a | string:?\\n | string:?é | operator:?',
    ],
    'numbers with underscores, prefixes, floats and exponents' => [
        '1_000 0xFF_ff 0b1010 0o17 1.5 1_0.2_5e-3 2.0E+9',
        'number:1_000 | number:0xFF_ff | number:0b1010 | number:0o17 | number:1.5 | number:1_0.2_5e-3 | number:2.0E+9',
    ],
    'a range is not a float' => [
        '1..10 1...3 a.b',
        'number:1 | operator:.. | number:10 | number:1 | operator:... | number:3 | punctuation:. | property:b',
    ],
    'a number glued to a name is not split' => [
        'x1 a_2 0x',
        'number:0',
    ],
    'the pipe and the pattern-match operators' => [
        'a |> f() = b <> c ++ d \\\\ e && !f',
        'operator:|> | function:f | punctuation:( | punctuation:) | operator:= | operator:<> | operator:++ | operator:\\\\ | operator:&& | operator:!',
    ],
    'a capture with an arity, a captured remote function and a capture argument' => [
        '&price/1 &Enum.sum/1 &(&1 + 1) a / 2',
        'operator:& | function:price | operator:/ | number:1 | operator:& | type:Enum | punctuation:. | function:sum | operator:/ | number:1 | operator:& | punctuation:( | variable:&1 | operator:+ | number:1 | punctuation:) | operator:/ | number:2',
    ],
    'a division is not a capture' => [
        'a/2 b / 3',
        'operator:/ | number:2 | operator:/ | number:3',
    ],
    'binaries and bit syntax' => [
        '<<a::8, rest::binary>> <<>> a <> b',
        'punctuation:<< | operator::: | number:8 | punctuation:, | operator::: | punctuation:>> | punctuation:<< | punctuation:>> | operator:<>',
    ],
    'comments, also after code and at the end of the input' => [
        "a # one\n# two",
        'comment:# one | comment:# two',
    ],
    'a hash inside a string or a sigil is not a comment' => [
        '"# no" ~r/#no/ ?#',
        'string:" | string:# no | string:" | string:~r/ | string:#no | string:/ | string:?#',
    ],
    'underscored names, and names with a question mark or bang, are plain unless called' => [
        '_ _x valid? save! ok?(x)',
        'function:ok? | punctuation:( | punctuation:)',
    ],
    'a not-equal operator is not a bang name' => [
        'a!=b',
        'operator:!=',
    ],
    'special forms and builtins' => [
        '__MODULE__.run() __ENV__ inspect x',
        'constant:__MODULE__ | punctuation:. | function:run | punctuation:( | punctuation:) | constant:__ENV__ | function:inspect',
    ],
    'typespec names are types, except the function in a spec' => [
        "@spec run(integer(), String.t()) :: :ok | atom()\nfoo",
        'annotation:@spec | function:run | punctuation:( | type:integer | punctuation:( | punctuation:) | punctuation:, | type:String | punctuation:. | type:t | punctuation:( | punctuation:) | punctuation:) | operator::: | constant::ok | operator:| | type:atom | punctuation:( | punctuation:)',
    ],
    'a type attribute names a type' => [
        "@type t :: %{a: integer}\n@opaque u :: x",
        'annotation:@type | type:t | operator::: | punctuation:% | punctuation:{ | property:a | punctuation:: | type:integer | punctuation:} | annotation:@opaque | type:u | operator::: | type:x',
    ],
    'a struct and a map update' => [
        '%Order{id: 1} %{m | k: v}',
        'punctuation:% | type:Order | punctuation:{ | property:id | punctuation:: | number:1 | punctuation:} | punctuation:% | punctuation:{ | operator:| | property:k | punctuation:: | punctuation:}',
    ],
]);

test('every byte is emitted exactly once and no run is empty', function () {
    $openers = [
        '"',
        "'",
        '"""',
        "'''",
        '#{',
        '}',
        '{',
        '~r/',
        '~s(',
        '~S[',
        '~w<',
        '~H"""',
        ':"',
        '\\',
        '\\u{',
        '\\x4',
        '?',
        '?\\',
        '@doc ',
        '@',
        '&',
        '<<',
        '>>',
        '::',
        "\n\"\"\"",
        'def ',
        'fn ',
        '0x',
        '1.5e',
        '..',
        '#',
    ];
    $inputs = ['', "\n", "\xff\xfe", "\"\xff#{\xfe}\"", "\x00", "~s(\xe3", '?日', '"日本語" # é', "\"\"\"\r\n a\r\n \"\"\"\r\n", "\"a\\\n\"", 'a#{', '"#{'];
    foreach ($openers as $opener) {
        $inputs[] = $opener;
        $inputs[] = $opener . "\n";
        $inputs[] = str_repeat($opener, 50);
        $inputs[] = str_repeat($opener . ' x ', 50);
    }
    $inputs[] = file_get_contents(__DIR__ . '/../../../examples/sample.ex');

    foreach ($inputs as $input) {
        $runs = elixir_runs($input);

        expect(implode('', array_column($runs, 1)))->toBe($input);
        expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
    }
});

test('the sample file is read without a plain keyword or a half-coloured string', function () {
    $sample = file_get_contents(__DIR__ . '/../../../examples/sample.ex');
    $tokens = elixir_tokens($sample);

    expect($tokens)->toContain(
        'keyword:defmodule',
        'keyword:defp',
        'annotation:@moduledoc',
        'doc-comment:"""',
        'string:~r/',
        'operator:|>',
        'variable:&1',
        'constant::ok',
        'type:Order',
    );
    expect(substr_count($sample, "\n"))->toBeGreaterThan(40)->toBeLessThan(71);
});

test('nesting stops at a fixed depth without losing a byte', function () {
    $deep = str_repeat('"#{', 500) . 'x' . str_repeat('}"', 500);
    $runs = elixir_runs($deep);

    expect(implode('', array_column($runs, 1)))->toBe($deep);
});

test('adversarial input scales linearly', function (string $unit) {
    $lexer = new ElixirLexer();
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
    $small = $time(str_repeat($unit, (int) (8_192 / strlen($unit))));
    $large = $time(str_repeat($unit, (int) (32_768 / strlen($unit))));

    expect($large)->toBeLessThan(max(1.0, $small * 10), "{$small} ms at 8 KB, {$large} ms at 32 KB");
})->with([
    'double quotes' => ['"'],
    'single quotes' => ["'"],
    'heredoc openers' => ['"""'],
    'heredoc lines' => ["\"\"\"\n  a\n"],
    'interpolation openers in a string' => ['"#{'],
    'interpolation openers in a heredoc' => ["\"\"\"\n#{"],
    'sigil openers' => ['~r/'],
    'sigil openers with brackets' => ['~s('],
    'capital sigil heredocs' => ['~S"""'],
    'quoted atoms' => [':"'],
    'backslashes in a string' => ['"\\'],
    'unicode escapes' => ['"\\u{'],
    'hashes' => ['#'],
    'braces' => ['{'],
    'closing braces' => ['}'],
    'capture marks' => ['&'],
    'character literals' => ['?\\'],
    'at signs' => ['@doc '],
    'bit syntax' => ['<<'],
    'dots' => ['.'],
    'a long name' => ['a'],
    'a long number' => ['1'],
]);
