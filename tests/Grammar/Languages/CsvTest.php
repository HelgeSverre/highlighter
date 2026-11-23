<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\CsvLexer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run the lexer writes for $code, plain ones included, as [kind, text].
 *
 * @return list<array{TokenKind, string}>
 */
function csv_runs(string $code, string $delimiter = ','): array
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
    new CsvLexer($delimiter)->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ". */
function csv_tokens(string $code, string $delimiter = ','): string
{
    $out = [];
    foreach (csv_runs($code, $delimiter) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

test('csv tokenizes', function (string $code, string $expected) {
    expect(csv_tokens($code))->toBe($expected);
})->with([
    'the first record is the header; delimiters are punctuation' => [
        "id,name\n1,Ada",
        'property:id | punctuation:, | property:name | number:1 | punctuation:,',
    ],
    'only the first record is a header, also with Windows line breaks and leading blank lines' => [
        "\r\n\nid\r\n2\r\n3",
        'property:id | number:2 | number:3',
    ],
    'a quoted header field is a property, with its escapes split out' => [
        "\"a \"\"b\"\"\",c\n\"x\"",
        'property:"a  | string-escape:"" | property:b | string-escape:"" | property:" | punctuation:, | property:c | string:"x"',
    ],
    'a quoted field is a string and the delimiter inside it is not punctuation' => [
        "h\n\"a, b\"",
        'property:h | string:"a, b"',
    ],
    'a doubled quote is an escape' => [
        "h\n\"say \"\"hi\"\"\"",
        'property:h | string:"say  | string-escape:"" | string:hi | string-escape:"" | string:"',
    ],
    'an empty quoted field is a string' => [
        "h,i\n\"\",\"\"",
        'property:h | punctuation:, | property:i | string:"" | punctuation:, | string:""',
    ],
    'a quoted field spans lines' => [
        "h\n\"one\ntwo\r\nthree\"\n7",
        "property:h | string:\"one\ntwo\r\nthree\" | number:7",
    ],
    'the record after a multi-line header is a data row' => [
        "\"h\nh\"\nx\n5",
        "property:\"h\nh\" | number:5",
    ],
    'numbers: signs, decimals, exponents, percent' => [
        "h\n1,-2,+3.5,.5,1e3,2.5E-4,50%",
        'property:h | number:1 | punctuation:, | number:-2 | punctuation:, | number:+3.5 | punctuation:, | number:.5 | punctuation:, | number:1e3 | punctuation:, | number:2.5E-4 | punctuation:, | number:50%',
    ],
    'a field is a number only if all of it is one' => [
        "h\n1.2.3,12px,1e,-,.,0x1F,1 2",
        'property:h | punctuation:, | punctuation:, | punctuation:, | punctuation:, | punctuation:, | punctuation:,',
    ],
    'true, false, null and friends are constants in any casing, only as a whole field' => [
        "h\ntrue,False,NULL,nil,none,truest,nullable,\"true\"",
        'property:h | constant:true | punctuation:, | constant:False | punctuation:, | constant:NULL | punctuation:, | constant:nil | punctuation:, | constant:none | punctuation:, | punctuation:, | punctuation:, | string:"true"',
    ],
    'empty fields have no token of their own' => [
        "h\n,,\n",
        'property:h | punctuation:, | punctuation:,',
    ],
    'blanks around an unquoted field stay outside its token' => [
        "h\n 5 , true ,  x  ",
        'property:h | number:5 | punctuation:, | constant:true | punctuation:,',
    ],
    'blanks before an opening quote are allowed; text after the closing quote is plain' => [
        "h\n  \"a\" tail,\"b\"x,\"c\"",
        'property:h | string:"a" | punctuation:, | string:"b" | punctuation:, | string:"c"',
    ],
    'a quote in the middle of a field is ordinary text' => [
        "h\na\"b,5\"",
        'property:h | punctuation:,',
    ],
    'an unclosed quote runs to the end of the input' => [
        "h\n\"open, 1\nstill 2\n",
        "property:h | string:\"open, 1\nstill 2\n",
    ],
    'a quote closed right before the end of the input' => [
        "h\n\"a\"",
        'property:h | string:"a"',
    ],
    'a doubled quote at the very end leaves the string open' => [
        "h\n\"a\"\"",
        'property:h | string:"a | string-escape:""',
    ],
]);

test('tsv uses a tab as delimiter, so commas are text and a tab inside quotes is not a delimiter', function () {
    expect(csv_tokens("id\tname\n1\t\"a\tb\"\ttrue, x", "\t"))
        ->toBe(
            "property:id | punctuation:\t | property:name | number:1 | punctuation:\t | string:\"a\tb\" | punctuation:\t",
        );
    expect(csv_tokens("a,b\t1", "\t"))->toBe("property:a,b | punctuation:\t | property:1");
});

test('a semicolon delimiter works the same way', function () {
    expect(csv_tokens("a;b\n\"x;y\";2", ';'))->toBe('property:a | punctuation:; | property:b | string:"x;y" | punctuation:; | number:2');
});

test('the sample file is lexed without losing a byte, with every construct present', function () {
    $sample = (string) file_get_contents(__DIR__ . '/../../../examples/sample.csv');
    $runs = csv_runs($sample);

    expect(implode('', array_column($runs, 1)))->toBe($sample);

    $kinds = array_unique(array_map(static fn (array $run): string => $run[0]->value, $runs));
    foreach (['property', 'string', 'string-escape', 'number', 'constant', 'punctuation'] as $kind) {
        expect($kinds)->toContain($kind);
    }
    expect(array_filter($runs, static fn (array $run): bool => $run[0] === TokenKind::Property && str_contains($run[1], "\n")))->toBe([]);
});

test('every byte is emitted exactly once and no run is empty', function (string $delimiter) {
    $openers = ['"', '""', '"""', ',', "\t", ';', "\n", "\r", "\r\n", '"a', 'a"', "\"\n", ' ', ' "', '" ', '1', '-', '.', 'true'];
    $inputs = ['', ' ', "\n", "\xff\xfe", "a,\xff\n\"\xfe", "\x00,\"\x00", '日本語,"café"', "a,b\r\n1,2\r\n"];
    foreach ($openers as $opener) {
        $inputs[] = $opener;
        $inputs[] = str_repeat($opener, 50);
        $inputs[] = str_repeat($opener . "\n", 50);
        $inputs[] = 'h,' . str_repeat($opener, 50);
    }

    foreach ($inputs as $input) {
        $runs = csv_runs($input, $delimiter);

        expect(implode('', array_column($runs, 1)))->toBe($input);
        expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
    }
})->with([',', "\t", ';']);

test('adversarial input scales linearly', function (string $unit, string $prefix = '') {
    $lexer = new CsvLexer();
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
    'quotes' => ['"'],
    'quote pairs' => ['""'],
    'escapes in a row' => ['""', '"a'],
    'unclosed quotes, a line each' => ["\"a\n"],
    'a quote opening each field' => ['"a,'],
    'quoted fields with escapes' => ['"a""b",'],
    'delimiters' => [','],
    'empty records' => ["\n"],
    'blanks before a quote' => [' "'],
    'long unquoted fields' => ['a'],
    'unclosed quote after a header' => ['"x', "h\n"],
]);
