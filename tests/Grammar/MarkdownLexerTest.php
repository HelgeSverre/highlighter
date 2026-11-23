<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\MarkdownLexer;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Language\LanguageRegistry;

test('markdown tokenizes', function (string $code, string $expected) {
    expect(tokens('markdown', $code))->toBe($expected);
})->with([
    'headings, emphasis and inline code' => [
        "## Title\nsome **bold** and _italic_ and `code` and ***both***",
        'keyword:## Title | type:**bold** | constant:_italic_ | string:`code` | type:***both***',
    ],
    'links and images' => [
        'see [the *site*](https://example.com) and ![img](a.png)',
        'punctuation:[ | constant:*site* | punctuation:]( | string:https://example.com | punctuation:) | punctuation:! | punctuation:[ | punctuation:]( | string:a.png | punctuation:)',
    ],
    'blockquote, list markers and a thematic break' => [
        "> quoted `x`\n- one\n2. two\n3) three\n---",
        'operator:>  | string:`x` | operator:- | operator:2. | operator:3) | comment:---',
    ],
    'autolinks are strings; other angle brackets are text' => ['visit <https://example.com> or <a@b.c> not <b>', 'string:<https://example.com> | string:<a@b.c>'],
    'a fence without a language is one string' => ["```\nraw text\nmore\n```\nafter", "punctuation:``` | string:raw text\nmore\n | punctuation:```"],
    'a fence delegates to the language it names' => [
        "```php\nfunction f() {}\n```",
        'punctuation:``` | type:php | keyword:function | function-definition:f | punctuation:( | punctuation:) | punctuation:{ | punctuation:} | punctuation:```',
    ],
    'a fence in an unknown language is a string, not an error' => ["~~~cobol extra\nls -la\n~~~~", "punctuation:~~~ | type:cobol | string:ls -la\n | punctuation:~~~~"],
    'an unterminated fence runs to the end' => ["```mermaid\ngraph TD", 'punctuation:``` | type:mermaid | string:graph TD'],
    'escapes, snake_case and arithmetic are not emphasis' => ['a \\*not bold\\* b \\é snake_case_name 2 * 3 * 4', 'string-escape:\\* | string-escape:\\*'],
    'a heading needs a space; triple backticks with a closer on the line are inline code' => ["#hashtag\n```inline``` code", 'string:```inline```'],
    'list markers, breaks, emphasis edges, double-backtick code and mailto' => [
        "+ plus\n     ```\n--\n* * *\na*b* c *d*e **x **y** `` a ` b `` <mailto:a@b.c> ******",
        'operator:+ | comment:* * * | constant:*b* | constant:*d* | type:**x **y** | string:`` a ` b `` | string:<mailto:a@b.c>',
    ],
    'a fence closes only on a fence at least as long' => ["````\n```\ninner\n````\nout", "punctuation:```` | string:```\ninner\n | punctuation:````"],
    'an empty link target emits no empty run; an unclosed link is text' => ['[a]() [b] [c](d', 'punctuation:[ | punctuation:]( | punctuation:)'],
]);

test('a backslash escape keeps the character after the escaped one', function () {
    expect(new Highlighter()->highlight('\\*asterisk\\*', 'markdown'))->toBe('<span class="hl-string-escape">\\*</span>asterisk<span class="hl-string-escape">\\*</span>');
});

test('deeply nested unclosed markdown fences stay fast', function () {
    $start = hrtime(true);
    $tokens = new Highlighter()->tokens(str_repeat("```md\n", 4000), 'markdown');

    expect(count($tokens))
        ->toBeGreaterThan(4)
        ->and((hrtime(true) - $start) / 1e9)
        ->toBeLessThan(1.0);
});

