<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Exception\InvalidRenderOptionsException;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\IndentGuides;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Renderer\SpanRenderer;
use HelgeSverre\Highlighter\Support\Source;
use HelgeSverre\Highlighter\Theme\Themes;
use HelgeSverre\Highlighter\TokenKind as K;

function guides(array $runs, ?RenderOptions $options = null): string
{
    return render(new SpanRenderer(Themes::githubDark(), $options ?? new RenderOptions(indentGuides: true)), $runs);
}

test('the leading whitespace of each line becomes one indent element, and nothing else does', function () {
    expect(guides([
        [K::Keyword, 'if'],
        [K::Plain,   " x:\n    y  z\n\t\tw\nv"],
    ]))
        ->toBe(implode("\n", [
            '<span class="hl-line"><span class="hl-keyword">if</span> x:</span>',
            '<span class="hl-line"><span class="hl-indent">    </span>y  z</span>',
            '<span class="hl-line"><span class="hl-indent">		</span>w</span>',
            '<span class="hl-line">v</span>',
        ]));
});

test('leading whitespace split over several runs still makes one indent element', function () {
    expect(guides([
        [K::Plain,   "a\n  "],
        [K::Plain,   '  '],
        [K::Keyword, 'return'],
    ]))
        ->toBe("<span class=\"hl-line\">a</span>\n<span class=\"hl-line\"><span class=\"hl-indent\">    </span><span class=\"hl-keyword\">return</span></span>");
});

test('the indent of a line inside a multi-line comment or string is split out of the token', function () {
    expect(guides([[K::DocComment, "/**\n     * x\n     */"]]))
        ->toBe(implode("\n", [
            '<span class="hl-line"><span class="hl-doc-comment">/**</span></span>',
            '<span class="hl-line"><span class="hl-indent">     </span><span class="hl-doc-comment">* x</span></span>',
            '<span class="hl-line"><span class="hl-indent">     </span><span class="hl-doc-comment">*/</span></span>',
        ]));
});

test('a line of only whitespace is all indent, and an empty line has none', function () {
    expect(guides([[K::Plain, "a\n    \n\nb"]]))
        ->toBe(
            "<span class=\"hl-line\">a</span>\n<span class=\"hl-line\"><span class=\"hl-indent\">    </span></span>\n<span class=\"hl-line\"></span>\n<span class=\"hl-line\">b</span>",
        );
});

test('indent guides and wrap mode work together: the line indent is still measured', function () {
    expect(guides([[K::Plain, "a\n    b"]], new RenderOptions(wrap: true, indentGuides: true)))
        ->toBe("<span class=\"hl-line\">a</span>\n<span class=\"hl-line\" style=\"--hl-line-indent:4ch\"><span class=\"hl-indent\">    </span>b</span>");
});

test('block() sets the detected indent unit on the block, and the tab size when given one', function () {
    $highlighter = new Highlighter();

    expect($highlighter->block("{\n  \"a\": 1\n}", 'json', new RenderOptions(indentGuides: true)))
        ->toStartWith('<pre class="hl-block hl-scroll" data-lang="json" style="--hl-indent-unit:2">')
        ->and($highlighter->block("{\n\t\"a\": 1\n}", 'json', new RenderOptions(indentGuides: true, tabSize: 4)))
        ->toStartWith('<pre class="hl-block hl-scroll" data-lang="json" style="--hl-scroll-tab-size:4;--hl-indent-unit:var(--hl-scroll-tab-size)">')
        ->and($highlighter->block(str_repeat("x\n", 1200), 'json', new RenderOptions(lineNumbers: true, indentGuides: true, title: 'T')))
        ->toStartWith('<figure class="hl-block" data-lang="json" style="--hl-gutter-width:4ch;--hl-indent-unit:4"><figcaption')
        ->and($highlighter->block('x', 'json', new RenderOptions(tabSize: 2)))
        ->toStartWith('<pre class="hl-block hl-scroll" data-lang="json" style="--hl-scroll-tab-size:2">');
});

