<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Renderer\AnsiRenderer;
use HelgeSverre\Highlighter\Renderer\FontRenderer;
use HelgeSverre\Highlighter\Renderer\JsonRenderer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\Renderer\SpanRenderer;
use HelgeSverre\Highlighter\Theme\Themes;
use HelgeSverre\Highlighter\TokenKind;

/** Feed a fixed run sequence through a renderer. */
function render(Renderer $renderer): string
{
    $renderer->open();
    $renderer->write(TokenKind::Keyword, 'function');
    $renderer->write(TokenKind::Plain, ' x<y> & "z" ');
    $renderer->write(TokenKind::String, '"s"');

    return $renderer->flush();
}

test('span renderer escapes HTML exactly once and leaves plain runs unwrapped', function () {
    $out = render(new SpanRenderer());

    expect($out)
        ->toContain('<span class="hl-keyword">function</span>')
        ->and($out)
        ->toContain('x&lt;y&gt; &amp; &quot;z&quot;') // plain, escaped, no span
        ->and($out)
        ->not
        ->toContain('&amp;lt;') // not double-escaped
        ->and($out)
        ->toContain('<span class="hl-string">&quot;s&quot;</span>');
});

test('span renderer flush resets the buffer for reuse', function () {
    $renderer = new SpanRenderer();
    $first = render($renderer);
    $second = render($renderer);

    expect($second)->toBe($first);
});

test('font renderer pulls colors from the theme', function () {
    $theme = Themes::githubDark();
    $out = render(new FontRenderer($theme));

    expect($out)->toContain('<font color="' . $theme->style(TokenKind::Keyword)->color . '">function</font>');
});

test('ansi renderer emits truecolor SGR and a reset, and passes plain through', function () {
    $theme = Themes::githubDark();
    $out = render(new AnsiRenderer($theme));

    expect($out)
        ->toContain("\e[" . $theme->style(TokenKind::Keyword)->toAnsiParameters() . 'm')
        ->and($out)
        ->toContain("\e[0m")
        ->and($out)
        ->toContain(' x<y> & "z" '); // plain bytes untouched
});

test('json renderer produces a valid, decodable token stream', function () {
    $out = render(new JsonRenderer(0));
    $decoded = json_decode($out, true);

    expect($decoded)
        ->toBeArray()
        ->and($decoded[0])
        ->toBe(['kind' => 'keyword', 'text' => 'function'])
        ->and($decoded[2])
        ->toBe(['kind' => 'string', 'text' => '"s"']);
});
