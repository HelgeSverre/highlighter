<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Theme;

use HelgeSverre\Highlighter\TokenKind;
use NoDiscard;

/**
 * Maps every {@see TokenKind} to a {@see Style}, plus a page background/foreground.
 *
 * Immutable: `withStyle()` returns a modified copy via `clone with`. The stylesheet
 * for {@see \HelgeSverre\Highlighter\Renderer\SpanRenderer} is exposed as the computed
 * virtual property {@see $css} (a PHP 8.4 property hook) so callers read `$theme->css`
 * as data, never having to call a builder.
 *
 * @phpstan-type StyleMap array<string, Style>
 */
final class Theme
{
    /**
     * Computed stylesheet — a get-only virtual property, recomputed on read. For a
     * dual theme it also emits the dark palette, wrapped per {@see $darkMode}.
     */
    public string $css {
        get {
            $rules = $this->tokenRules($this->styles);
            if ($this->dark === null) {
                return implode("\n", $rules);
            }

            $darkRules = $this->tokenRules($this->dark->styles);
            if ($this->darkMode === DarkMode::Media) {
                $indented = array_map(static fn (string $rule): string => '  ' . $rule, $darkRules);
                $rules[] = "@media (prefers-color-scheme: dark) {\n" . implode("\n", $indented) . "\n}";
            } else {
                foreach ($darkRules as $rule) {
                    $rules[] = ".{$this->classPrefix}dark {$rule}";
                }
            }

            return implode("\n", $rules);
        }
    }

    /**
     * @param StyleMap $styles
     * @return list<string> one CSS rule per non-plain token kind
     */
    private function tokenRules(array $styles): array
    {
        $rules = [];
        foreach ($styles as $value => $style) {
            if ($value === TokenKind::Plain->value) {
                continue; // plain runs are emitted bare; the container sets the base color.
            }
            $rules[] = ".{$this->classPrefix}{$value} { {$style->toCssDeclarations()} }";
        }

        return $rules;
    }

    /**
     * @param StyleMap $styles keyed by {@see TokenKind::$value}
     */
    public function __construct(
        public readonly string $name,
        public readonly array $styles,
        public readonly string $background = '#ffffff',
        public readonly string $foreground = '#000000',
        public readonly string $classPrefix = 'hl-',
        public readonly ?Theme $dark = null,
        public readonly DarkMode $darkMode = DarkMode::Media,
    ) {}

    /** The style for a kind, falling back to the Plain style. */
    public function style(TokenKind $kind): Style
    {
        return $this->styles[$kind->value] ?? $this->styles[TokenKind::Plain->value] ?? new Style($this->foreground);
    }

    #[NoDiscard('the returned copy carries the new style; the original Theme is unchanged')]
    public function withStyle(TokenKind $kind, Style $style): self
    {
        return clone($this, ['styles' => [...$this->styles, $kind->value => $style]]);
    }

    #[NoDiscard]
    public function withClassPrefix(string $classPrefix): self
    {
        return clone($this, ['classPrefix' => $classPrefix]);
    }
}
