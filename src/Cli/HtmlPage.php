<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Cli;

use HelgeSverre\Highlighter\Theme\DarkMode;
use HelgeSverre\Highlighter\Theme\Style;
use HelgeSverre\Highlighter\Theme\Theme;

/**
 * A standalone HTML document around highlighted blocks: the theme's stylesheet
 * inlined, page colors taken from the theme, nothing loaded from elsewhere, so
 * the file can be opened, mailed or archived as it is.
 *
 * @internal
 */
final class HtmlPage
{
    public static function render(Theme $theme, string $title, string $body): string
    {
        $p = $theme->classPrefix;
        $dark = $theme->darkMode === DarkMode::Media ? $theme->dark : null;
        $followsSystem = $dark !== null;
        $rules = [
            ':root{color-scheme:' . match (true) {
                    $followsSystem => 'light dark',
                    self::isDark($theme) => 'dark',
                    default => 'light',
                }
                . '}',
            "body{margin:0;background:{$theme->background};color:{$theme->foreground}}",
            // The theme pads the code and scrolls the block; the page sets only what a
            // fragment leaves to its host: the font, the tab size, and blocks edge to edge.
            ".{$p}block{--{$p}block-margin:0;--{$p}scroll-tab-size:4;font:13px/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace}",
        ];
        if ($dark !== null) {
            $rules[] = "@media (prefers-color-scheme:dark){body{background:{$dark->background};color:{$dark->foreground}}}";
        }

        return implode("\n", [
            '<!doctype html>',
            '<html lang="en">',
            '<head>',
            '<meta charset="utf-8">',
            '<meta name="viewport" content="width=device-width, initial-scale=1">',
            '<title>' . self::escape($title) . '</title>',
            '<style>',
            ...$rules,
            $theme->css,
            '</style>',
            '</head>',
            '<body>',
            $body,
            '</body>',
            '</html>',
        ]);
    }

    public static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function isDark(Theme $theme): bool
    {
        [$r, $g, $b] = new Style($theme->background)->rgb();

        return ((0.299 * $r) + (0.587 * $g) + (0.114 * $b)) < 128;
    }
}
