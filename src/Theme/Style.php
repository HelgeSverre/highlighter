<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Theme;

use NoDiscard;

/**
 * How one {@see \HelgeSverre\Highlighter\TokenKind} should look: a foreground
 * color plus optional weight/slant. Immutable — the `with*` methods return a
 * modified copy via PHP 8.5 `clone with`.
 */
final readonly class Style
{
    public function __construct(
        public string $color,
        public bool $bold = false,
        public bool $italic = false,
    ) {}

    #[NoDiscard('the returned copy is the modified style; the original is unchanged')]
    public function withColor(string $color): self
    {
        // PHP 8.5 "clone with": rewrites a readonly property during the clone.
        return clone($this, ['color' => $color]);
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

    /** The CSS declarations for this style, e.g. `color:#569cd6;font-style:italic`. */
    public function toCssDeclarations(): string
    {
        $out = "color:{$this->color}";
        if ($this->bold) {
            $out .= ';font-weight:bold';
        }
        if ($this->italic) {
            $out .= ';font-style:italic';
        }

        return $out;
    }

    /** The ANSI SGR parameters for this style (24-bit truecolor), e.g. `38;2;86;156;214;1`. */
    public function toAnsiParameters(): string
    {
        [$r, $g, $b] = $this->rgb();
        $params = "38;2;{$r};{$g};{$b}";
        if ($this->bold) {
            $params .= ';1';
        }
        if ($this->italic) {
            $params .= ';3';
        }

        return $params;
    }

    /** @return array{int,int,int} */
    public function rgb(): array
    {
        $hex = ltrim($this->color, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        return [
            (int) hexdec(substr($hex, 0, 2)),
            (int) hexdec(substr($hex, 2, 2)),
            (int) hexdec(substr($hex, 4, 2)),
        ];
    }
}
