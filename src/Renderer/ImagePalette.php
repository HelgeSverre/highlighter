<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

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
    private const float GUTTER = 0.6;

    /** Opacity of the window title. */
    private const float TITLE = 0.6;

    /** @var array{highlight: Rgba, add: Rgba, del: Rgba} the band colors, as in the stylesheet */
    private const array BANDS = [
        'highlight' => [127, 127, 127, 0.14],
        'add' => [46, 160, 67, 0.15],
        'del' => [248, 81, 73, 0.13],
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

    /** @var Rgba */
    public array $gutter;

    /** @var Rgba */
    public array $title;

    public function __construct(Theme $theme)
    {
        $this->background = self::rgba($theme->background);
        $this->foreground = self::rgba($theme->plain()->color);
        $this->gutter = $this->fade($this->foreground, self::GUTTER);
        $this->title = $this->fade($this->foreground, self::TITLE);
    }

    /**
     * The highlight or diff band color for a line, or null when unbanded. Diff marks
     * win over a plain highlight, and a removal over an addition, as in the stylesheet.
     *
     * @return Rgba|null
     */
    public static function band(?RenderOptions $options, int $line): ?array
    {
        if ($options === null) {
            return null;
        }

        return match (true) {
            $options->isRemoved($line) => self::BANDS['del'],
            $options->isAdded($line) => self::BANDS['add'],
            $options->isHighlighted($line) => self::BANDS['highlight'],
            default => null,
        };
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
