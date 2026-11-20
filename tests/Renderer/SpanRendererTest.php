<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Renderer\SpanRenderer;
use HelgeSverre\Highlighter\Theme\Style;
use HelgeSverre\Highlighter\Theme\Themes;
use HelgeSverre\Highlighter\TokenKind as K;

const RUNS = [
    [K::Keyword,     'if'],
    [K::Plain,       ' x<y> & "z" '],
    [K::Punctuation, '('],
    [K::String,      "'s'"],
    [K::String,      '"t"'],
    [K::Punctuation, ')'],
];

test('without a theme every kind keeps its span and text is escaped exactly once', function () {
    expect(render(new SpanRenderer(), RUNS))
        ->toBe(
            '<span class="hl-keyword">if</span> x&lt;y&gt; &amp; &quot;z&quot; <span class="hl-punctuation">(</span><span class="hl-string">&#039;s&#039;&quot;t&quot;</span><span class="hl-punctuation">)</span>',
        );
});

test('with a theme, kinds it styles like plain text are emitted bare and adjacent runs merge', function () {
    // github-dark colors punctuation like plain text.
    expect(render(new SpanRenderer(Themes::githubDark()), RUNS))
        ->toBe(
            '<span class="hl-keyword">if</span> x&lt;y&gt; &amp; &quot;z&quot; (<span class="hl-string">&#039;s&#039;&quot;t&quot;</span>)',
        );
});

test('a kind the theme does style keeps its span', function () {
    $theme = Themes::githubDark()->withStyle(K::Punctuation, new Style('#ff0000'));

    expect(render(new SpanRenderer($theme), [[K::Punctuation, '('], [K::Plain, 'x']]))->toBe('<span class="hl-punctuation">(</span>x');
});

test('the class prefix comes from the theme', function () {
    $theme = Themes::classic()->withClassPrefix('code-');

    expect(render(new SpanRenderer($theme, new RenderOptions()), [[K::Keyword, 'if']]))->toBe('<span class="code-line"><span class="code-keyword">if</span></span>');
});

test('a renderer is reusable: flush resets it, and so does open', function () {
    $renderer = new SpanRenderer(null, new RenderOptions(lineNumbers: true));
    $first = render($renderer, RUNS);

    $renderer->write(K::Keyword, 'stale');
    $renderer->write(K::Plain, "\n");

    expect(render($renderer, RUNS))->toBe($first)->and($renderer->flush())->toBe('');
});

test('invalid UTF-8 is substituted, never dropped', function () {
    expect(render(new SpanRenderer(), [[K::String, "a\xFFb"]]))->toBe("<span class=\"hl-string\">a\u{FFFD}b</span>");
});

test('line mode wraps each line, keeps real newlines and blank lines, and splits multi-line tokens', function () {
    $html = render(new SpanRenderer(null, new RenderOptions(lineNumbers: true, firstLine: 9)), [
        [K::Keyword, 'a'],
        [K::Plain,   "\n\n"],
        [K::Comment, "/* one\ntwo */"],
        [K::Plain,   ' <'],
    ]);

    expect($html)
        ->toBe(implode("\n", [
            '<span class="hl-line" data-line="9"><span class="hl-keyword">a</span></span>',
            '<span class="hl-line" data-line="10"></span>',
            '<span class="hl-line" data-line="11"><span class="hl-comment">/* one</span></span>',
            '<span class="hl-line" data-line="12"><span class="hl-comment">two */</span> &lt;</span>',
        ]))
        ->and(html_entity_decode(strip_tags($html)))
        ->toBe("a\n\n/* one\ntwo */ <");
});

test('line mode: highlight, diff and focus map to per-line classes', function () {
    $options = new RenderOptions(highlight: [1], add: ['2'], remove: [3], focus: [1]);

    expect(render(new SpanRenderer(null, $options), [[
        K::Plain,
        "a\nb\nc\nd",
    ]]))->toBe(implode("\n", [
        '<span class="hl-line hl-highlight hl-focus">a</span>',
        '<span class="hl-line hl-add hl-dim">b</span>',
        '<span class="hl-line hl-del hl-dim">c</span>',
        '<span class="hl-line hl-dim">d</span>',
    ]));
});

test('line mode: no gutter attribute without lineNumbers, and empty input renders nothing', function () {
    expect(render(new SpanRenderer(null, new RenderOptions()), [[K::Plain, 'a']]))
        ->toBe('<span class="hl-line">a</span>')
        ->and(render(new SpanRenderer(null, new RenderOptions()), []))
        ->toBe('');
});

test('line mode merges adjacent runs within a line, and open() discards a pending run', function () {
    $renderer = new SpanRenderer(null, new RenderOptions());
    $renderer->open();
    $renderer->write(K::Keyword, 'stale');
    $renderer->open();
    $renderer->write(K::String, "'a'");
    $renderer->write(K::String, "'b'\n'c'");

    expect($renderer->flush())
        ->toBe(
            "<span class=\"hl-line\"><span class=\"hl-string\">&#039;a&#039;&#039;b&#039;</span></span>\n<span class=\"hl-line\"><span class=\"hl-string\">&#039;c&#039;</span></span>",
        );
});

test('render options reject line numbers that cannot exist', function (Closure $build, string $message) {
    expect($build)->toThrow(HelgeSverre\Highlighter\Exception\InvalidRenderOptionsException::class, $message);
})->with([
    'first line zero' => [fn () => new RenderOptions(firstLine: 0), 'firstLine must be 1 or greater, got 0.'],
    'negative entry' => [fn () => new RenderOptions(highlight: [-1]), "'highlight' takes line numbers"],
    'non-numeric entry' => [fn () => new RenderOptions(add: ['x']), "'add' takes line numbers (positive whole numbers), got string 'x'."],
    'fractional entry' => [fn () => new RenderOptions(remove: ['2.7']), "'remove' takes line numbers"],
    'null entry' => [fn () => new RenderOptions(focus: [null]), "'focus' takes line numbers (positive whole numbers), got null."],
]);

test('a trailing newline fed straight to a line-mode renderer adds no empty last line', function () {
    expect(render(new SpanRenderer(null, new RenderOptions()), [[K::Plain, "a\n"]]))->toBe('<span class="hl-line">a</span>');
});
