<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Renderer\AnsiRenderer;
use HelgeSverre\Highlighter\Renderer\ColorDepth;
use HelgeSverre\Highlighter\Renderer\FontRenderer;
use HelgeSverre\Highlighter\Renderer\JsonRenderer;
use HelgeSverre\Highlighter\Theme\Themes;
use HelgeSverre\Highlighter\TokenKind as K;

test('font renderer: colors, bold and italic come from the theme; text is escaped; plain is bare', function () {
    // classic: keywords are blue, comments italic green.
    expect(render(new FontRenderer(Themes::classic()), [
        [K::Keyword, 'if'],
        [K::Plain,   ' a<b '],
        [K::Comment, '// "c"'],
        [K::Number,  '1'],
    ]))
        ->toBe(
            '<font color="#0000ff">if</font> a&lt;b <i><font color="#008000">// &quot;c&quot;</font></i><font color="#6f008a">1</font>',
        );
});

test('json renderer: a decodable stream that survives invalid UTF-8 and resets between uses', function () {
    $renderer = new JsonRenderer(0);

    expect(render($renderer, [
        [K::Keyword, 'if'],
        [K::String,  "\"\xFF\""],
    ]))
        ->toBe('[{"kind":"keyword","text":"if"},{"kind":"string","text":"\"\ufffd\""}]')
        ->and(render($renderer, []))
        ->toBe('[]')
        ->and(render(new JsonRenderer(), [[K::Plain, 'é/']]))
        ->toBe("[\n    {\n        \"kind\": \"plain\",\n        \"text\": \"é/\"\n    }\n]");
});

test('ansi renderer: each depth emits its own escape form', function (ColorDepth $depth, string $expected) {
    // github-dark keyword is #ff7b72; comments are #9198a1 italic.
    expect(render(new AnsiRenderer(Themes::githubDark(), $depth), [[K::Keyword, 'fn'], [K::Plain, ' x '], [K::Comment, '#']]))->toBe($expected);
})->with([
    'truecolor' => [ColorDepth::TrueColor, "\e[38;2;255;123;114mfn\e[0m x \e[38;2;145;152;161;3m#\e[0m"],
    '256: nearest cube color' => [ColorDepth::Color256, "\e[38;5;209mfn\e[0m x \e[38;5;103;3m#\e[0m"],
    '16: the basic color of the same hue' => [ColorDepth::Color16, "\e[91mfn\e[0m x \e[90;3m#\e[0m"],
    'none' => [ColorDepth::NoColor, 'fn x #'],
]);

test('ansi renderer: bold is emitted, and kinds styled like plain text are not colored', function () {
    // classic: definitions bold brown; operators and punctuation are the foreground color.
    expect(render(new AnsiRenderer(Themes::classic()), [
        [K::FunctionDefinition, 'f'],
        [K::Operator,           '+'],
        [K::Punctuation,        ';'],
    ]))->toBe("\e[38;2;121;94;38;1mf\e[0m+;");
});

test('every renderer carries a definition and a parameter in their own colours', function () {
    $runs = [
        [K::Keyword,            'fn'],
        [K::Plain,              ' '],
        [K::FunctionDefinition, 'f'],
        [K::Punctuation,        '('],
        [K::Parameter,          'x'],
        [K::Punctuation,        ')'],
    ];

    expect(render(new AnsiRenderer(Themes::githubDark()), $runs))
        ->toBe("\e[38;2;255;123;114mfn\e[0m \e[38;2;210;168;255;1mf\e[0m(\e[38;2;121;192;255;3mx\e[0m)")
        ->and(render(new FontRenderer(Themes::classic()), $runs))
        ->toContain('<b><font color="#795e26">f</font></b>')
        ->toContain('<i><font color="#001080">x</font></i>')
        ->and(render(new JsonRenderer(0), $runs))
        ->toContain('{"kind":"function-definition","text":"f"}')
        ->toContain('{"kind":"parameter","text":"x"}');
});

test('every renderer carries a doc tag and a comment marker in their own styles', function () {
    $runs = [
        [K::DocComment,    '/** '],
        [K::DocTag,        '@param'],
        [K::DocComment,    ' */'],
        [K::Plain,         ' '],
        [K::Comment,       '// '],
        [K::CommentMarker, 'TODO:'],
    ];

    // github-dark: a doc tag is the red of keywords, a marker the grey of comments in bold; both italic.
    expect(render(new AnsiRenderer(Themes::githubDark()), $runs))
        ->toBe("\e[38;2;145;152;161;3m/** \e[0m\e[38;2;255;123;114;3m@param\e[0m\e[38;2;145;152;161;3m */\e[0m \e[38;2;145;152;161;3m// \e[0m\e[38;2;145;152;161;1;3mTODO:\e[0m")
        ->and(render(new FontRenderer(Themes::classic()), $runs))
        ->toContain('<i><font color="#5c5c5c">@param</font></i>')
        ->toContain('<i><b><font color="#008000">TODO:</font></b></i>')
        ->and(render(new JsonRenderer(0), $runs))
        ->toContain('{"kind":"doc-tag","text":"@param"}')
        ->toContain('{"kind":"comment-marker","text":"TODO:"}');
});

