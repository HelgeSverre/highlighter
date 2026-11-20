<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Theme;

use HelgeSverre\Highlighter\Exception\InvalidThemeException;
use HelgeSverre\Highlighter\TokenKind;
use NoDiscard;

/**
 * Maps every {@see TokenKind} to a {@see Style}, plus a background/foreground, and
 * owns everything CSS: the class prefix and the stylesheet that pairs with
 * {@see \HelgeSverre\Highlighter\Renderer\SpanRenderer} output.
 *
 * Immutable: the `with*` methods return a modified copy via `clone with`. The
 * stylesheet is the computed virtual property {@see $css} (a PHP 8.4 property hook).
 *
 * @phpstan-type StyleMap array<string, Style>
 */
final class Theme
{
    /**
     * The complete stylesheet for this theme, recomputed on read:
     *
     *  - a container rule (`.hl-code`) carrying the background and base text color;
     *  - one rule per distinct token style (kinds that share a style share a rule;
     *    kinds that look like plain text get none, see {@see unstyledKinds()});
     *  - the line-mode rules (gutter numbers, highlight/diff tints, dim);
     *  - for a dual theme, the dark palette, activated per {@see $darkMode}.
     */
    public string $css {
        get {
            $p = $this->classPrefix;
            $skip = $this->unstyledKinds();

            $rules = [
                ".{$p}code{background:{$this->background};" . self::declarations($this->plain(), []) . '}',
                ".{$p}code>code{display:inline-block;min-width:100%}",
                ...$this->tokenRules($this, null, $skip, ''),
                // An empty line still needs a box, or its highlight/diff tint has no height.
                ".{$p}line:empty::after{content:\"\\200b\"}",
                ".{$p}line[data-line]::before{content:attr(data-line);display:inline-block;min-width:var(--{$p}gutter,3ch);margin-right:1em;text-align:right;opacity:.4;user-select:none;-webkit-user-select:none}",
                ".{$p}highlight,.{$p}add,.{$p}del{display:inline-block;min-width:100%}",
                ".{$p}highlight{background:rgba(127,127,127,.18)}",
                ".{$p}add{background:rgba(46,160,67,.18)}",
                ".{$p}del{background:rgba(248,81,73,.18)}",
                ".{$p}dim{opacity:.45}",
            ];

            $dark = $this->dark;
            if ($dark === null) {
                return implode("\n", $rules);
            }

            $container = "background:{$dark->background};" . self::declarations($dark->plain(), [$this->plain()]);
            if ($this->darkMode === DarkMode::Media) {
                $rules[] =
                    "@media (prefers-color-scheme:dark){\n"
                    . implode("\n", [
                        ".{$p}code{{$container}}",
                        ...$this->tokenRules($dark, $this, $skip, ''),
                    ])
                    . "\n}";
            } else {
                // The toggle class works on an ancestor or on the container itself.
                $rules[] = ".{$p}dark .{$p}code,.{$p}code.{$p}dark{{$container}}";
                array_push($rules, ...$this->tokenRules($dark, $this, $skip, ".{$p}dark "));
            }

            return implode("\n", $rules);
        }
    }

    public readonly string $background;

    public readonly string $foreground;

    /**
     * @param StyleMap    $styles      keyed by {@see TokenKind::$value}
     * @param string      $classPrefix prepended to every CSS class this theme's stylesheet and renderer use
     * @param Theme|null  $dark        the dark palette of a dual theme; only its styles and colors are used
     */
    public function __construct(
        public readonly string $name,
        public readonly array $styles,
        string $background = '#ffffff',
        string $foreground = '#000000',
        public readonly string $classPrefix = 'hl-',
        public readonly ?Theme $dark = null,
        public readonly DarkMode $darkMode = DarkMode::Media,
    ) {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_-]*$/D', $classPrefix) !== 1) {
            throw InvalidThemeException::classPrefix($classPrefix);
        }
        $this->background = Style::hex($background);
        $this->foreground = Style::hex($foreground);
    }

    /** The style for a kind, falling back to the plain-text style. */
    public function style(TokenKind $kind): Style
    {
        return $this->styles[$kind->value] ?? $this->plain();
    }

    /** The style of plain text: the Plain entry, or the foreground color. */
    public function plain(): Style
    {
        return $this->styles[TokenKind::Plain->value] ?? new Style($this->foreground);
    }

    /**
     * The kinds this theme renders exactly like plain text (in the dark palette too,
     * for a dual theme). They need neither a CSS rule nor a wrapping element —
     * punctuation in most themes — which is what keeps the rendered DOM small.
     *
     * @return list<TokenKind> always includes {@see TokenKind::Plain}
     */
    public function unstyledKinds(): array
    {
        $kinds = [];
        foreach (TokenKind::cases() as $kind) {
            if (! $this->style($kind)->equals($this->plain())) {
                continue;
            }
            if ($this->dark !== null && ! $this->dark->style($kind)->equals($this->dark->plain())) {
                continue;
            }
            $kinds[] = $kind;
        }

        return $kinds;
    }

    /** The stylesheet wrapped in a `<style>` element, ready to echo into a page. */
    public function styleTag(): string
    {
        return "<style>\n{$this->css}\n</style>";
    }

    #[NoDiscard('the returned copy carries the new style; the original Theme is unchanged')]
    public function withStyle(TokenKind $kind, Style $style): self
    {
        return clone($this, ['styles' => [...$this->styles, $kind->value => $style]]);
    }

    #[NoDiscard]
    public function withClassPrefix(string $classPrefix): self
    {
        return new self($this->name, $this->styles, $this->background, $this->foreground, $classPrefix, $this->dark, $this->darkMode);
    }

    /**
     * One rule per distinct declaration block, selectors grouped.
     *
     * @param Theme|null      $over  the palette these rules override (a dual theme's light side)
     * @param list<TokenKind> $skip
     * @return list<string>
     */
    private function tokenRules(Theme $palette, ?Theme $over, array $skip, string $scope): array
    {
        $selectors = [];
        foreach (TokenKind::cases() as $kind) {
            if (in_array($kind, $skip, true)) {
                continue;
            }
            // A token inherits weight and slant from the container, and in a dark palette
            // from the light rule it overrides: whatever those set and this style
            // does not must be reset explicitly.
            $inherited = $over === null ? [$palette->plain()] : [$palette->plain(), $over->plain(), $over->style($kind)];
            $selectors[self::declarations($palette->style($kind), $inherited)][] = "{$scope}.{$this->classPrefix}{$kind->value}";
        }

        $rules = [];
        foreach ($selectors as $declarations => $group) {
            $rules[] = implode(',', $group) . '{' . $declarations . '}';
        }

        return $rules;
    }

    /** @param list<Style> $inherited styles whose bold/italic would otherwise show through */
    private static function declarations(Style $style, array $inherited): string
    {
        $out = "color:{$style->color}";
        if ($style->bold) {
            $out .= ';font-weight:bold';
        } elseif (array_any($inherited, static fn (Style $other): bool => $other->bold)) {
            $out .= ';font-weight:normal';
        }
        if ($style->italic) {
            $out .= ';font-style:italic';
        } elseif (array_any($inherited, static fn (Style $other): bool => $other->italic)) {
            $out .= ';font-style:normal';
        }

        return $out;
    }
}
