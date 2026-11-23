<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Theme;

use HelgeSverre\Highlighter\TokenKind;

/**
 * Built-in themes. Each factory returns a fresh {@see Theme}; tweak one with the
 * `with*` withers rather than mutating it.
 */
final class Themes
{
    public static function default(): Theme
    {
        return self::githubDark();
    }

    public static function githubDark(): Theme
    {
        return self::build(
            'github-dark',
            '#0d1117',
            '#c9d1d9',
            [
                TokenKind::Keyword->value => ['#ff7b72'],
                TokenKind::Type->value => ['#ffa657'],
                TokenKind::Function->value => ['#d2a8ff'],
                TokenKind::FunctionDefinition->value => ['#d2a8ff'],
                TokenKind::Parameter->value => ['#ffa657'],
                TokenKind::Variable->value => ['#79c0ff'],
                TokenKind::String->value => ['#a5d6ff'],
                TokenKind::StringEscape->value => ['#79c0ff'],
                TokenKind::Number->value => ['#79c0ff'],
                TokenKind::Comment->value => ['#8b949e', false, true],
                TokenKind::DocComment->value => ['#8b949e', false, true],
                TokenKind::DocTag->value => ['#ff7b72', false, true],
                TokenKind::CommentMarker->value => ['#8b949e', true, true],
                TokenKind::Operator->value => ['#ff7b72'],
                TokenKind::Punctuation->value => ['#c9d1d9'],
                TokenKind::Tag->value => ['#7ee787'],
                TokenKind::AttributeName->value => ['#79c0ff'],
                TokenKind::AttributeValue->value => ['#a5d6ff'],
                TokenKind::Property->value => ['#79c0ff'],
                TokenKind::Constant->value => ['#79c0ff'],
                TokenKind::Annotation->value => ['#d2a8ff'],
                TokenKind::Inserted->value => ['#7ee787'],
                TokenKind::Deleted->value => ['#ffa198'],
                TokenKind::DiffHeader->value => ['#8b949e'],
                TokenKind::DiffPath->value => ['#e6edf3', true],
                TokenKind::DiffRange->value => ['#d2a8ff'],
            ],
            ['#79c0ff', '#56d364', '#e3b341', '#ffa198', '#ff9bce', '#d2a8ff'],
            '#f85149',
        );
    }

    public static function githubLight(): Theme
    {
        return self::build(
            'github-light',
            '#ffffff',
            '#24292e',
            [
                TokenKind::Keyword->value => ['#d73a49'],
                TokenKind::Type->value => ['#6f42c1'],
                TokenKind::Function->value => ['#6f42c1'],
                TokenKind::FunctionDefinition->value => ['#6f42c1'],
                TokenKind::Parameter->value => ['#e36209'],
                TokenKind::Variable->value => ['#e36209'],
                TokenKind::String->value => ['#032f62'],
                TokenKind::StringEscape->value => ['#22863a'],
                TokenKind::Number->value => ['#005cc5'],
                TokenKind::Comment->value => ['#6a737d', false, true],
                TokenKind::DocComment->value => ['#6a737d', false, true],
                TokenKind::DocTag->value => ['#d73a49', false, true],
                TokenKind::CommentMarker->value => ['#6a737d', true, true],
                TokenKind::Operator->value => ['#d73a49'],
                TokenKind::Punctuation->value => ['#24292e'],
                TokenKind::Tag->value => ['#22863a'],
                TokenKind::AttributeName->value => ['#6f42c1'],
                TokenKind::AttributeValue->value => ['#032f62'],
                TokenKind::Property->value => ['#005cc5'],
                TokenKind::Constant->value => ['#005cc5'],
                TokenKind::Annotation->value => ['#6f42c1'],
                TokenKind::Inserted->value => ['#22863a'],
                TokenKind::Deleted->value => ['#b31d28'],
                TokenKind::DiffHeader->value => ['#57606a'],
                TokenKind::DiffPath->value => ['#24292f', true],
                TokenKind::DiffRange->value => ['#6f42c1'],
            ],
            ['#0969da', '#1a7f37', '#9a6700', '#cf222e', '#bf3989', '#8250df'],
            '#82071e',
        );
    }