test('without a registry a fenced block is left as a string', function () {
    $tokens = [];
    new MarkdownLexer()->tokenize("```php\n\$x;\n```", new class($tokens) implements HelgeSverre\Highlighter\Renderer\Renderer {
        /** @param list<string> $tokens */
        public function __construct(
            private array &$tokens,
        ) {}

        public function open(): void {}

        public function write(HelgeSverre\Highlighter\TokenKind $kind, string $text): void
        {
            $this->tokens[] = $kind->value . ':' . $text;
        }

        public function flush(): string
        {
            return '';
        }
    });

    expect($tokens)->toContain("string:\$x;\n")->and(new LanguageRegistry()->tryGet('php'))->not->toBeNull();
});

test('emphasis needs both markers to hug their text', function (string $code, string $expected) {
    expect(tokens('markdown', $code))->toBe($expected);
})->with([
    'space after the opener' => ['a * b* c', ''],
    'space before the closer' => ['a *b * c', ''],
    'underscore opening inside a word' => ['a_b_ c', ''],
    'underscore closing inside a word' => ['_a_b c', ''],
    'both hug' => ['a *b* _c_ d', 'constant:*b* | constant:_c_'],
]);

test('a link with an empty target emits no empty run', function () {
    expect(runs('markdown', '[a]()'))->toBe(['punctuation:[', 'plain:a', 'punctuation:](', 'punctuation:)']);
});

test('a backslash escapes ASCII punctuation only, and never splits a multi-byte character', function () {
    expect(runs('markdown', 'a \\é \\_b\\_ <mailto:x>'))->toBe([
        'plain:a ',
        'plain:\\',
        'plain:é ',
        'string-escape:\\_',
        'plain:b',
        'string-escape:\\_',
        'plain: ',
        'string:<mailto:x>',
    ]);
});

test('front matter at the very start is handed to its language', function (string $code, string $expected) {
    expect(tokens('markdown', $code))->toBe($expected);
})->with([
    'yaml between dashes' => [
        "---\ntitle: Hi\ntags: [a]\n---\n# Head",
        'punctuation:--- | property:title | punctuation:: | string:Hi | property:tags | punctuation:: | punctuation:[ | string:a | punctuation:] | punctuation:--- | keyword:# Head',
    ],
    'yaml closed by dots, fences with trailing spaces' => [
        "--- \r\ndraft: true\n... \n*x*",
        'punctuation:--- | property:draft | punctuation:: | constant:true | punctuation:... | constant:*x*',
    ],
    'toml between pluses' => [
        "+++\ntitle = \"Hi\"\n+++\ntext",
        'punctuation:+++ | property:title | operator:= | string:"Hi" | punctuation:+++',
    ],
    'an empty block' => ["---\n---\n", 'punctuation:--- | punctuation:---'],
]);

test('dashes that do not open front matter are a thematic break', function (string $code, string $expected) {
    expect(tokens('markdown', $code))->toBe($expected);
})->with([
    'without a closing fence' => ["---\ntitle: Hi\n", 'comment:---'],
    'not on the first line' => ["\n---\na: b\n---", 'comment:--- | comment:---'],
    'four dashes' => ["----\na: b\n----", 'comment:---- | comment:----'],
    'text after the fence' => ["--- x\na: b\n---", 'comment:---'],
    'toml is not closed by dashes' => ["+++\na = 1\n---", 'comment:---'],
]);

test('without a registry front matter is a string', function () {
    $collector = new class implements HelgeSverre\Highlighter\Renderer\Renderer {
        /** @var list<string> */
        public array $runs = [];

        public function open(): void {}

        public function write(HelgeSverre\Highlighter\TokenKind $kind, string $text): void
        {
            $this->runs[] = $kind->value . ':' . $text;
        }

        public function flush(): string
        {
            return '';
        }
    };
    new MarkdownLexer()->tokenize("---\na: b\n---\nx", $collector);

    expect($collector->runs)->toBe(['punctuation:---', "string:\na: b\n", 'punctuation:---', "plain:\n", 'plain:x']);
});
