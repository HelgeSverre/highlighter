<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Exception\InvalidImageOptionsException;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\ImageOptions;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Renderer\SvgRenderer;
use HelgeSverre\Highlighter\Theme\Style;
use HelgeSverre\Highlighter\Theme\Themes;
use HelgeSverre\Highlighter\TokenKind as K;

/** A renderer on a grid of 10px cells and 20px lines with no padding, so positions read as columns. */
function svg_grid(?RenderOptions $options = null, ?string $title = null): SvgRenderer
{
    return new SvgRenderer(Themes::classic(), $options, new ImageOptions(fontSize: 10, lineHeight: 2, charWidth: 1, padding: 0, windowTitle: $title));
}

/** Each tspan of the output as "x:text". */
function svg_spans(string $svg): string
{
    preg_match_all('/<tspan x="([^"]+)"[^>]*>([^<]*)<\/tspan>/', $svg, $matches, PREG_SET_ORDER);

    return implode(' | ', array_map(static fn (array $match): string => $match[1] . ':' . html_entity_decode($match[2], ENT_XML1 | ENT_QUOTES, 'UTF-8'), $matches));
}

function svg_is_well_formed(string $svg): bool
{
    $document = new DOMDocument();

    return $document->loadXML($svg, LIBXML_NONET) && $document->documentElement?->namespaceURI === 'http://www.w3.org/2000/svg';
}

test('a small snippet renders to exactly this document', function () {
    $svg = render(new SvgRenderer(Themes::classic()), [
        [K::Keyword,  'if'],
        [K::Plain,    ' ('],
        [K::Variable, '$a'],
        [K::Plain,    ") {\n    "],
        [K::Comment,  '// ok'],
        [K::Plain,    "\n}\n"],
    ]);

    expect($svg)->toBe(<<<'SVG'
        <svg xmlns="http://www.w3.org/2000/svg" width="108" height="95" viewBox="0 0 108 95">
        <rect width="108" height="95" fill="#fffdf7"/>
        <g font-family="ui-monospace, SFMono-Regular, Menlo, Consolas, 'Liberation Mono', 'DejaVu Sans Mono', monospace" font-size="14" fill="#000000" xml:space="preserve" style="font-variant-ligatures:none">
        <text y="30.7"><tspan x="16" fill="#0000ff">if</tspan><tspan x="41.2">(</tspan><tspan x="49.6" fill="#001080">$a</tspan><tspan x="66.4">) {</tspan></text>
        <text y="51.7"><tspan x="49.6" fill="#008000" font-style="italic">// ok</tspan></text>
        <text y="72.7"><tspan x="16">}</tspan></text>
        </g>
        </svg>

        SVG);
});

test('the same input gives the same bytes, and flush resets the renderer for reuse', function () {
    $renderer = svg_grid(new RenderOptions(lineNumbers: true));
    $runs = [[K::Keyword, 'fn'], [K::Plain, " x\n\ty"]];

    $first = render($renderer, $runs);

    expect(render($renderer, $runs))->toBe($first);

    $renderer->write(K::Plain, 'leftover');
    $renderer->flush();

    expect(render($renderer, $runs))->toBe($first);
});

test('text, title and font family are XML-escaped', function () {
    $renderer = new SvgRenderer(Themes::classic(), null, new ImageOptions(windowTitle: '<b> & "x"'), fontFamily: 'My "Mono" & <Co>');
    $svg = render($renderer, [
        [K::String, '"<a href=\'x\'>&amp;</a>"'],
        [K::Plain,  ' ]]> <!-- -->'],
    ]);

    expect(svg_is_well_formed($svg))
        ->toBeTrue()
        ->and($svg)
        ->toContain('font-family="My &quot;Mono&quot; &amp; &lt;Co&gt;"')
        ->toContain('>&lt;b&gt; &amp; &quot;x&quot;</text>')
        ->toContain('>&quot;&lt;a href=\'x\'&gt;&amp;amp;&lt;/a&gt;&quot;</tspan>')
        ->toContain('>]]&gt; &lt;!-- --&gt;</tspan>');
});

