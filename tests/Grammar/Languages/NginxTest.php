<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\NginxLexer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run the lexer writes for $code, plain ones included, as [kind, text].
 *
 * @return list<array{TokenKind, string}>
 */
function nginx_runs(string $code): array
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
    new NginxLexer()->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ". */
function nginx_tokens(string $code): string
{
    $out = [];
    foreach (nginx_runs($code) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

test('nginx tokenizes', function (string $code, string $expected) {
    expect(nginx_tokens($code))->toBe($expected);
})->with([
    'a directive is a keyword, its terminator punctuation' => [
        'worker_processes auto;',
        'keyword:worker_processes | punctuation:;',
    ],
    'a block name is a keyword and so are the braces punctuation' => [
        'http { server { } }',
        'keyword:http | punctuation:{ | keyword:server | punctuation:{ | punctuation:} | punctuation:}',
    ],
    'a comment runs to the end of the line and starts only where a word could' => [
        "# top\nroot /a#b; # tail",
        'comment:# top | keyword:root | punctuation:; | comment:# tail',
    ],
    'sizes and times are numbers, a word that merely starts with digits is not' => [
        'a 10m 30s 1k 100ms 1.1 80 8x 1.2.3;',
        'keyword:a | number:10m | number:30s | number:1k | number:100ms | number:1.1 | number:80 | punctuation:;',
    ],
    'on and off are constants, only as whole words' => [
        'gzip on; x off; y online;',
        'keyword:gzip | constant:on | punctuation:; | keyword:x | constant:off | punctuation:; | keyword:y | punctuation:;',
    ],
    'variables in plain words and braced variables' => [
        'set $a x$b${c}y$;',
        'keyword:set | variable:$a | variable:$b | variable:${c} | punctuation:;',
    ],
    'variables inside strings, escapes too, and a lone dollar is text' => [
        'return 200 "a $x ${y} \n $ $-";',
        'keyword:return | number:200 | string:"a  | variable:$x | string:  | variable:${y} | string:  | string-escape:\n | string: $ $-" | punctuation:;',
    ],
    'backslash pairs other than the real escapes stay inside the string run' => [
        'location ~ "^/\d{3}$" { } set $x "\."; if ($http_user_agent ~* "(android|bb\d+|meego).+mobile") { }',
        'keyword:location | operator:~ | string:"^/\d{3}$" | punctuation:{ | punctuation:} | keyword:set | variable:$x | string:"\." | punctuation:; | keyword:if | punctuation:( | variable:$http_user_agent | operator:~* | string:"(android|bb\d+|meego).+mobile" | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'the escapes nginx unescapes are marked' => [
        'return 200 "a\tb\"c";',
        'keyword:return | number:200 | string:"a | string-escape:\t | string:b | string-escape:\" | string:c" | punctuation:;',
    ],
    'single quoted strings interpolate as well' => [
        "log_format m '\$a b';",
        "keyword:log_format | string:' | variable:\$a | string: b' | punctuation:;",
    ],
    'location modifiers are operators and the regex after a tilde is a string' => [
        'location ~* \.php$ { }',
        'keyword:location | operator:~* | string:\.php$ | punctuation:{ | punctuation:}',
    ],
    'location with = and ^~ and a plain prefix' => [
        'location = /a { } location ^~ /b { } location /c { }',
        'keyword:location | operator:= | punctuation:{ | punctuation:} | keyword:location | operator:^~ | punctuation:{ | punctuation:} | keyword:location | punctuation:{ | punctuation:}',
    ],
    'if takes parentheses, comparison and file test operators' => [
        'if ($a = b) { } if ($a != "c") { } if (!-f $f) { } if (-d $d) { }',
        'keyword:if | punctuation:( | variable:$a | operator:= | punctuation:) | punctuation:{ | punctuation:} | keyword:if | punctuation:( | variable:$a | operator:!= | string:"c" | punctuation:) | punctuation:{ | punctuation:} | keyword:if | punctuation:( | operator:!-f | variable:$f | punctuation:) | punctuation:{ | punctuation:} | keyword:if | punctuation:( | operator:-d | variable:$d | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'if with a negated regex match' => [
        'if ($h !~* ^www) { }',
        'keyword:if | punctuation:( | variable:$h | operator:!~* | string:^www | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'a regex in an if condition keeps its own parentheses' => [
        'if ($host ~* ^(www\.)?(.+)$) { }',
        'keyword:if | punctuation:( | variable:$host | operator:~* | string:^(www\.)?(.+)$ | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'a regex followed by a separate closing parenthesis' => [
        'if ($request_method !~ ^(GET|HEAD|POST)$ ) { return 444; }',
        'keyword:if | punctuation:( | variable:$request_method | operator:!~ | string:^(GET|HEAD|POST)$ | punctuation:) | punctuation:{ | keyword:return | number:444 | punctuation:; | punctuation:}',
    ],
    'a regex that is a group, then the closing parenthesis' => [
        'if ($a ~ (x|y)) { }',
        'keyword:if | punctuation:( | variable:$a | operator:~ | string:(x|y) | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'a group in the middle of a regex' => [
        'if ($uri ~ ^/(a|b)/) { }',
        'keyword:if | punctuation:( | variable:$uri | operator:~ | string:^/(a|b)/ | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'the closing parenthesis is found with the brace attached, and past a comment' => [
        "if (\$a ~ (x)){ } if (\$b = c) # why\n{ }",
        'keyword:if | punctuation:( | variable:$a | operator:~ | string:(x) | punctuation:) | punctuation:{ | punctuation:} | keyword:if | punctuation:( | variable:$b | operator:= | punctuation:) | comment:# why | punctuation:{ | punctuation:}',
    ],
    'a bare variable condition and padded parentheses' => [
        'if ($slow) { } if ( $a = b ) { }',
        'keyword:if | punctuation:( | variable:$slow | punctuation:) | punctuation:{ | punctuation:} | keyword:if | punctuation:( | variable:$a | operator:= | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'the regex of fastcgi_split_path_info is a string' => [
        'fastcgi_split_path_info ^(.+\.php)(/.+)$;',
        'keyword:fastcgi_split_path_info | string:^(.+\.php)(/.+)$ | punctuation:;',
    ],
    'on and off are constants as option values' => [
        'proxy_cache_path /c keys_zone=c:10m use_temp_path=off;',
        'keyword:proxy_cache_path | property:keys_zone | operator:= | property:use_temp_path | operator:= | constant:off | punctuation:;',
    ],
    'a word that starts with a tilde is a regex anywhere' => [
        'server_name ~^(?<sub>.+)\.a\.com$ b.com;',
        'keyword:server_name | operator:~ | string:^(?<sub>.+)\.a\.com$ | punctuation:;',
    ],
    'the pattern of rewrite is a string, its replacement has variables' => [
        'rewrite ^/(.*)$ /n/$1 last;',
        'keyword:rewrite | string:^/(.*)$ | variable:$1 | punctuation:;',
    ],
    'a table block has keys, not directives' => [
        "map \$a \$b {\n default x;\n ~^/o/ 1;\n abc 2;\n include m.conf;\n}",
        'keyword:map | variable:$a | variable:$b | punctuation:{ | keyword:default | punctuation:; | operator:~ | string:^/o/ | number:1 | punctuation:; | number:2 | punctuation:; | keyword:include | punctuation:; | punctuation:}',
    ],
    'directives are keywords again after a table block closes' => [
        'map $a $b { x y; } root /r;',
        'keyword:map | variable:$a | variable:$b | punctuation:{ | punctuation:; | punctuation:} | keyword:root | punctuation:;',
    ],
    'name=value options split in the directives that have them' => [
        'listen 443 ssl backlog=511; limit_req zone=a burst=5 nodelay; x a=1;',
        'keyword:listen | number:443 | property:backlog | operator:= | number:511 | punctuation:; | keyword:limit_req | property:zone | operator:= | property:burst | operator:= | number:5 | punctuation:; | keyword:x | punctuation:;',
    ],
    'a lua block body stays plain and braces and strings inside it do not end it' => [
        "content_by_lua_block {\n local t = { a = \"}\" } -- }\n x = [[ } ]]\n}\nroot /r;",
        'keyword:content_by_lua_block | punctuation:{ | punctuation:} | keyword:root | punctuation:;',
    ],
    'an unclosed lua block runs to the end' => [
        'init_by_lua_block { { x',
        'keyword:init_by_lua_block | punctuation:{',
    ],
    'an unterminated string runs to the end' => [
        'a "b $c',
        'keyword:a | string:"b  | variable:$c',
    ],
]);

test('what must not be coloured', function (string $code, string $expected) {
    expect(nginx_tokens($code))->toBe($expected);
})->with([
    'a hash inside a word is not a comment' => ['root a#b;', 'keyword:root | punctuation:;'],
    'a hash inside a string is not a comment' => ['a "# x";', 'keyword:a | string:"# x" | punctuation:;'],
    'modifiers outside location are plain words' => ['root = ^~ -f;', 'keyword:root | punctuation:;'],
    'a regex is not searched for variables' => ['location ~ ^/(\w+)$x { }', 'keyword:location | operator:~ | string:^/(\w+)$x | punctuation:{ | punctuation:}'],
    'an if condition still closes at its last parenthesis' => ['if ($a = b)', 'keyword:if | punctuation:( | variable:$a | operator:= | punctuation:)'],
    'a parenthesis inside the condition is part of its word' => [
        'if ($a = b) c) { }',
        'keyword:if | punctuation:( | variable:$a | operator:= | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'parentheses outside if belong to the word' => ['location ~ (a|b) { }', 'keyword:location | operator:~ | string:(a|b) | punctuation:{ | punctuation:}'],
    'a name=value word in other directives is plain' => ['set $a b=1;', 'keyword:set | variable:$a | punctuation:;'],
    'a number in the first position is still a directive' => ['100 x;', 'keyword:100 | punctuation:;'],
    'a braced name that never closes is not a variable' => ['a ${b;', 'keyword:a | punctuation:{ | keyword:b | punctuation:;'],
]);

test('every byte is emitted exactly once and no run is empty', function () {
    $sample = file_get_contents(__DIR__ . '/../../../examples/sample.nginx');
    expect(nginx_tokens($sample))->toContain('keyword:location');

    $openers = [
        '"',
        "'",
        '"\\',
        '${',
        '$',
        '${a',
        '{',
        '}',
        ';',
        '#',
        '(',
        ')',
        'if (',
        'location ~ ',
        'map a b {',
        'x_by_lua_block {',
        'x_by_lua_block { "',
        'x_by_lua_block { --[[',
        'x_by_lua_block { [[',
        '~',
        '~*',
        "\\",
        "\r\n",
    ];
    $inputs = [$sample, substr($sample, 0, 500), '', "\n", "\xff\xfe", "a \xff;", "\"\xc3", "a \"\\\xc3\xa9\"", "\x00", '日本語 { ;', "if (\$a ~ \xff) { }"];
    foreach ($openers as $opener) {
        $inputs[] = $opener;
        $inputs[] = $opener . 'a';
        $inputs[] = str_repeat($opener, 50);
        $inputs[] = str_repeat($opener . ' a ', 50);
    }

    foreach ($inputs as $input) {
        $runs = nginx_runs($input);

        expect(implode('', array_column($runs, 1)))->toBe($input);
        expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
    }
});

test('adversarial input scales linearly', function (string $unit) {
    $lexer = new NginxLexer();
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
    'quote and dollar' => ['"$'],
    'quote and backslash' => ['"\\'],
    'braced variable openers' => ['${'],
    'braced variable with name' => ['${a'],
    'dollars' => ['$'],
    'open braces' => ['{'],
    'close braces' => ['}'],
    'open braces after a directive' => ['a {'],
    'table block openers' => ['map {'],
    'if parentheses' => ['if ('],
    'if closing parentheses' => ['if ) '],
    'if closing parentheses before comments' => ["if a) #\n"],
    'lua blocks' => ['x_by_lua_block {'],
    'lua blocks with a string' => ['x_by_lua_block { "'],
    'lua long comments' => ['x_by_lua_block { --[['],
    'lua long strings' => ['x_by_lua_block { [['],
    'lua dashes' => ['x_by_lua_block { -'],
    'lua braces' => ['x_by_lua_block { {'],
    'comments' => ['#'],
    'tildes' => ['~ '],
    'semicolons' => [';'],
    'words' => ['abc '],
]);
