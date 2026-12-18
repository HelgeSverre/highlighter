<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Exception\InvalidRenderOptionsException;
use HelgeSverre\Highlighter\Exception\InvalidThemeException;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Renderer\SpanRenderer;
use HelgeSverre\Highlighter\Support\Source;
use HelgeSverre\Highlighter\Theme\Style;
use HelgeSverre\Highlighter\Theme\Theme;
use HelgeSverre\Highlighter\Theme\Themes;
use HelgeSverre\Highlighter\TokenKind as K;

/**
 * Each bracket as `depth:char`, in source order, with `!` for unmatched; everything
 * else is dropped. Reads the code of a block rendered with bracket pairs.
 */
function bracket_depths(string $html): string
{
    preg_match_all('/<span class="(?:hl-punctuation )?hl-bracket-([0-9]+|unmatched)">([^<]+)<\/span>/', $html, $matches, PREG_SET_ORDER);
    $out = [];
    foreach ($matches as [, $level, $text]) {
        foreach (str_split($text) as $char) {
            $out[] = ($level === 'unmatched' ? '!' : $level) . ':' . $char;
        }
    }

    return implode(' ', $out);
}

function bracket_block(string $code, string $language, int $levels = 3): string
{
    return new Highlighter()->block($code, $language, new RenderOptions(bracketPairs: true, bracketLevels: $levels));
}

test('an opener and its closer get the same depth class, cycling through three levels by default', function () {
    expect(bracket_depths(bracket_block('f(a[b({c: [d]})])', 'js')))
        ->toBe('1:( 2:[ 3:( 1:{ 2:[ 2:] 1:} 3:) 2:] 1:)');
});

test('the markup is one span per bracket, and adjacent brackets of one depth share it', function () {
    expect(render(new SpanRenderer(Themes::githubDark(), new RenderOptions(bracketPairs: true)), [
        [K::Plain,       'f'],
        [K::Punctuation, '()'],
        [K::Punctuation, ';'],
    ]))->toBe('<span class="hl-line">f<span class="hl-bracket-1">()</span>;</span>');
});

test('nesting carries across lines', function () {
    $html = bracket_block("if (a) {\n    foo(\n        [1, 2],\n    );\n}", 'php');

    expect(bracket_depths($html))
        ->toBe('1:( 1:) 1:{ 2:( 3:[ 3:] 2:) 1:}')
        ->and(substr_count($html, '<span class="hl-line">'))
        ->toBe(5);
});

test('nesting carries across a collapsible range and line states', function () {
    $html = new Highlighter()->block("{\n(\n[\n]\n)\n}", 'js', new RenderOptions(lineNumbers: true, highlight: [2], collapse: ['3-4'], bracketPairs: true));

    expect(bracket_depths($html))->toBe('1:{ 2:( 3:[ 3:] 2:) 1:}');
});

test('bracketLevels sets how many depth classes the levels cycle through', function () {
    expect(bracket_depths(bracket_block('((((()))))', 'js', 2)))
        ->toBe('1:( 2:( 1:( 2:( 1:( 1:) 2:) 1:) 2:) 1:)')
        ->and(bracket_depths(bracket_block('((((()))))', 'js', 1)))
        ->toBe('1:( 1:( 1:( 1:( 1:( 1:) 1:) 1:) 1:) 1:)')
        ->and(bracket_depths(bracket_block('((((((()))))))', 'js', 6)))
        ->toBe('1:( 2:( 3:( 4:( 5:( 6:( 1:( 1:) 6:) 5:) 4:) 3:) 2:) 1:)');
});

test('a closer with no opener of its kind open is unmatched, and does not change the depth', function () {
    expect(bracket_depths(bracket_block(') ( ] ) }', 'js')))->toBe('!:) 1:( !:] 1:) !:}');
});

test('a closer that matches an outer opener closes it, and the openers left open inside it', function () {
    // The ( is never closed; the } still pairs with the {, and the next bracket starts at depth 1 again.
    expect(bracket_depths(bracket_block('{ ( } [ ]', 'js')))->toBe('1:{ 2:( 1:} 1:[ 1:]');
});

test('an opener that is never closed keeps its depth class', function () {
    expect(bracket_depths(bracket_block('f(a, [b', 'js')))->toBe('1:( 2:[');
});

test('brackets inside strings and comments are other token kinds and stay uncoloured, while a regex literal pairs its own', function () {
    $html = bracket_block("f('(', \"[\", /[(]/, `{`) // )\n/* } */", 'js');

    // The class of the regex is a bracket pair of the pattern; the `(` inside it is a literal.
    expect(bracket_depths($html))->toBe('1:( 2:[ 2:] 1:)');
});

