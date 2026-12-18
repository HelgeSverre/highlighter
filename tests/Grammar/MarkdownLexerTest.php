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

test('a fence label resolves as the bridges resolve it', function (string $code, string $expected) {
    expect(tokens('markdown', $code))->toBe($expected);
})->with([
    'a file extension with its dot' => ["```.php\necho 1;\n```", 'punctuation:``` | type:.php | keyword:echo | number:1 | punctuation:; | punctuation:```'],
    'a CSS class' => ["```language-php\necho 1;\n```", 'punctuation:``` | type:language-php | keyword:echo | number:1 | punctuation:; | punctuation:```'],
    'any case' => ["```PHP\necho 1;\n```", 'punctuation:``` | type:PHP | keyword:echo | number:1 | punctuation:; | punctuation:```'],
    'a double extension' => ["```.blade.php\n@if (\$a)\n```", 'punctuation:``` | type:.blade.php | keyword:@if | punctuation:( | variable:$a | punctuation:) | punctuation:```'],
    'an extension without its dot' => ["```mjs\nconst a = 1;\n```", 'punctuation:``` | type:mjs | keyword:const | operator:= | number:1 | punctuation:; | punctuation:```'],
    'a diff of a language' => ["```diff-php\n+echo 1;\n```", 'punctuation:``` | type:diff-php | inserted:+echo 1; | punctuation:```'],
    'an unknown label leaves a string' => ["```nope\necho 1;\n```", "punctuation:``` | type:nope | string:echo 1;\n | punctuation:```"],
]);

test('a fence in a blockquote is a fence, read as one text', function (string $code, string $expected) {
    expect(tokens('markdown', $code))->toBe($expected);
})->with([
    'a fence in a language' => [
        "> ```php\n> echo 1;\n> ```",
        'operator:>  | punctuation:``` | type:php | operator:>  | keyword:echo | number:1 | punctuation:; | operator:>  | punctuation:```',
    ],
    'a string over two lines' => [
        "> ```php\n> \$a = 'one\n> two';\n> ```",
        "operator:>  | punctuation:``` | type:php | operator:>  | variable:\$a | operator:= | string:'one\n | operator:>  | string:two' | punctuation:; | operator:>  | punctuation:```",
    ],
    'a comment over two lines' => [
        "> ```js\n> /* a\n> b */\n> ```\nafter",
        "operator:>  | punctuation:``` | type:js | operator:>  | comment:/* a\n | operator:>  | comment:b */ | operator:>  | punctuation:```",
    ],
    'a nested blockquote' => [
        "> > ```php\n> > echo 1;\n> > ```",
        'operator:> >  | punctuation:``` | type:php | operator:> >  | keyword:echo | number:1 | punctuation:; | operator:> >  | punctuation:```',
    ],
    'markers without a space' => [
        ">```php\n>echo 1;\n>```",
        'operator:> | punctuation:``` | type:php | operator:> | keyword:echo | number:1 | punctuation:; | operator:> | punctuation:```',
    ],
    'a line outside the quote ends the fence' => [
        "> ```php\n> echo 1;\n\nafter *x*",
        'operator:>  | punctuation:``` | type:php | operator:>  | keyword:echo | number:1 | punctuation:; | constant:*x*',
    ],
    'a deeper marker is content' => [
        "> ```\n> > not a quote\n> ```",
        "operator:>  | punctuation:``` | operator:>  | string:> not a quote\n | operator:>  | punctuation:```",
    ],
    'markdown in a quoted fence quotes a fence of its own' => [
        "> ```md\n> > ```php\n> > echo 1;\n> > ```\n> ```",
        'operator:>  | punctuation:``` | type:md | operator:>  | operator:>  | punctuation:``` | type:php | operator:>  | operator:>  | keyword:echo | number:1 | punctuation:; | operator:>  | operator:>  | punctuation:``` | operator:>  | punctuation:```',
    ],
]);

test('every level of a blockquote prefix is a marker', function () {
    expect(tokens('markdown', "> > nested *x*\n>> tight"))->toBe('operator:> >  | constant:*x* | operator:>> ');
});

test('a quoted fence splits its runs where each prefix goes back in', function () {
    expect(runs('markdown', "> ```php\n> \$a = 'x\n> y';\n> ```"))->toBe([
        'operator:> ',
        'punctuation:```',
        'type:php',
        "plain:\n",
        'operator:> ',
        'variable:$a',
        'plain: ',
        'operator:=',
        'plain: ',
        "string:'x\n",
        'operator:> ',
        "string:y'",
        'punctuation:;',
        "plain:\n",
        'operator:> ',
        'punctuation:```',
    ]);
});

test('quoted fences with irregular prefixes are lossless', function (string $code) {
    expect(implode('', array_map(static fn (string $run): string => substr($run, (int) strpos($run, ':') + 1), runs('markdown', $code))))->toBe($code);
})->with([
    'lazy markers' => [">```php\n>echo 1;\n>\n> ```"],
    'tabs and indents' => ["  >\t```php\n  >\techo 1;\n >  ```"],
    'a prefix with nothing after it at the end' => ["> ```php\n> echo 1;\n>"],
    'an opener at the end' => ['> ```php'],
    'a line outside the quote' => ["> ```php\n> a\nb\n> ```"],
    'carriage returns' => ["> ```php\r\n> echo 1;\r\n> ```\r\n"],
    'fewer levels than the opener' => ["> > ```php\n> echo 1;\n> > ```"],
]);

test('HTML comments are comments', function (string $code, string $expected) {
    expect(tokens('markdown', $code))->toBe($expected);
})->with([
    'inline' => ['a <!-- note --> b', 'comment:<!-- note -->'],
    'the shortest forms, and one left open' => ['a <!--> b <!---> c <!-- open', 'comment:<!--> | comment:<!--->'],
    'a block over lines; the rest of its last line is raw HTML' => ["<!--\nhidden *x*\n--> tail *z*\n*y*", "comment:<!--\nhidden *x*\n--> | constant:*y*"],
    'an unterminated block runs to the end' => ["x\n<!-- never closed\n*y*", "comment:<!-- never closed\n*y*"],
    'in a blockquote' => ['> a <!-- c --> b', 'operator:>  | comment:<!-- c -->'],
]);

test('quoted fences and HTML comments scale linearly', function (string $unit) {
    $highlighter = new Highlighter();
    // Best of three, so a busy machine does not turn into a false alarm.
    $time = static function (string $input) use ($highlighter): float {
        $best = INF;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $start = hrtime(true);
            (void) $highlighter->tokens($input, 'markdown');
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    };

    // 4x the input: linear work takes ~4x the time, quadratic ~16x.
    $small = $time(str_repeat($unit, (int) (8_192 / strlen($unit))));
    $large = $time(str_repeat($unit, (int) (32_768 / strlen($unit))));

    expect($large)->toBeLessThan(max(1.0, $small * 10), "{$small} ms at 8 KB, {$large} ms at 32 KB");
})->with([
    'quoted fence openers' => ["> ```php\n"],
    'nested quoted markdown fences' => ["> ```md\n> "],
    'quoted fences that close' => ["> ```php\n> a\n> ```\n"],
    'quoted fences ended by a blank line' => ["> ```php\n> 'a\n\n"],
    'deep quotes' => ['> > > > '],
    'comment openers on one line' => ['a <!-- '],
    'comment openers, a line each' => ["<!--\n"],
    'closed comments' => ['<!-- a --> '],
]);
