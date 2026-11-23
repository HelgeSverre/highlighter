<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Exception\InvalidThemeException;
use HelgeSverre\Highlighter\Grammar\DiffLexer;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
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

test('a definition falls back to the function style and a parameter to the variable style, before plain text', function () {
    $theme = new Theme('tiny', [K::Function->value => new Style('#00f'), K::Variable->value => new Style('#0f0')], foreground: '#222');

    expect($theme->style(K::FunctionDefinition)->color)
        ->toBe('#00f')
        ->and($theme->style(K::Parameter)->color)
        ->toBe('#0f0')
        ->and(new Theme('bare', [], foreground: '#222')->style(K::Parameter)->color)
        ->toBe('#222')
        ->and($theme->withStyle(K::Parameter, new Style('#f80'))->style(K::Parameter)->color)
        ->toBe('#f80');
});

test('the built-in themes set a definition in its call colour in bold, and a parameter in its variable colour in italic', function (
    Theme $theme,
    string $definition,
    string $parameter,
) {
    expect($theme->style(K::FunctionDefinition))
        ->toEqual($theme->style(K::Function)->withBold())
        ->and($theme->style(K::FunctionDefinition)->color)
        ->toBe($definition)
        ->and($theme->style(K::Parameter))
        ->toEqual($theme->style(K::Variable)->withItalic())
        ->and($theme->style(K::Parameter)->color)
        ->toBe($parameter)
        ->and($theme->style(K::Parameter)->color)
        ->not
        ->toBe($theme->style(K::Type)->color)
        ->and($theme->css)
        ->toContain('.hl-function-definition{color:var(--hl-function-definition-color,' . $definition . ');font-weight:bold}')
        ->toContain('.hl-parameter{color:var(--hl-parameter-color,' . $parameter . ');font-style:italic}');
})->with([
    // GitHub's purple entity and blue constant.
    'github-dark' => [Themes::githubDark(), '#d2a8ff', '#79c0ff'],
    'github-light' => [Themes::githubLight(), '#6639ba', '#0550ae'],
    // classic's brown functions and navy variables.
    'classic' => [Themes::classic(), '#795e26', '#001080'],
]);

test('a doc tag falls back to the doc comment style and a marker to the comment style, before plain text', function () {
    $theme = new Theme('tiny', [K::Comment->value => new Style('#0a0', italic: true), K::DocComment->value => new Style('#00a')], foreground: '#222');

    expect($theme->style(K::DocTag))
        ->toEqual(new Style('#00a'))
        ->and($theme->style(K::CommentMarker))
        ->toEqual(new Style('#0a0', italic: true))
        ->and(new Theme('bare', [], foreground: '#222')->style(K::CommentMarker)->color)
        ->toBe('#222');
});

test('the built-in themes colour doc tags like keywords and set markers in bold in the comment colour', function (Theme $theme, string $tag, string $marker) {
    expect($theme->style(K::DocTag))
        ->toEqual(new Style($tag, italic: true))
        ->and($theme->style(K::CommentMarker))
        ->toEqual(new Style($marker, bold: true, italic: true))
        ->and($theme->style(K::CommentMarker)->color)
        ->toBe($theme->style(K::Comment)->color);
})->with([
    // GitHub colours a doc tag the red of its keywords.
    'github-dark' => [Themes::githubDark(), '#ff7b72', '#9198a1'],
    'github-light' => [Themes::githubLight(), '#cf222e', '#59636e'],
    // classic, like Visual Studio, sets the tags of its green doc comments in grey.
    'classic' => [Themes::classic(), '#5c5c5c', '#008000'],
]);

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
        ->toContain(
            ':is(pre,figure).hl-block{margin:var(--hl-block-margin);padding:0;border:0;border-radius:var(--hl-block-border-radius);background:var(--hl-block-background);color:var(--hl-block-color);font-weight:bold;font-style:italic}',
        )
        ->toContain('.hl-keyword{color:var(--hl-keyword-color,#f00);font-weight:normal;font-style:normal}')
        ->toContain('.hl-comment{color:var(--hl-comment-color,#999);font-weight:normal;font-style:italic}');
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
        ->toContain(':where(.x-dark .x-block,.x-block.x-dark,.x-dark .x-inline,.x-inline.x-dark){--x-block-background:#0d1117;--x-block-color:#f0f6fc;')
        ->and(Themes::dual(Themes::classic()->withClassPrefix('c-'), Themes::githubDark())->classPrefix)
        ->toBe('c-')
        ->and(Themes::auto()->darkMode)
        ->toBe(DarkMode::Media);
});

