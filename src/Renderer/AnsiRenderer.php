<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

use HelgeSverre\Highlighter\Theme\Style;
use HelgeSverre\Highlighter\Theme\Theme;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Emits ANSI SGR escape sequences for terminal output — the engine running
 * outside the browser. The {@see ColorDepth} controls the escape tier: 24-bit
 * truecolor, the xterm 256 cube, the basic 16 colors, or no color at all, so a
 * theme's hex palette renders correctly on any terminal.
 *
 * Plain runs pass through untouched; styled runs are wrapped in `\e[…m … \e[0m`.
 */
final class AnsiRenderer implements Renderer
{
    private const string RESET = "\e[0m";

    private string $buffer = '';

    public function __construct(
        private readonly Theme $theme,
        private readonly ColorDepth $depth = ColorDepth::TrueColor,
    ) {}

    /** Build a renderer whose color tier matches the current terminal. */
    public static function fromEnvironment(Theme $theme): self
    {
        return new self($theme, ColorDepth::fromEnvironment());
    }

    public function open(): void
    {
        $this->buffer = '';
    }

    public function write(TokenKind $kind, string $text): void
    {
        if ($kind === TokenKind::Plain || $this->depth === ColorDepth::NoColor) {
            $this->buffer .= $text;

            return;
        }

        $style = $this->theme->style($kind);
        $this->buffer .= "\e[" . $this->sgr($style) . 'm' . $text . self::RESET;
    }

    public function flush(): string
    {
        $out = $this->buffer;
        $this->buffer = '';

        return $out;
    }

    /** The SGR parameters for a style at this renderer's color depth. */
    private function sgr(Style $style): string
    {
        [$r, $g, $b] = $style->rgb();

        $color = match ($this->depth) {
            ColorDepth::TrueColor => "38;2;{$r};{$g};{$b}",
            ColorDepth::Color256 => '38;5;' . self::toAnsi256($r, $g, $b),
            ColorDepth::Color16 => (string) self::toAnsi16($r, $g, $b),
            ColorDepth::NoColor => '', // unreachable; handled in write()
        };

        if ($style->bold) {
            $color .= ';1';
        }
        if ($style->italic) {
            $color .= ';3';
        }

        return $color;
    }

    /** Map an RGB color to the nearest xterm-256 index (6×6×6 cube + grayscale ramp). */
    private static function toAnsi256(int $r, int $g, int $b): int
    {
        // Near-gray colors land on the 24-step grayscale ramp (indices 232–255).
        if (abs($r - $g) < 8 && abs($g - $b) < 8) {
            if ($r < 8) {
                return 16;
            }
            if ($r > 248) {
                return 231;
            }

            return (int) round((($r - 8) / 247) * 24) + 232;
        }

        $cube = static fn (int $v): int => match (true) {
            $v < 48 => 0,
            $v < 115 => 1,
            default => min(5, (int) round(($v - 35) / 40)),
        };

        return 16 + (36 * $cube($r)) + (6 * $cube($g)) + $cube($b);
    }

    /** Map an RGB color to the nearest of the 16 basic ANSI foreground codes. */
    private static function toAnsi16(int $r, int $g, int $b): int
    {
        // 16-color palette: [code, r, g, b]. Codes 30–37 (normal) and 90–97 (bright).
        $palette = [
            [30, 0, 0, 0],
            [31, 205, 0, 0],
            [32, 0, 205, 0],
            [33, 205, 205, 0],
            [34, 0, 0, 238],
            [35, 205, 0, 205],
            [36, 0, 205, 205],
            [37, 229, 229, 229],
            [90, 127, 127, 127],
            [91, 255, 0, 0],
            [92, 0, 255, 0],
            [93, 255, 255, 0],
            [94, 92, 92, 255],
            [95, 255, 0, 255],
            [96, 0, 255, 255],
            [97, 255, 255, 255],
        ];

        $best = 37;
        $bestDistance = PHP_INT_MAX;
        foreach ($palette as [$code, $pr, $pg, $pb]) {
            $distance = ($r - $pr) ** 2 + ($g - $pg) ** 2 + ($b - $pb) ** 2;
            if ($distance < $bestDistance) {
                $bestDistance = $distance;
                $best = $code;
            }
        }

        return $best;
    }
}
