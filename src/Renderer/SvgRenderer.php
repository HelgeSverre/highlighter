<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

use HelgeSverre\Highlighter\Theme\Style;
use HelgeSverre\Highlighter\Theme\Theme;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Renders highlighted code as a standalone SVG document: the theme's background,
 * one `<text>` per line, one `<tspan>` per run of the same look, optional gutter
 * numbers and an optional window title bar.
 *
 * There is no font engine here, so the layout is a grid of character cells that
 * assumes a monospace font with a fixed advance of {@see ImageOptions::$charWidth}
 * em (0.6 by default, which fits Menlo, SF Mono, Consolas, DejaVu Sans Mono and
 * most others). Every tspan carries its own `x`, so text snaps back onto the grid
 * at every run boundary, every tab stop and every wide character even when the
 * viewer's font disagrees; within one run only the font decides. Wide characters
 * take two cells and combining marks none (see {@see CellGrid}). Ligatures are
 * turned off so `->` stays two cells.
 *
 * {@see RenderOptions} are honoured: gutter numbers from `firstLine`, highlight and
 * diff bands across the full width, and dimming outside the focused lines. The
 * output is deterministic: the same input gives the same bytes.
 */
final class SvgRenderer implements Renderer
{
    public const string DEFAULT_FONT = "ui-monospace, SFMono-Regular, Menlo, Consolas, 'Liberation Mono', 'DejaVu Sans Mono', monospace";

    /** Default cell width in em when {@see ImageOptions::$charWidth} is null. */
    public const float CHAR_WIDTH = 0.6;

    private const int ESCAPE = ENT_XML1 | ENT_COMPAT | ENT_SUBSTITUTE;

    private readonly CellGrid $grid;

    private readonly ImagePalette $palette;

    /** @var array<string, string> kind value => tspan attributes, '' for kinds that look like plain text */
    private readonly array $attributes;

    /** Font family and size, for every text element. */
    private readonly string $fontAttributes;

    /** Fill, weight and slant of plain text, for the group that holds the code. */
    private readonly string $plainAttributes;

    public function __construct(
        Theme $theme,
        private readonly ?RenderOptions $options = null,
        private readonly ImageOptions $image = new ImageOptions(),
        string $fontFamily = self::DEFAULT_FONT,
    ) {
        $this->grid = new CellGrid($image->tabWidth);
        $this->palette = new ImagePalette($theme);

        $plain = $theme->plain();
        $attributes = [];
        foreach (TokenKind::cases() as $kind) {
            $attributes[$kind->value] = self::styleAttributes($theme->style($kind), $plain);
        }
        $this->attributes = $attributes;

        $this->fontAttributes = ' font-family="' . htmlspecialchars($fontFamily, self::ESCAPE, 'UTF-8') . '" font-size="' . self::number($image->fontSize) . '"';
        $this->plainAttributes = self::fill(ImagePalette::rgba($plain->color)) . ($plain->bold ? ' font-weight="bold"' : '') . ($plain->italic ? ' font-style="italic"' : '');
    }

    public function open(): void
    {
        $this->grid->reset();
    }

    public function write(TokenKind $kind, string $text): void
    {
        $this->grid->write($kind, $text);
    }

    public function flush(): string
    {
        $lines = $this->grid->lines();
        $columns = $this->grid->columns();
        $this->grid->reset();

        $image = $this->image;
        $fontSize = $image->fontSize;
        $cell = ($image->charWidth ?? self::CHAR_WIDTH) * $fontSize;
        $lineHeight = $image->lineHeight * $fontSize;
        $first = $this->options !== null ? $this->options->firstLine : 1;
        $numbered = $this->options !== null && $this->options->lineNumbers;

        $gutterColumns = $numbered ? strlen((string) ($first + count($lines) - 1)) : 0;
        $codeX = $image->padding + ($numbered ? ($gutterColumns + 2) * $cell : 0.0);
        $top = $image->windowTitle !== null ? $image->titleBarHeight() : $image->padding;
        $width = (int) ceil($codeX + ($columns * $cell) + $image->padding);
        $height = (int) ceil($top + (count($lines) * $lineHeight) + $image->padding);
        // The baseline that centres the em box in the line box, for a font whose
        // ascent is 0.8 em (true of the common monospace fonts to within a pixel).
        $baseline = (($lineHeight - $fontSize) / 2) + ($fontSize * 0.8);

        $radius = $image->cornerRadius();
        $out = [
            '<svg xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="' . $height . '" viewBox="0 0 ' . $width . ' ' . $height . '">',
            '<rect width="' . $width . '" height="' . $height . '"' . ($radius > 0 ? ' rx="' . self::number($radius) . '"' : '') . self::fill($this->palette->background) . '/>',
        ];
        if ($image->windowTitle !== null) {
            array_push($out, ...$this->titleBar($image->windowTitle, $width));
        }

        $bands = [];
        $gutter = [];
        $text = [];
        foreach ($lines as $index => $segments) {
            $number = $first + $index;
            $y = $top + ($index * $lineHeight);
            $decoration = CellGrid::decoration($this->options, $number);
            $dim = $decoration['dim'] ? ' opacity="' . self::number(ImagePalette::DIM) . '"' : '';

            if ($decoration['band'] !== null) {
                $bands[] =
                    '<rect y="'
                    . self::number($y)
                    . '" width="'
                    . $width
                    . '" height="'
                    . self::number($lineHeight)
                    . '"'
                    . self::fill(ImagePalette::BANDS[$decoration['band']])
                    . '/>';
            }
            $baselineY = self::number($y + $baseline);
            if ($numbered) {
                $gutter[] = '<text x="' . self::number($image->padding + ($gutterColumns * $cell)) . '" y="' . $baselineY . '"' . $dim . '>' . $number . '</text>';
            }
            $spans = $this->spans($segments, $codeX, $cell);
            if ($spans !== '') {
                $text[] = '<text y="' . $baselineY . '"' . $dim . '>' . $spans . '</text>';
            }
        }

        array_push($out, ...$bands);
        if ($gutter !== []) {
            $out[] = '<g' . $this->fontAttributes . self::fill($this->palette->fade($this->palette->foreground, ImagePalette::GUTTER)) . ' text-anchor="end">';
            array_push($out, ...$gutter);
            $out[] = '</g>';
        }
        if ($text !== []) {
            $out[] = '<g' . $this->fontAttributes . $this->plainAttributes . ' xml:space="preserve" style="font-variant-ligatures:none">';
            array_push($out, ...$text);
            $out[] = '</g>';
        }
        $out[] = '</svg>';

        return implode("\n", $out) . "\n";
    }

