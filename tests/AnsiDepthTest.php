<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Renderer\AnsiRenderer;
use HelgeSverre\Highlighter\Renderer\ColorDepth;
use HelgeSverre\Highlighter\Theme\Themes;
use HelgeSverre\Highlighter\TokenKind;

function ansi_at(ColorDepth $depth): string
{
    $renderer = new AnsiRenderer(Themes::githubDark(), $depth);
    $renderer->open();
    $renderer->write(TokenKind::Keyword, 'fn');
    $renderer->write(TokenKind::Plain, ' x');

    return $renderer->flush();
}

test('truecolor emits 24-bit SGR', function () {
    expect(ansi_at(ColorDepth::TrueColor))->toContain("\e[38;2;255;123;114")->and(ansi_at(ColorDepth::TrueColor))->toContain("\e[0m");
});

test('256 emits a palette index and keeps red reddish (not gray)', function () {
    $out = ansi_at(ColorDepth::Color256);
    expect($out)->toMatch('/\e\[38;5;\d+/');

    // #ff7b72 must land in the color cube (16–231), not the gray ramp (232–255).
    preg_match('/\e\[38;5;(\d+)/', $out, $m);
    expect((int) $m[1])->toBeLessThan(232)->toBeGreaterThanOrEqual(16);
});

test('16-color emits a basic foreground code', function () {
    expect(ansi_at(ColorDepth::Color16))->toMatch('/\e\[(3[0-7]|9[0-7])/');
});

test('no-color passes text through with no escapes', function () {
    expect(ansi_at(ColorDepth::NoColor))->toBe('fn x');
});

test('plain runs are never colored at any depth', function () {
    foreach ([ColorDepth::TrueColor, ColorDepth::Color256, ColorDepth::Color16] as $depth) {
        expect(ansi_at($depth))->toContain('fn')->toEndWith(' x');
    }
});

test('fromEnvironment honors NO_COLOR and COLORTERM', function () {
    putenv('NO_COLOR=1');
    expect(ColorDepth::fromEnvironment())->toBe(ColorDepth::NoColor);
    putenv('NO_COLOR');

    putenv('COLORTERM=truecolor');
    expect(ColorDepth::fromEnvironment())->toBe(ColorDepth::TrueColor);
    putenv('COLORTERM');
});