test('control bytes, invalid UTF-8, noncharacters and bidi overrides become visible characters, never invalid XML', function () {
    $svg = render(svg_grid(), [[K::Plain, "a\x00b\e[1m\x7f \xFF\xFE c\u{FFFF} \u{202E}evil\u{2066}"]]);

    expect(svg_is_well_formed($svg))
        ->toBeTrue()
        ->and(svg_spans($svg))
        ->toBe("0:a\u{2400}b\u{241B}[1m\u{2421} \u{FFFD}\u{FFFD} c\u{FFFD} \u{FFFD}evil\u{FFFD}");
});

test('tabs advance to the next tab stop and restart positioning there', function () {
    $svg = render(svg_grid(), [[K::Plain, "a\tb\n\tc\n  \td\nab\t\tz"]]);

    expect(svg_spans($svg))->toBe('0:a | 40:b | 40:c | 40:d | 0:ab | 80:z');
});

test('tab width is an option', function () {
    $renderer = new SvgRenderer(Themes::classic(), null, new ImageOptions(fontSize: 10, charWidth: 1, padding: 0, tabWidth: 8));

    expect(svg_spans(render($renderer, [[K::Plain, "a\tb"]])))->toBe('0:a | 80:b');
});

test('wide characters take two cells and get their own position, combining marks take none', function () {
    // e + U+0301 is one cell; 中 and 😀 are two; the family emoji is joined by ZWJs into one wide cell.
    $svg = render(svg_grid(), [[K::Plain, "e\u{0301}x中y😀z\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}!"]]);

    expect(svg_spans($svg))->toBe("0:e\u{0301}x | 20:中 | 40:y | 50:😀 | 70:z | 80:\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467} | 100:!");
});

test('the canvas is as wide as the widest line in cells, counting wide characters twice', function () {
    $svg = render(svg_grid(), [[K::Plain, "ab\n中文字\nabcd"]]);

    expect($svg)->toStartWith('<svg xmlns="http://www.w3.org/2000/svg" width="60" height="60" viewBox="0 0 60 60">');
});

test('spaces at the edges of a run become position, and runs that look alike are merged', function () {
    // Plain and punctuation look the same in classic; keyword does not.
    $svg = render(svg_grid(), [[K::Plain, '  a'], [K::Punctuation, '('], [K::Plain, 'b  '], [K::Keyword, 'if'], [K::Plain, '   ']]);

    expect(svg_spans($svg))->toBe('20:a(b | 70:if');
});

test('lines with no visible text emit no text element, and empty input is one empty line', function () {
    $blank = render(svg_grid(), [[K::Plain, "a\n   \n\nb"]]);
    $empty = render(svg_grid(), []);

    expect(substr_count($blank, '<text '))
        ->toBe(2)
        ->and($blank)
        ->toContain('height="80"')
        ->and($empty)
        ->toStartWith('<svg xmlns="http://www.w3.org/2000/svg" width="0" height="20"')
        ->not->toContain('<text');
});

test('a trailing newline does not add a line, and carriage returns are dropped', function () {
    expect(render(svg_grid(), [[K::Plain, "a\r\nb\r\n"]]))
        ->toContain('height="40"')
        ->and(svg_spans(render(svg_grid(), [[K::Plain, "a\r\nb\r\n"]])))
        ->toBe('0:a | 0:b');
});

test('line numbers are right-aligned in a gutter sized for the last number, counted from the first line', function () {
    $svg = render(svg_grid(new RenderOptions(lineNumbers: true, firstLine: 9)), [[K::Plain, "a\nb"]]);

    // Two digits plus two cells of gap: the code starts at column 4.
    expect($svg)
        ->toContain('<g font-family="')
        ->toContain('fill="#666563" text-anchor="end">' . "\n" . '<text x="20" y="13">9</text>' . "\n" . '<text x="20" y="33">10</text>')
        ->and(svg_spans($svg))
        ->toBe('40:a | 40:b');
});