    /**
     * One line's tspans. Neighbouring segments that look the same are merged; leading
     * and trailing spaces become position instead of text, so they cannot drift.
     *
     * @param list<array{kind: TokenKind, text: string, column: int, width: int, wide: bool}> $segments
     */
    private function spans(array $segments, float $codeX, float $cell): string
    {
        /** @var list<array{attributes: string, text: string, column: int, width: int, wide: bool}> $merged */
        $merged = [];
        foreach ($segments as $segment) {
            $attributes = $this->attributes[$segment['kind']->value];
            $last = array_key_last($merged);
            if (
                $last !== null
                && $merged[$last]['attributes'] === $attributes
                && ! $merged[$last]['wide']
                && ! $segment['wide']
                && ($merged[$last]['column'] + $merged[$last]['width']) === $segment['column']
            ) {
                $merged[$last]['text'] .= $segment['text'];
                $merged[$last]['width'] += $segment['width'];

                continue;
            }
            $merged[] = [
                'attributes' => $attributes,
                'text' => $segment['text'],
                'column' => $segment['column'],
                'width' => $segment['width'],
                'wide' => $segment['wide'],
            ];
        }

        $out = '';
        foreach ($merged as $span) {
            $text = rtrim($span['text'], ' ');
            $trimmed = ltrim($text, ' ');
            if ($trimmed === '') {
                continue;
            }
            $column = $span['column'] + (strlen($text) - strlen($trimmed));
            $out .= '<tspan x="' . self::number($codeX + ($column * $cell)) . '"' . $span['attributes'] . '>' . htmlspecialchars($trimmed, self::ESCAPE, 'UTF-8') . '</tspan>';
        }

        return $out;
    }

    /** @return list<string> */
    private function titleBar(string $title, int $width): array
    {
        $image = $this->image;
        $unit = $image->fontSize / 7;
        $centre = $image->titleBarHeight() / 2;

        $out = [];
        foreach (ImagePalette::DOTS as $index => $color) {
            $out[] =
                '<circle cx="'
                . self::number($image->padding + (3 * $unit) + ($index * 10 * $unit))
                . '" cy="'
                . self::number($centre)
                . '" r="'
                . self::number(3 * $unit)
                . '"'
                . self::fill($color)
                . '/>';
        }
        $title = CellGrid::clean($title);
        if ($title !== '') {
            $out[] =
                '<text x="'
                . self::number($width / 2)
                . '" y="'
                . self::number($centre + ($image->fontSize * 0.3))
                . '"'
                . $this->fontAttributes
                . self::fill($this->palette->fade($this->palette->foreground, ImagePalette::TITLE))
                . ' text-anchor="middle">'
                . htmlspecialchars($title, self::ESCAPE, 'UTF-8')
                . '</text>';
        }

        return $out;
    }

    /** The tspan attributes that make a style differ from plain text. */
    private static function styleAttributes(Style $style, Style $plain): string
    {
        if ($style->equals($plain)) {
            return '';
        }
        $out = '';
        if ($style->color !== $plain->color) {
            $color = ImagePalette::rgba($style->color);
            $out = self::fill($color);
            // fill-opacity inherits on its own: an opaque color under a translucent plain one needs it reset.
            if ($color[3] >= 1.0 && ImagePalette::rgba($plain->color)[3] < 1.0) {
                $out .= ' fill-opacity="1"';
            }
        }
        if ($style->bold !== $plain->bold) {
            $out .= $style->bold ? ' font-weight="bold"' : ' font-weight="normal"';
        }
        if ($style->italic !== $plain->italic) {
            $out .= $style->italic ? ' font-style="italic"' : ' font-style="normal"';
        }

        return $out;
    }

    /**
     * A fill as `#rrggbb` plus `fill-opacity`: eight-digit hex is SVG 2 only, and
     * many rasterizers still read SVG 1.1.
     *
     * @param array{int, int, int, float} $color
     */
    private static function fill(array $color): string
    {
        $out = sprintf(' fill="#%02x%02x%02x"', $color[0], $color[1], $color[2]);

        return $color[3] < 1.0 ? $out . ' fill-opacity="' . self::number($color[3]) . '"' : $out;
    }

    /** A length with at most two decimals and no trailing zeros, independent of locale. */
    private static function number(float|int $value): string
    {
        $out = rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');

        return $out === '-0' ? '0' : $out;
    }
}