    /**
     * A retro palette: blue/purple/gray/brown keyword levels, green comments and
     * blue strings, on parchment.
     */
    public static function classic(): Theme
    {
        return self::build(
            'classic',
            '#fffdf7',
            '#000000',
            [
                TokenKind::Keyword->value => ['#0000ff', true],
                TokenKind::Type->value => ['#800080'],
                TokenKind::Function->value => ['#808080'],
                TokenKind::FunctionDefinition->value => ['#808080', true],
                TokenKind::Parameter->value => ['#a52a2a'],
                TokenKind::Variable->value => ['#a52a2a'],
                TokenKind::String->value => ['#0000ff'],
                TokenKind::StringEscape->value => ['#000080'],
                TokenKind::Number->value => ['#a52a2a'],
                TokenKind::Comment->value => ['#008000', false, true],
                TokenKind::DocComment->value => ['#008000', false, true],
                TokenKind::DocTag->value => ['#808080', false, true],
                TokenKind::CommentMarker->value => ['#008000', true, true],
                TokenKind::Operator->value => ['#000000'],
                TokenKind::Punctuation->value => ['#000000'],
                TokenKind::Tag->value => ['#800080'],
                TokenKind::AttributeName->value => ['#0000ff'],
                TokenKind::AttributeValue->value => ['#0000ff'],
                TokenKind::Property->value => ['#808080'],
                TokenKind::Constant->value => ['#a52a2a'],
                TokenKind::Annotation->value => ['#800080'],
                TokenKind::Inserted->value => ['#008000'],
                TokenKind::Deleted->value => ['#d00000'],
                TokenKind::DiffHeader->value => ['#666666'],
                TokenKind::DiffPath->value => ['#000000', true],
                TokenKind::DiffRange->value => ['#800080'],
            ],
            ['#0431fa', '#267f26', '#7b3814', '#a0007a', '#00707a', '#6a1b9a'],
            '#d00000',
        );
    }

    /**
     * Combine two themes into one whose stylesheet carries both palettes — light by
     * default, dark activated per {@see DarkMode} (OS preference, or a `.hl-dark`
     * class). The light palette is the active one for the ANSI/font renderers, and
     * the light theme's class prefix is the one used.
     */
    public static function dual(Theme $light, Theme $dark, DarkMode $mode = DarkMode::Media, ?string $name = null): Theme
    {
        return new Theme(
            name: $name ?? $light->name . '+' . $dark->name,
            styles: $light->styles,
            background: $light->background,
            foreground: $light->foreground,
            classPrefix: $light->classPrefix,
            dark: $dark,
            darkMode: $mode,
            bracketColors: $light->bracketColors,
            unmatchedBracketColor: $light->unmatchedBracketColor,
        );
    }

    /** @return array<string, Theme> name => theme */
    public static function all(): array
    {
        $all = [];
        foreach (self::names() as $name) {
            $all[$name] = self::byName($name) ?? self::default();
        }

        return $all;
    }

    /** @return list<string> */
    public static function names(): array
    {
        return ['github-dark', 'github-light', 'classic', 'auto'];
    }

    public static function byName(string $name): ?Theme
    {
        return match ($name) {
            'github-dark' => self::githubDark(),
            'github-light' => self::githubLight(),
            'classic' => self::classic(),
            'auto' => self::auto(),
            default => null,
        };
    }

    /** GitHub light, switching to GitHub dark with the OS preference. */
    public static function auto(): Theme
    {
        return self::dual(self::githubLight(), self::githubDark(), name: 'auto');
    }

    /**
     * Every bracket colour is at least 4.5:1 against its background (WCAG AA), and
     * the first three, the default bracket levels, are far apart in hue.
     *
     * @param array<string, array{0: string, 1?: bool, 2?: bool}> $map
     * @param list<string> $brackets
     */
    private static function build(string $name, string $background, string $foreground, array $map, array $brackets, string $unmatchedBracket): Theme
    {
        $styles = [TokenKind::Plain->value => new Style($foreground)];
        foreach ($map as $value => $spec) {
            $styles[$value] = new Style($spec[0], $spec[1] ?? false, $spec[2] ?? false);
        }

        return new Theme($name, $styles, $background, $foreground, bracketColors: $brackets, unmatchedBracketColor: $unmatchedBracket);
    }
}