test('highlighted, added and removed lines get full-width bands; a removal wins over an addition', function () {
    $svg = render(svg_grid(new RenderOptions(highlight: [1], add: [2, 3], remove: [3])), [[K::Plain, "a\nb\nc\nd"]]);

    expect($svg)
        ->toContain('<rect y="0" width="10" height="20" fill="#7f7f7f" fill-opacity="0.14"/>')
        ->toContain('<rect y="20" width="10" height="20" fill="#2ea043" fill-opacity="0.15"/>')
        ->toContain('<rect y="40" width="10" height="20" fill="#f85149" fill-opacity="0.13"/>')
        ->and(substr_count($svg, '<rect '))
        ->toBe(4);
});

test('lines outside the focus are dimmed, gutter numbers included', function () {
    $svg = render(svg_grid(new RenderOptions(lineNumbers: true, focus: [2])), [[K::Plain, "a\nb\nc"]]);

    expect($svg)
        ->toContain('<text y="13" opacity="0.45"><tspan x="30">a</tspan></text>')
        ->toContain('<text y="33"><tspan x="30">b</tspan></text>')
        ->toContain('<text x="10" y="53" opacity="0.45">3</text>');
});

test('a window title bar draws three dots and the title, pushes the code down and rounds the corners', function () {
    $svg = render(svg_grid(null, 'main.php'), [[K::Plain, 'abcdefghij']]);

    // The bar is 18/7 font sizes high; the dots sit on its centre line.
    expect($svg)
        ->toContain('<svg xmlns="http://www.w3.org/2000/svg" width="100" height="46" viewBox="0 0 100 46">')
        ->toContain('<rect width="100" height="46" rx="8" fill="#fffdf7"/>')
        ->toContain('<circle cx="4.29" cy="12.86" r="4.29" fill="#ff5f57"/>')
        ->toContain('<circle cx="18.57" cy="12.86" r="4.29" fill="#febc2e"/>')
        ->toContain('<circle cx="32.86" cy="12.86" r="4.29" fill="#28c840"/>')
        ->toContain('text-anchor="middle">main.php</text>')
        ->toContain('<text y="38.71">');
});

test('an empty title draws the bar without a title; the radius is an option', function () {
    $renderer = new SvgRenderer(Themes::classic(), null, new ImageOptions(windowTitle: '', radius: 3));
    $svg = render($renderer, [[K::Plain, 'x']]);

    expect($svg)
        ->toContain('rx="3"')
        ->toContain('<circle ')
        ->not->toContain('text-anchor="middle"');
});

test('font family, size and line height are options', function () {
    $renderer = new SvgRenderer(Themes::classic(), null, new ImageOptions(fontSize: 20, lineHeight: 1, charWidth: 0.5, padding: 2), fontFamily: 'Iosevka');
    $svg = render($renderer, [[K::Plain, "ab\ncd"]]);

    expect($svg)
        ->toContain('width="24" height="44"')
        ->toContain('<g font-family="Iosevka" font-size="20"')
        ->toContain('<text y="18"><tspan x="2">ab</tspan></text>')
        ->toContain('<text y="38"><tspan x="2">cd</tspan></text>');
});

test('colors with alpha become an opaque fill plus fill-opacity, and weight and slant are reset against plain', function () {
    $theme = Themes::classic()
        ->withStyle(K::Plain, new Style('#11223380', bold: true, italic: true))
        ->withStyle(K::Keyword, new Style('#00f', italic: true))
        ->withStyle(K::Comment, new Style('#11223380'));
    $svg = render(new SvgRenderer($theme), [[K::Keyword, 'if'], [K::Plain, ' '], [K::Comment, '#']]);

    expect($svg)
        ->toContain('fill="#112233" fill-opacity="0.5" font-weight="bold" font-style="italic" xml:space')
        ->toContain('<tspan x="16" fill="#0000ff" fill-opacity="1" font-weight="normal">if</tspan>')
        ->toContain('<tspan x="41.2" font-weight="normal" font-style="normal">#</tspan>');
});

