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
        return self::build('github-dark', '#0d1117', '#c9d1d9', [
            TokenKind::Keyword->value => ['#ff7b72'],
            TokenKind::Type->value => ['#ffa657'],
            TokenKind::Function->value => ['#d2a8ff'],
            TokenKind::Variable->value => ['#79c0ff'],
            TokenKind::String->value => ['#a5d6ff'],
            TokenKind::StringEscape->value => ['#79c0ff'],
            TokenKind::Number->value => ['#79c0ff'],
            TokenKind::Comment->value => ['#8b949e', false, true],
            TokenKind::DocComment->value => ['#8b949e', false, true],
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
        ]);
    }

    public static function githubLight(): Theme
    {
        return self::build('github-light', '#ffffff', '#24292e', [
            TokenKind::Keyword->value => ['#d73a49'],
            TokenKind::Type->value => ['#6f42c1'],
            TokenKind::Function->value => ['#6f42c1'],
            TokenKind::Variable->value => ['#e36209'],
            TokenKind::String->value => ['#032f62'],
            TokenKind::StringEscape->value => ['#22863a'],
            TokenKind::Number->value => ['#005cc5'],
            TokenKind::Comment->value => ['#6a737d', false, true],
            TokenKind::DocComment->value => ['#6a737d', false, true],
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
        ]);
    }

    /**
     * A retro palette: blue/purple/gray/brown keyword levels, green comments and
     * blue strings, on parchment.
     */
    public static function classic(): Theme
    {
        return self::build('classic', '#fffdf7', '#000000', [
            TokenKind::Keyword->value => ['#0000ff', true],
            TokenKind::Type->value => ['#800080'],
            TokenKind::Function->value => ['#808080'],
            TokenKind::Variable->value => ['#a52a2a'],
            TokenKind::String->value => ['#0000ff'],
            TokenKind::StringEscape->value => ['#000080'],
            TokenKind::Number->value => ['#a52a2a'],
            TokenKind::Comment->value => ['#008000', false, true],
            TokenKind::DocComment->value => ['#008000', false, true],
            TokenKind::Operator->value => ['#000000'],
            TokenKind::Punctuation->value => ['#000000'],
            TokenKind::Tag->value => ['#800080'],
            TokenKind::AttributeName->value => ['#0000ff'],
            TokenKind::AttributeValue->value => ['#0000ff'],
            TokenKind::Property->value => ['#808080'],
            TokenKind::Constant->value => ['#a52a2a'],
            TokenKind::Annotation->value => ['#800080'],
            TokenKind::Inserted->value => ['#008000'],
            TokenKind::Deleted->value => ['#ff0000'],
        ]);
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
     * @param array<string, array{0: string, 1?: bool, 2?: bool}> $map
     */
    private static function build(string $name, string $background, string $foreground, array $map): Theme
    {
        $styles = [TokenKind::Plain->value => new Style($foreground)];
        foreach ($map as $value => $spec) {
            $styles[$value] = new Style($spec[0], $spec[1] ?? false, $spec[2] ?? false);
        }

        return new Theme($name, $styles, $background, $foreground);
    }
}