test('ansi renderer: color is closed and reopened around newlines', function () {
    expect(render(new AnsiRenderer(Themes::githubDark()), [[K::String, "a\nb"]]))->toBe("\e[38;2;165;214;255ma\e[0m\n\e[38;2;165;214;255mb\e[0m");
});

test('ansi renderer: control bytes in the source cannot drive the terminal', function () {
    $out = render(new AnsiRenderer(Themes::githubDark(), ColorDepth::NoColor), [[K::String, "\e[2J\x07\ttab\x7f"]]);

    expect($out)->toBe("\u{241B}[2J\u{2407}\ttab\u{2421}");
});

test('256-color mapping is exact at cube and gray levels', function (string $hex, int $index) {
    $theme = Themes::githubDark()->withStyle(K::Keyword, new HelgeSverre\Highlighter\Theme\Style($hex));

    expect(render(new AnsiRenderer($theme, ColorDepth::Color256), [[K::Keyword, 'x']]))->toBe("\e[38;5;{$index}mx\e[0m");
})->with([
    ['#870000', 88],
    ['#af0000', 124],
    ['#d70000', 160],
    ['#ff0000', 196],
    ['#5f87af', 67],
    ['#000000', 16],
    ['#ffffff', 231],
    ['#080808', 232],
    ['#eeeeee', 255],
    ['#808080', 244],
]);

