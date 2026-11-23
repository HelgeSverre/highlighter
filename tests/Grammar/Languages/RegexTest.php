<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\RegexLexer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run the lexer writes for $code, plain ones included — straight from the lexer.
 *
 * @return list<array{TokenKind, string}>
 */
function regex_runs(string $code): array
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
    new RegexLexer()->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ". */
function regex_tokens(string $code): string
{
    $out = [];
    foreach (regex_runs($code) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

test('regex tokenizes', function (string $code, string $expected) {
    expect(regex_tokens($code))->toBe($expected);
})->with([
    'class escapes are string escapes' => ['\d\W\s', 'string-escape:\d | string-escape:\W | string-escape:\s'],
    'hex, unicode and property escapes' => [
        '\x41\x{263A}\u00e9\u{1F600}\p{L}\P{Lu}\pL',
        'string-escape:\x41 | string-escape:\x{263A} | string-escape:\u00e9 | string-escape:\u{1F600} | string-escape:\p{L} | string-escape:\P{Lu} | string-escape:\pL',
    ],
    'an escaped metacharacter is an escape, not an operator' => [
        '\.\*\(\[\\\\',
        'string-escape:\. | string-escape:\* | string-escape:\( | string-escape:\[ | string-escape:\\\\',
    ],
    'word boundaries and string anchors are keywords' => ['\bx\B\Aa\zb\Z\G', 'keyword:\b | keyword:\B | keyword:\A | keyword:\z | keyword:\Z | keyword:\G'],
    'line anchors are keywords' => ['^a$', 'keyword:^ | keyword:$'],
    'numbered and named backreferences are variables' => [
        '\1\12\k<n>\k{n}\k\'n\'\g{-1}\g2\g<n>',
        'variable:\1 | variable:\12 | variable:\k<n> | variable:\k{n} | variable:\k\'n\' | variable:\g{-1} | variable:\g2 | variable:\g<n>',
    ],
    'a bare k or g escape is only an escape' => ['\k\g\x\u', 'string-escape:\k | string-escape:\g | string-escape:\x | string-escape:\u'],
    'quantifiers with lazy and possessive marks' => [
        'a*b+c?d*?e+?f??g*+h++',
        'operator:* | operator:+ | operator:? | operator:*? | operator:+? | operator:?? | operator:*+ | operator:++',
    ],
    'braced quantifiers' => ['a{3}b{2,}c{2,5}?d{,4}+', 'operator:{3} | operator:{2,} | operator:{2,5}? | operator:{,4}+'],
    'a brace that is not a quantifier is literal' => ['a{}b{,}c{x}d{1', ''],
    'alternation is an operator' => ['a|b', 'operator:|'],
    'capturing and non-capturing groups' => ['(a)(?:b)', 'punctuation:( | punctuation:) | punctuation:( | annotation:?: | punctuation:)'],
    'named groups in three spellings' => [
        '(?<a>x)(?\'b\'x)(?P<c>x)',
        'punctuation:( | annotation:?< | property:a | annotation:> | punctuation:) | punctuation:( | annotation:?\' | property:b | annotation:\' | punctuation:) | punctuation:( | annotation:?P< | property:c | annotation:> | punctuation:)',
    ],
    'lookarounds' => [
        '(?=a)(?!b)(?<=c)(?<!d)',
        'punctuation:( | annotation:?= | punctuation:) | punctuation:( | annotation:?! | punctuation:) | punctuation:( | annotation:?<= | punctuation:) | punctuation:( | annotation:?<! | punctuation:)',
    ],
    'atomic groups and branch reset' => ['(?>a)(?|b)', 'punctuation:( | annotation:?> | punctuation:) | punctuation:( | annotation:?| | punctuation:)'],
    'inline flags' => ['(?i)a(?i-s:b)(?-m)', 'punctuation:( | annotation:?i) | punctuation:( | annotation:?i-s: | punctuation:) | punctuation:( | annotation:?-m)'],
    'a comment group' => ['a(?#why not)b', 'punctuation:( | comment:?#why not)'],
    'recursion and named references' => [
        '(?R)(?1)(?-1)(?&n)(?P=n)(?P>n)',
        'punctuation:( | variable:?R | punctuation:) | punctuation:( | variable:?1 | punctuation:) | punctuation:( | variable:?-1 | punctuation:) | punctuation:( | variable:?&n | punctuation:) | punctuation:( | annotation:?P= | variable:n | punctuation:) | punctuation:( | annotation:?P> | variable:n | punctuation:)',
    ],
    'a character class with ranges' => ['[a-z0-9_]', 'punctuation:[ | operator:- | operator:- | punctuation:]'],
    'a negated class' => ['[^abc]', 'punctuation:[ | operator:^ | punctuation:]'],
    'a leading or trailing dash and a leading bracket are members' => [
        '[-a][a-][]a][^]a]',
        'punctuation:[ | punctuation:] | punctuation:[ | punctuation:] | punctuation:[ | punctuation:] | punctuation:[ | operator:^ | punctuation:]',
    ],
    'metacharacters inside a class are literal' => ['[.*+?(){}|^$]', 'punctuation:[ | punctuation:]'],
    'escapes inside a class' => ['[\d\]\-\b]', 'punctuation:[ | string-escape:\d | string-escape:\] | string-escape:\- | string-escape:\b | punctuation:]'],
    'a posix class' => ['[[:alpha:][:^digit:]]', 'punctuation:[ | constant:[:alpha:] | constant:[:^digit:] | punctuation:]'],
    'a bracket that is not a posix class is literal' => ['[[:a][:]]', 'punctuation:[ | punctuation:] | punctuation:[ | punctuation:]'],
    'a quoted run is a string' => ['\Qa.b*\E+', 'string-escape:\Q | string:a.b*\E | operator:+'],
    'a delimited regex with flags' => ['/a+/gi', 'punctuation:/ | operator:+ | punctuation:/ | annotation:gi'],
    'an escaped slash inside a delimited regex' => ['/a\/b/', 'punctuation:/ | string-escape:\/ | punctuation:/'],
    'a leading slash without flags that fit is a plain pattern' => ['/usr/bin', ''],
    'a lone leading slash is plain' => ['/a', ''],
    'plain text and a dot are not coloured' => ['hello.world', ''],
    'a trailing backslash is an escape' => ['a\\', 'string-escape:\\'],
    'a group that is cut off' => ['(?<n', 'punctuation:( | operator:?'],
    'each line is its own regex' => ["a+\n^b", 'operator:+ | keyword:^'],
]);

test('regex pattern is an embeddable entry point', function () {
    $collector = new class implements Renderer {
        public string $text = '';

        public string $kinds = '';

        public function open(): void {}

        public function write(TokenKind $kind, string $text): void
        {
            $this->text .= $text;
            $this->kinds .= $kind->value . ':' . $text . '|';
        }

        public function flush(): string
        {
            return '';
        }
    };
    $source = 'let r = /a+\d/g;';
    new RegexLexer()->pattern($source, $collector, 9, 13);

    expect($collector->text)->toBe('a+\d')->and($collector->kinds)->toBe('plain:a|operator:+|string-escape:\d|');
});

test('regex pattern clamps an out-of-range end and writes nothing for an empty range', function () {
    $collector = new class implements Renderer {
        public int $writes = 0;

        public function open(): void {}

        public function write(TokenKind $kind, string $text): void
        {
            $this->writes++;
        }

        public function flush(): string
        {
            return '';
        }
    };
    $lexer = new RegexLexer();
    $lexer->pattern('abc', $collector, 3);
    $lexer->pattern('abc', $collector, 2, 1);
    expect($collector->writes)->toBe(0);
    $lexer->pattern('abc', $collector, 1, 99);
    expect($collector->writes)->toBe(1);
});

test('regex sample file is lossless and has no empty runs', function () {
    $sample = (string) file_get_contents(__DIR__ . '/../../../examples/sample.regex');
    $runs = regex_runs($sample);

    expect(implode('', array_map(static fn (array $r): string => $r[1], $runs)))
        ->toBe($sample)
        ->and(array_filter($runs, static fn (array $r): bool => $r[1] === ''))
        ->toBe([]);
});

test('regex hostile input is lossless and never throws', function (string $input) {
    $runs = regex_runs($input);

    expect(implode('', array_map(static fn (array $r): string => $r[1], $runs)))
        ->toBe($input)
        ->and(array_filter($runs, static fn (array $r): bool => $r[1] === ''))
        ->toBe([]);
})->with([
    'empty' => [''],
    'binary' => ["\x00\xff\xfe\\\x80[\x80(?\xc3"],
    'cut off in a utf-8 character after a backslash' => ["a\\\xc3"],
    'crlf lines' => ["a+\r\n\r\n(b)\r"],
    'unclosed everything' => ['([(?<n[^\Q\k<\x{\p{{3,(?#'],
    'only openers' => ['(((((((('],
    'a slash only' => ['/'],
    'two slashes' => ['//'],
    'not a regex at all' => ["SELECT * FROM t WHERE a = 'b';\n{\"a\": [1, 2]}"],
]);

test('regex adversarial input scales linearly', function (string $unit) {
    $lexer = new RegexLexer();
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

    $small = $time(str_repeat($unit, (int) (8_192 / strlen($unit))));
    $large = $time(str_repeat($unit, (int) (32_768 / strlen($unit))));

    expect($large)->toBeLessThan(max(1.0, $small * 10), "{$small} ms at 8 KB, {$large} ms at 32 KB");
})->with([
    'open parentheses' => ['('],
    'open groups with a marker' => ['(?'],
    'unclosed named groups' => ['(?<n'],
    'unclosed quoted-name groups' => ["(?'n"],
    'unclosed comment groups' => ['(?#'],
    'open classes' => ['['],
    'open classes, a line each' => ["[\n"],
    'open negated classes' => ['[^'],
    'open posix classes' => ['[[:'],
    'unclosed back references' => ['\k<'],
    'unclosed back references, a line each' => ["\\k<a\n"],
    'unclosed subroutine references' => ['\g{'],
    'unclosed hex escapes' => ['\x{'],
    'unclosed unicode escapes' => ['\u{'],
    'unclosed property escapes' => ['\p{'],
    'quote openers' => ['\Q'],
    'quote openers, a line each' => ["\\Qa\n"],
    'open braces' => ['{1,'],
    'slashes' => ['/'],
    'slashes, a line each' => ["/a\n"],
    'backslashes' => ['\\'],
]);
