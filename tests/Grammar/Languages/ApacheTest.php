<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\ApacheLexer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run the lexer writes for $code, plain ones included, as [kind, text].
 *
 * @return list<array{TokenKind, string}>
 */
function apache_runs(string $code): array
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
    new ApacheLexer()->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ". */
function apache_tokens(string $code): string
{
    $out = [];
    foreach (apache_runs($code) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

test('apache tokenizes', function (string $code, string $expected) {
    expect(apache_tokens($code))->toBe($expected);
})->with([
    'a comment is a whole line, after blanks only' => [
        "# one\n   # two\nListen 80 # not a comment",
        'comment:# one | comment:# two | keyword:Listen | number:80',
    ],
    'the first word of a line is a directive' => [
        "ServerName example.com\n\tKeepAlive Off",
        'keyword:ServerName | keyword:KeepAlive | constant:Off',
    ],
    'section tags: brackets are punctuation, the name a tag, the argument a string' => [
        "<VirtualHost *:80>\n</VirtualHost>",
        'punctuation:< | tag:VirtualHost | string:*:80 | punctuation:> | punctuation:</ | tag:VirtualHost | punctuation:>',
    ],
    'a quoted tag argument keeps references and regex escapes apart' => [
        '<FilesMatch "\.(php|inc)$">',
        'punctuation:< | tag:FilesMatch | string:"\.(php|inc)$" | punctuation:>',
    ],
    'a tag that never closes ends at the line break' => [
        "<Directory /srv\nListen 80",
        'punctuation:< | tag:Directory | string:/srv | keyword:Listen | number:80',
    ],
    'a lone angle bracket is plain' => [
        "< x\n</ y",
        '',
    ],
    'quoted strings with escaped quotes and references' => [
        'LogFormat "%h \"%r\" ${X} %{Y}e" combined',
        'keyword:LogFormat | string:"%h  | string-escape:\" | string:%r | string-escape:\" | string:  | variable:${X} | string:  | variable:%{Y} | string:e"',
    ],
    'a single-quoted string' => [
        "SetEnv NAME 'a b'",
        "keyword:SetEnv | string:'a b'",
    ],
    'an unterminated quote ends at the line break' => [
        "Header set X \"open\nListen 80",
        'keyword:Header | string:"open | keyword:Listen | number:80',
    ],
    'references outside quotes; an unclosed or empty one is plain' => [
        'Define A ${HOME}/x %{ENV:FOO} ${ } ${x %{}',
        'keyword:Define | variable:${HOME} | variable:%{ENV:FOO}',
    ],
    'On, Off, None, All and granted are constants, only as whole words' => [
        'Options None All Online Allowed',
        'keyword:Options | constant:None | constant:All',
    ],
    'a number is a word of digits only' => [
        'Timeout 60 6x 1.5 -3',
        'keyword:Timeout | number:60',
    ],
    'rewrite rule pattern and substitution are strings with variables inside' => [
        'RewriteRule ^a/(.*)$ /b/$1?x=%{QUERY_STRING} [L,R=301,NC]',
        'keyword:RewriteRule | string:^a/(.*)$ | string:/b/ | variable:$1 | string:?x= | variable:%{QUERY_STRING} | annotation:[L,R=301,NC]',
    ],
    'rewrite condition: the test is a variable, the pattern a string' => [
        'RewriteCond %{HTTP_HOST} !^www\. [NC,OR]',
        'keyword:RewriteCond | variable:%{HTTP_HOST} | string:!^www\. | annotation:[NC,OR]',
    ],
    'a flag list may hold a server variable reference' => [
        'RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]',
        'keyword:RewriteRule | string:.* | string:- | annotation:[E=HTTP_AUTHORIZATION: | variable:%{HTTP:Authorization} | annotation:]',
    ],
    'a server variable inside a flag list followed by more flags' => [
        'RewriteRule ^ - [E=X:%{HTTP:Y},L]',
        'keyword:RewriteRule | string:^ | string:- | annotation:[E=X: | variable:%{HTTP:Y} | annotation:,L]',
    ],
    'a rewrite map lookup is a variable around its nested references' => [
        'RewriteRule ^(.*)$ ${lc:$1} [R]',
        'keyword:RewriteRule | string:^(.*)$ | variable:${lc: | variable:$1 | variable:} | annotation:[R]',
    ],
    'a rewrite map lookup with a default is one variable' => [
        'RewriteRule ^(.*)$ ${map:key|default} [R]',
        'keyword:RewriteRule | string:^(.*)$ | variable:${map:key|default} | annotation:[R]',
    ],
    'a rewrite map lookup as the condition test holds a nested server variable' => [
        'RewriteCond ${lc:%{HTTP_HOST}} ^www',
        'keyword:RewriteCond | variable:${lc: | variable:%{HTTP_HOST} | variable:} | string:^www',
    ],
    'a stray closing brace is not a variable' => [
        'Header set X a}b',
        'keyword:Header',
    ],
    'a bracketed class in a pattern is not a flag list' => [
        'RewriteRule [a-z]+ /x [L]',
        'keyword:RewriteRule | string:[a-z]+ | string:/x | annotation:[L]',
    ],
    'brackets after a blank in another directive, or with other text inside, are not flags' => [
        "Header set X [L]\nRewriteRule a b [not a flag]\nRewriteRule a b [L]x",
        'keyword:Header | keyword:RewriteRule | string:a | string:b | keyword:RewriteRule | string:a | string:b',
    ],
    'an escaped blank stays inside a pattern' => [
        'RewriteRule ^a\ b$ /c',
        'keyword:RewriteRule | string:^a\ b$ | string:/c',
    ],
    'a backslash at the end of a line continues it; the next line holds arguments, not a directive' => [
        "Header set X y \\\n    Listen\nListen 1",
        'keyword:Header | string-escape:\ | keyword:Listen | number:1',
    ],
    'continuation with a carriage return' => [
        "RewriteRule a b \\\r\n  [L]",
        'keyword:RewriteRule | string:a | string:b | string-escape:\ | annotation:[L]',
    ],
    'a continuation inside a quoted string carries the string on to the next line' => [
        "Header set X \"a \\\n b\"",
        'keyword:Header | string:"a  | string-escape:\ | string: b"',
    ],
    'a string continued over several lines with carriage returns, then more arguments' => [
        "Header set CSP \"default-src 'self'; \\\r\n  img-src * \\\r\n  data:\" env=X\nListen 80",
        "keyword:Header | string:\"default-src 'self';  | string-escape:\\ | string:  img-src *  | string-escape:\\ | string:  data:\" | keyword:Listen | number:80",
    ],
    'an escaped backslash before the line break does not continue the string' => [
        "Header set X \"a\\\\\nListen 80",
        'keyword:Header | string:"a | string-escape:\\\\ | keyword:Listen | number:80',
    ],
    'a flag list may unset a variable and hold a wildcard' => [
        'RewriteRule ^ - [E=!X,L]',
        'keyword:RewriteRule | string:^ | string:- | annotation:[E=!X,L]',
    ],
    'a cookie flag with a wildcard domain' => [
        'RewriteRule ^ - [CO=a:b:*.example.com]',
        'keyword:RewriteRule | string:^ | string:- | annotation:[CO=a:b:*.example.com]',
    ],
    'a hash inside a pattern is text' => [
        'RewriteCond %{REQUEST_URI} ^/#x',
        'keyword:RewriteCond | variable:%{REQUEST_URI} | string:^/#x',
    ],
]);

test('lines that are not Apache configuration stay plain', function () {
    expect(apache_tokens("42\n\"x\n= ;\n"))->toBe('number:42 | string:"x');
    expect(apache_tokens('-flag'))->toBe('');
});

test('a sample file is read as written and every byte comes out once', function () {
    $sample = file_get_contents(__DIR__ . '/../../../examples/sample.apacheconf');
    $runs = apache_runs($sample);

    expect(implode('', array_column($runs, 1)))->toBe($sample);
    $kinds = array_unique(array_map(static fn (array $run): string => $run[0]->value, $runs));
    foreach (['comment', 'keyword', 'tag', 'string', 'variable', 'annotation', 'constant', 'number', 'string-escape', 'punctuation'] as $kind) {
        expect($kinds)->toContain($kind);
    }
});

test('every byte is emitted exactly once and no run is empty', function () {
    $openers = [
        '<',
        '</',
        '<A',
        '</A',
        '>',
        '"',
        "'",
        '[',
        ']',
        '\\',
        "\\\r",
        '${',
        '%{',
        '$',
        '%',
        '#',
        'RewriteRule ',
        'RewriteRule a b [',
        'RewriteCond a [L',
        'A "',
        "A \\\n",
        "A \"\\\n",
        "A \"\\\r\n",
        '<A "',
        "\r",
        "\r\n",
    ];
    $inputs = ['', ' ', "\n", "\xff\xfe", "A \xff\xfe", "A \"\xff\\", "\x00", "A\x00 \x00", '日本語 "café"', "A b\\", "A \"b\\\\\""];
    foreach ($openers as $opener) {
        $inputs[] = $opener;
        $inputs[] = $opener . "\n";
        $inputs[] = str_repeat($opener, 50);
        $inputs[] = str_repeat($opener . "\n", 50);
        $inputs[] = 'Key ' . str_repeat($opener, 50);
        $inputs[] = 'RewriteRule a b ' . str_repeat($opener, 50);
    }

    foreach ($inputs as $input) {
        $runs = apache_runs($input);

        expect(implode('', array_column($runs, 1)))->toBe($input);
        expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
    }
});

test('adversarial input scales linearly', function (string $unit, string $prefix = '') {
    $lexer = new ApacheLexer();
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
    'open flag brackets' => ['[', 'RewriteRule a b '],
    'open flag brackets after blanks' => [' [', 'RewriteRule a b '],
    'open flag brackets, a line each' => ["[\n", 'RewriteRule a b '],
    'unclosed quotes on one line' => ['"', 'A '],
    'unclosed quotes, a line each' => ["\"\n"],
    'escaped quotes' => ['\\"', 'A "'],
    'unclosed references' => ['${', 'A '],
    'unclosed percent references in a string' => ['%{', 'A "'],
    'dollar signs' => ['$', 'RewriteRule a '],
    'unclosed tags' => ['<A '],
    'unclosed tags, a line each' => ["<A\n"],
    'angle brackets in a tag' => ['>', '<A '],
    'continuations' => ["\\\n"],
    'continuations with carriage returns' => ["\\\r\n"],
    'continuations inside a string' => ["\\\n", 'A "'],
    'continuations inside a string, a string each' => ["\"\\\n", 'A '],
    'backslashes in a word' => ['\\a', 'A '],
    'comment markers' => ['#', 'A '],
]);
