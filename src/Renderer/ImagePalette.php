<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

use HelgeSverre\Highlighter\Theme\Style;
use HelgeSverre\Highlighter\Theme\Theme;

/**
 * Colors the image renderers derive from a {@see Theme}, as plain RGB plus an alpha
 * in 0..1, with the stylesheet's translucent effects (dimmed lines, gutter numbers,
 * highlight and diff bands) worked out the same way for SVG and PNG.
 *
 * A dual theme's dark palette is not used: pass `$theme->dark` to render it.
 *
 * @internal
 *
 * @phpstan-type Rgba array{int, int, int, float}
 */
final readonly class ImagePalette
{
    /** Opacity of a dimmed line, the default `--hl-dimmed-opacity` of the stylesheet. */
    public const float DIM = 0.45;

    /** Opacity of a gutter number, as `[data-line]::before`. */
    public const float GUTTER = 0.4;

    /** Opacity of the window title. */
    public const float TITLE = 0.6;

    /** @var array{highlight: Rgba, add: Rgba, del: Rgba} the band colors, as in the stylesheet */
    public const array BANDS = [
        'highlight' => [127, 127, 127, 0.18],
        'add' => [46, 160, 67, 0.18],
        'del' => [248, 81, 73, 0.18],
    ];

    /** @var list<Rgba> the close, minimize and zoom dots */
    public const array DOTS = [
        [255, 95, 87, 1.0],
        [254, 188, 46, 1.0],
        [40, 200, 64, 1.0],
    ];

    /** @var Rgba */
    public array $background;

    /** @var Rgba */
    public array $foreground;

    public function __construct(Theme $theme)
    {
        $this->background = self::rgba($theme->background);
        $this->foreground = self::rgba($theme->plain()->color);
    }

    /**
     * A style's color, optionally faded toward the background by an opacity.
     *
     * @return Rgba
     */
    public function color(Style $style, float $opacity = 1.0): array
    {
        return $this->fade(self::rgba($style->color), $opacity);
    }

    /**
     * Fade a color toward the background, so the result is opaque wherever the color
     * was: the same pixels a translucent glyph would give, without relying on the
     * target to composite.
     *
     * @param Rgba $color
     * @return Rgba
     */
    public function fade(array $color, float $opacity): array
    {
        if ($opacity >= 1.0) {
            return $color;
        }
        [$br, $bg, $bb] = $this->background;
        $mix = static fn (int $from, int $to): int => (int) round($from + (($to - $from) * $opacity));

        return [$mix($br, $color[0]), $mix($bg, $color[1]), $mix($bb, $color[2]), $color[3]];
    }

    /**
     * Parse a normalized theme hex color (`#rgb`, `#rgba`, `#rrggbb`, `#rrggbbaa`).
     *
     * @return Rgba
     */
    public static function rgba(string $hex): array
    {
        $digits = substr($hex, 1);
        if (strlen($digits) <= 4) {
            $digits = implode('', array_map(static fn (string $digit): string => $digit . $digit, str_split($digits)));
        }
        $alpha = strlen($digits) === 8 ? hexdec(substr($digits, 6, 2)) / 255 : 1.0;

        return [(int) hexdec(substr($digits, 0, 2)), (int) hexdec(substr($digits, 2, 2)), (int) hexdec(substr($digits, 4, 2)), round($alpha, 3)];
    }
}
