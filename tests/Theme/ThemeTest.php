<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Exception\InvalidThemeException;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Theme\DarkMode;
use HelgeSverre\Highlighter\Theme\Style;
use HelgeSverre\Highlighter\Theme\Theme;
use HelgeSverre\Highlighter\Theme\Themes;
use HelgeSverre\Highlighter\TokenKind as K;

test('a style is immutable: with* return modified copies', function () {
    $style = new Style('#FFF');
    $changed = $style->withColor('#ff0000')->withBold()->withItalic();
    $recolored = $changed->withColor('#00f');

    expect([$style->color, $style->bold, $style->italic])
        ->toBe(['#fff', false, false])
        ->and([$changed->color, $changed->bold, $changed->italic])
        ->toBe(['#ff0000', true, true])
        ->and($changed->withBold(false)->bold)
        ->toBeFalse()
        ->and([$recolored->color, $recolored->bold, $recolored->italic])
        ->toBe(['#00f', true, true])
        ->and($style->equals(new Style('#fff')))
        ->toBeTrue()
        ->and($style->equals($style->withBold()))
        ->toBeFalse()
        ->and($style->equals($style->withItalic()))
        ->toBeFalse()
        ->and($style->equals(new Style('#ffe')))
        ->toBeFalse();
});

test('a style color must be a hex color', function (string $color) {
    expect(fn () => new Style($color))->toThrow(InvalidThemeException::class);
})->with(['red', 'rgb(255, 0, 0)', '#12', '#12345', '', '#ggg', 'red" onmouseover="x', '#fff}body{display:none']);

test('hex colors parse to rgb in every accepted form', function (string $color, array $rgb) {
    expect(new Style($color)->rgb())->toBe($rgb);
})->with([['#abc', [170, 187, 204]], ['ABC', [170, 187, 204]], [' #569cd6 ', [86, 156, 214]], ['#569cd680', [86, 156, 214]], ['#abcf', [170, 187, 204]]]);

test('a theme rejects an unsafe class prefix or color', function (Closure $build) {
    expect($build)->toThrow(InvalidThemeException::class);
})->with([
    fn () => new Theme('t', [], classPrefix: '"><script>'),
    fn () => new Theme('t', [], classPrefix: ''),
    fn () => new Theme('t', [], classPrefix: "hl-\n"),
    fn () => new Theme('t', [], classPrefix: '1x'),
    fn () => new Theme('t', [], foreground: 'black'),
    fn () => Themes::githubDark()->withClassPrefix('a b'),
    fn () => new Theme('t', [], background: 'url(x)'),
]);

test('withStyle returns a new theme and leaves the original alone', function () {
    $theme = Themes::githubDark();
    $changed = $theme->withStyle(K::Keyword, new Style('#123456'));

    expect($theme->style(K::Keyword)->color)->toBe('#ff7b72')->and($changed->style(K::Keyword)->color)->toBe('#123456');
});

test('a kind without a style falls back to plain text, and counts as unstyled', function () {
    $theme = new Theme('tiny', [K::Keyword->value => new Style('#f00')], foreground: '#222');

    expect($theme->style(K::Comment)->color)
        ->toBe('#222')
        ->and($theme->unstyledKinds())
        ->toContain(K::Plain, K::Comment)
        ->not->toContain(K::Keyword);
});

test('the plain style is the Plain entry when there is one, else the foreground', function () {
    expect(new Theme('t', [], foreground: '#123')->plain()->color)
        ->toBe('#123')
        ->and(new Theme('t', [K::Plain->value => new Style('#456', bold: true)], foreground: '#123')->plain())
        ->toEqual(new Style('#456', bold: true));
});

test('tokens reset weight and slant they would inherit from bold or italic plain text', function () {
    $theme = new Theme('t', [
        K::Plain->value => new Style('#000', bold: true, italic: true),
        K::Keyword->value => new Style('#f00'),
        K::Comment->value => new Style('#999', italic: true),
    ]);

    expect($theme->css)
        ->toContain('.hl-code{background:#ffffff;color:#000;font-weight:bold;font-style:italic}')
        ->toContain('.hl-keyword{color:#f00;font-weight:normal;font-style:normal}')
        ->toContain('.hl-comment{color:#999;font-weight:normal;font-style:italic}');
});

test('a dual theme keeps its dark palette, mode and light colors through withers and defaults', function () {
    $dual = Themes::dual(Themes::classic(), Themes::githubDark(), DarkMode::CssClass);
    $prefixed = $dual->withClassPrefix('x-');

    expect($dual->name)
        ->toBe('classic+github-dark')
        ->and([$dual->background, $dual->classPrefix])
        ->toBe(['#fffdf7', 'hl-'])
        ->and([$prefixed->dark?->name, $prefixed->darkMode, $prefixed->background])
        ->toBe(['github-dark', DarkMode::CssClass, '#fffdf7'])
        ->and($prefixed->css)
        ->toContain('.x-dark .x-code,.x-code.x-dark{background:#0d1117;color:#c9d1d9}')
        ->and(Themes::dual(Themes::classic()->withClassPrefix('c-'), Themes::githubDark())->classPrefix)
        ->toBe('c-')
        ->and(Themes::auto()->darkMode)
        ->toBe(DarkMode::Media);
});

test('a dark palette resets italic that the light palette set', function () {
    $light = new Theme('l', [K::Keyword->value => new Style('#00f', italic: true)]);
    $dark = new Theme('d', [K::Keyword->value => new Style('#f00')], background: '#000', foreground: '#fff');

    expect(Themes::dual($light, $dark)->css)->toContain(".hl-keyword{color:#f00;font-style:normal}\n}");
});

