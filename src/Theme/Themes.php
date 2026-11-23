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

    /**
     * GitHub's dark syntax palette, the Primer `prettylights` colours of
     * `@primer/primitives` 10, on GitHub's dark canvas. Where GitHub's web view and
     * its VS Code theme disagree, or give two kinds this library tells apart one
     * colour, the roles follow the VS Code theme; see {@see self::github()}.
     */
    public static function githubDark(): Theme
    {
        return self::github(
            'github-dark',
            '#0d1117',
            '#f0f6fc',
            [
                'keyword' => '#ff7b72',
                'entity' => '#d2a8ff',
                'type' => '#ffa657',
                'constant' => '#79c0ff',
                'string' => '#a5d6ff',
                'green' => '#7ee787',
                'comment' => '#9198a1',
                'deleted' => '#ffa198',
            ],
            ['#e3b341', '#ff9bce', '#1cb0ab', '#79c0ff', '#56d364', '#d2a8ff'],
            '#f85149',
        );
    }

    /** GitHub's light syntax palette, the light counterpart of {@see self::githubDark()}. */
    public static function githubLight(): Theme
    {
        return self::github(
            'github-light',
            '#ffffff',
            '#1f2328',
            [
                'keyword' => '#cf222e',
                'entity' => '#6639ba',
                'type' => '#953800',
                'constant' => '#0550ae',
                'string' => '#0a3069',
                'green' => '#116329',
                'comment' => '#59636e',
                'deleted' => '#82071e',
            ],
            ['#805900', '#bf3989', '#106e75', '#0969da', '#1a7f37', '#8250df'],
            '#82071e',
        );
    }

    /**
     * The repo's own light theme, on parchment, after the editors of the 2000s: a
     * blue keyword, a dark red string, a green comment, and one hue for each other
     * role, each at least 4.5:1 against the background. Bold marks where a name is
     * made (a function definition) and what must not be missed (a comment marker, a
     * diff's path); italic marks comments and parameters.
     */
    public static function classic(): Theme
    {
        return self::build(
            'classic',
            '#fffdf7',
            '#000000',
            [
                TokenKind::Keyword->value => ['#0000ff'],
                TokenKind::Type->value => ['#1e6f86'],
                TokenKind::Function->value => ['#795e26'],
                TokenKind::FunctionDefinition->value => ['#795e26', true],
                TokenKind::Parameter->value => ['#001080', false, true],
                TokenKind::Variable->value => ['#001080'],
                TokenKind::String->value => ['#a31515'],
                // Code inside a string, so it takes the colour of code: an escape, and the escapes and classes of a regex.
                TokenKind::StringEscape->value => ['#0000ff'],
                TokenKind::Number->value => ['#6f008a'],
                TokenKind::Comment->value => ['#008000', false, true],
                TokenKind::DocComment->value => ['#008000', false, true],
                TokenKind::DocTag->value => ['#5c5c5c', false, true],
                TokenKind::CommentMarker->value => ['#008000', true, true],
                TokenKind::Operator->value => ['#000000'],
                TokenKind::Punctuation->value => ['#000000'],
                TokenKind::Tag->value => ['#800000'],
                TokenKind::AttributeName->value => ['#0451a5'],
                TokenKind::AttributeValue->value => ['#a31515'],
                TokenKind::Property->value => ['#0451a5'],
                TokenKind::Constant->value => ['#6f008a'],
                TokenKind::Annotation->value => ['#6f008a'],
                TokenKind::Inserted->value => ['#006400'],
                TokenKind::Deleted->value => ['#c00000'],
                TokenKind::DiffHeader->value => ['#5c5c5c'],
                TokenKind::DiffPath->value => ['#000000', true],
                TokenKind::DiffRange->value => ['#6f008a'],
            ],
            ['#a0007a', '#a85400', '#5f6300', '#0431fa', '#1d6f1d', '#6a1b9a'],
            '#c00000',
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
     * Both GitHub themes share one mapping from token kind to palette role.
     *
     *  - Keywords and operators are red, as GitHub colours `keyword.operator`.
     *  - Functions, decorators and attributes are the purple of a Primer `entity`; a
     *    definition is that purple in bold, so it stands out from its calls.
     *  - Types and class names are orange, as in GitHub's VS Code theme.
     *  - Constants, numbers, variables, properties and attribute names are the blue of
     *    a Primer `constant`; a parameter is that blue in italic, so it stands out from
     *    the type next to it and from a variable.
     *  - Strings and attribute values are the string blue; escapes, and the escapes
     *    and classes of a regex, are the green of a Primer `string-regexp`, which is
     *    also the colour of markup tags and of inserted lines. Primer's light
     *    `entity-tag` is the constant blue, which would draw a tag like its attribute
     *    names; both themes use the green, as GitHub's VS Code theme does.
     *  - Comments are the grey of a Primer `comment`, in italic; a doc tag is a
     *    keyword in italic, as GitHub colours a JSDoc tag, and a marker is bold.
     *  - Punctuation is plain text, so it gets no element.
     *  - A hunk's range is the entity purple, as Primer's dark `meta-diff-range` is.
     *  - Inserted text is the tag green and deleted text a red that reads on the plain
     *    background: Primer's dark `markup-inserted` and `markup-deleted` text is
     *    near white, made for a tinted line, and a flat diff has none.
     *  - The first three bracket colours, the default levels, are yellow, pink and
     *    teal, which no token uses; the other three are GitHub's blue, green and purple.
     *
     * @param array{keyword: string, entity: string, type: string, constant: string, string: string, green: string, comment: string, deleted: string} $c
     * @param list<string> $brackets
     */
    private static function github(string $name, string $background, string $foreground, array $c, array $brackets, string $unmatchedBracket): Theme
    {
        return self::build(
            $name,
            $background,
            $foreground,
            [
                TokenKind::Keyword->value => [$c['keyword']],
                TokenKind::Type->value => [$c['type']],
                TokenKind::Function->value => [$c['entity']],
                TokenKind::FunctionDefinition->value => [$c['entity'], true],
                TokenKind::Parameter->value => [$c['constant'], false, true],
                TokenKind::Variable->value => [$c['constant']],
                TokenKind::String->value => [$c['string']],
                TokenKind::StringEscape->value => [$c['green']],
                TokenKind::Number->value => [$c['constant']],
                TokenKind::Comment->value => [$c['comment'], false, true],
                TokenKind::DocComment->value => [$c['comment'], false, true],
                TokenKind::DocTag->value => [$c['keyword'], false, true],
                TokenKind::CommentMarker->value => [$c['comment'], true, true],
                TokenKind::Operator->value => [$c['keyword']],
                TokenKind::Punctuation->value => [$foreground],
                TokenKind::Tag->value => [$c['green']],
                TokenKind::AttributeName->value => [$c['constant']],
                TokenKind::AttributeValue->value => [$c['string']],
                TokenKind::Property->value => [$c['constant']],
                TokenKind::Constant->value => [$c['constant']],
                TokenKind::Annotation->value => [$c['entity']],
                TokenKind::Inserted->value => [$c['green']],
                TokenKind::Deleted->value => [$c['deleted']],
                TokenKind::DiffHeader->value => [$c['comment']],
                TokenKind::DiffPath->value => [$foreground, true],
                TokenKind::DiffRange->value => [$c['entity']],
            ],
            $brackets,
            $unmatchedBracket,
        );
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
