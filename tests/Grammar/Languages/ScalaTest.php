<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\KeywordGrammar;
use HelgeSverre\Highlighter\Language\Configs;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run the grammar writes for $code, plain ones included, as [kind, text].
 *
 * @return list<array{TokenKind, string}>
 */
function scala_runs(string $code): array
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
    new KeywordGrammar(Configs::scala())->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ". */
function scala_tokens(string $code): string
{
    $out = [];
    foreach (scala_runs($code) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

test('scala tokenizes', function (string $code, string $expected) {
    expect(scala_tokens($code))->toBe($expected);
})->with([
    'scala 3 keywords' => [
        'given Ord[Int] with',
        'keyword:given | type:Ord | punctuation:[ | type:Int | punctuation:] | keyword:with',
    ],
    'then, match and case in an expression' => [
        'if x then y else z',
        'keyword:if | keyword:then | keyword:else',
    ],
    'enum with derives' => [
        'enum E derives Eq',
        'keyword:enum | type:E | keyword:derives | type:Eq',
    ],
    'case class, object and trait names are types' => [
        "case class Item(name: String)\nsealed trait Status\nobject Open",
        'keyword:case | keyword:class | type:Item | punctuation:( | property:name | operator:: | type:String | punctuation:) | keyword:sealed | keyword:trait | type:Status | keyword:object | type:Open',
    ],
    'a def name is a function and a typed name is a property' => [
        '@tailrec def f(n: Int): Int',
        'annotation:@tailrec | keyword:def | function-definition:f | punctuation:( | parameter:n | operator:: | type:Int | punctuation:) | operator:: | type:Int',
    ],
    'a val with a type annotation' => [
        'val x: Int = 1',
        'keyword:val | property:x | operator:: | type:Int | operator:= | number:1',
    ],
    'an interpolated string with a block and a name' => [
        's"a ${b} $c"',
        'string:"a  | punctuation:${ | punctuation:} | string:  | variable:$c | string:"',
    ],
    'an f interpolator keeps the format as text' => [
        'f"$x%.2f"',
        'string:" | variable:$x | string:%.2f"',
    ],
    'a raw interpolator' => [
        'raw"a$b"',
        'string:"a | variable:$b | string:"',
    ],
    'a triple-quoted string has no escapes and may contain quotes' => [
        '"""a "b" \d+ c"""',
        'string:"""a "b" \d+ c"""',
    ],
    'a triple-quoted string spans lines' => [
        "\"\"\"\n  |a\n  \"\"\".stripMargin",
        "string:\"\"\"\n  |a\n  \"\"\" | punctuation:. | property:stripMargin",
    ],
    'symbols and characters' => [
        "'total; 'x'; '\\n'",
        "annotation:'total | punctuation:; | string:'x' | punctuation:; | string:'\\n'",
    ],
    'comments nest' => [
        "// c\nval x /* a /* b */ c */ = 1",
        'comment:// c | keyword:val | comment:/* a /* b */ c */ | operator:= | number:1',
    ],
    'a doc comment' => [
        '/** Docs. */ def f',
        'doc-comment:/** Docs. */ | keyword:def | function-definition:f',
    ],
    'number suffixes' => [
        '10L + 1.5f + 2e3 + 0x1FL + 1_000',
        'number:10L | operator:+ | number:1.5f | operator:+ | number:2e3 | operator:+ | number:0x1FL | operator:+ | number:1_000',
    ],
    'annotations' => [
        '@main def run(): Unit',
        'annotation:@main | keyword:def | function-definition:run | punctuation:( | punctuation:) | operator:: | type:Unit',
    ],
    'a backtick name is not a keyword' => [
        'val `type` = 1',
        'keyword:val | operator:= | number:1',
    ],
    'all-caps names are types, not constants' => [
        'override def run: IO[Unit] = IO.println("hi")',
        'keyword:override | keyword:def | function-definition:run | operator:: | type:IO | punctuation:[ | type:Unit | punctuation:] | operator:= | type:IO | punctuation:. | function:println | punctuation:( | string:"hi" | punctuation:)',
    ],
    'acronym types stay types' => [
        'UUID URI ZIO MAX_SIZE',
        'type:UUID | type:URI | type:ZIO | type:MAX_SIZE',
    ],
    'a plain string does not interpolate' => [
        'val price = "Costs $USD and ${x}"',
        'keyword:val | operator:= | string:"Costs $USD and ${x}"',
    ],
    'a plain string keeps its escapes' => [
        '"a\nb"',
        'string:"a | string-escape:\n | string:b"',
    ],
    'a triple-quoted interpolator interpolates' => [
        's"""{"id": $id, "n": ${u.name}}"""',
        'string:"""{"id":  | variable:$id | string:, "n":  | punctuation:${ | punctuation:. | property:name | punctuation:} | string:}"""',
    ],
    'a custom interpolator interpolates' => [
        'sql"select $x"',
        'string:"select  | variable:$x | string:"',
    ],
    'an unprefixed triple-quoted string stays raw' => [
        '"""\d+ $x"""',
        'string:"""\d+ $x"""',
    ],
    'a raw interpolator has no escapes but interpolates' => [
        'raw"\d+\s$x"',
        'string:"\d+\s | variable:$x | string:"',
    ],
    'an s interpolator has escapes' => [
        's"a\n$x"',
        'string:"a | string-escape:\n | variable:$x | string:"',
    ],
    'a backtick name with spaces is one token' => [
        'def `weird name`(a: Int) = a',
        'keyword:def | function-definition:`weird name` | punctuation:( | parameter:a | operator:: | type:Int | punctuation:) | operator:=',
    ],
    'a method called with a block is a function' => [
        'xs.map { x => x * 2 }',
        'punctuation:. | function:map | punctuation:{ | parameter:x | operator:=> | operator:* | number:2 | punctuation:}',
    ],
    'a plain word is not a type, a call is a function' => [
        'foo(bar)',
        'function:foo | punctuation:( | punctuation:)',
    ],
    'end, open and as are ordinary names' => [
        'val end = open + as',
        'keyword:val | operator:= | operator:+',
    ],
    'a triple-quoted string closes at the last three quotes of a run' => [
        'val q = """He said "hi"""" + rest',
        'keyword:val | operator:= | string:"""He said "hi"""" | operator:+',
    ],
    'a triple-quoted interpolator closes at the last three quotes of a run' => [
        's"""say "$x"""" + rest',
        'string:"""say " | variable:$x | string:"""" | operator:+',
    ],
    'a run of quotes leaves exactly three to close' => [
        '""""""" + """""" + x',
        'string:""""""" | operator:+ | string:"""""" | operator:+',
    ],
    'two triple-quoted strings on a line stay two' => [
        '"""a""" + """b"""',
        'string:"""a""" | operator:+ | string:"""b"""',
    ],
    'a doubled dollar is a dollar, not a name' => [
        's"$$x and $$"',
        'string:" | string-escape:$$ | string:x and  | string-escape:$$ | string:"',
    ],
    'a doubled dollar in a raw interpolator' => [
        'raw"$$x"',
        'string:" | string-escape:$$ | string:x"',
    ],
    'a dollar before a quote is a quote, and the string goes on' => [
        's"say $"hi$" now" + x',
        'string:"say  | string-escape:$" | string:hi | string-escape:$" | string: now" | operator:+',
    ],
    'a dollar run before a name: the pair is a dollar, the rest a name' => [
        's"$$$x"',
        'string:" | string-escape:$$ | variable:$x | string:"',
    ],
    'a plain string keeps doubled dollars as text' => [
        '"$$x"',
        'string:"$$x"',
    ],
]);

test('definitions, calls and parameters are told apart', function (string $code, string $expected) {
    expect(scala_tokens($code))->toBe($expected);
})->with([
    'definitions, curried and contextual parameter lists, and calls' => [
        'def f[A](x: Int, ys: List[A] = Nil)(using ctx: Ctx): Int = f(x, ys)',
        'keyword:def | function-definition:f | punctuation:[ | type:A | punctuation:] | punctuation:( | parameter:x | operator:: | type:Int | punctuation:, | parameter:ys | operator:: | type:List | punctuation:[ | type:A | punctuation:] | operator:= | type:Nil | punctuation:) | punctuation:( | keyword:using | parameter:ctx | operator:: | type:Ctx | punctuation:) | operator:: | type:Int | operator:= | function:f | punctuation:( | punctuation:, | punctuation:)',
    ],
    'lambdas: a tuple of names and one name before the arrow' => [
        'xs.map((a, b) => a + b).filter(y => y > 0)',
        'punctuation:. | function:map | punctuation:( | punctuation:( | parameter:a | punctuation:, | parameter:b | punctuation:) | operator:=> | operator:+ | punctuation:) | punctuation:. | function:filter | punctuation:( | parameter:y | operator:=> | operator:> | number:0 | punctuation:)',
    ],
    'a case pattern and a function type are not lambdas' => [
        "xs match { case x => x; case (a, b) => a }\nval g: (Int, Int) => Int = h",
        'keyword:match | punctuation:{ | keyword:case | operator:=> | punctuation:; | keyword:case | punctuation:( | punctuation:, | punctuation:) | operator:=> | punctuation:} | keyword:val | property:g | operator:: | punctuation:( | type:Int | punctuation:, | type:Int | punctuation:) | operator:=> | type:Int | operator:=',
    ],
]);

test('the sample tokenizes without losing a byte', function () {
    $code = (string) file_get_contents(__DIR__ . '/../../../examples/sample.scala');
    $runs = scala_runs($code);

    expect(implode('', array_column($runs, 1)))->toBe($code);
    expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
    $kinds = array_unique(array_map(static fn (array $run): string => $run[0]->value, $runs));
    expect($kinds)->toContain('keyword', 'type', 'function', 'annotation', 'string', 'comment', 'number', 'variable');
});

test('the sample colours its constructs', function () {
    $tokens = scala_tokens((string) file_get_contents(__DIR__ . '/../../../examples/sample.scala'));

    expect($tokens)
        ->toContain('keyword:given')
        ->toContain('keyword:using')
        ->toContain('keyword:extension')
        ->toContain('keyword:enum')
        ->toContain('keyword:then')
        ->toContain('annotation:@tailrec')
        ->toContain('number:10L')
        ->toContain('number:0.25f')
        ->toContain('function:sum')
        ->toContain('variable:$name')
        ->toContain('string-escape:$$')
        ->toContain('string:""""');
});

test('every byte is emitted exactly once and no run is empty', function () {
    $openers = [
        '"',
        '"""',
        "'",
        "'a",
        "'\\",
        '`',
        '/*',
        '*/',
        '//',
        '/**',
        '${',
        '$',
        '@',
        's"',
        'f"',
        'raw"',
        's"""',
        '\\',
        '(',
        '{',
        '}',
        "\n",
        '0x',
        '1e',
        'def ',
        'case ',
        'given ',
        '::',
        "\xff",
        "\x00",
        'é',
        '日本',
    ];
    $inputs = ['', ' ', "\xff\xfe", "s\"\xc3", "\"\\\xff\"", "/*\xff", "x\x00y"];
    foreach ($openers as $opener) {
        $inputs[] = $opener;
        $inputs[] = str_repeat($opener, 50);
        $inputs[] = 's"' . str_repeat($opener, 50);
        $inputs[] = 's"${' . str_repeat($opener, 50);
        $inputs[] = str_repeat($opener . "\n", 50);
    }
    $inputs[] = (string) file_get_contents(__DIR__ . '/../../../examples/sample.scala');
    $inputs[] = substr((string) file_get_contents(__DIR__ . '/../../../examples/sample.scala'), 0, 333);
    $inputs[] = str_repeat('s"${a} ${', 100);
    $inputs[] = str_repeat("def f(x: Int) = s\"\"\"\${x}\n", 20);

    foreach ($inputs as $input) {
        $runs = scala_runs($input);

        expect(implode('', array_column($runs, 1)))->toBe($input);
        expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
    }
});

test('adversarial input scales linearly', function (string $unit) {
    $grammar = new KeywordGrammar(Configs::scala());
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

    $small = $time(str_repeat($unit, (int) (8_192 / strlen($unit))));
    $large = $time(str_repeat($unit, (int) (32_768 / strlen($unit))));

    expect($large)->toBeLessThan(max(1.0, $small * 10), "{$small} ms at 8 KB, {$large} ms at 32 KB");
})->with([
    'string' => ['"'],
    'triple quote' => ['"""'],
    'interpolated string' => ['s"'],
    'interpolation opener' => ['s"${'],
    'nested interpolation' => ['s"${s"${'],
    'block comment' => ['/*'],
    'doc comment' => ['/**'],
    'nested comment' => ['/* /*'],
    'symbol or character' => ["'"],
    'character escape' => ["'\\"],
    'backtick' => ['`'],
    'annotation' => ['@'],
    'brace' => ['{'],
    'dollar' => ['$'],
    'doubled dollar' => ['s"$$'],
    'quote runs' => ['"""""'],
    'interpolated quote runs' => ['s""""'],
    'many interpolations on one line' => ['s"${}'],
    'names before colons' => ['a: '],
    'case lists' => ['case '],
]);
