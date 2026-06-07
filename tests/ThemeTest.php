<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Theme\Style;
use HelgeSverre\Highlighter\Theme\Theme;
use HelgeSverre\Highlighter\Theme\Themes;
use HelgeSverre\Highlighter\TokenKind;

test('Style.with* returns a modified copy via clone-with, leaving the original intact', function () {
    $style = new Style('#ffffff');
    $modified = $style->withColor('#ff0000')->withBold();

    expect($style->color)
        ->toBe('#ffffff') // original untouched
        ->and($style->bold)
        ->toBeFalse()
        ->and($modified->color)
        ->toBe('#ff0000') // copy carries the change
        ->and($modified->bold)
        ->toBeTrue();
});

test('Theme.withStyle returns a new immutable theme', function () {
    $theme = Themes::githubDark();
    $changed = $theme->withStyle(TokenKind::Keyword, new Style('#123456'));

    expect($theme->style(TokenKind::Keyword)->color)
        ->not->toBe('#123456')->and($changed->style(TokenKind::Keyword)->color)->toBe('#123456')->and($changed)
        ->not->toBe($theme);
});

test('the css property hook generates a stylesheet for the active classes', function () {
    $css = Themes::githubDark()->css;

    expect($css)
        ->toContain('.hl-keyword {')
        ->and($css)
        ->toContain('.hl-comment {')
        ->and($css)
        ->toContain('font-style:italic') // comments are italic in this theme
        ->and($css)
        ->not->toContain('.hl-plain {'); // plain is emitted bare, no rule
});

test('the Style ansi parameters reflect color and emphasis', function () {
    $style = new Style('#569cd6', bold: true, italic: true);

    expect($style->toAnsiParameters())->toBe('38;2;86;156;214;1;3');
});

test('highlight() and the with-ers are marked #[\\NoDiscard]', function () {
    $highlight = new ReflectionMethod(Highlighter::class, 'highlight');
    $withStyle = new ReflectionMethod(Theme::class, 'withStyle');

    expect($highlight->getAttributes(NoDiscard::class))
        ->not->toBeEmpty()->and($withStyle->getAttributes(NoDiscard::class))
        ->not->toBeEmpty();
});
