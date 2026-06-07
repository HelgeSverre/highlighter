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
     * Detect the terminal's capability from the environment, honoring NO_COLOR,
     * COLORTERM and TERM (the de-facto convention shared by most CLI tools).
     */
    public static function fromEnvironment(): self
    {
        if (getenv('NO_COLOR') !== false) {
            return self::NoColor;
        }

        $colorterm = (string) getenv('COLORTERM');
        if (str_contains($colorterm, 'truecolor') || str_contains($colorterm, '24bit')) {
            return self::TrueColor;
        }

        $term = (string) getenv('TERM');
        if ($term === '' || $term === 'dumb') {
            return self::NoColor;
        }
        if (str_contains($term, '256color')) {
            return self::Color256;
        }

        return self::Color16;
    }
}
