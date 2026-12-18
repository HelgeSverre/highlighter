<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\MarkupFlavor;
use HelgeSverre\Highlighter\Grammar\MarkupLexer;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run a component flavor of the markup lexer writes for $code, plain ones
 * included, as [kind, text], with the built-in languages to delegate to.
 *
 * @return list<array{TokenKind, string}>
 */
function component_runs(MarkupFlavor $flavor, string $code): array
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
    new MarkupLexer(new LanguageRegistry(), $flavor)->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ". */
function component_tokens(MarkupFlavor $flavor, string $code): string
{
    $out = [];
    foreach (component_runs($flavor, $code) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

test('vue tokenizes', function (string $code, string $expected) {
    expect(component_tokens(MarkupFlavor::Vue, $code))->toBe($expected);
})->with([
    'an interpolation is JavaScript between punctuation' => [
        '<p>Hi {{ user.name ?? "you" }}!</p>',
        'punctuation:< | tag:p | punctuation:> | punctuation:{{ | punctuation:. | property:name | operator:?? | string:"you" | punctuation:}} | punctuation:< | punctuation:/ | tag:p | punctuation:>',
    ],
    'directive values are JavaScript; directive names and their quotes keep markup colours' => [
        '<li v-for="(item, i) in items" :key="item.id" @click="pick(i)" v-on:keyup.enter="n++">',
        'punctuation:< | tag:li | attr-name:v-for | operator:= | attr-value:" | punctuation:( | punctuation:, | punctuation:) | keyword:in | attr-value:" | attr-name::key | operator:= | attr-value:" | punctuation:. | property:id | attr-value:" | attr-name:@click | operator:= | attr-value:" | function:pick | punctuation:( | punctuation:) | attr-value:" | attr-name:v-on:keyup.enter | operator:= | attr-value:" | operator:++ | attr-value:" | punctuation:>',
    ],
    'slot shorthand, prop shorthand, v-bind and a bare directive value' => [
        "<C #item=\"{ row }\" .size='2' v-bind=\"attrs\" @click=go>",
        "punctuation:< | tag:C | attr-name:#item | operator:= | attr-value:\" | punctuation:{ | punctuation:} | attr-value:\" | attr-name:.size | operator:= | attr-value:' | number:2 | attr-value:' | attr-name:v-bind | operator:= | attr-value:\" | attr-value:\" | attr-name:@click | operator:= | punctuation:>",
    ],
    'a value with a greater-than in it stays one value' => [
        '<p v-if="a > 1" class="x">',
        'punctuation:< | tag:p | attr-name:v-if | operator:= | attr-value:" | operator:> | number:1 | attr-value:" | attr-name:class | operator:= | attr-value:"x" | punctuation:>',
    ],
    'ordinary attributes, single braces and a mustache in an attribute are not script' => [
        '<a title="{{ x }}" v="1" data-v-if="a">{ x } {{ never closed',
        'punctuation:< | tag:a | attr-name:title | operator:= | attr-value:"{{ x }}" | attr-name:v | operator:= | attr-value:"1" | attr-name:data-v-if | operator:= | attr-value:"a" | punctuation:>',
    ],
    'like Vue, the first closer ends an interpolation' => [
        "{{ '}}' }}",
        "punctuation:{{ | string:' | punctuation:}}",
    ],
    'the lang attribute picks the script and style grammar' => [
        '<script setup lang="ts">let n: number</script><style lang="scss">$c: red;</style>',
        'punctuation:< | tag:script | attr-name:setup | attr-name:lang | operator:= | attr-value:"ts" | punctuation:> | keyword:let | property:n | operator:: | type:number | punctuation:< | punctuation:/ | tag:script | punctuation:> | punctuation:< | tag:style | attr-name:lang | operator:= | attr-value:"scss" | punctuation:> | variable:$c | punctuation:: | constant:red | punctuation:; | punctuation:< | punctuation:/ | tag:style | punctuation:>',
    ],
    'an unknown lang falls back to the element default' => [
        '<script lang=coffee>let n: number</script>',
        'punctuation:< | tag:script | attr-name:lang | operator:= | attr-value:coffee | punctuation:> | keyword:let | property:n | operator:: | punctuation:< | punctuation:/ | tag:script | punctuation:>',
    ],
    'braces inside a script are JavaScript, not interpolation' => [
        '<script>const t = "{{ a }}"</script>',
        'punctuation:< | tag:script | punctuation:> | keyword:const | operator:= | string:"{{ a }}" | punctuation:< | punctuation:/ | tag:script | punctuation:>',
    ],
    'with <script lang="ts"> the template expressions are TypeScript' => [
        "<p :title=\"x as string\">{{ n satisfies number }}</p>\n<script setup lang=\"ts\">let a = 1</script>",
        'punctuation:< | tag:p | attr-name::title | operator:= | attr-value:" | keyword:as | type:string | attr-value:" | punctuation:> | punctuation:{{ | keyword:satisfies | type:number | punctuation:}} | punctuation:< | punctuation:/ | tag:p | punctuation:> | punctuation:< | tag:script | attr-name:setup | attr-name:lang | operator:= | attr-value:"ts" | punctuation:> | keyword:let | operator:= | number:1 | punctuation:< | punctuation:/ | tag:script | punctuation:>',
    ],
    'without it they are JavaScript' => [
        '<p>{{ x as string }}</p>',
        'punctuation:< | tag:p | punctuation:> | punctuation:{{ | keyword:as | punctuation:}} | punctuation:< | punctuation:/ | tag:p | punctuation:>',
    ],
]);

test('svelte tokenizes', function (string $code, string $expected) {
    expect(component_tokens(MarkupFlavor::Svelte, $code))->toBe($expected);
})->with([
    'if, else if and else blocks' => [
        '{#if a > 1}x{:else if b}y{:else}z{/if}',
        'punctuation:{ | keyword:#if | operator:> | number:1 | punctuation:} | punctuation:{ | keyword::else | keyword:if | punctuation:} | punctuation:{ | keyword::else | punctuation:} | punctuation:{ | keyword:/if | punctuation:}',
    ],
    'each splits at as; await at then and catch' => [
        '{#each items as { id }, i}{/each}{#await load() then v}{:catch e}{/await}',
        'punctuation:{ | keyword:#each | keyword:as | punctuation:{ | punctuation:} | punctuation:, | punctuation:} | punctuation:{ | keyword:/each | punctuation:} | punctuation:{ | keyword:#await | function:load | punctuation:( | punctuation:) | keyword:then | punctuation:} | punctuation:{ | keyword::catch | punctuation:} | punctuation:{ | keyword:/await | punctuation:}',
    ],
    'special tags' => [
        '{@html post.body}{@const total = 1}',
        'punctuation:{ | keyword:@html | punctuation:. | property:body | punctuation:} | punctuation:{ | keyword:@const | operator:= | number:1 | punctuation:}',
    ],
    'a block tag needs its sigil right after the brace' => [
        '{asap}{ #if }{#}',
        'punctuation:{ | punctuation:} | punctuation:{ | keyword:if | punctuation:} | punctuation:{ | punctuation:}',
    ],
    'directive attributes keep markup colours; their braced values are JavaScript' => [
        '<input bind:value={name} on:click={() => go(1)} class:active>',
        'punctuation:< | tag:input | attr-name:bind:value | operator:= | punctuation:{ | punctuation:} | attr-name:on:click | operator:= | punctuation:{ | punctuation:( | punctuation:) | operator:=> | function:go | punctuation:( | number:1 | punctuation:) | punctuation:} | attr-name:class:active | punctuation:>',
    ],
    'a spread and a quoted value with an expression whose quotes do not end the value' => [
        '<Row {...item} class="a {on ? "x" : "y"} b" id="z">',
        'punctuation:< | tag:Row | punctuation:{ | punctuation:. | punctuation:. | punctuation:. | punctuation:} | attr-name:class | operator:= | attr-value:"a  | punctuation:{ | operator:? | string:"x" | operator:: | string:"y" | punctuation:} | attr-value: b" | attr-name:id | operator:= | attr-value:"z" | punctuation:>',
    ],
    'braces in strings and template literals do not close the expression' => [
        '{a ? "}" : `${b + "}"}}`}<b>',
        'punctuation:{ | operator:? | string:"}" | operator:: | string:` | punctuation:${ | operator:+ | string:"}" | punctuation:} | string:}` | punctuation:} | punctuation:< | tag:b | punctuation:>',
    ],
    'nested braces balance' => [
        '{fn({ a: { b: 1 } })}<i>',
        'punctuation:{ | function:fn | punctuation:( | punctuation:{ | property:a | operator:: | punctuation:{ | property:b | operator:: | number:1 | punctuation:} | punctuation:} | punctuation:) | punctuation:} | punctuation:< | tag:i | punctuation:>',
    ],
    'scripts, styles and comments are not searched for expressions' => [
        '<script lang="ts">const s: string = "{#if a}"</script><style>p { color: red }</style><!-- {#if b} -->',
        'punctuation:< | tag:script | attr-name:lang | operator:= | attr-value:"ts" | punctuation:> | keyword:const | property:s | operator:: | type:string | operator:= | string:"{#if a}" | punctuation:< | punctuation:/ | tag:script | punctuation:> | punctuation:< | tag:style | punctuation:> | tag:p | punctuation:{ | property:color | punctuation:: | constant:red | punctuation:} | punctuation:< | punctuation:/ | tag:style | punctuation:> | comment:<!-- {#if b} -->',
    ],
    'an expression without its closing brace is the rest of the input' => [
        '<p>{a <b>c</b>',
        'punctuation:< | tag:p | punctuation:> | punctuation:{ | operator:< | operator:> | operator:< | operator:/ | operator:>',
    ],
    'with <script lang="ts"> the template expressions are TypeScript' => [
        "<script lang=\"ts\">let n = 1</script>\n<p on:click={() => go(n as number)}>{n as number}</p>",
        'punctuation:< | tag:script | attr-name:lang | operator:= | attr-value:"ts" | punctuation:> | keyword:let | operator:= | number:1 | punctuation:< | punctuation:/ | tag:script | punctuation:> | punctuation:< | tag:p | attr-name:on:click | operator:= | punctuation:{ | punctuation:( | punctuation:) | operator:=> | function:go | punctuation:( | keyword:as | type:number | punctuation:) | punctuation:} | punctuation:> | punctuation:{ | keyword:as | type:number | punctuation:} | punctuation:< | punctuation:/ | tag:p | punctuation:>',
    ],
]);

test('astro tokenizes', function (string $code, string $expected) {
    expect(component_tokens(MarkupFlavor::Astro, $code))->toBe($expected);
})->with([
    'front matter is TypeScript between its fences' => [
        "---\nconst n: number = 1;\n---\n<p>{n}</p>",
        'punctuation:--- | keyword:const | property:n | operator:: | type:number | operator:= | number:1 | punctuation:; | punctuation:--- | punctuation:< | tag:p | punctuation:> | punctuation:{ | punctuation:} | punctuation:< | punctuation:/ | tag:p | punctuation:>',
    ],
    'front matter may follow blank lines and its fences may have trailing spaces' => [
        "\n  \n--- \r\nlet a\n---\t\n<b>",
        'punctuation:--- | keyword:let | punctuation:--- | punctuation:< | tag:b | punctuation:>',
    ],
    'dashes without a closing fence, later in the file or with text after them are not front matter' => [
        "--- x\nlet a\n---\n<b>---\n",
        'punctuation:< | tag:b | punctuation:>',
    ],
    'quoted values are literal; braced values and spreads are expressions' => [
        '<Card href="/{x}" title={t} {...props} />',
        'punctuation:< | tag:Card | attr-name:href | operator:= | attr-value:"/{x}" | attr-name:title | operator:= | punctuation:{ | punctuation:} | punctuation:{ | punctuation:. | punctuation:. | punctuation:. | punctuation:} | punctuation:/ | punctuation:>',
    ],
    'an expression may hold markup, an apostrophe in its text included' => [
        "{ok && <p>it's {n}</p>}<i>",
        'punctuation:{ | operator:&& | punctuation:< | tag:p | punctuation:> | punctuation:{ | punctuation:} | punctuation:</ | tag:p | punctuation:> | punctuation:} | punctuation:< | tag:i | punctuation:>',
    ],
    'scripts are TypeScript by default; lang picks the style grammar' => [
        '<script>let n: number</script><style lang="scss">$c: 1;</style>',
        'punctuation:< | tag:script | punctuation:> | keyword:let | property:n | operator:: | type:number | punctuation:< | punctuation:/ | tag:script | punctuation:> | punctuation:< | tag:style | attr-name:lang | operator:= | attr-value:"scss" | punctuation:> | variable:$c | punctuation:: | number:1 | punctuation:; | punctuation:< | punctuation:/ | tag:style | punctuation:>',
    ],
]);

test('without a registry expressions and front matter are plain text, never lost', function (MarkupFlavor $flavor, string $code) {
    $collector = new class implements Renderer {
        public string $text = '';

        public function open(): void {}

        public function write(TokenKind $kind, string $text): void
        {
            $this->text .= $text;
        }

        public function flush(): string
        {
            return '';
        }
    };
    new MarkupLexer(null, $flavor)->tokenize($code, $collector);

    expect($collector->text)->toBe($code);
})->with([
    'vue' => [MarkupFlavor::Vue, '<p :a="b">{{ c }}</p><script lang="ts">d</script>'],
    'svelte' => [MarkupFlavor::Svelte, '{#if a}<p class="{b}" on:x={c}>{d}</p>{/if}'],
    'astro' => [MarkupFlavor::Astro, "---\nlet a\n---\n<p>{a}</p><script>b</script>"],
]);

test('every byte is emitted exactly once and no run is empty', function (MarkupFlavor $flavor) {
    $openers = [
        '{',
        '}',
        '{{',
        '}}',
        '{#if ',
        '{:else if ',
        '{#each a as ',
        '{#await a then ',
        '{@html ',
        '{/',
        '"',
        "'",
        '`',
        '${',
        '\\',
        '<a b={',
        '<a b="{',
        '<a {',
        '<a :b="',
        '<a @b=',
        '<a v-c=\'',
        '<script lang="',
        '<script lang=ts>',
        '<style lang=',
        '<!--',
        '---',
        "---\n",
        '+++',
    ];
    $inputs = ['', "\n", "\xff\xfe", "{\xff}", "<a b={\xff", "---\n\xff\n---\n", '日本語 {x}', "{a ? 'b' : \"c\"}", '{`a${b`c${d}`}`}'];
    foreach ($openers as $opener) {
        $inputs[] = $opener;
        $inputs[] = $opener . "x\n";
        $inputs[] = str_repeat($opener, 50);
        $inputs[] = str_repeat($opener . "\n", 50);
    }

    foreach ($inputs as $input) {
        $runs = component_runs($flavor, $input);

        expect(implode('', array_column($runs, 1)))->toBe($input);
        expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
    }
})->with([MarkupFlavor::Vue, MarkupFlavor::Svelte, MarkupFlavor::Astro]);

test('adversarial input scales linearly', function (MarkupFlavor $flavor, string $unit) {
    $lexer = new MarkupLexer(new LanguageRegistry(), $flavor);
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
    'vue: unclosed interpolations' => [MarkupFlavor::Vue, '{{'],
    'vue: single braces' => [MarkupFlavor::Vue, '{ '],
    'vue: unclosed directive values' => [MarkupFlavor::Vue, '<a :b="'],
    'vue: closed interpolations' => [MarkupFlavor::Vue, '{{ a }}'],
    'vue: script tags that never close' => [MarkupFlavor::Vue, '<script '],
    'svelte: script tags with a lang that is not ts' => [MarkupFlavor::Svelte, '<script lang=x>'],
    'svelte: unclosed braces' => [MarkupFlavor::Svelte, '{'],
    'svelte: closing braces' => [MarkupFlavor::Svelte, '}'],
    'svelte: closed expressions' => [MarkupFlavor::Svelte, '{a}'],
    'svelte: each blocks without as' => [MarkupFlavor::Svelte, '{#each a b}'],
    'svelte: unclosed quoted expressions' => [MarkupFlavor::Svelte, '<a b="{'],
    'svelte: quotes in an expression' => [MarkupFlavor::Svelte, '{"'],
    'svelte: template literals' => [MarkupFlavor::Svelte, '{`${'],
    'astro: front matter openers' => [MarkupFlavor::Astro, "---\n"],
    'astro: unclosed attribute expressions' => [MarkupFlavor::Astro, '<a b={'],
    'astro: apostrophes' => [MarkupFlavor::Astro, "{it's}"],
]);