test('a dark palette renders on its own background', function () {
    expect(render(new SvgRenderer(Themes::githubDark()), [[K::Keyword, 'fn']]))
        ->toContain('fill="#0d1117"/>')
        ->toContain('<tspan x="16" fill="#ff7b72">fn</tspan>');
});

test('the highlighter drives it like any renderer', function () {
    $svg = new Highlighter()->highlight("<?php\necho 1;\n", 'php', new SvgRenderer(Themes::githubLight()));

    expect(svg_is_well_formed($svg))->toBeTrue()->and(svg_spans($svg))->toContain('echo');
});

test('impossible sizes are rejected', function (array $arguments) {
    expect(static fn () => new ImageOptions(...$arguments))->toThrow(InvalidImageOptionsException::class);
})->with([
    'zero font size' => [['fontSize' => 0]],
    'negative line height' => [['lineHeight' => -1]],
    'zero cell width' => [['charWidth' => 0.0]],
    'infinite font size' => [['fontSize' => INF]],
    'tab width 0' => [['tabWidth' => 0]],
    'negative padding' => [['padding' => -1]],
    'negative radius' => [['radius' => -0.5]],
]);

test('hostile input always gives a well-formed document without warnings', function () {
    mt_srand(7);
    $atoms = ["\n", "\t", "\r", ' ', '<', '&', ']]>', "\x00", "\e", "\xFF", "\xC3", "\xE4\xB8", '中', "\u{0301}", "\u{200D}", '😀', "\u{202E}", "\u{FFFE}", 'a'];
    $kinds = K::cases();
    $renderer = svg_grid(new RenderOptions(lineNumbers: true, highlight: [2], focus: [1]), "t\x01<");

    for ($i = 0; $i < 300; $i++) {
        $renderer->open();
        $count = mt_rand(1, 30);
        for ($j = 0; $j < $count; $j++) {
            $renderer->write($kinds[mt_rand(0, count($kinds) - 1)], $atoms[mt_rand(0, count($atoms) - 1)] . (($j % 3) === 0 ? random_bytes(2) : ''));
        }

        expect(svg_is_well_formed($renderer->flush()))->toBeTrue();
    }
});

test('rendering time grows linearly with the input', function () {
    $line = "\$x = foo('中文', 1); // é\t😀\n";
    $time = static function (string $code): float {
        $renderer = new SvgRenderer(Themes::classic());
        $start = hrtime(true);
        $renderer->open();
        $renderer->write(K::Plain, $code);
        $renderer->flush();

        return (float) (hrtime(true) - $start);
    };
    $small = str_repeat($line, (int) (8_192 / strlen($line)));
    $large = str_repeat($line, (int) (32_768 / strlen($line)));
    $time($small);

    expect($time($large) / max(1.0, $time($small)))->toBeLessThan(10);
});

test('a definition and a parameter are filled with their own colours', function () {
    $svg = render(new SvgRenderer(Themes::githubDark()), [
        [K::FunctionDefinition, 'f'],
        [K::Plain,              '('],
        [K::Parameter,          'x'],
        [K::Plain,              ')'],
    ]);

    expect($svg)
        ->toMatch('/<tspan[^>]*fill="#d2a8ff" font-weight="bold"[^>]*>f<\/tspan>/')
        ->toMatch('/<tspan[^>]*fill="#79c0ff" font-style="italic"[^>]*>x<\/tspan>/');
});

test('a doc tag and a comment marker are filled and set in their own styles', function () {
    $svg = render(new SvgRenderer(Themes::githubDark()), [
        [K::DocComment,    '/** '],
        [K::DocTag,        '@param'],
        [K::DocComment,    ' */ // '],
        [K::CommentMarker, 'TODO:'],
    ]);

    expect($svg)
        ->toMatch('/<tspan[^>]*fill="#ff7b72" font-style="italic"[^>]*>@param<\/tspan>/')
        ->toMatch('/<tspan[^>]*fill="#9198a1" font-weight="bold" font-style="italic"[^>]*>TODO:<\/tspan>/');
});
