<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Theme\DarkMode;
use HelgeSverre\Highlighter\Theme\Themes;
use HelgeSverre\Highlighter\TokenKind;

test('a single theme emits no dark block', function () {
    expect(Themes::githubDark()->css)
        ->not->toContain('@media')->and(Themes::githubDark()->css)
        ->not->toContain('.hl-dark');
});

test('a dual theme emits base rules plus a prefers-color-scheme dark block', function () {
    $css = Themes::dual(Themes::light(), Themes::githubDark())->css;

    expect($css)
        ->toContain('.hl-keyword { color:#d73a49 }') // light base
        ->and($css)
        ->toContain('@media (prefers-color-scheme: dark) {')
        ->and($css)
        ->toContain('.hl-keyword { color:#ff7b72 }'); // dark override
});

test('class mode scopes the dark palette under .hl-dark', function () {
    $css = Themes::dual(Themes::light(), Themes::githubDark(), DarkMode::CssClass)->css;

    expect($css)
        ->toContain('.hl-dark .hl-keyword { color:#ff7b72 }')
        ->and($css)
        ->not->toContain('@media');
});

test('the active (light) palette drives style() for ANSI/font renderers', function () {
    $dual = Themes::dual(Themes::light(), Themes::githubDark());

    expect($dual->style(TokenKind::Keyword)->color)
        ->toBe(Themes::light()->style(TokenKind::Keyword)->color)
        ->and($dual->dark)
        ->not->toBeNull();
});

test('the built-in "auto" theme is dual', function () {
    expect(Themes::all())
        ->toHaveKey('auto')
        ->and(Themes::all()['auto']->dark)
        ->not->toBeNull();
});
