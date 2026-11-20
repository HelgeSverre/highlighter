<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Theme;

use HelgeSverre\Highlighter\Exception\InvalidThemeException;
use NoDiscard;

/**
 * How one {@see \HelgeSverre\Highlighter\TokenKind} should look: a foreground
 * color plus optional weight/slant. Immutable — the `with*` methods return a
 * modified copy.
 *
 * The color is a hex color (`#rgb`, `#rgba`, `#rrggbb`, `#rrggbbaa`). It is written
 * into CSS, HTML attributes and ANSI escapes, so anything else is rejected here.
 */
final readonly class Style
{
    public string $color;

    public function __construct(
        string $color,
        public bool $bold = false,
        public bool $italic = false,
    ) {
        $this->color = self::hex($color);
    }

    /** Validate and normalize a hex color (trimmed, lowercased, leading `#`). */
    public static function hex(string $color): string
    {
        $hex = strtolower(ltrim(trim($color), '#'));
        if (! in_array(strlen($hex), [3, 4, 6, 8], true) || strspn($hex, '0123456789abcdef') !== strlen($hex)) {
            throw InvalidThemeException::color($color);
        }

        return '#' . $hex;
    }

    #[NoDiscard('the returned copy is the modified style; the original is unchanged')]
    public function withColor(string $color): self
    {
        return new self($color, $this->bold, $this->italic);
    }

    #[NoDiscard]
    public function withBold(bool $bold = true): self
    {
        return clone($this, ['bold' => $bold]);
    }

    #[NoDiscard]
    public function withItalic(bool $italic = true): self
    {
        return clone($this, ['italic' => $italic]);
    }

    /** Same color, weight and slant. */
    public function equals(self $other): bool
    {
        return $this->color === $other->color && $this->bold === $other->bold && $this->italic === $other->italic;
    }

    /**
     * Red, green and blue as 0–255 (an alpha channel, if present, is ignored).
     *
     * @return array{int,int,int}
     */
    public function rgb(): array
    {
        $hex = substr($this->color, 1);
        if (strlen($hex) < 6) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        return [
            (int) hexdec(substr($hex, 0, 2)),
            (int) hexdec(substr($hex, 2, 2)),
            (int) hexdec(substr($hex, 4, 2)),
        ];
    }
}
