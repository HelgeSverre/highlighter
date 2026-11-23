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
 * Plain runs pass through; styled runs are wrapped in `\e[…m … \e[0m`. Control
 * bytes in the source (ESC, BEL, …) are shown as visible symbols, never sent raw.
 */
final class AnsiRenderer implements Renderer
{
    private const string RESET = "\e[0m";

    /** Bytes a terminal would act on: C0 controls (except tab and newline) and DEL. */
    private const string CONTROLS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f\x7f";

    /** @var array<string, string> kind value => opening escape, or '' for uncolored kinds */
    private readonly array $openers;

    private string $buffer = '';

    public function __construct(
        Theme $theme,
        ColorDepth $depth = ColorDepth::TrueColor,
    ) {
        $openers = [];
        foreach (TokenKind::cases() as $kind) {
            // Kinds the theme styles like plain text stay uncolored, like plain text does.
            $openers[$kind->value] = $depth === ColorDepth::NoColor || $theme->style($kind)->equals($theme->plain())
                ? ''
                : "\e[" . self::sgr($theme->style($kind), $depth) . 'm';
        }
        $this->openers = $openers;
    }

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
        if ($text === '') {
            return;
        }
        if (strcspn($text, self::CONTROLS) !== strlen($text)) {
            $text = self::neutralize($text);
        }
        if (str_contains($text, "\xC2")) {
            // C1 controls (U+0080–U+009F, e.g. the one-character CSI) are escapes too.
            $text = (string) preg_replace('/\xC2[\x80-\x9F]/', "\u{FFFD}", $text);
        }

        $opener = $this->openers[$kind->value];
        if ($opener === '') {
            $this->buffer .= $text;

            return;
        }

        // Close and reopen the color around each newline, so a pager or a prompt that
        // prints between lines never inherits it.
        $this->buffer .= $opener . str_replace("\n", self::RESET . "\n" . $opener, $text) . self::RESET;
    }

    public function flush(): string
    {
        $out = $this->buffer;
        $this->buffer = '';

        return $out;
    }

    /**
     * Replace control bytes with their visible Unicode "control picture" (ESC → ␛),
     * so highlighted source can never drive the terminal.
     */
    private static function neutralize(string $text): string
    {
        static $map = null;
        if ($map === null) {
            $map = ["\x7f" => "\u{2421}"];
            for ($byte = 0; $byte < 0x20; $byte++) {
                if (! ($byte !== 0x09 && $byte !== 0x0a)) {
                    continue;
                }

                $map[chr($byte)] = "\xE2\x90" . chr(0x80 + $byte);
            }
        }

        return strtr($text, $map);
    }

    /** The SGR parameters for a style at a color depth. */
    private static function sgr(Style $style, ColorDepth $depth): string
    {
        [$r, $g, $b] = $style->rgb();

        $params = match ($depth) {
            ColorDepth::TrueColor => "38;2;{$r};{$g};{$b}",
            ColorDepth::Color256 => '38;5;' . self::toAnsi256($r, $g, $b),
            ColorDepth::Color16, ColorDepth::NoColor => (string) self::toAnsi16($r, $g, $b),
        };

        if ($style->bold) {
            $params .= ';1';
        }
        if ($style->italic) {
            $params .= ';3';
        }

        return $params;
    }

    /** Map an RGB color to the nearest xterm-256 index (6×6×6 cube + grayscale ramp). */
    private static function toAnsi256(int $r, int $g, int $b): int
    {
        // Near-gray colors land on the 24-step grayscale ramp (232–255: 8, 18, … 238),
        // unless pure black or white from the cube is closer.
        if (abs($r - $g) < 8 && abs($g - $b) < 8) {
            if ($r < 4) {
                return 16;
            }
            if ($r > 246) {
                return 231;
            }

            return 232 + max(0, min(23, (int) round(($r - 8) / 10)));
        }

        // Cube levels are 0, 95, 135, 175, 215, 255.
        $cube = static fn (int $v): int => match (true) {
            $v < 48 => 0,
            $v < 115 => 1,
            default => (int) round(($v - 55) / 40),
        };

        return 16 + (36 * $cube($r)) + (6 * $cube($g)) + $cube($b);
    }

    /**
     * Map an RGB color to one of the 16 basic ANSI foreground codes by hue, not by
     * distance: a salmon keyword stays red and an orange type stays yellow, where the
     * nearest palette entry in RGB space would be gray.
     */
    private static function toAnsi16(int $r, int $g, int $b): int
    {
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);

        // Little saturation: one of the four grays, by brightness. The brightness is
        // the middle of the channels, not the brightest one, so a bluish comment grey
        // such as GitHub's #9198a1 stays grey instead of turning into the text colour.
        $gray = intdiv($max + $min, 2);
        if (($max - $min) < 40) {
            return match (true) {
                $gray < 64 => 30,
                $gray < 160 => 90,
                $gray < 240 => 37,
                default => 97,
            };
        }

        // Otherwise the channels in the upper half of the color's own range pick
        // the hue (red 1, green 2, blue 4), and a strong primary picks the bright set.
        $threshold = (($max + $min) / 2) - 8;
        $hue = ($r >= $threshold ? 1 : 0) | ($g >= $threshold ? 2 : 0) | ($b >= $threshold ? 4 : 0);

        return ($max >= 230 ? 90 : 30) + $hue;
    }
}
