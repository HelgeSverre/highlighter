<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\HttpLexer;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run the lexer writes for $code, plain ones included, as [kind, text].
 *
 * @return list<array{TokenKind, string}>
 */
function http_runs(string $code, bool $registry = true): array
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
    new HttpLexer($registry ? new LanguageRegistry() : null)->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ". */
function http_tokens(string $code, bool $registry = true): string
{
    $out = [];
    foreach (http_runs($code, $registry) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

test('http tokenizes', function (string $code, string $expected) {
    expect(http_tokens($code))->toBe($expected);
})->with([
    'a request line: method, target, version' => [
        "GET /users?id=1 HTTP/1.1\nHost: example.com",
        'keyword:GET | string:/users?id=1 | constant:HTTP/1.1 | property:Host | punctuation:: | string:example.com',
    ],
    'the version is optional' => [
        "DELETE https://example.com/a/1\n",
        'keyword:DELETE | string:https://example.com/a/1',
    ],
    'a bare URL is a request' => [
        "https://example.com/ping\nAccept: */*",
        'string:https://example.com/ping | property:Accept | punctuation:: | string:*/*',
    ],
    'a lowercase word is not a method' => [
        'get /x HTTP/1.1',
        '',
    ],
    'a method without a target is not a request' => [
        "GET\nPOST \n",
        '',
    ],
    'a status line: version, code, reason' => [
        "HTTP/1.1 404 Not Found\nContent-Length: 0",
        'constant:HTTP/1.1 | number:404 | property:Content-Length | punctuation:: | number:0',
    ],
    'HTTP/2 status line' => [
        "HTTP/2 200\n",
        'constant:HTTP/2 | number:200',
    ],
    'a status without three digits is not a number' => [
        "HTTP/1.1 20 OK\nHTTP/1.1 2000 OK",
        'constant:HTTP/1.1',
    ],
    'header values are strings, a lone number is a number' => [
        "GET / HTTP/1.1\nX-Retry: 3\nX-Ratio: -1.5\nX-Id: 3a\nX-Empty:\nUser-Agent: curl/8.0",
        'keyword:GET | string:/ | constant:HTTP/1.1 | property:X-Retry | punctuation:: | number:3 | property:X-Ratio | punctuation:: | number:-1.5 | property:X-Id | punctuation:: | string:3a | property:X-Empty | punctuation:: | property:User-Agent | punctuation:: | string:curl/8.0',
    ],
    'a header value keeps its colons' => [
        "GET / HTTP/1.1\nReferer: https://a.test:8080/x",
        'keyword:GET | string:/ | constant:HTTP/1.1 | property:Referer | punctuation:: | string:https://a.test:8080/x',
    ],
    'a folded value and an indented query line are strings' => [
        "GET /search\n  ?q=1\n  &page=2\nVia: a,\n  b",
        'keyword:GET | string:/search | string:?q=1 | string:&page=2 | property:Via | punctuation:: | string:a, | string:b',
    ],
    'a header line without a colon stays plain' => [
        "GET / HTTP/1.1\nnot a header\nHost: a",
        'keyword:GET | string:/ | constant:HTTP/1.1 | property:Host | punctuation:: | string:a',
    ],
    'comments before a request, and separators' => [
        "# note\n// other\n### Next\nGET / HTTP/1.1",
        'comment:# note | comment:// other | comment:### Next | keyword:GET | string:/ | constant:HTTP/1.1',
    ],
    'a separator ends the body and starts a new message' => [
        "POST /a\nContent-Type: text/plain\n\nhello\n### two\nGET /b",
        'keyword:POST | string:/a | property:Content-Type | punctuation:: | string:text/plain | comment:### two | keyword:GET | string:/b',
    ],
    'a hash-free line that mentions ### mid-line is not a separator' => [
        "POST /a\n\nbody ### not\nmore",
        'keyword:POST | string:/a',
    ],
    'placeholders are variables in the target, headers and definitions' => [
        "@host = {{base}}/v1\nGET {{host}}/u/{{ id }}\nAuthorization: Bearer {{token}}",
        'variable:@host | operator:= | variable:{{base}} | string:/v1 | keyword:GET | variable:{{host}} | string:/u/ | variable:{{ id }} | property:Authorization | punctuation:: | string:Bearer  | variable:{{token}}',
    ],
    'an unclosed or empty placeholder is text' => [
        "GET /a/{{b\nX: {{}} {{c}",
        'keyword:GET | string:/a/{{b | property:X | punctuation:: | string:{{}} {{c}',
    ],
    'a JSON body is highlighted as JSON, with placeholders' => [
        "POST /a\nContent-Type: application/json; charset=utf-8\n\n{\"id\": {{id}}, \"ok\": true}",
        'keyword:POST | string:/a | property:Content-Type | punctuation:: | string:application/json; charset=utf-8 | punctuation:{ | property:"id" | operator:: | variable:{{id}} | punctuation:, | property:"ok" | operator:: | constant:true | punctuation:}',
    ],
    'a +json type is JSON, and the header name is case-insensitive' => [
        "POST /a\ncontent-type: application/vnd.api+json\n\n[1]",
        'keyword:POST | string:/a | property:content-type | punctuation:: | string:application/vnd.api+json | punctuation:[ | number:1 | punctuation:]',
    ],
    'an XML body is highlighted as XML' => [
        "POST /a\nContent-Type: application/xml\n\n<a b=\"1\"/>",
        'keyword:POST | string:/a | property:Content-Type | punctuation:: | string:application/xml | punctuation:< | tag:a | attr-name:b | operator:= | attr-value:"1" | punctuation:/ | punctuation:>',
    ],
    'a form body stays plain' => [
        "POST /a\nContent-Type: application/x-www-form-urlencoded\n\na=1&b=2",
        'keyword:POST | string:/a | property:Content-Type | punctuation:: | string:application/x-www-form-urlencoded',
    ],
    'a body without a Content-Type stays plain, placeholders aside' => [
        "POST /a\n\n{\"a\": 1} {{x}}",
        'keyword:POST | string:/a | variable:{{x}}',
    ],
    'the Content-Type of one message does not leak into the next' => [
        "POST /a\nContent-Type: application/json\n\n[1]\n###\nPOST /b\n\n[2]",
        'keyword:POST | string:/a | property:Content-Type | punctuation:: | string:application/json | punctuation:[ | number:1 | punctuation:] | comment:### | keyword:POST | string:/b',
    ],
]);

test('http without a registry leaves the body plain', function () {
    expect(http_tokens("POST /a\nContent-Type: application/json\n\n{\"a\": {{x}}}", false))
        ->toBe(
            'keyword:POST | string:/a | property:Content-Type | punctuation:: | string:application/json | variable:{{x}}',
        );
});

test('a status line follows a request in the same file', function () {
    $runs = http_runs("GET /a\n###\nHTTP/1.1 200 OK\n");

    expect(array_map(static fn (array $run): string => $run[0]->value . ':' . $run[1], $runs))->toBe([
        'keyword:GET',
        'plain: ',
        'string:/a',
        "plain:\n",
        'comment:###',
        "plain:\n",
        'constant:HTTP/1.1',
        'plain: ',
        'number:200',
        'plain: OK',
        "plain:\n",
    ]);
});

test('every byte is emitted exactly once and no run is empty', function () {
    $sample = (string) file_get_contents(__DIR__ . '/../../../examples/sample.http');
    $openers = [
        'GET ',
        'GET / HTTP/1.1',
        'HTTP/1.1 200 ',
        'HTTP/',
        '###',
        '#',
        '//',
        '@a =',
        '{{',
        '}}',
        '{{a}}',
        'Content-Type: application/json',
        'Content-Type: text/html',
        'Content-Type: application/xml',
        ':',
        ' ',
        "\t",
        "\r",
        "\r\n",
        "\n",
        "\n\n",
        "\n###\n",
        '{',
        '<',
        '"',
        "\n\nHTTP/1.1 200\n",
        'M-SEARCH * ',
        '-',
    ];
    $inputs = [
        '',
        "\n",
        "\xff\xfe",
        "GET /\xff\n\xfe: \xff\n\n\xff",
        "\x00",
        "POST /\nContent-Type: application/json\n\n\x00\xff{",
        '日本語',
        "GET /\r\nA: b\r\n\r\nbody\r\n",
        $sample,
        substr($sample, 0, 333),
        substr($sample, 200),
    ];
    foreach ($openers as $opener) {
        $inputs[] = $opener;
        $inputs[] = $opener . "\n";
        $inputs[] = str_repeat($opener, 50);
        $inputs[] = str_repeat($opener . "\n", 50);
        $inputs[] = "POST /a\nContent-Type: application/json\n\n" . str_repeat($opener, 20);
        $inputs[] = "POST /a\nContent-Type: text/html\n\n" . str_repeat($opener, 20);
    }

    foreach ($inputs as $input) {
        foreach ([true, false] as $registry) {
            $runs = http_runs($input, $registry);

            expect(implode('', array_column($runs, 1)))->toBe($input);
            expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
        }
    }
});

test('the sample file is read as it is meant to be', function () {
    $tokens = http_tokens((string) file_get_contents(__DIR__ . '/../../../examples/sample.http'));

    expect($tokens)
        ->toContain('keyword:POST | variable:{{host}}')
        ->toContain('property:Content-Type | punctuation:: | string:application/json; charset=utf-8 | punctuation:{')
        ->toContain('constant:HTTP/1.1 | number:201')
        ->toContain('tag:h1 | attr-name:class');
});

test('adversarial input scales linearly', function (string $unit) {
    $lexer = new HttpLexer(new LanguageRegistry());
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
    'placeholder openers on one line' => ['{{'],
    'placeholder openers in a header value' => ["GET /\nX: {{"],
    'placeholder openers, a line each' => ["GET /{{\n"],
    'placeholder openers in a JSON body' => ["POST /\nContent-Type: application/json\n\n{{"],
    'placeholder openers in a plain body' => ["POST /\n\n{{"],
    'separators' => ["###\n"],
    'separator-looking text in a body' => ["POST /\n\n ###\n"],
    'request lines' => ["GET /\n"],
    'status lines' => ["HTTP/1.1 200 OK\n"],
    'headers' => ["A: b\n"],
    'colons' => [':'],
    'blank lines' => ["\n"],
    'bodies of HTML' => ["GET /\nContent-Type: text/html\n\n<a "],
    'status-looking lines after blank lines in a body' => ["POST /\n\nx\n\nHTTP/1.1 20 x\n"],
    'blank lines in a body' => ["POST /\n\nx\n \n"],
    'long versions after blank lines in a body' => ["POST /\n\nx\n\nHTTP/1.1.1.1.1.1.1.1 "],
    'requests with responses' => ["POST /\nContent-Type: application/json\n\n{}\n\nHTTP/1.1 200 OK\n\n"],
    'header comments' => ["GET /\n# a\n// b\n"],
    'dashed methods' => ["M-SEARCH * HTTP/1.1\n"],
]);

test('a response after a request without a separator starts a new message', function () {
    $code = "GET /api/users/1 HTTP/1.1\nHost: example.com\n\nHTTP/1.1 200 OK\nContent-Type: application/json\n\n{\"id\": 1}\n";

    expect(http_tokens($code))
        ->toBe(
            'keyword:GET | string:/api/users/1 | constant:HTTP/1.1 | property:Host | punctuation:: | string:example.com'
            . ' | constant:HTTP/1.1 | number:200 | property:Content-Type | punctuation:: | string:application/json'
            . ' | punctuation:{ | property:"id" | operator:: | number:1 | punctuation:}',
        );
});

test('a body that merely mentions HTTP/1.1 stays a body', function () {
    expect(http_tokens("POST /a\nContent-Type: application/json\n\n{\"v\": \"HTTP/1.1 200\"}\n"))
        ->toBe(
            'keyword:POST | string:/a | property:Content-Type | punctuation:: | string:application/json'
            . ' | punctuation:{ | property:"v" | operator:: | string:"HTTP/1.1 200" | punctuation:}',
        );
});

test('a response after a request with a body starts a new message', function () {
    $code = "POST /a HTTP/1.1\nContent-Type: application/json\n\n{\"a\":1}\n\nHTTP/1.1 201 Created\nContent-Type: application/json\n\n{\"id\":2}";

    expect(http_tokens($code))
        ->toBe(
            'keyword:POST | string:/a | constant:HTTP/1.1 | property:Content-Type | punctuation:: | string:application/json'
            . ' | punctuation:{ | property:"a" | operator:: | number:1 | punctuation:}'
            . ' | constant:HTTP/1.1 | number:201 | property:Content-Type | punctuation:: | string:application/json'
            . ' | punctuation:{ | property:"id" | operator:: | number:2 | punctuation:}',
        );
});

test('a response after a multi-line body with blank lines and carriage returns', function () {
    $code = "POST /a\r\nContent-Type: text/plain\r\n\r\none\r\n\r\ntwo\r\n  \r\nHTTP/2 204\r\nX-A: b\r\n";

    expect(http_tokens($code))
        ->toBe('keyword:POST | string:/a | property:Content-Type | punctuation:: | string:text/plain | constant:HTTP/2 | number:204 | property:X-A | punctuation:: | string:b');
});

test('a status line inside a body that does not follow a blank line stays body', function () {
    expect(http_tokens("POST /a\nContent-Type: text/plain\n\nsee\nHTTP/1.1 200 OK\nX-A: b\n"))
        ->toBe('keyword:POST | string:/a | property:Content-Type | punctuation:: | string:text/plain');
});

test('text after a blank line that only starts like a status line stays body', function () {
    expect(http_tokens("POST /a\n\nx\n\nHTTP/1.1 20 OK\n\nHTTP/1.1 2000 OK\n\nHTTP/x 200\nA: b"))
        ->toBe('keyword:POST | string:/a');
});

test('methods may hold dashes between letters', function () {
    expect(http_tokens("M-SEARCH * HTTP/1.1\nMAN: \"ssdp:discover\"\n-GET /a\nGET- /b"))
        ->toBe('keyword:M-SEARCH | string:* | constant:HTTP/1.1 | property:MAN | punctuation:: | string:"ssdp:discover"');
    expect(http_tokens("-GET /a\nGET- /b"))->toBe('');
});

test('comment lines between headers are comments', function () {
    expect(http_tokens("GET /a\nAccept: */*\n# off for now\n// X-Debug: 1\nHost: b\n\n# body text"))
        ->toBe('keyword:GET | string:/a | property:Accept | punctuation:: | string:*/* | comment:# off for now | comment:// X-Debug: 1 | property:Host | punctuation:: | string:b');
});
