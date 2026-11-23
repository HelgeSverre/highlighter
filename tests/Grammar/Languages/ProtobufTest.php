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
function protobuf_runs(string $code): array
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
    new KeywordGrammar(Configs::protobuf())->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ". */
function protobuf_tokens(string $code): string
{
    $out = [];
    foreach (protobuf_runs($code) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

test('protobuf tokenizes', function (string $code, string $expected) {
    expect(protobuf_tokens($code))->toBe($expected);
})->with([
    'syntax and package' => [
        'syntax = "proto3"; package a.b;',
        'keyword:syntax | operator:= | string:"proto3" | punctuation:; | keyword:package | property:a | punctuation:. | property:b | punctuation:;',
    ],
    'edition' => [
        'edition = "2023";',
        'keyword:edition | operator:= | string:"2023" | punctuation:;',
    ],
    'import with modifier' => [
        'import public "a/b.proto"; import weak "c.proto";',
        'keyword:import | keyword:public | string:"a/b.proto" | punctuation:; | keyword:import | keyword:weak | string:"c.proto" | punctuation:;',
    ],
    'message declaration and field' => [
        'message Foo { string name = 1; }',
        'keyword:message | type:Foo | punctuation:{ | type:string | property:name | operator:= | number:1 | punctuation:; | punctuation:}',
    ],
    'message used as a field type before it is declared' => [
        "message A { Bar b = 1; }\nmessage Bar {}",
        'keyword:message | type:A | punctuation:{ | type:Bar | property:b | operator:= | number:1 | punctuation:; | punctuation:} | keyword:message | type:Bar | punctuation:{ | punctuation:}',
    ],
    'repeated, optional and required labels' => [
        'repeated int32 a = 1; optional bool b = 2; required bytes c = 3;',
        'keyword:repeated | type:int32 | property:a | operator:= | number:1 | punctuation:; | keyword:optional | type:bool | property:b | operator:= | number:2 | punctuation:; | keyword:required | type:bytes | property:c | operator:= | number:3 | punctuation:;',
    ],
    'map field' => [
        'map<string, Item> items = 3;',
        'keyword:map | operator:< | type:string | punctuation:, | type:Item | operator:> | property:items | operator:= | number:3 | punctuation:;',
    ],
    'enum with values' => [
        'enum Color { COLOR_UNSPECIFIED = 0; RED = 1; }',
        'keyword:enum | type:Color | punctuation:{ | constant:COLOR_UNSPECIFIED | operator:= | number:0 | punctuation:; | constant:RED | operator:= | number:1 | punctuation:; | punctuation:}',
    ],
    'oneof' => [
        'oneof kind { string a = 1; }',
        'keyword:oneof | property:kind | punctuation:{ | type:string | property:a | operator:= | number:1 | punctuation:; | punctuation:}',
    ],
    'reserved numbers, ranges and names' => [
        'reserved 2, 15 to 20, 40 to max; reserved "old";',
        'keyword:reserved | number:2 | punctuation:, | number:15 | keyword:to | number:20 | punctuation:, | number:40 | keyword:to | keyword:max | punctuation:; | keyword:reserved | string:"old" | punctuation:;',
    ],
    'extensions range' => [
        'extensions 100 to 199;',
        'keyword:extensions | number:100 | keyword:to | number:199 | punctuation:;',
    ],
    'extend a qualified message' => [
        'extend google.protobuf.FieldOptions { optional int32 x = 5; }',
        'keyword:extend | property:google | punctuation:. | property:protobuf | punctuation:. | type:FieldOptions | punctuation:{ | keyword:optional | type:int32 | property:x | operator:= | number:5 | punctuation:; | punctuation:}',
    ],
    'service with unary and streaming rpcs' => [
        'service S { rpc A(Req) returns (stream Res); rpc B(stream Req) returns (Res); }',
        'keyword:service | type:S | punctuation:{ | keyword:rpc | function-definition:A | punctuation:( | type:Req | punctuation:) | keyword:returns | punctuation:( | keyword:stream | type:Res | punctuation:) | punctuation:; | keyword:rpc | function-definition:B | punctuation:( | keyword:stream | type:Req | punctuation:) | keyword:returns | punctuation:( | type:Res | punctuation:) | punctuation:; | punctuation:}',
    ],
    'option statement' => [
        'option java_package = "x.y";',
        'keyword:option | property:java_package | operator:= | string:"x.y" | punctuation:;',
    ],
    'field options' => [
        'int32 a = 1 [deprecated = true, default = -2];',
        'type:int32 | property:a | operator:= | number:1 | punctuation:[ | property:deprecated | operator:= | constant:true | punctuation:, | property:default | operator:= | operator:- | number:2 | punctuation:] | punctuation:;',
    ],
    'hex number and float' => [
        'optional int32 h = 1 [default = 0x1F]; optional double d = 2 [default = 1.5e3];',
        'keyword:optional | type:int32 | property:h | operator:= | number:1 | punctuation:[ | property:default | operator:= | number:0x1F | punctuation:] | punctuation:; | keyword:optional | type:double | property:d | operator:= | number:2 | punctuation:[ | property:default | operator:= | number:1.5e3 | punctuation:] | punctuation:;',
    ],
    'line and block comments' => [
        "// a\n/* b\nc */ int32 x = 1;",
        'comment:// a | comment:/* b
c */ | type:int32 | property:x | operator:= | number:1 | punctuation:;',
    ],
    'single-quoted string with an escape' => [
        "option a = 'it\\'s';",
        "keyword:option | property:a | operator:= | string:'it | string-escape:\\' | string:s' | punctuation:;",
    ],
    'a comment marker inside a string is not a comment' => [
        'option a = "//x";',
        'keyword:option | property:a | operator:= | string:"//x" | punctuation:;',
    ],
    'a keyword inside a comment is not a keyword' => [
        '// message Foo',
        'comment:// message Foo',
    ],
    'words that merely contain a keyword are not keywords' => [
        'string messages = 1; string mapping = 2;',
        'type:string | property:messages | operator:= | number:1 | punctuation:; | type:string | property:mapping | operator:= | number:2 | punctuation:;',
    ],
    'a lowercase name after message is still a declared type' => [
        'message foo {}',
        'keyword:message | type:foo | punctuation:{ | punctuation:}',
    ],
    'plain text is left alone' => [
        '',
        '',
    ],
]);

test('the sample tokenizes without losing a byte', function () {
    $code = (string) file_get_contents(__DIR__ . '/../../../examples/sample.proto');
    $runs = protobuf_runs($code);

    expect(implode('', array_column($runs, 1)))->toBe($code);
    expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
});

test('the sample colours its constructs', function () {
    $tokens = protobuf_tokens((string) file_get_contents(__DIR__ . '/../../../examples/sample.proto'));

    expect($tokens)
        ->toContain('keyword:syntax')
        ->toContain('keyword:package')
        ->toContain('keyword:import')
        ->toContain('keyword:option')
        ->toContain('keyword:message | type:Order')
        ->toContain('keyword:enum | type:Status')
        ->toContain('keyword:service | type:OrderService')
        ->toContain('keyword:rpc | function-definition:GetOrder')
        ->toContain('keyword:returns')
        ->toContain('keyword:stream | type:Order')
        ->toContain('keyword:oneof | property:payment')
        ->toContain('keyword:map | operator:< | type:string')
        ->toContain('keyword:repeated | type:LineItem | property:items')
        ->toContain('keyword:optional | type:string | property:coupon')
        ->toContain('keyword:reserved | number:4')
        ->toContain('keyword:extend')
        ->toContain('type:Customer | property:customer | operator:= | number:2')
        ->toContain('constant:STATUS_PAID | operator:= | number:1')
        ->toContain('property:deprecated | operator:= | constant:true')
        ->toContain('comment:// Order service API.')
        ->toContain('comment:/* A customer');
});

test('every byte is emitted exactly once and no run is empty', function () {
    $inputs = [
        '',
        "\0\x01\xff\xfe",
        "message \xc3\xa9 { string \xe2\x82\xac = 1; }",
        '"',
        "'",
        '"unterminated',
        '/*',
        '/* unterminated',
        'message',
        'message {',
        'rpc',
        'rpc (',
        'map<',
        'map<string,',
        '[',
        '[deprecated =',
        '= 1;',
        '0x',
        '1e',
        '1e+',
        '.',
        '..',
        "\r\n\r\n",
        "// comment\r\nmessage A {}\r\n",
    ];
    foreach (['"', "'", '/*', '//', '[', '{', '(', '<', 'message ', 'rpc ', 'map<', 'reserved ', 'oneof '] as $opener) {
        $inputs[] = str_repeat($opener, 50);
        $inputs[] = str_repeat($opener . "\n", 50);
    }
    $sample = (string) file_get_contents(__DIR__ . '/../../../examples/sample.proto');
    $inputs[] = $sample;
    $inputs[] = substr($sample, 0, 333);
    $inputs[] = substr($sample, 0, -7);
    $inputs[] = str_repeat("message A {\n", 30);

    foreach ($inputs as $input) {
        $runs = protobuf_runs($input);

        expect(implode('', array_column($runs, 1)))->toBe($input);
        expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
    }
});

test('adversarial input scales linearly', function (string $unit) {
    $grammar = new KeywordGrammar(Configs::protobuf());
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
    'single-quoted string' => ["'"],
    'string escape' => ['"\\'],
    'block comment' => ['/*'],
    'line comment' => ['//'],
    'message declarator' => ['message '],
    'rpc declarator' => ['rpc '],
    'map opener' => ['map<'],
    'bracket' => ['['],
    'brace' => ['{'],
    'parenthesis' => ['('],
    'angle bracket' => ['<'],
    'reserved' => ['reserved 1 to '],
    'dot' => ['a.'],
    'number' => ['1e'],
]);
