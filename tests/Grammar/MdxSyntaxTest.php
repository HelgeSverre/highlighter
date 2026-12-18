<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\MarkdownLexer;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/** A registry that knows MDX, whether or not the built-ins do yet. */
function mdx_registry(): LanguageRegistry
{
    $registry = new LanguageRegistry();
    $registry->register('mdx', static fn () => new MarkdownLexer($registry, mdx: true), [], ['mdx']);

    return $registry;
}

/**
 * Every run the MDX lexer writes for $code, plain ones included, as [kind, text];
 * with no registry the lexer has no other grammar to hand script to.
 *
 * @return list<array{TokenKind, string}>
 */
function mdx_runs(string $code, ?LanguageRegistry $registry): array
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
    new MarkdownLexer($registry, mdx: true)->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ". */
function mdx_tokens(string $code): string
{
    $out = [];
    foreach (mdx_runs($code, mdx_registry()) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

test('mdx tokenizes', function (string $code, string $expected) {
    expect(mdx_tokens($code))->toBe($expected);
})->with([
    'import and export at the top are script' => [
        "import { Chart } from './chart'\nexport const n = 2\n\ntext",
        "keyword:import | punctuation:{ | type:Chart | punctuation:} | keyword:from | string:'./chart' | keyword:export | keyword:const | operator:= | number:2",
    ],
    'a blank line inside an exported function does not end it' => [
        "export function F() {\n  const a = 1\n\n  return a\n}\n\n*x*",
        'keyword:export | keyword:function | function-definition:F | punctuation:( | punctuation:) | punctuation:{ | keyword:const | operator:= | number:1 | keyword:return | punctuation:} | constant:*x*',
    ],
    'an expression in text' => ['Total: {count * 2} items', 'punctuation:{ | operator:* | number:2 | punctuation:}'],
    'a comment is a comment in braces' => ['{/* note */}', 'punctuation:{ | comment:/* note */ | punctuation:}'],
    'a self-closing tag with an expression attribute' => [
        '<Chart data={x} height="2" />',
        'punctuation:< | tag:Chart | attr-name:data | operator:= | punctuation:{ | punctuation:} | attr-name:height | operator:= | attr-value:"2" | punctuation:/>',
    ],
    'a block tag with Markdown children' => [
        "<Note type=\"tip\">\n  Some **bold** and `code`\n\n  - item\n</Note>",
        'punctuation:< | tag:Note | attr-name:type | operator:= | attr-value:"tip" | punctuation:> | type:**bold** | string:`code` | operator:- | punctuation:</ | tag:Note | punctuation:>',
    ],
    'a tag whose attributes run over lines, then text' => [
        "<Chart\n  data={[1]}\n/> and *more*",
        'punctuation:< | tag:Chart | attr-name:data | operator:= | punctuation:{ | punctuation:[ | number:1 | punctuation:] | punctuation:} | punctuation:/> | constant:*more*',
    ],
    'inline tags around Markdown' => [
        'a <Badge>**new**</Badge> b',
        'punctuation:< | tag:Badge | punctuation:> | type:**new** | punctuation:</ | tag:Badge | punctuation:>',
    ],
    'fragments, member and namespaced names, spreads' => [
        '<></> <motion.div {...props} xlink:href="#a" />',
        'punctuation:< | punctuation:> | punctuation:</ | punctuation:> | punctuation:< | tag:motion.div | punctuation:{ | punctuation:. | punctuation:. | punctuation:. | punctuation:} | attr-name:xlink:href | operator:= | attr-value:"#a" | punctuation:/>',
    ],
    'an expression over several lines' => [
        "{items.map(i =>\n  <li>{i}</li>\n)}\nafter *x*",
        'punctuation:{ | punctuation:. | function:map | punctuation:( | parameter:i | operator:=> | punctuation:< | tag:li | punctuation:> | punctuation:{ | punctuation:} | punctuation:</ | tag:li | punctuation:> | punctuation:) | punctuation:} | constant:*x*',
    ],
    'braces in strings, templates and comments do not close an expression' => [
        '{f(\'}\', `}${a}`) /* } */}',
        'punctuation:{ | function:f | punctuation:( | string:\'}\' | punctuation:, | string:`} | punctuation:${ | punctuation:} | string:` | punctuation:) | comment:/* } */ | punctuation:}',
    ],
    'an apostrophe in JSX text inside an expression' => [
        "{ok && <p>it's {n}</p>}",
        'punctuation:{ | operator:&& | punctuation:< | tag:p | punctuation:> | punctuation:{ | punctuation:} | punctuation:</ | tag:p | punctuation:> | punctuation:}',
    ],
    'a heading keeps its keyword colour around an expression' => [
        '## Hello {name}!',
        'keyword:## Hello  | punctuation:{ | punctuation:} | keyword:!',
    ],
    'expressions in a blockquote, a list item and link text' => [
        "> {a}\n- {b}\n[{c}](u)",
        'operator:>  | punctuation:{ | punctuation:} | operator:- | punctuation:{ | punctuation:} | punctuation:[ | punctuation:{ | punctuation:} | punctuation:]( | string:u | punctuation:)',
    ],
    'link text bounds an expression' => ["[{a](u)\n}", 'punctuation:[ | punctuation:]( | string:u | punctuation:)'],
    'front matter still goes to YAML' => ["---\na: b\n---\n{x}", 'punctuation:--- | property:a | punctuation:: | string:b | punctuation:--- | punctuation:{ | punctuation:}'],
]);

test('an expression or tag in emphasis keeps its colours, with the emphasis around it', function (string $code, string $expected) {
    expect(mdx_tokens($code))->toBe($expected);
})->with([
    'an expression in emphasis' => ['*hello {user.name}*', 'constant:*hello  | punctuation:{ | punctuation:. | property:name | punctuation:} | constant:*'],
    'an expression in strong' => ['**strong {x}** after', 'type:**strong  | punctuation:{ | punctuation:} | type:**'],
    'an expression in underscore emphasis' => ['_x {y}_', 'constant:_x  | punctuation:{ | punctuation:} | constant:_'],
    'an expression alone in emphasis' => ['*{x}*', 'constant:* | punctuation:{ | punctuation:} | constant:*'],
    'a marker inside an expression closes nothing' => ['*a {b*c}* d', 'constant:*a  | punctuation:{ | operator:* | punctuation:} | constant:*'],
    'a tag in emphasis' => ['*a <B>c</B>*', 'constant:*a  | punctuation:< | tag:B | punctuation:> | constant:c | punctuation:</ | tag:B | punctuation:> | constant:*'],
    'emphasis in link text' => ['[*a {b}*](u)', 'punctuation:[ | constant:*a  | punctuation:{ | punctuation:} | constant:* | punctuation:]( | string:u | punctuation:)'],
    'an expression that runs past the line leaves the marker text' => ["*a {\n}* b", 'punctuation:{ | punctuation:}'],
    'an escaped brace stays emphasis' => ['*a \\{b}*', 'constant:*a \\{b}*'],
]);

test('a fence in a blockquote stays code', function () {
    expect(mdx_tokens("> ```js\n> {x}\n> ```\n{y}"))
        ->toBe('operator:>  | punctuation:``` | type:js | operator:>  | punctuation:{ | punctuation:} | operator:>  | punctuation:``` | punctuation:{ | punctuation:}');
});

test('emphasis in markdown without the mdx flag is unchanged', function () {
    expect(tokens('markdown', '*hello {user.name}* **s {x}** _a <b>c</b>_'))->toBe('constant:*hello {user.name}* | type:**s {x}** | constant:_a <b>c</b>_');
});

test('fenced code stays code, whatever it contains', function (string $code, string $expected) {
    expect(mdx_tokens($code))->toBe($expected);
})->with([
    'a fence without a language' => ["```\n<Chart />\n{x}\nimport a from 'b'\n```", "punctuation:``` | string:<Chart />\n{x}\nimport a from 'b'\n | punctuation:```"],
    'a fence in a language' => ["~~~js\n{x}\n~~~", 'punctuation:~~~ | type:js | punctuation:{ | punctuation:} | punctuation:~~~'],
    'inline code' => ['`<Chart />` and `{x}`', 'string:`<Chart />` | string:`{x}`'],
    'a fence inside a tag' => [
        "<Tabs>\n  ```\n  {x}\n  ```\n</Tabs>",
        "punctuation:< | tag:Tabs | punctuation:> | punctuation:``` | string:  {x}\n | punctuation:``` | punctuation:</ | tag:Tabs | punctuation:>",
    ],
]);

test('what MDX does not colour', function (string $code) {
    expect(mdx_tokens($code))->toBe('');
})->with([
    'an HTML comment' => ['<!-- not a comment -->'],
    'an HTML comment over lines' => ["<!--\nnot a comment\n-->"],
    'an autolink' => ['<https://example.com>'],
    'a less-than sign in prose' => ['a < b and 1<2'],
    'a less-than before a word that is no tag' => ['if a <b, then c'],
    'a brace with no closer' => ['a { b'],
    'import inside a paragraph' => ["We need to\nimport this"],
    'import with an indent' => ['  import x'],
    'a word that only starts with import' => ['important things'],
    'a tag that never closes' => ['<Chart data="x"'],
]);

test('an escaped brace is an escape, not an expression', function () {
    expect(mdx_tokens('\\{x} and # \\{y}'))->toBe('string-escape:\\{ | string-escape:\\{')->and(mdx_tokens('# a \\{y}'))->toBe('keyword:# a \\{y}');
});

test('without a registry script is plain text', function () {
    $runs = mdx_runs("import a from 'b'\n\n<A x={1}>{y}</A>", null);

    expect(array_map(static fn (array $run): string => $run[0]->value . ':' . $run[1], $runs))
        ->toContain(
            "plain:import a from 'b'",
            'tag:A',
            'plain:1',
            'plain:y',
        );
});

test('mdx in a fence of mdx is read with its own offsets', function () {
    expect(mdx_tokens("{a}\n```mdx\n<B />\n```\n{c}"))
        ->toBe(
            'punctuation:{ | punctuation:} | punctuation:``` | type:mdx | punctuation:< | tag:B | punctuation:/> | punctuation:``` | punctuation:{ | punctuation:}',
        );
});

test('markdown without the mdx flag is unchanged', function () {
    expect(tokens('markdown', '<https://x.y> {a} <B />'))->toBe('string:<https://x.y>');
});

test('output is lossless and free of empty runs on hostile input', function () {
    $openers = [
        '{',
        '}',
        '<',
        '</',
        '<>',
        '<A',
        '<A ',
        '<A x=',
        '<A x="',
        "<A x='",
        '<A {',
        '/>',
        '>',
        '`',
        '${',
        '"',
        "'",
        '/*',
        'import ',
        'export ',
        '```',
        '# ',
        '> ',
        '- ',
        '[',
        '](',
        '\\',
        "\r",
        "\xC3",
        "\xA9",
    ];
    $inputs = [];
    foreach ($openers as $opener) {
        $inputs[] = $opener;
        $inputs[] = $opener . "\n";
        $inputs[] = str_repeat($opener, 50);
        $inputs[] = str_repeat($opener . "\n", 50);
        $inputs[] = "a {$opener} b {c} <D>{$opener}</D>\n\n";
    }

    foreach ($inputs as $input) {
        $runs = mdx_runs($input, mdx_registry());

        expect(implode('', array_column($runs, 1)))->toBe($input);
        expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
    }
});

test('the sample file is read losslessly', function () {
    $code = (string) file_get_contents(__DIR__ . '/../../examples/sample.mdx');

    expect(implode('', array_column(mdx_runs($code, mdx_registry()), 1)))->toBe($code);
});

test('adversarial input scales linearly', function (string $unit) {
    $lexer = new MarkdownLexer(mdx_registry(), mdx: true);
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
    'open braces on one line' => ['{'],
    'open braces, a line each' => ["{\n"],
    'braces then a quote' => ['{"'],
    'braces then a template' => ['{`'],
    'braces then a comment' => ['{/*'],
    'open tags' => ['<A '],
    'open tags, a line each' => ["<A\n"],
    'tags with an open brace' => ['<A {'],
    'tags with an open quote' => ['<A x="'],
    'tags alternating quotes' => ['<A \'<A "'],
    'closed tags' => ['<A>'],
    'closed expressions' => ['{a}'],
    'tags in link text' => ['[<A '],
    'braces in link text' => ['[{'],
    'headings with braces' => ["# {\n"],
    'headings with tags' => ["# <A \n"],
    'exports' => ["export {\n"],
    'exports after blank lines' => ["export a\n\n"],
    'expressions over lines' => ["{\n}\n"],
    'apostrophes in an expression' => ["{it's "],
    'emphasis openers before braces' => ['*a {'],
    'emphasis openers before tags' => ['*a <A '],
    'emphasis around expressions' => ['*{a}'],
    'strong openers before closed expressions' => ['**a {b} '],
    'quoted fence openers' => ["> ```js\n"],
]);