test('a dark palette resets italic that the light palette set', function () {
    $light = new Theme('l', [K::Keyword->value => new Style('#00f', italic: true)]);
    $dark = new Theme('d', [K::Keyword->value => new Style('#f00')], background: '#000', foreground: '#fff');

    expect(Themes::dual($light, $dark)->css)->toContain(".hl-keyword{font-style:normal}\n}");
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

test('the stylesheet opens with the custom properties, then the block, scroll area, code and one rule per styled kind', function () {
    $css = explode("\n", Themes::classic()->css);

    expect(array_slice($css, 0, 31))->toBe([
        ':where(.hl-block,.hl-inline){'
            . '--hl-block-background:#fffdf7;--hl-block-color:#000000;--hl-keyword-color:#0000ff;--hl-type-color:#1e6f86;--hl-function-color:#795e26;'
            . '--hl-function-definition-color:#795e26;--hl-parameter-color:#001080;--hl-variable-color:#001080;--hl-string-color:#a31515;--hl-string-escape-color:#0000ff;--hl-number-color:#6f008a;--hl-comment-color:#008000;'
            . '--hl-doc-comment-color:#008000;--hl-doc-tag-color:#5c5c5c;--hl-comment-marker-color:#008000;--hl-tag-color:#800000;--hl-attr-name-color:#0451a5;--hl-attr-value-color:#a31515;'
            . '--hl-property-color:#0451a5;--hl-constant-color:#6f008a;--hl-annotation-color:#6f008a;--hl-inserted-color:#006400;--hl-deleted-color:#c00000;'
            . '--hl-diff-header-color:#5c5c5c;--hl-diff-path-color:#000000;--hl-diff-range-color:#6f008a;'
            . '--hl-bracket-1-color:#a0007a;--hl-bracket-2-color:#a85400;--hl-bracket-3-color:#5f6300;--hl-bracket-4-color:#0431fa;--hl-bracket-5-color:#1d6f1d;'
            . '--hl-bracket-6-color:#6a1b9a;--hl-bracket-unmatched-color:#c00000;'
            . '--hl-block-margin:1em 0;--hl-block-border-radius:0;--hl-code-padding-block:.75em;--hl-code-padding-inline:1em;--hl-inline-padding:.125em .375em;--hl-inline-border-radius:.25em;'
            . '--hl-header-background:color-mix(in srgb,var(--hl-block-color) 6%,var(--hl-block-background));'
            . '--hl-header-color:color-mix(in srgb,var(--hl-block-color) 85%,var(--hl-block-background));'
            . '--hl-header-border-color:color-mix(in srgb,var(--hl-block-color) 15%,var(--hl-block-background));'
            . '--hl-header-padding:.5em 1em;--hl-header-gap:.75em;--hl-header-font-size:.875em;--hl-header-text-lines:3;'
            . '--hl-language-badge-color:color-mix(in srgb,var(--hl-block-color) 70%,var(--hl-block-background));--hl-toolbar-gap:.5em;'
            . '--hl-copy-button-background:transparent;--hl-copy-button-color:currentColor;'
            . '--hl-copy-button-border-color:color-mix(in srgb,var(--hl-block-color) 30%,var(--hl-block-background));'
            . '--hl-copy-button-padding:.125em .625em;--hl-copy-button-border-radius:.375em;--hl-copy-button-max-width:16em;'
            . '--hl-copy-button-hover-background:color-mix(in srgb,var(--hl-block-color) 10%,var(--hl-block-background));'
            . '--hl-copy-button-copied-color:var(--hl-inserted-color,currentColor);'
            . '--hl-gutter-width:3ch;--hl-gutter-gap:1em;--hl-line-number-color:color-mix(in srgb,var(--hl-block-color) 60%,var(--hl-block-background));'
            . '--hl-highlighted-background:rgba(127,127,127,.14);--hl-added-background:rgba(46,160,67,.15);--hl-removed-background:rgba(248,81,73,.13);'
            . '--hl-added-change-background:rgba(46,160,67,.35);--hl-removed-change-background:rgba(248,81,73,.3);'
            . '--hl-file-header-background:color-mix(in srgb,var(--hl-block-color) 8%,transparent);--hl-hunk-header-background:rgba(56,139,253,.12);'
            . '--hl-targeted-background:rgba(212,167,44,.2);--hl-dimmed-opacity:.45;'
            . '--hl-collapsible-summary-background:color-mix(in srgb,var(--hl-block-color) 8%,transparent);'
            . '--hl-collapsible-summary-color:color-mix(in srgb,var(--hl-block-color) 70%,var(--hl-block-background));'
            . '--hl-collapsible-summary-label:" lines";--hl-collapsible-summary-label-one:" line";--hl-hanging-indent:2ch;--hl-line-indent:0ch;--hl-scroll-tab-size:8;'
            . '--hl-bracket-unmatched-decoration:underline wavy;--hl-indent-unit:4;'
            . '--hl-indent-guide-color:color-mix(in srgb,var(--hl-block-color) 15%,var(--hl-block-background));--hl-indent-guide-width:1px;'
            . '--hl-selection-background:rgba(56,139,253,.3)}',
        // Element and class, so a site's `pre`, `code` or `.prose pre` rule cannot restyle the parts of a block.
        ':is(pre,figure).hl-block{margin:var(--hl-block-margin);padding:0;border:0;border-radius:var(--hl-block-border-radius);background:var(--hl-block-background);color:var(--hl-block-color)}',
        '.hl-block .hl-scroll{margin:0;padding:0;border:0;border-radius:0;background:none;color:inherit}',
        '.hl-scroll{overflow-x:auto;tab-size:var(--hl-scroll-tab-size)}',
        'code.hl-inline{border:0;background:var(--hl-block-background);color:var(--hl-block-color);padding:var(--hl-inline-padding);border-radius:var(--hl-inline-border-radius)}',
        'code.hl-code{display:inline-block;box-sizing:border-box;min-width:100%;margin:0;padding:var(--hl-code-padding-block) var(--hl-code-padding-inline);border:0;border-radius:0;background:none;color:inherit}',
        'code.hl-code::before,code.hl-code::after,code.hl-inline::before,code.hl-inline::after{content:none}',
        '.hl-keyword{color:var(--hl-keyword-color,#0000ff)}',
        '.hl-type{color:var(--hl-type-color,#1e6f86)}',
        '.hl-function{color:var(--hl-function-color,#795e26)}',
        '.hl-function-definition{color:var(--hl-function-definition-color,#795e26);font-weight:bold}',
        '.hl-parameter{color:var(--hl-parameter-color,#001080);font-style:italic}',
        '.hl-variable{color:var(--hl-variable-color,#001080)}',
        '.hl-string{color:var(--hl-string-color,#a31515)}',
        '.hl-string-escape{color:var(--hl-string-escape-color,#0000ff)}',
        '.hl-number{color:var(--hl-number-color,#6f008a)}',
        '.hl-comment{color:var(--hl-comment-color,#008000);font-style:italic}',
        '.hl-doc-comment{color:var(--hl-doc-comment-color,#008000);font-style:italic}',
        '.hl-doc-tag{color:var(--hl-doc-tag-color,#5c5c5c);font-style:italic}',
        '.hl-comment-marker{color:var(--hl-comment-marker-color,#008000);font-weight:bold;font-style:italic}',
        '.hl-tag{color:var(--hl-tag-color,#800000)}',
        '.hl-attr-name{color:var(--hl-attr-name-color,#0451a5)}',
        '.hl-attr-value{color:var(--hl-attr-value-color,#a31515)}',
        '.hl-property{color:var(--hl-property-color,#0451a5)}',
        '.hl-constant{color:var(--hl-constant-color,#6f008a)}',
        '.hl-annotation{color:var(--hl-annotation-color,#6f008a)}',
        '.hl-inserted{color:var(--hl-inserted-color,#006400)}',
        '.hl-deleted{color:var(--hl-deleted-color,#c00000)}',
        '.hl-diff-header{color:var(--hl-diff-header-color,#5c5c5c)}',
        '.hl-diff-path{color:var(--hl-diff-path-color,#000000);font-weight:bold}',
        '.hl-diff-range{color:var(--hl-diff-range-color,#6f008a)}',
    ]);
});

test('every theme colours the parts of a diff, each at least 4.5:1 against its background', function (Theme $theme) {
    $luminance = static function (string $hex): float {
        $channels = array_map(static function (int $channel): float {
            $c = $channel / 255;

            return $c <= 0.039_28 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, new Style($hex)->rgb());

        return (0.2126 * $channels[0]) + (0.7152 * $channels[1]) + (0.0722 * $channels[2]);
    };
    $background = $luminance($theme->background);

    foreach ([K::Inserted, K::Deleted, K::DiffHeader, K::DiffPath, K::DiffRange] as $kind) {
        $color = $luminance($theme->style($kind)->color);
        $ratio = (max($color, $background) + 0.05) / (min($color, $background) + 0.05);

        expect($theme->style($kind)->equals($theme->plain()))
            ->toBeFalse("{$theme->name} leaves {$kind->value} plain")
            ->and($ratio)
            ->toBeGreaterThanOrEqual(4.5, "{$theme->name} {$kind->value}");
    }
})->with([
    'github-dark' => fn () => Themes::githubDark(),
    'github-light' => fn () => Themes::githubLight(),
    'classic' => fn () => Themes::classic(),
]);

test('a diff\'s line states and inline changes are tinted through custom properties, and the diff stats take the change colours', function () {
    expect(Themes::classic()->css)
        ->toContain('.hl-highlighted,.hl-added,.hl-removed,.hl-file-header,.hl-hunk-header,.hl-line:target{display:inline-block;box-sizing:content-box;min-width:100%;')
        ->toContain('.hl-file-header{background:var(--hl-file-header-background)}')
        ->toContain('.hl-hunk-header{background:var(--hl-hunk-header-background)}')
        ->toContain('.hl-added .hl-inline-change{background:var(--hl-added-change-background)}')
        ->toContain('.hl-removed .hl-inline-change{background:var(--hl-removed-change-background)}')
        ->toContain('.hl-diff-stats-added{color:var(--hl-inserted-color,#006400)}')
        ->toContain('.hl-diff-stats-removed{color:var(--hl-deleted-color,#c00000)}');
});

test('every line state, the gutter and the chrome are styled through custom properties', function () {
    expect(Themes::classic()->css)
        ->toContain(
            '.hl-line[data-line]::before{content:attr(data-line);display:inline-block;min-width:var(--hl-gutter-width);margin-inline-end:var(--hl-gutter-gap);text-align:right;color:var(--hl-line-number-color);user-select:none;-webkit-user-select:none}',
        )
        ->toContain('.hl-highlighted{background:var(--hl-highlighted-background)}')
        ->toContain('.hl-added{background:var(--hl-added-background)}')
        ->toContain('.hl-removed{background:var(--hl-removed-background)}')
        ->toContain('.hl-line:target{background:var(--hl-targeted-background)}')
        ->toContain('.hl-dimmed{opacity:var(--hl-dimmed-opacity)}')
        ->toContain('.hl-collapsible-summary::before{content:"\25B8\A0" attr(data-line-count) var(--hl-collapsible-summary-label)}')
        ->toContain('.hl-collapsible[open]>.hl-collapsible-summary::before{content:"\25BE\A0" attr(data-line-count) var(--hl-collapsible-summary-label)}')
        ->toContain('.hl-wrap{white-space:pre-wrap;overflow-wrap:anywhere}')
        ->toContain(
            '.hl-block>.hl-header{display:flex;flex-wrap:wrap;align-items:center;gap:var(--hl-header-gap);margin:0;padding:var(--hl-header-padding);font-size:var(--hl-header-font-size);font-family:inherit;font-style:normal;font-weight:400;text-align:start;background:var(--hl-header-background);color:var(--hl-header-color);border-bottom:1px solid var(--hl-header-border-color);border-start-start-radius:inherit;border-start-end-radius:inherit}',
        );
});

test('every custom property the stylesheet reads is declared on the block, so none falls back by accident', function (Theme $theme) {
    $css = $theme->css;
    $p = $theme->classPrefix;
    preg_match('/^:where\(\.' . preg_quote($p, '/') . 'block,\.' . preg_quote($p, '/') . 'inline\)\{([^}]*)\}/', $css, $declared);
    preg_match_all('/--([A-Za-z0-9_-]+):/', $declared[1] ?? '', $names);
    preg_match_all('/var\(--([A-Za-z0-9_-]+)/', $css, $reads);

    expect(array_values(array_diff(array_unique($reads[1]), $names[1])))
        ->toBe([])
        ->and(array_unique($names[1]))
        ->toHaveCount(count($names[1]));
})->with([
    'default' => fn () => Themes::githubDark(),
    'dual, custom prefix' => fn () => Themes::dual(Themes::classic()->withClassPrefix('code-'), Themes::githubDark(), DarkMode::CssClass),
]);

test('no rule draws a side border as an accent; the header rule is the only border besides the copy button outline and its copied colour', function (Theme $theme) {
    $css = $theme->css;

    expect($css)
        ->not
        ->toMatch('/[;{]border-(left|right|inline)[a-z-]*:/')
        // Resets to 0, which keep a site's pre and code borders off a block, draw nothing.
        ->and(preg_match_all('/[;{](border[a-z-]*):(?!0[;}])/', $css, $borders))
        ->toBe(9)
        // Corners: the block's own radius property, inline code, an inline change, the header's
        // top corners following the block's; then the header rule, the copy button outline and
        // the colour of that outline once the button has copied.
        ->and($borders[1])
        ->toBe([
            'border-radius',
            'border-radius',
            'border-radius',
            'border-bottom',
            'border-start-start-radius',
            'border-start-end-radius',
            'border',
            'border-radius',
            'border-color',
        ]);
})->with([
    'default' => fn () => Themes::githubDark(),
    'auto' => fn () => Themes::auto(),
]);

test('a dual theme adds the dark palette in a media block, resetting weight and slant it drops', function () {
    $css = Themes::dual(Themes::classic(), Themes::githubDark())->css;
    $dark = substr($css, (int) strpos($css, '@media (prefers-color-scheme:dark){'));

    expect($css)
        ->toContain(".hl-keyword{color:var(--hl-keyword-color,#0000ff)}\n")
        // classic leaves operators plain, github-dark colors them: both sides need a property.
        ->toContain(".hl-operator{color:var(--hl-operator-color,#000000)}\n")
        ->and($dark)
        ->toBe(
            "@media (prefers-color-scheme:dark){\n"
            . ':where(.hl-block,.hl-inline){--hl-block-background:#0d1117;--hl-block-color:#f0f6fc;--hl-keyword-color:#ff7b72;--hl-type-color:#ffa657;'
            . '--hl-function-color:#d2a8ff;--hl-function-definition-color:#d2a8ff;--hl-parameter-color:#79c0ff;--hl-variable-color:#79c0ff;--hl-string-color:#a5d6ff;--hl-string-escape-color:#7ee787;--hl-number-color:#79c0ff;'
            . '--hl-comment-color:#9198a1;--hl-doc-comment-color:#9198a1;--hl-doc-tag-color:#ff7b72;--hl-comment-marker-color:#9198a1;--hl-operator-color:#ff7b72;--hl-tag-color:#7ee787;--hl-attr-name-color:#79c0ff;'
            . '--hl-attr-value-color:#a5d6ff;--hl-property-color:#79c0ff;--hl-constant-color:#79c0ff;--hl-annotation-color:#d2a8ff;'
            . '--hl-inserted-color:#7ee787;--hl-deleted-color:#ffa198;--hl-diff-header-color:#9198a1;--hl-diff-path-color:#f0f6fc;--hl-diff-range-color:#d2a8ff;'
            . '--hl-bracket-1-color:#e3b341;--hl-bracket-2-color:#ff9bce;--hl-bracket-3-color:#1cb0ab;--hl-bracket-4-color:#79c0ff;--hl-bracket-5-color:#56d364;'
            . "--hl-bracket-6-color:#d2a8ff;--hl-bracket-unmatched-color:#f85149}\n"
            // Both palettes set definitions bold, parameters and comments italic and markers in both, so no weight or slant needs a reset.
            . '}',
        );
});

test('a dark palette sets weight on the block when its plain text differs from the light one', function () {
    $light = new Theme('l', [K::Keyword->value => new Style('#00f')]);
    $dark = new Theme('d', [K::Plain->value => new Style('#fff', bold: true), K::Keyword->value => new Style('#f00')], background: '#000');

    expect(Themes::dual($light, $dark)->css)
        ->toContain("\n:is(pre,figure).hl-block{font-weight:bold}\n")
        ->toContain("\n.hl-keyword{font-weight:normal}\n")
        ->and(Themes::dual($light, $dark, DarkMode::CssClass)->css)
        ->toContain("\n.hl-dark .hl-block,.hl-block.hl-dark{font-weight:bold}\n")
        ->toContain("\n.hl-dark .hl-keyword{font-weight:normal}");
});

test('class mode scopes the dark palette under the dark class, on an ancestor or the block itself', function () {
    $css = Themes::dual(Themes::githubLight(), Themes::githubDark(), DarkMode::CssClass)->css;

    expect($css)
        ->not->toContain('@media')->toContain(
            ':where(.hl-dark .hl-block,.hl-block.hl-dark,.hl-dark .hl-inline,.hl-inline.hl-dark){--hl-block-background:#0d1117;--hl-block-color:#f0f6fc;--hl-keyword-color:#ff7b72;',
        )
        // Both palettes use the same weights, so no font rule is needed.
        ->not->toContain('.hl-dark .hl-keyword');
});

test('the light palette of a dual theme is the active one for style()', function () {
    $dual = Themes::auto();

    expect($dual->style(K::Keyword)->color)->toBe('#cf222e')->and($dual->dark?->style(K::Keyword)->color)->toBe('#ff7b72');
});

test('markup and stylesheet always agree: every class in the HTML has a rule, under any prefix', function (Theme $theme) {
    $highlighter = new Highlighter(theme: $theme);
    // A diff that reads its files in their own languages, for inline changes and diff line states.
    $registry = new LanguageRegistry();
    $registry->register('diff', static fn () => new DiffLexer($registry));
    $html = $highlighter->block(samples()['php'] . "\n\n" . samples()['html'], 'markdown', new RenderOptions(
        lineNumbers: true,
        highlight: [1],
        add: [2],
        remove: [3],
        focus: [1],
        collapse: ['4-6'],
        lineAnchors: 'L',
        wrap: true,
        title: 'T',
        fileName: 'f.md',
        languageBadge: true,
        copyButton: true,
        bracketPairs: true,
        bracketLevels: 6,
        indentGuides: true,
    )) . $highlighter->block(samples()['php'], 'php') . $highlighter->block(samples()['html'], 'html') . $highlighter->block(samples()['fsharp'], 'fsharp') . new Highlighter($registry, $theme)->block(samples()['diff'], 'diff', new RenderOptions(diffStats: true));

    preg_match_all('/class="([^"]+)"/', $html, $matches);
    $classes = array_unique(explode(' ', implode(' ', $matches[1])));
    // Hooks with no styling of their own.
    $classes = array_diff($classes, [$theme->classPrefix . 'focused', $theme->classPrefix . 'title', $theme->classPrefix . 'file-name']);

    expect(count($classes))->toBeGreaterThan(20);
    foreach ($classes as $class) {
        expect($class)
            ->toStartWith($theme->classPrefix)
            ->and(preg_match('/\.' . preg_quote($class, '/') . '[,{>\[:+ ]/', $highlighter->css()))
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

test('every built-in theme gives every token kind a style of its own, and tells apart the kinds that sit side by side', function (Theme $theme, array $plain) {
    foreach (K::cases() as $kind) {
        if ($kind === K::Plain) {
            continue;
        }
        expect(array_key_exists($kind->value, $theme->styles))
            ->toBeTrue("{$theme->name} has no style for {$kind->value}")
            ->and($theme->style($kind)->equals($theme->plain()))
            ->toBe(in_array($kind, $plain, true), "{$theme->name} {$kind->value}");
    }

    $apart = [
        [K::FunctionDefinition, K::Function],
        [K::Parameter,          K::Variable],
        [K::Parameter,          K::Type],
        [K::Type,               K::Function],
        [K::Type,               K::Keyword],
        [K::String,             K::Keyword],
        [K::StringEscape,       K::String],
        [K::Number,             K::String],
        [K::DocTag,             K::DocComment],
        [K::CommentMarker,      K::Comment],
        [K::Comment,            K::String],
        [K::Tag,                K::AttributeName],
        [K::AttributeName,      K::AttributeValue],
        [K::Property,           K::String],
        [K::Inserted,           K::Deleted],
        [K::DiffPath,           K::DiffHeader],
        [K::DiffRange,          K::DiffHeader],
    ];
    foreach ($apart as [$a, $b]) {
        expect($theme->style($a)->equals($theme->style($b)))->toBeFalse("{$theme->name} draws {$a->value} like {$b->value}");
    }
})->with([
    'github-dark' => [Themes::githubDark(), [K::Punctuation]],
    'github-light' => [Themes::githubLight(), [K::Punctuation]],
    // Visual Studio's operators are the text colour too.
    'classic' => [Themes::classic(), [K::Operator, K::Punctuation]],
]);

/**
 * The WCAG contrast ratio of two opaque colours given as RGB.
 *
 * @param array{int, int, int} $a
 * @param array{int, int, int} $b
 */
function contrast_ratio(array $a, array $b): float
{
    $luminance = static function (array $rgb): float {
        $channels = array_map(static function (int $channel): float {
            $c = $channel / 255;

            return $c <= 0.039_28 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, $rgb);

        return (0.2126 * $channels[0]) + (0.7152 * $channels[1]) + (0.0722 * $channels[2]);
    };
    $x = $luminance($a);
    $y = $luminance($b);

    return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
}

test('every built-in theme keeps its text readable on the block and on every tinted line', function (Theme $theme) {
    $css = $theme->css;
    $background = new Style($theme->background)->rgb();
    $over = static fn (array $top, float $alpha): array => array_map(
        static fn (int $i): int => (int) round(($top[$i] * $alpha) + ($background[$i] * (1 - $alpha))),
        [0, 1, 2],
    );
    // The tints as the stylesheet declares them, laid over the block background.
    $tint = static function (string $name) use ($css, $over): array {
        preg_match('/--hl-' . $name . ':rgba\((\d+),(\d+),(\d+),([.\d]+)\)/', $css, $m);

        return $over([(int) $m[1], (int) $m[2], (int) $m[3]], (float) $m[4]);
    };
    $lines = [
        'block' => $background,
        'highlighted' => $tint('highlighted-background'),
        'added' => $tint('added-background'),
        'removed' => $tint('removed-background'),
        'hunk header' => $tint('hunk-header-background'),
        'targeted' => $tint('targeted-background'),
    ];
    $changes = ['added change' => $tint('added-change-background'), 'removed change' => $tint('removed-change-background')];
    // Comments may be quieter on a tinted line, as GitHub's are; on the block itself they read like code.
    $quiet = [K::Comment, K::DocComment, K::CommentMarker, K::DiffHeader];

    foreach (K::cases() as $kind) {
        $color = new Style($theme->style($kind)->color)->rgb();
        foreach ($lines as $name => $ground) {
            $minimum = $name === 'block' || ! in_array($kind, $quiet, true) ? 4.5 : 3.0;
            expect(contrast_ratio($color, $ground))->toBeGreaterThanOrEqual($minimum, "{$theme->name} {$kind->value} on the {$name}");
        }
        foreach ($changes as $name => $ground) {
            expect(contrast_ratio($color, $ground))->toBeGreaterThanOrEqual(3.0, "{$theme->name} {$kind->value} on an {$name}");
        }
    }
    foreach ([...$theme->bracketColors, $theme->unmatchedBracketColor] as $color) {
        foreach ($lines as $name => $ground) {
            expect(contrast_ratio(new Style($color)->rgb(), $ground))->toBeGreaterThanOrEqual($name === 'block' ? 4.5 : 3.0, "{$theme->name} bracket {$color} on the {$name}");
        }
    }

    // Line numbers are the text colour mixed into the background.
    preg_match('/--hl-line-number-color:color-mix\(in srgb,var\(--hl-block-color\) (\d+)%/', $css, $m);
    $numbers = $over(new Style($theme->plain()->color)->rgb(), (int) $m[1] / 100);
    expect(contrast_ratio($numbers, $background))->toBeGreaterThanOrEqual(3.0, "{$theme->name} line numbers");
})->with([
    'github-dark' => fn () => Themes::githubDark(),
    'github-light' => fn () => Themes::githubLight(),
    'classic' => fn () => Themes::classic(),
]);

test('the copy button stays one line wide at most, shows hover and copied states, and selected code takes the theme selection colour', function () {
    expect(Themes::githubDark()->css)
        ->toContain(';--hl-copy-button-max-width:16em;')
        ->toContain(
            '.hl-block .hl-copy-button{font:inherit;cursor:pointer;margin:0;padding:var(--hl-copy-button-padding);background:var(--hl-copy-button-background);color:var(--hl-copy-button-color);border:1px solid var(--hl-copy-button-border-color);border-radius:var(--hl-copy-button-border-radius);max-width:var(--hl-copy-button-max-width);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}',
        )
        ->toContain('.hl-block .hl-copy-button:hover{background:var(--hl-copy-button-hover-background)}')
        ->toContain('.hl-block .hl-copy-button[data-copied]{color:var(--hl-copy-button-copied-color);border-color:currentColor}')
        ->toContain(';--hl-copy-button-copied-color:var(--hl-inserted-color,currentColor);')
        ->toContain('.hl-block ::selection,.hl-inline::selection,.hl-inline ::selection{background:var(--hl-selection-background)}');
});