test('built-in themes resolve by name', function () {
    expect(Themes::names())
        ->toBe(['github-dark', 'github-light', 'classic', 'auto'])
        ->and(array_keys(Themes::all()))
        ->toBe(Themes::names())
        ->and(Themes::byName('nope'))
        ->toBeNull()
        ->and(Themes::default()->name)
        ->toBe('github-dark');

    foreach (Themes::names() as $name) {
        expect(Themes::byName($name)?->name)->toBe($name);
    }
});

test('the stylesheet: container, grouped token rules, line rules', function () {
    expect(Themes::classic()->css)
        ->toBe(implode("\n", [
            '.hl-code{background:#fffdf7;color:#000000}',
            '.hl-code>code{display:inline-block;min-width:100%}',
            '.hl-keyword{color:#0000ff;font-weight:bold}',
            '.hl-type,.hl-tag,.hl-annotation{color:#800080}',
            '.hl-function,.hl-property{color:#808080}',
            '.hl-variable,.hl-number,.hl-constant{color:#a52a2a}',
            '.hl-string,.hl-attr-name,.hl-attr-value{color:#0000ff}',
            '.hl-string-escape{color:#000080}',
            '.hl-comment,.hl-doc-comment{color:#008000;font-style:italic}',
            '.hl-inserted{color:#008000}',
            '.hl-deleted{color:#ff0000}',
            '.hl-line:empty::after{content:"\200b"}',
            '.hl-line[data-line]::before{content:attr(data-line);display:inline-block;min-width:var(--hl-gutter,3ch);margin-right:1em;text-align:right;opacity:.4;user-select:none;-webkit-user-select:none}',
            '.hl-highlight,.hl-add,.hl-del{display:inline-block;min-width:100%}',
            '.hl-highlight{background:rgba(127,127,127,.18)}',
            '.hl-add{background:rgba(46,160,67,.18)}',
            '.hl-del{background:rgba(248,81,73,.18)}',
            '.hl-dim{opacity:.45}',
        ]));
});

test('a dual theme adds the dark palette in a media block, resetting weight and slant it drops', function () {
    $css = Themes::dual(Themes::classic(), Themes::githubDark())->css;
    $dark = substr($css, (int) strpos($css, '@media (prefers-color-scheme:dark){'));

    expect($css)
        ->toContain(".hl-keyword{color:#0000ff;font-weight:bold}\n")
        // classic leaves operators plain, github-dark colors them: both sides need a rule.
        ->toContain(".hl-operator{color:#000000}\n")
        ->and($dark)
        ->toStartWith("@media (prefers-color-scheme:dark){\n.hl-code{background:#0d1117;color:#c9d1d9}\n.hl-keyword{color:#ff7b72;font-weight:normal}\n")
        ->toContain(".hl-operator{color:#ff7b72}\n")
        ->toContain('.hl-comment,.hl-doc-comment{color:#8b949e;font-style:italic}')
        ->toEndWith("\n}");
});

test('class mode scopes the dark palette under the toggle class, on an ancestor or the block itself', function () {
    $css = Themes::dual(Themes::githubLight(), Themes::githubDark(), DarkMode::CssClass)->css;

    expect($css)
        ->not
        ->toContain('@media')
        ->toContain('.hl-dark .hl-code,.hl-code.hl-dark{background:#0d1117;color:#c9d1d9}')
        ->toContain('.hl-dark .hl-keyword,.hl-dark .hl-operator{color:#ff7b72}');
});

test('the light palette of a dual theme is the active one for style()', function () {
    $dual = Themes::auto();

    expect($dual->style(K::Keyword)->color)->toBe('#d73a49')->and($dual->dark?->style(K::Keyword)->color)->toBe('#ff7b72');
});

test('markup and stylesheet always agree: every class in the HTML has a rule, under any prefix', function (Theme $theme) {
    $highlighter = new Highlighter(theme: $theme);
    $html =
        $highlighter->block(samples()['php'] . "\n\n" . samples()['html'], 'markdown', new RenderOptions(lineNumbers: true, highlight: [1], add: [2], remove: [3], focus: [1]))
        . $highlighter->block(samples()['php'], 'php')
        . $highlighter->block(samples()['html'], 'html')
        . $highlighter->block(samples()['fsharp'], 'fsharp');

    preg_match_all('/class="([^"]+)"/', $html, $matches);
    $classes = array_unique(explode(' ', implode(' ', $matches[1])));
    // Marker classes with no styling of their own.
    $classes = array_diff($classes, [$theme->classPrefix . 'line', $theme->classPrefix . 'focus']);

    expect(count($classes))->toBeGreaterThan(10);
    foreach ($classes as $class) {
        expect($class)
            ->toStartWith($theme->classPrefix)
            ->and(preg_match('/\.' . preg_quote($class, '/') . '[,{>\[]/', $highlighter->css()))
            ->toBe(1, "no CSS rule for .{$class}");
    }
    if ($theme->classPrefix !== 'hl-') {
        expect($html . $highlighter->css())->not->toContain('hl-');
    }
})->with([
    'default' => fn () => Themes::githubDark(),
    'classic, custom prefix' => fn () => Themes::classic()->withClassPrefix('x_'),
    'dual, custom prefix' => fn () => Themes::dual(Themes::classic()->withClassPrefix('code-'), Themes::githubDark(), DarkMode::CssClass),
]);
