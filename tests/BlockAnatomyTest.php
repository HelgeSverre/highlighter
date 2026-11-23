<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\AnsiRenderer;
use HelgeSverre\Highlighter\Renderer\ColorDepth;
use HelgeSverre\Highlighter\Renderer\JsonRenderer;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Support\Source;
use HelgeSverre\Highlighter\Theme\Themes;

/** The text content of a block's code element, as a browser would compute it. */
function code_text(string $block): string
{
    preg_match('#<code class="[^"]*code">(.*)</code>#s', $block, $match);

    return html_entity_decode(strip_tags($match[1] ?? ''), ENT_QUOTES | ENT_HTML5);
}

test('without a header the pre is both the block and the scroll area', function () {
    expect(new Highlighter()->block('1', 'json'))
        ->toBe('<pre class="hl-block hl-scroll" data-lang="json"><code class="hl-code"><span class="hl-number">1</span></code></pre>')
        ->and(new Highlighter()->block('1', 'json', new RenderOptions()))
        ->toBe('<pre class="hl-block hl-scroll" data-lang="json"><code class="hl-code"><span class="hl-line"><span class="hl-number">1</span></span></code></pre>');
});

test('a header makes the block a figure whose figcaption is the header, in title, file name, badge, toolbar order', function () {
    $block = new Highlighter()->block('1', 'json', new RenderOptions(title: 'Config', fileName: 'app.json', languageBadge: true, copyButton: true));

    expect($block)->toBe(
        '<figure class="hl-block" data-lang="json">'
        . '<figcaption class="hl-header">'
        . '<span class="hl-title">Config</span>'
        . '<span class="hl-file-name">app.json</span>'
        . '<span class="hl-language-badge">json</span>'
        . '<div class="hl-toolbar"><button type="button" class="hl-copy-button" hidden>Copy</button></div>'
        . '</figcaption>'
        . '<pre class="hl-scroll"><code class="hl-code"><span class="hl-line"><span class="hl-number">1</span></span></code></pre>'
        . '</figure>',
    );
});

test('each header option alone creates the header with only its own part', function (RenderOptions $options, string $header) {
    expect(new Highlighter()->block('x', 'js', $options))
        ->toBe(
            '<figure class="hl-block" data-lang="js"><figcaption class="hl-header">'
            . $header
            . '</figcaption><pre class="hl-scroll"><code class="hl-code"><span class="hl-line">x</span></code></pre></figure>',
        );
})->with([
    'title' => [new RenderOptions(title: 'T'), '<span class="hl-title">T</span>'],
    'file name' => [new RenderOptions(fileName: 'a.js'), '<span class="hl-file-name">a.js</span>'],
    'language badge' => [new RenderOptions(languageBadge: true), '<span class="hl-language-badge">js</span>'],
    'language badge text' => [new RenderOptions(languageBadge: 'JavaScript'), '<span class="hl-language-badge">JavaScript</span>'],
    'copy button' => [new RenderOptions(copyButton: true), '<div class="hl-toolbar"><button type="button" class="hl-copy-button" hidden>Copy</button></div>'],
    'copy button label' => [
        new RenderOptions(copyButton: true, copyLabel: 'Kopier'),
        '<div class="hl-toolbar"><button type="button" class="hl-copy-button" hidden>Kopier</button></div>',
    ],
]);

test('the language badge shows the canonical id, whatever alias the block was asked for', function () {
    expect(new Highlighter()->block('x', 'JavaScript', new RenderOptions(languageBadge: true)))->toContain('<span class="hl-language-badge">js</span>');
});

test('options that leave the header out keep the pre as the block', function () {
    expect(new Highlighter()->block('x', 'js', new RenderOptions(languageBadge: false, copyButton: false, copyLabel: 'Kopier')))->toStartWith('<pre class="hl-block hl-scroll"');
});

test('every text in the header is escaped', function () {
    $block = new Highlighter()->block('x', 'js', new RenderOptions(title: '<b>"T"</b>', fileName: "a&b'.js", languageBadge: '<i>', copyButton: true, copyLabel: '<script>'));

    expect($block)
        ->toContain('<span class="hl-title">&lt;b&gt;&quot;T&quot;&lt;/b&gt;</span>')
        ->toContain('<span class="hl-file-name">a&amp;b&#039;.js</span>')
        ->toContain('<span class="hl-language-badge">&lt;i&gt;</span>')
        ->toContain('hidden>&lt;script&gt;</button>')
        ->not->toContain('<b>')
        ->not->toContain('<script>');
});

test('wrap mode marks the scroll area, with or without a header', function () {
    $highlighter = new Highlighter();

    expect($highlighter->block('x', 'js', new RenderOptions(wrap: true)))
        ->toStartWith('<pre class="hl-block hl-scroll hl-wrap" data-lang="js"><code class="hl-code">')
        ->and($highlighter->block('x', 'js', new RenderOptions(wrap: true, title: 'T')))
        ->toContain('</figcaption><pre class="hl-scroll hl-wrap"><code class="hl-code">');
});