test('a punctuation run that holds a bracket among other characters is split, the rest keeping its own run', function () {
    // JavaScript emits `${` as one punctuation run.
    expect(bracket_block('`a${b}`', 'js'))
        ->toContain('$<span class="hl-bracket-1">{</span>')
        ->and(bracket_depths(bracket_block('`a${b}`', 'js')))
        ->toBe('1:{ 1:}');
});

test('only punctuation counts: brackets the grammar emits as other kinds are left alone', function () {
    expect(render(new SpanRenderer(Themes::githubDark(), new RenderOptions(bracketPairs: true)), [
        [K::Operator, '('],
        [K::Plain, '[x]'],
        [K::Punctuation, ')'],
    ]))->toBe('<span class="hl-line"><span class="hl-operator">(</span>[x]<span class="hl-bracket-unmatched">)</span></span>');
});

test('a theme that styles punctuation keeps the punctuation class on every bracket', function () {
    $theme = Themes::githubDark()->withStyle(K::Punctuation, new Style('#ff0000', bold: true));

    expect(render(new SpanRenderer($theme, new RenderOptions(bracketPairs: true)), [[K::Punctuation, '(;)']]))
        ->toBe(
            '<span class="hl-line"><span class="hl-punctuation hl-bracket-1">(</span><span class="hl-punctuation">;</span><span class="hl-punctuation hl-bracket-1">)</span></span>',
        )
        // The bracket rule comes after the punctuation rule, so its colour wins at equal specificity.
        ->and(strpos($theme->css, '.hl-bracket-1{') > strpos($theme->css, '.hl-punctuation{'))
        ->toBeTrue();
});

test('a reused renderer starts every document at depth zero', function () {
    $renderer = new SpanRenderer(Themes::githubDark(), new RenderOptions(bracketPairs: true));
    render($renderer, [[K::Punctuation, '((((']]);

    expect(render($renderer, [[K::Punctuation, '()']]))->toBe('<span class="hl-line"><span class="hl-bracket-1">()</span></span>');
});

test('the classes follow the theme prefix', function () {
    expect(new Highlighter(theme: Themes::classic()->withClassPrefix('x-'))->block('[)', 'js', new RenderOptions(bracketPairs: true)))
        ->toContain('<span class="x-bracket-1">[</span><span class="x-bracket-unmatched">)</span>');
});

test('off by default: no option, and no other option, adds a bracket class', function () {
    $source = samples()['php'];
    $highlighter = new Highlighter();

    expect($highlighter->block($source, 'php', new RenderOptions(lineNumbers: true, wrap: true)))
        ->not->toContain('bracket')->and($highlighter->block($source, 'php'))
        ->not->toContain('bracket');
});

test('the text content stays the source', function () {
    $source = samples()['php'] . "\n)]}" . samples()['js'];
    $html = new Highlighter()->block($source, 'php', new RenderOptions(lineNumbers: true, wrap: true, bracketPairs: true, indentGuides: true));
    preg_match('#<code class="hl-code">(.*)</code>#s', $html, $match);

    expect(html_entity_decode(strip_tags($match[1]), ENT_QUOTES | ENT_HTML5))->toBe(Source::normalize($source));
});

test('deep nesting and floods of mismatched closers stay linear', function (string $unit) {
    $renderer = new SpanRenderer(Themes::githubDark(), new RenderOptions(bracketPairs: true));
    $time = static function (string $code) use ($renderer): float {
        $start = hrtime(true);
        render($renderer, [[K::Punctuation, $code]]);

        return (float) (hrtime(true) - $start);
    };
    $small = str_repeat($unit, (int) (8_192 / strlen($unit)));
    $large = str_repeat($unit, (int) (32_768 / strlen($unit)));
    $time($small);

    expect($time($large) / max(1.0, $time($small)))->toBeLessThan(10);
})->with([
    'openers' => ['('],
    'openers then one far closer' => ['([{'],
    'unmatched closers' => [']'],
    'alternating mismatches' => ['(]'],
]);

test('thirty thousand openers followed by as many closers of another kind are fast', function () {
    $code = str_repeat('(', 30_000) . str_repeat(']', 30_000) . '{' . str_repeat(')', 30_000);
    $start = hrtime(true);
    $html = render(new SpanRenderer(Themes::githubDark(), new RenderOptions(bracketPairs: true)), [[K::Punctuation, $code]]);

    expect((hrtime(true) - $start) / 1e9)
        ->toBeLessThan(1.0)
        ->and(html_entity_decode(strip_tags($html)))
        ->toBe($code);
});

