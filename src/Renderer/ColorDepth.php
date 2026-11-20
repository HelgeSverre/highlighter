<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

/**
 * How much color a terminal can show. {@see AnsiRenderer} degrades a theme's hex
 * colors to the chosen tier so output looks right everywhere from a truecolor
 * terminal down to a 16-color TTY (or no color at all).
 */
enum ColorDepth
{
    case TrueColor; // 24-bit: \e[38;2;R;G;Bm
    case Color256; // xterm 256: \e[38;5;Nm
    case Color16; // 8 + 8 bright: \e[3Xm / \e[9Xm
    case NoColor; // plain text, no escapes

    /**
     * Detect the terminal's capability from the environment, following the shared
     * conventions: a non-empty NO_COLOR disables color; COLORTERM and TERM pick the
     * tier; FORCE_COLOR (non-empty, not "0") guarantees at least 16 colors.
     */
    public static function fromEnvironment(): self
    {
        if ((string) getenv('NO_COLOR') !== '') {
            return self::NoColor;
        }

        $colorterm = strtolower((string) getenv('COLORTERM'));
        $term = strtolower((string) getenv('TERM'));

        $depth = match (true) {
            $term === '' || $term === 'dumb' => self::NoColor,
            str_contains($colorterm, 'truecolor'), str_contains($colorterm, '24bit'), str_contains($term, '-direct'), str_contains($term, 'kitty') => self::TrueColor,
            str_contains($term, '256color') => self::Color256,
            default => self::Color16,
        };

        return $depth === self::NoColor && self::forced() ? self::Color16 : $depth;
    }

    /**
     * The depth to use when writing to $stream: no color unless it is an interactive
     * terminal (so piping to a file or another program yields plain text), with
     * FORCE_COLOR as the override.
     *
     * @param resource $stream
     */
    public static function forStream(mixed $stream): self
    {
        return stream_isatty($stream) || self::forced() ? self::fromEnvironment() : self::NoColor;
    }

    private static function forced(): bool
    {
        $force = (string) getenv('FORCE_COLOR');

        return $force !== '' && $force !== '0' && (string) getenv('NO_COLOR') === '';
    }
}