test('the widened gutter goes on the block, so a figure carries it to the scroll area', function () {
    $code = str_repeat("x\n", 1200);
    $highlighter = new Highlighter();

    expect($highlighter->block($code, 'json', new RenderOptions(lineNumbers: true, title: 'T')))
        ->toStartWith('<figure class="hl-block" data-lang="json" style="--hl-gutter-width:4ch"><figcaption class="hl-header">')
        ->and($highlighter->block($code, 'json', new RenderOptions(lineNumbers: true, wrap: true)))
        ->toStartWith('<pre class="hl-block hl-scroll hl-wrap" data-lang="json" style="--hl-gutter-width:4ch">')
        // Collapsible ranges keep one newline per line boundary, so the count holds.
        ->and($highlighter->block("a\nb\nc", 'json', new RenderOptions(lineNumbers: true, firstLine: 9_998, collapse: ['9999-10000'])))
        ->toStartWith('<pre class="hl-block hl-scroll" data-lang="json" style="--hl-gutter-width:5ch">');
});

test('every part at once, pinned', function () {
    $options = new RenderOptions(
        lineNumbers: true,
        firstLine: 3,
        highlight: [4],
        add: [7],
        remove: [6],
        focus: [4, 7],
        collapse: ['5-6'],
        lineAnchors: 'cfg-L',
        wrap: true,
        title: 'Config',
        fileName: 'app.json',
        languageBadge: true,
        copyButton: true,
    );

    expect(new Highlighter()->block("[\n1,\n2,\n3,\n4]", 'json', $options))
        ->toBe(implode('', [
            '<figure class="hl-block" data-lang="json">',
            '<figcaption class="hl-header"><span class="hl-title">Config</span><span class="hl-file-name">app.json</span><span class="hl-language-badge">json</span>',
            '<div class="hl-toolbar"><button type="button" class="hl-copy-button" hidden>Copy</button></div></figcaption>',
            '<pre class="hl-scroll hl-wrap"><code class="hl-code">',
            "<span class=\"hl-line hl-dimmed\" id=\"cfg-L3\" data-line=\"3\">[</span>\n",
            "<span class=\"hl-line hl-highlighted hl-focused\" id=\"cfg-L4\" data-line=\"4\"><span class=\"hl-number\">1</span>,</span>\n",
            '<details class="hl-collapsible"><summary class="hl-collapsible-summary" data-line-count="2"></summary>',
            "<span class=\"hl-line hl-dimmed\" id=\"cfg-L5\" data-line=\"5\"><span class=\"hl-number\">2</span>,</span>\n",
            "<span class=\"hl-line hl-removed hl-dimmed\" id=\"cfg-L6\" data-line=\"6\"><span class=\"hl-number\">3</span>,</span>\n</details>",
            '<span class="hl-line hl-added hl-focused" id="cfg-L7" data-line="7"><span class="hl-number">4</span>]</span>',
            '</code></pre></figure>',
        ]));
});

test('the code element\'s text content is the source, whatever the options, so a copy button can copy it', function (?RenderOptions $options) {
    $source = samples()['php'];

    expect(code_text(new Highlighter()->block($source, 'php', $options)))->toBe(Source::normalize($source));
})->with([
    'flat' => [null],
    'line mode' => [new RenderOptions()],
    'everything' => [new RenderOptions(
        lineNumbers: true,
        highlight: [1, 2],
        focus: [3],
        collapse: ['2-4', [6, 9], '12-400'],
        lineAnchors: 'L',
        wrap: true,
        title: 'T',
        copyButton: true,
    )],
]);

test('a block with a header and no code still closes every element', function () {
    expect(new Highlighter()->block('', 'php', new RenderOptions(title: 'Empty', collapse: ['1-2'])))
        ->toBe(
            '<figure class="hl-block" data-lang="php"><figcaption class="hl-header"><span class="hl-title">Empty</span></figcaption><pre class="hl-scroll"><code class="hl-code"></code></pre></figure>',
        );
});

test('a custom class prefix reaches every part of the block', function () {
    $block = new Highlighter(theme: Themes::classic()->withClassPrefix('x-'))->block("a\nb", 'js', new RenderOptions(
        lineNumbers: true,
        collapse: ['2-2'],
        wrap: true,
        title: 'T',
        fileName: 'f',
        languageBadge: true,
        copyButton: true,
    ));

    preg_match_all('/class="([^"]+)"/', $block, $matches);
    $classes = explode(' ', implode(' ', $matches[1]));

    expect($classes)
        ->toBe([
            'x-block',
            'x-header',
            'x-title',
            'x-file-name',
            'x-language-badge',
            'x-toolbar',
            'x-copy-button',
            'x-scroll',
            'x-wrap',
            'x-code',
            'x-line',
            'x-collapsible',
            'x-collapsible-summary',
            'x-line',
        ])
        ->and($block)
        ->not->toContain('hl-');
});

test('the ANSI and JSON renderers know nothing of the block: they render tokens, and block() stays HTML', function () {
    $ansi = new Highlighter(defaultRenderer: new AnsiRenderer(Themes::githubDark(), ColorDepth::NoColor));
    $json = new Highlighter(defaultRenderer: new JsonRenderer(0));
    $options = new RenderOptions(lineNumbers: true, collapse: ['1-1'], wrap: true, title: 'T', copyButton: true);

    expect($ansi->highlight("[1,\n2]", 'json'))
        ->toBe("[1,\n2]")
        ->and($json->highlight('[1]', 'json'))
        ->toBe('[{"kind":"punctuation","text":"["},{"kind":"number","text":"1"},{"kind":"punctuation","text":"]"}]')
        ->and($ansi->block('[1]', 'json', $options))
        ->toBe($json->block('[1]', 'json', $options))
        ->toStartWith('<figure class="hl-block" data-lang="json"><figcaption class="hl-header">')
        ->and(Highlighter::forTerminal()->block('1', 'json', $options))
        ->toBe(new Highlighter()->block('1', 'json', $options));
});