test('every built-in theme colours six levels and unmatched brackets with at least 4.5:1 contrast, in light and dark', function (Theme $palette) {
    $luminance = static function (string $hex): float {
        $channel = static function (int $value): float {
            $c = $value / 255;

            return $c <= 0.039_28 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };
        [$r, $g, $b] = new Style($hex)->rgb();

        return (0.2126 * $channel($r)) + (0.7152 * $channel($g)) + (0.0722 * $channel($b));
    };
    $background = $luminance($palette->background);

    expect($palette->bracketColors)->toHaveCount(6);
    foreach ([...$palette->bracketColors, $palette->unmatchedBracketColor] as $color) {
        $levels = [$luminance($color), $background];
        expect((max($levels) + 0.05) / (min($levels) + 0.05))->toBeGreaterThanOrEqual(4.5, "{$palette->name}: {$color}");
    }
    // The three default levels are three different colours.
    expect(array_unique(array_slice($palette->bracketColors, 0, 3)))->toHaveCount(3);
})->with([
    'github-dark' => fn () => Themes::githubDark(),
    'github-light' => fn () => Themes::githubLight(),
    'classic' => fn () => Themes::classic(),
    'auto, dark palette' => fn () => Themes::auto()->dark,
]);

test('the stylesheet declares six bracket colours and the dark palette redefines them', function () {
    $css = Themes::auto()->css;

    expect($css)
        ->toContain('--hl-bracket-1-color:#805900;')
        ->toContain('--hl-bracket-6-color:#8250df;--hl-bracket-unmatched-color:#82071e')
        ->toContain("\n.hl-bracket-1{color:var(--hl-bracket-1-color,#805900)}\n")
        ->toContain("\n.hl-bracket-6{color:var(--hl-bracket-6-color,#8250df)}\n")
        ->toContain("\n.hl-bracket-unmatched{color:var(--hl-bracket-unmatched-color,#82071e);text-decoration:var(--hl-bracket-unmatched-decoration)}\n")
        ->and(substr($css, (int) strpos($css, '@media')))
        ->toContain('--hl-bracket-1-color:#e3b341;')
        ->toContain('--hl-bracket-unmatched-color:#f85149}');
});

test('a theme given fewer bracket colours repeats them, and one given none gets a default for its background', function () {
    $three = new Theme('t', [], bracketColors: ['#111', '#222', '#333']);

    expect($three->bracketColors)
        ->toBe(['#111', '#222', '#333', '#111', '#222', '#333'])
        ->and(new Theme('light', [], background: '#fafafa')->bracketColors)
        ->toBe(Themes::githubLight()->bracketColors)
        ->and(new Theme('dark', [], background: '#101010')->bracketColors)
        ->toBe(Themes::githubDark()->bracketColors)
        ->and(new Theme('dark', [], background: '#101010')->unmatchedBracketColor)
        ->toBe('#f85149')
        ->and(Themes::classic()->withClassPrefix('x-')->bracketColors)
        ->toBe(Themes::classic()->bracketColors);
});

test('a theme rejects more than six bracket colours, a non-list or a colour that is not hex', function (Closure $build) {
    expect($build)->toThrow(InvalidThemeException::class);
})->with([
    fn () => new Theme('t', [], bracketColors: array_fill(0, 7, '#000')),
    fn () => new Theme('t', [], bracketColors: [1 => '#000']),
    fn () => new Theme('t', [], bracketColors: ['red']),
    fn () => new Theme('t', [], unmatchedBracketColor: 'url(x)'),
]);

test('bracketLevels must be 1 to 6', function (int $levels) {
    expect(fn () => new RenderOptions(bracketLevels: $levels))->toThrow(InvalidRenderOptionsException::class, 'bracketLevels must be 1 to 6');
})->with([0, 7, -1]);

test('PHP attributes, Bash case patterns and diff hunks do not produce false unmatched brackets', function () {
    expect(bracket_depths(bracket_block('#[Route("/x")]', 'php')))
        ->toBe('1:[ 2:( 2:) 1:]')
        ->and(bracket_depths(bracket_block('case "$x" in y) echo y;; (z) echo z;; esac', 'bash')))
        ->toBe('1:( 1:)')
        ->and(bracket_depths(bracket_block("-function a() {\n+function b() {\n     return 1;\n }", 'diff-js')))
        ->toBe('1:( 1:) 1:{ 1:( 1:) 1:{ 1:}');
});