test('color depth detection follows NO_COLOR, FORCE_COLOR, COLORTERM and TERM', function (array $env, ColorDepth $expected) {
    $names = ['NO_COLOR', 'FORCE_COLOR', 'COLORTERM', 'TERM'];
    $saved = array_map(getenv(...), array_combine($names, $names));

    try {
        foreach ($names as $name) {
            putenv(array_key_exists($name, $env) ? "{$name}={$env[$name]}" : $name);
        }
        expect(ColorDepth::fromEnvironment())->toBe($expected);
    } finally {
        foreach ($saved as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }
})->with([
    'NO_COLOR wins' => [['NO_COLOR' => '1', 'COLORTERM' => 'truecolor', 'TERM' => 'xterm'], ColorDepth::NoColor],
    'an empty NO_COLOR does not count' => [['NO_COLOR' => '', 'TERM' => 'xterm'], ColorDepth::Color16],
    'COLORTERM truecolor' => [['COLORTERM' => 'truecolor', 'TERM' => 'xterm'], ColorDepth::TrueColor],
    'COLORTERM 24bit' => [['COLORTERM' => '24bit', 'TERM' => 'xterm'], ColorDepth::TrueColor],
    'a direct-color TERM' => [['TERM' => 'xterm-direct'], ColorDepth::TrueColor],
    'kitty' => [['TERM' => 'xterm-kitty'], ColorDepth::TrueColor],
    'COLORTERM in any case' => [['COLORTERM' => 'TrueColor', 'TERM' => 'xterm'], ColorDepth::TrueColor],
    '256color, any case' => [['TERM' => 'xterm-256COLOR'], ColorDepth::Color256],
    'a plain TERM' => [['TERM' => 'vt100'], ColorDepth::Color16],
    'dumb' => [['TERM' => 'dumb', 'COLORTERM' => 'truecolor'], ColorDepth::NoColor],
    'no TERM' => [[], ColorDepth::NoColor],
    'FORCE_COLOR lifts a colorless terminal' => [['FORCE_COLOR' => '1', 'TERM' => 'dumb'], ColorDepth::Color16],
    'FORCE_COLOR=0 does not' => [['FORCE_COLOR' => '0'], ColorDepth::NoColor],
    'NO_COLOR beats FORCE_COLOR' => [['NO_COLOR' => '1', 'FORCE_COLOR' => '1', 'TERM' => 'xterm'], ColorDepth::NoColor],
]);

test('a stream that is not a terminal gets no color unless forced', function () {
    $stream = fopen('php://memory', 'w');
    $saved = [getenv('FORCE_COLOR'), getenv('TERM'), getenv('NO_COLOR'), getenv('COLORTERM')];

    try {
        putenv('TERM=xterm-256color');
        putenv('NO_COLOR');
        putenv('COLORTERM');
        putenv('FORCE_COLOR');
        expect(ColorDepth::forStream($stream))->toBe(ColorDepth::NoColor);

        putenv('FORCE_COLOR=1');
        expect(ColorDepth::forStream($stream))->toBe(ColorDepth::Color256);
    } finally {
        foreach (['FORCE_COLOR', 'TERM', 'NO_COLOR', 'COLORTERM'] as $i => $name) {
            putenv($saved[$i] === false ? $name : "{$name}={$saved[$i]}");
        }
    }
});

test('every renderer is empty again after flush, without a new open()', function (HelgeSverre\Highlighter\Renderer\Renderer $renderer, string $empty) {
    $renderer->open();
    $renderer->write(K::Keyword, 'if');

    expect($renderer->flush())->not->toBe($empty)->and($renderer->flush())->toBe($empty);

    $renderer->write(K::Keyword, 'stale');
    $renderer->open();
    expect($renderer->flush())->toBe($empty);
})->with([
    'font' => [fn () => new FontRenderer(Themes::classic()), ''],
    'ansi' => [fn () => new AnsiRenderer(Themes::classic()), ''],
    'json' => [fn () => new JsonRenderer(0), '[]'],
    'span' => [fn () => new HelgeSverre\Highlighter\Renderer\SpanRenderer(), ''],
]);

test('font renderer: invalid UTF-8 is substituted, and a short or alpha hex becomes #rrggbb', function () {
    $theme = Themes::classic()->withStyle(K::Number, new HelgeSverre\Highlighter\Theme\Style('#1234'));

    expect(render(new FontRenderer($theme), [[K::Number, "1\xFF"]]))->toBe("<font color=\"#112233\">1\u{FFFD}</font>");
});

test('ansi renderer: C1 controls and carriage returns are neutralized, also in a multi-line run', function () {
    expect(render(new AnsiRenderer(Themes::githubDark()), [[K::String, "a\u{9B}31m\r\n\eb"]]))
        ->toBe("\e[38;2;165;214;255ma\u{FFFD}31m\u{240D}\e[0m\n\e[38;2;165;214;255m\u{241B}b\e[0m");
});

test('16-color mapping keeps the hue: pastel theme colors do not collapse to gray', function (string $hex, int $code) {
    $theme = Themes::githubDark()->withStyle(K::Keyword, new HelgeSverre\Highlighter\Theme\Style($hex));

    expect(render(new AnsiRenderer($theme, ColorDepth::Color16), [[K::Keyword, 'x']]))->toBe("\e[{$code}mx\e[0m");
})->with([
    ['#000000', 30],
    ['#cc0000', 31],
    ['#00cc00', 32],
    ['#cccc00', 33],
    ['#0000cc', 34],
    ['#cc00cc', 35],
    ['#00cccc', 36],
    ['#e5e5e5', 37],
    ['#ff0000', 91],
    ['#00ff00', 92],
    ['#ffff00', 93],
    ['#ff00ff', 95],
    ['#00ffff', 96],
    ['#ffffff', 97],
    // the github-dark and classic palettes
    ['#ff7b72', 91],
    ['#ffa657', 93],
    ['#d2a8ff', 95],
    ['#79c0ff', 96],
    ['#7ee787', 92],
    ['#8b949e', 90],
    ['#9198a1', 90],
    ['#59636e', 90],
    ['#a52a2a', 31],
    ['#808080', 90],
    ['#333333', 30],
]);

test('256-color mapping: a near-gray color uses the gray ramp, a tinted one the cube', function () {
    $ansi = static fn (string $hex): string => render(
        new AnsiRenderer(Themes::githubDark()->withStyle(K::Keyword, new HelgeSverre\Highlighter\Theme\Style($hex)), ColorDepth::Color256),
        [[K::Keyword, 'x']],
    );

    expect($ansi('#808486'))->toBe("\e[38;5;244mx\e[0m")->and($ansi('#808890'))->toBe("\e[38;5;102mx\e[0m");
});

test('json renderer substitutes invalid UTF-8 even when asked to ignore it', function () {
    expect(render(new JsonRenderer(JSON_INVALID_UTF8_IGNORE), [[K::String, "a\xFFb"]]))->toBe('[{"kind":"string","text":"a\ufffdb"}]');
});

test('ansi renderer shows a carriage return instead of letting it rewind the line', function () {
    expect(render(new AnsiRenderer(Themes::githubDark(), ColorDepth::NoColor), [[K::Plain, "safe\rEVIL"]]))->toBe("safe\u{240D}EVIL");
});