test('the indent unit is the most frequent step deeper, the way editors guess it', function (string $code, string $unit) {
    expect(IndentGuides::unit($code))->toBe($unit);
})->with([
    'two spaces' => ["a\n  b\n    c\n  d\ne", '2'],
    'four spaces' => ["a\n    b\n        c\n    d", '4'],
    'three spaces' => ["a\n   b\n      c", '3'],
    'aligned continuation lines lose to the real steps' => ["a\n    b\n          c\n    d\n        e\n    f\n        g", '4'],
    'doc comment stars are skipped' => ["class A\n{\n    /**\n     * x\n     */\n    f\n}", '4'],
    'tabs' => ["a\n\tb\n\t\tc", 'var(--hl-scroll-tab-size)'],
    'mostly tabs' => ["a\n\tb\n\t\tc\n  d", 'var(--hl-scroll-tab-size)'],
    'mostly spaces' => ["a\n  b\n  c\n\td", '2'],
    'a tie goes to the smaller step' => ["a\n  b\nc\n    d", '2'],
    'blank lines do not break a step' => ["a\n\n    b\n\n        c", '4'],
    'steps wider than 8 are alignment' => ["a\n            b", '4'],
    'no indentation' => ["a\nb", '4'],
    'empty' => ['', '4'],
]);

test('the tab unit follows the theme prefix', function () {
    expect(IndentGuides::unit("a\n\tb", 'x-'))->toBe('var(--x-scroll-tab-size)');
});

test('tabSize must be 1 to 16', function (int $size) {
    expect(fn () => new RenderOptions(tabSize: $size))->toThrow(InvalidRenderOptionsException::class, 'tabSize must be 1 to 16');
})->with([0, 17]);

test('off by default: no option, and no other option, adds an indent element or unit', function () {
    $source = samples()['php'];
    $highlighter = new Highlighter();

    expect($highlighter->block($source, 'php', new RenderOptions(lineNumbers: true, wrap: true, bracketPairs: true)))
        ->not->toContain('indent"')
        ->not->toContain('indent-unit')->and($highlighter->block($source, 'php'))
        ->not->toContain('indent');
});

test('the text content stays the source, in every language sample', function (string $language) {
    $source = samples()[$language];
    $html = new Highlighter()->block($source, $language, new RenderOptions(lineNumbers: true, collapse: ['2-5'], indentGuides: true, bracketPairs: true));
    preg_match('#<code class="hl-code">(.*)</code>#s', $html, $match);

    expect(html_entity_decode(strip_tags($match[1]), ENT_QUOTES | ENT_HTML5))->toBe(Source::normalize($source));
})->with(fn () => array_keys(samples()));

test('the stylesheet draws one guide per indent unit from custom properties', function () {
    expect(Themes::classic()->css)
        ->toContain(
            "\n.hl-indent{display:inline-block;white-space:pre;text-indent:0;background:linear-gradient(to right,var(--hl-indent-guide-color) var(--hl-indent-guide-width),transparent 0) 0 0/calc(var(--hl-indent-unit)*1ch) 100% repeat-x}\n",
        )
        ->toContain(';--hl-indent-unit:4;--hl-indent-guide-color:color-mix(in srgb,var(--hl-block-color) 15%,var(--hl-block-background));--hl-indent-guide-width:1px}');
});

test('a deeply indented flood stays linear', function () {
    $time = static function (string $code): float {
        $start = hrtime(true);
        guides([[K::Plain, $code]]);

        return (float) (hrtime(true) - $start);
    };
    $line = str_repeat(' ', 200) . "x\n";
    $small = str_repeat($line, (int) (8_192 / strlen($line)));
    $large = str_repeat($line, (int) (32_768 / strlen($line)));
    $time($small);

    expect($time($large) / max(1.0, $time($small)))
        ->toBeLessThan(10)
        ->and(IndentGuides::unit(str_repeat("\t", 30_000)))
        ->toBe('4');
});
