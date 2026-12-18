<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Theme;

use HelgeSverre\Highlighter\Exception\InvalidThemeException;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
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
    /** Bracket pair colours for a theme that brings none: those of the GitHub themes, for dark and light backgrounds. */
    private const array DARK_BRACKETS = ['#e3b341', '#ff9bce', '#1cb0ab', '#79c0ff', '#56d364', '#d2a8ff'];

    private const array LIGHT_BRACKETS = ['#805900', '#bf3989', '#106e75', '#0969da', '#1a7f37', '#8250df'];

    /**
     * The complete stylesheet for this theme, recomputed on read. Every colour and
     * spacing is a custom property declared on `:where(.hl-block)`, which has zero
     * specificity, so a page restyles a block by setting a property on `.hl-block`
     * without overriding a rule. `docs/block-anatomy.md` lists every property.
     *
     *  - the custom properties: the palette, then chrome colours mixed from it;
     *  - the block, scroll area and code;
     *  - one rule per token kind the theme styles differently from plain text (the
     *    others get no element, see {@see unstyledKinds()});
     *  - the bracket pair depths, after the token rules so they win over punctuation;
     *  - line mode: line numbers, line states (including a diff's file and hunk header
     *    lines and inline changes), collapsible ranges, wrap mode, indent guides;
     *  - the header;
     *  - for a dual theme, the dark palette, activated per {@see $darkMode}: it
     *    redefines the palette properties, and resets weight and slant where they differ.
     */
    public string $css {
        get {
            $p = $this->classPrefix;
            $skip = $this->unstyledKinds();
            // The negative inline margin lets a tinted row reach the code's edges.
            $bleed = "margin-inline:calc(-1*var(--{$p}code-padding-inline));padding-inline:var(--{$p}code-padding-inline)";
            $hang = "var(--{$p}line-indent) + var(--{$p}hanging-indent)";
            $gutter = "var(--{$p}gutter-width) + var(--{$p}gutter-gap)";

            $rules = [
                ":where(.{$p}block,.{$p}inline){" . $this->palette($this, $skip) . self::chromeProperties($p) . '}',
                // Sites style pre, code, figure, figcaption and button, often as
                // `.prose pre`: the block's own elements take every box property such
                // rules set, by element and class, so neither wins on order alone.
                ":is(pre,figure).{$p}block{margin:var(--{$p}block-margin);padding:0;border:0;border-radius:var(--{$p}block-border-radius);background:var(--{$p}block-background);color:var(--{$p}block-color)"
                    . self::font($this->plain(), [])
                    . '}',
                ".{$p}block .{$p}scroll{margin:0;padding:0;border:0;border-radius:0;background:none;color:inherit}",
                ".{$p}scroll{overflow-x:auto;tab-size:var(--{$p}scroll-tab-size)}",
                // Inline code in prose shares the palette but none of the block's layout.
                "code.{$p}inline{border:0;background:var(--{$p}block-background);color:var(--{$p}block-color);padding:var(--{$p}inline-padding);border-radius:var(--{$p}inline-border-radius)}",
                "code.{$p}code{display:inline-block;box-sizing:border-box;min-width:100%;margin:0;padding:var(--{$p}code-padding-block) var(--{$p}code-padding-inline);border:0;border-radius:0;background:none;color:inherit}",
                // Typography styles quote inline code with generated backticks.
                "code.{$p}code::before,code.{$p}code::after,code.{$p}inline::before,code.{$p}inline::after{content:none}",
                ...$this->tokenRules($skip),
                // After the token rules, so a bracket wins over a styled punctuation class.
                ...$this->bracketRules(),
                // An empty line still needs a box, or its tint has no height.
                ".{$p}line:empty::after{content:\"\\200b\"}",
                ".{$p}line[data-line]::before{content:attr(data-line);display:inline-block;min-width:var(--{$p}gutter-width);margin-inline-end:var(--{$p}gutter-gap);text-align:right;color:var(--{$p}line-number-color);user-select:none;-webkit-user-select:none}",
                ".{$p}highlighted,.{$p}added,.{$p}removed,.{$p}file-header,.{$p}hunk-header,.{$p}line:target{display:inline-block;box-sizing:content-box;min-width:100%;{$bleed}}",
                ".{$p}highlighted{background:var(--{$p}highlighted-background)}",
                ".{$p}added{background:var(--{$p}added-background)}",
                ".{$p}removed{background:var(--{$p}removed-background)}",
                ".{$p}file-header{background:var(--{$p}file-header-background)}",
                ".{$p}hunk-header{background:var(--{$p}hunk-header-background)}",
                ".{$p}inline-change{border-radius:.2em}",
                ".{$p}added .{$p}inline-change{background:var(--{$p}added-change-background)}",
                ".{$p}removed .{$p}inline-change{background:var(--{$p}removed-change-background)}",
                ".{$p}line:target{background:var(--{$p}targeted-background)}",
                ".{$p}dimmed{opacity:var(--{$p}dimmed-opacity)}",
                ".{$p}collapsible-summary{display:block;list-style:none;cursor:pointer;{$bleed};background:var(--{$p}collapsible-summary-background);color:var(--{$p}collapsible-summary-color);user-select:none;-webkit-user-select:none}",
                ".{$p}collapsible-summary::-webkit-details-marker{display:none}",
                // The label is generated, so it never becomes part of copied text.
                ".{$p}collapsible-summary::before{content:\"\\25B8\\A0\" attr(data-line-count) var(--{$p}collapsible-summary-label)}",
                ".{$p}collapsible[open]>.{$p}collapsible-summary::before{content:\"\\25BE\\A0\" attr(data-line-count) var(--{$p}collapsible-summary-label)}",
                // One line reads "1 line": CSS cannot pick a plural form from a number, but it can match this one.
                ".{$p}collapsible-summary[data-line-count=\"1\"]::before{content:\"\\25B8\\A0\" attr(data-line-count) var(--{$p}collapsible-summary-label-one)}",
                ".{$p}collapsible[open]>.{$p}collapsible-summary[data-line-count=\"1\"]::before{content:\"\\25BE\\A0\" attr(data-line-count) var(--{$p}collapsible-summary-label-one)}",
                ".{$p}wrap{white-space:pre-wrap;overflow-wrap:anywhere}",
                ".{$p}wrap>.{$p}code{display:block}",
                // Inline blocks, not blocks: the newline between two block boxes would
                // render as an empty row. Wrapped rows start past the line's own indent
                // (set per line by the renderer) plus the hanging indent; a negative
                // text-indent pulls the first row back to the start.
                ".{$p}wrap .{$p}line{display:inline-block;box-sizing:border-box;width:calc(100% + 2*var(--{$p}code-padding-inline));margin-inline:calc(-1*var(--{$p}code-padding-inline));padding-inline:calc(var(--{$p}code-padding-inline) + {$hang}) var(--{$p}code-padding-inline);text-indent:calc(-1*({$hang}))}",
                ".{$p}wrap .{$p}line[data-line]{padding-inline-start:calc(var(--{$p}code-padding-inline) + {$gutter} + {$hang});text-indent:calc(-1*({$gutter} + {$hang}))}",
                ".{$p}wrap .{$p}line::before{text-indent:0}",
                // One guide at the start of every indent unit. An inline block, so the
                // background spans the full line height and adjacent lines' guides meet;
                // its own text-indent is reset, since wrap mode's would shift it.
                ".{$p}indent{display:inline-block;white-space:pre;text-indent:0;background:linear-gradient(to right,var(--{$p}indent-guide-color) var(--{$p}indent-guide-width),transparent 0) 0 0/calc(var(--{$p}indent-unit)*1ch) 100% repeat-x}",
                ".{$p}block>.{$p}header{display:flex;flex-wrap:wrap;align-items:center;gap:var(--{$p}header-gap);margin:0;padding:var(--{$p}header-padding);font-size:var(--{$p}header-font-size);font-family:inherit;font-style:normal;font-weight:400;text-align:start;background:var(--{$p}header-background);color:var(--{$p}header-color);border-bottom:1px solid var(--{$p}header-border-color);border-start-start-radius:inherit;border-start-end-radius:inherit}",
                // A header holding only the copy button, still hidden because no script runs, would be an empty bar.
                ".{$p}block>.{$p}header:has(>.{$p}toolbar:only-child>.{$p}copy-button[hidden]:only-child){display:none}",
                // Header text is content: a long word wraps inside the header, and a long text stops after a few lines.
                ".{$p}title,.{$p}file-name,.{$p}language-badge{min-width:0;overflow-wrap:anywhere;display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:var(--{$p}header-text-lines);line-clamp:var(--{$p}header-text-lines);overflow:hidden}",
                ".{$p}language-badge,.{$p}toolbar{margin-inline-start:auto}",
                ".{$p}language-badge+.{$p}toolbar{margin-inline-start:0}",
                ".{$p}language-badge{color:var(--{$p}language-badge-color)}",
                ".{$p}diff-stats{font-variant-numeric:tabular-nums}",
                ".{$p}diff-stats-added{color:var(--{$p}inserted-color,{$this->style(TokenKind::Inserted)->color})}",
                ".{$p}diff-stats-removed{color:var(--{$p}deleted-color,{$this->style(TokenKind::Deleted)->color})}",
                ".{$p}toolbar{display:flex;gap:var(--{$p}toolbar-gap)}",
                ".{$p}block .{$p}copy-button{font:inherit;cursor:pointer;margin:0;padding:var(--{$p}copy-button-padding);background:var(--{$p}copy-button-background);color:var(--{$p}copy-button-color);border:1px solid var(--{$p}copy-button-border-color);border-radius:var(--{$p}copy-button-border-radius);max-width:var(--{$p}copy-button-max-width);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}",
                ".{$p}block .{$p}copy-button:hover{background:var(--{$p}copy-button-hover-background)}",
                // The script that copies sets data-copied for a moment; the button says so in the inserted colour.
                ".{$p}block .{$p}copy-button[data-copied]{color:var(--{$p}copy-button-copied-color);border-color:currentColor}",
                // The browser's own selection colour can sit too close to a token colour to read.
                ".{$p}block ::selection,.{$p}inline::selection,.{$p}inline ::selection{background:var(--{$p}selection-background)}",
            ];

            $dark = $this->dark;
            if ($dark === null) {
                return implode("\n", $rules);
            }

            $palette = $this->palette($dark, $skip);
            $font = ltrim(self::font($dark->plain(), [$this->plain()]), ';');
            if ($this->darkMode === DarkMode::Media) {
                $block = [":where(.{$p}block,.{$p}inline){{$palette}}"];
                if ($font !== '') {
                    $block[] = ":is(pre,figure).{$p}block{{$font}}";
                }
                $rules[] = "@media (prefers-color-scheme:dark){\n" . implode("\n", [...$block, ...$this->darkFontRules($dark, $skip, '')]) . "\n}";
            } else {
                // The dark class works on an ancestor or on the block itself.
                $rules[] = ":where(.{$p}dark .{$p}block,.{$p}block.{$p}dark,.{$p}dark .{$p}inline,.{$p}inline.{$p}dark){{$palette}}";
                if ($font !== '') {
                    $rules[] = ".{$p}dark .{$p}block,.{$p}block.{$p}dark{{$font}}";
                }
                array_push($rules, ...$this->darkFontRules($dark, $skip, ".{$p}dark "));
            }

            return implode("\n", $rules);
        }
    }

    public readonly string $background;

    public readonly string $foreground;

    /** Whether the background is dark (Rec. 709 luminance below 128). */
    public readonly bool $isDark;

    /**
     * The bracket pair colour of each depth, always six: a theme given fewer repeats
     * them in order. One given none gets a palette chosen for its background.
     *
     * @var list<string>
     */
    public readonly array $bracketColors;

    /** The colour of a closing bracket with no opener. */
    public readonly string $unmatchedBracketColor;

    /**
     * @param StyleMap    $styles      keyed by {@see TokenKind::$value}
     * @param string      $classPrefix prepended to every CSS class this theme's stylesheet and renderer use
     * @param Theme|null  $dark        the dark palette of a dual theme; only its styles and colors are used
     * @param list<string> $bracketColors one to six bracket pair colours, outermost depth first; [] for a default for the background
     * @param string|null $unmatchedBracketColor null for a default for the background
     */
    public function __construct(
        public readonly string $name,
        public readonly array $styles,
        string $background = '#ffffff',
        string $foreground = '#000000',
        public readonly string $classPrefix = 'hl-',
        public readonly ?Theme $dark = null,
        public readonly DarkMode $darkMode = DarkMode::Media,
        array $bracketColors = [],
        ?string $unmatchedBracketColor = null,
    ) {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_-]*$/D', $classPrefix) !== 1) {
            throw InvalidThemeException::classPrefix($classPrefix);
        }
        $this->background = Style::hex($background);
        $this->foreground = Style::hex($foreground);

        [$red, $green, $blue] = new Style($this->background)->rgb();
        $this->isDark = ((0.2126 * $red) + (0.7152 * $green) + (0.0722 * $blue)) < 128;
        if ($bracketColors === []) {
            $bracketColors = $this->isDark ? self::DARK_BRACKETS : self::LIGHT_BRACKETS;
        }
        $count = count($bracketColors);
        if (! array_is_list($bracketColors) || $count > RenderOptions::MAX_BRACKET_LEVELS) {
            throw new InvalidThemeException('bracketColors takes a list of one to ' . RenderOptions::MAX_BRACKET_LEVELS . " colours, got {$count}.");
        }
        $colors = [];
        for ($level = 0; $level < RenderOptions::MAX_BRACKET_LEVELS; $level++) {
            $colors[] = Style::hex($bracketColors[$level % $count]);
        }
        $this->bracketColors = $colors;
        $this->unmatchedBracketColor = Style::hex($unmatchedBracketColor ?? ($this->isDark ? '#f85149' : '#cf222e'));
    }

    /** The style for a kind, falling back to the style of {@see TokenKind::fallback()}, then to the plain-text style. */
    public function style(TokenKind $kind): Style
    {
        $style = $this->styles[$kind->value] ?? null;
        if ($style !== null) {
            return $style;
        }
        $fallback = $kind->fallback();

        return $fallback === null ? $this->plain() : $this->style($fallback);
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
        return new self(
            $this->name,
            $this->styles,
            $this->background,
            $this->foreground,
            $classPrefix,
            $this->dark,
            $this->darkMode,
            $this->bracketColors,
            $this->unmatchedBracketColor,
        );
    }

    /**
     * The palette properties: block background and text colour, one colour per
     * styled token kind, and the bracket pair colours.
     *
     * @param list<TokenKind> $skip
     */
    private function palette(Theme $palette, array $skip): string
    {
        $p = $this->classPrefix;
        $out = "--{$p}block-background:{$palette->background};--{$p}block-color:{$palette->plain()->color}";
        foreach (TokenKind::cases() as $kind) {
            if (in_array($kind, $skip, true)) {
                continue;
            }
            $out .= ";--{$p}{$kind->value}-color:{$palette->style($kind)->color}";
        }
        foreach ($palette->bracketColors as $index => $color) {
            $out .= ";--{$p}bracket-" . ($index + 1) . "-color:{$color}";
        }

        return $out . ";--{$p}bracket-unmatched-color:{$palette->unmatchedBracketColor}";
    }

    /**
     * Chrome spacing and colours. The colours are mixed from the palette properties,
     * so they follow a dark palette and a page's own block colours.
     */
    private static function chromeProperties(string $p): string
    {
        $mix = static fn (int $percent): string => "color-mix(in srgb,var(--{$p}block-color) {$percent}%,var(--{$p}block-background))";

        return implode('', [
            ";--{$p}block-margin:1em 0",
            ";--{$p}block-border-radius:0",
            ";--{$p}code-padding-block:.75em",
            ";--{$p}code-padding-inline:1em",
            ";--{$p}inline-padding:.125em .375em",
            ";--{$p}inline-border-radius:.25em",
            ";--{$p}header-background:" . $mix(6),
            ";--{$p}header-color:" . $mix(85),
            ";--{$p}header-border-color:" . $mix(15),
            ";--{$p}header-padding:.5em 1em",
            ";--{$p}header-gap:.75em",
            ";--{$p}header-font-size:.875em",
            ";--{$p}header-text-lines:3",
            ";--{$p}language-badge-color:" . $mix(70),
            ";--{$p}toolbar-gap:.5em",
            ";--{$p}copy-button-background:transparent",
            ";--{$p}copy-button-color:currentColor",
            ";--{$p}copy-button-border-color:" . $mix(30),
            ";--{$p}copy-button-padding:.125em .625em",
            ";--{$p}copy-button-border-radius:.375em",
            ";--{$p}copy-button-max-width:16em",
            ";--{$p}copy-button-hover-background:" . $mix(10),
            ";--{$p}copy-button-copied-color:var(--{$p}inserted-color,currentColor)",
            ";--{$p}gutter-width:3ch",
            ";--{$p}gutter-gap:1em",
            ";--{$p}line-number-color:" . $mix(60),
            ";--{$p}highlighted-background:rgba(127,127,127,.14)",
            ";--{$p}added-background:rgba(46,160,67,.15)",
            ";--{$p}removed-background:rgba(248,81,73,.13)",
            ";--{$p}added-change-background:rgba(46,160,67,.35)",
            ";--{$p}removed-change-background:rgba(248,81,73,.3)",
            ";--{$p}file-header-background:color-mix(in srgb,var(--{$p}block-color) 8%,transparent)",
            ";--{$p}hunk-header-background:rgba(56,139,253,.12)",
            ";--{$p}targeted-background:rgba(212,167,44,.2)",
            ";--{$p}dimmed-opacity:.45",
            ";--{$p}collapsible-summary-background:color-mix(in srgb,var(--{$p}block-color) 8%,transparent)",
            ";--{$p}collapsible-summary-color:" . $mix(70),
            ";--{$p}collapsible-summary-label:\" lines\"",
            ";--{$p}collapsible-summary-label-one:\" line\"",
            ";--{$p}hanging-indent:2ch",
            ";--{$p}line-indent:0ch",
            ";--{$p}scroll-tab-size:8",
            ";--{$p}bracket-unmatched-decoration:underline wavy",
            ";--{$p}indent-unit:4",
            ";--{$p}indent-guide-color:" . $mix(15),
            ";--{$p}indent-guide-width:1px",
            ";--{$p}selection-background:rgba(56,139,253,.3)",
        ]);
    }

    /**
     * One rule per styled kind. The colour falls back to this palette's own, so
     * inner HTML from {@see \HelgeSverre\Highlighter\Highlighter::highlight()} keeps
     * its colours even outside a block.
     *
     * @param list<TokenKind> $skip
     * @return list<string>
     */
    private function tokenRules(array $skip): array
    {
        $p = $this->classPrefix;
        $rules = [];
        foreach (TokenKind::cases() as $kind) {
            if (in_array($kind, $skip, true)) {
                continue;
            }
            $style = $this->style($kind);
            $rules[] = ".{$p}{$kind->value}{color:var(--{$p}{$kind->value}-color,{$style->color})" . self::font($style, [$this->plain()]) . '}';
        }

        return $rules;
    }

    /**
     * One rule per bracket depth, and one for an unmatched closer. Like the token
     * rules, the colour falls back to this palette's own.
     *
     * @return list<string>
     */
    private function bracketRules(): array
    {
        $p = $this->classPrefix;
        $rules = [];
        foreach ($this->bracketColors as $index => $color) {
            $level = $index + 1;
            $rules[] = ".{$p}bracket-{$level}{color:var(--{$p}bracket-{$level}-color,{$color})}";
        }
        $rules[] = ".{$p}bracket-unmatched{color:var(--{$p}bracket-unmatched-color,{$this->unmatchedBracketColor});text-decoration:var(--{$p}bracket-unmatched-decoration)}";

        return $rules;
    }

    /**
     * Weight and slant for the dark palette, only where they differ from the light
     * rule they override; kinds that share declarations share a rule.
     *
     * @param list<TokenKind> $skip
     * @return list<string>
     */
    private function darkFontRules(Theme $dark, array $skip, string $scope): array
    {
        $selectors = [];
        foreach (TokenKind::cases() as $kind) {
            if (in_array($kind, $skip, true)) {
                continue;
            }
            // A token inherits weight and slant from the block, and from the light
            // rule it overrides: whatever those set and this style does not must be
            // reset explicitly.
            $font = self::font($dark->style($kind), [$dark->plain(), $this->plain(), $this->style($kind)]);
            if ($font !== self::font($this->style($kind), [$this->plain()])) {
                $selectors[ltrim($font, ';')][] = "{$scope}.{$this->classPrefix}{$kind->value}";
            }
        }

        $rules = [];
        foreach ($selectors as $declarations => $group) {
            $rules[] = implode(',', $group) . '{' . $declarations . '}';
        }

        return $rules;
    }

    /**
     * Weight and slant declarations, each led by `;`.
     *
     * @param list<Style> $inherited styles whose bold/italic would otherwise show through
     */
    private static function font(Style $style, array $inherited): string
    {
        $out = '';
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
