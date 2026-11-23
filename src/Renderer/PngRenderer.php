<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

use GdImage;
use HelgeSverre\Highlighter\Exception\ImageRenderException;
use HelgeSverre\Highlighter\Exception\InvalidImageOptionsException;
use HelgeSverre\Highlighter\Theme\Theme;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Renders highlighted code as a PNG image with ext-gd and a TrueType or OpenType
 * font file the caller supplies (no font is bundled). {@see flush()} returns the PNG
 * bytes. The layout matches {@see SvgRenderer}: the same cell grid, gutter, bands,
 * dimming and title bar.
 *
 * Every character cluster is drawn at its own cell, so the grid holds whatever the
 * font's advance: by default the cell is the font's measured advance, and
 * {@see ImageOptions::$charWidth} overrides it. GD does no shaping and no font
 * fallback, so characters the font lacks are drawn as its missing-glyph box, and
 * complex scripts appear as isolated glyphs; give a font that covers the code.
 *
 * Bold and italic use the matching font files when given. Without a bold file, bold
 * is imitated by drawing the glyph twice one device pixel apart; without an italic
 * file, italic text is drawn upright.
 *
 * Lengths in {@see ImageOptions} are CSS pixels; `$scale` multiplies them (2 for a
 * sharp image on a high-density screen).
 */
final class PngRenderer implements Renderer
{
    /** GD takes sizes in points at 96 dpi. */
    private const float POINTS_PER_PIXEL = 0.75;

    /** Size the font is measured at, in pixels, so integer bounding boxes are precise enough. */
    private const float MEASURE_SIZE = 1000.0;

    private readonly CellGrid $grid;

    private readonly ImagePalette $palette;

    /** @var array<string, array{font: string, color: array{int, int, int, float}, fakeBold: bool}> kind value => drawing style */
    private readonly array $styles;

    /** Font advance, ascent and descent in em, from the regular font. */
    private readonly float $advance;

    private readonly float $ascent;

    private readonly float $descent;

    /**
     * @param string      $fontPath           regular face (.ttf, .otf, or the first face of a .ttc)
     * @param int         $scale              device pixels per CSS pixel, 1 to 8
     * @param string|null $boldFontPath       face for bold styles
     * @param string|null $italicFontPath     face for italic styles
     * @param string|null $boldItalicFontPath face for bold italic styles; falls back to bold, then italic
     * @param int         $maxPixels          refuse to allocate an image larger than this (GD keeps 4 bytes per pixel)
     */
    public function __construct(
        Theme $theme,
        private readonly string $fontPath,
        private readonly ?RenderOptions $options = null,
        private readonly ImageOptions $image = new ImageOptions(),
        private readonly int $scale = 1,
        ?string $boldFontPath = null,
        ?string $italicFontPath = null,
        ?string $boldItalicFontPath = null,
        private readonly int $maxPixels = 16_000_000,
    ) {
        if (! self::isSupported()) {
            throw ImageRenderException::missingGd();
        }
        if ($scale < 1 || $scale > 8) {
            throw InvalidImageOptionsException::scale($scale);
        }

        $box = self::box($fontPath, self::MEASURE_SIZE, 'M');
        $run = self::box($fontPath, self::MEASURE_SIZE, str_repeat('M', 11));
        $tall = self::box($fontPath, self::MEASURE_SIZE, 'Hgjpqy|');
        // Ten advances separate the left edges of the first and the eleventh M.
        $this->advance = (($run[2] - $run[0] - ($box[2] - $box[0])) / 10) / self::MEASURE_SIZE;
        $this->ascent = -min($tall[5], $tall[7]) / self::MEASURE_SIZE;
        $this->descent = max($tall[1], $tall[3]) / self::MEASURE_SIZE;

        foreach (array_filter([$boldFontPath, $italicFontPath, $boldItalicFontPath], static fn (?string $path): bool => $path !== null) as $path) {
            self::box($path, self::MEASURE_SIZE, 'M');
        }

        $this->grid = new CellGrid($image->tabWidth);
        $this->palette = new ImagePalette($theme);

        $styles = [];
        foreach (TokenKind::cases() as $kind) {
            $style = $theme->style($kind);
            $font = match (true) {
                $style->bold && $style->italic => $boldItalicFontPath ?? $boldFontPath ?? $italicFontPath ?? $fontPath,
                $style->bold => $boldFontPath ?? $fontPath,
                $style->italic => $italicFontPath ?? $fontPath,
                default => $fontPath,
            };
            $styles[$kind->value] = [
                'font' => $font,
                'color' => ImagePalette::rgba($style->color),
                'fakeBold' => $style->bold && $boldFontPath === null && ($boldItalicFontPath === null || ! $style->italic),
            ];
        }
        $this->styles = $styles;
    }

    /** Whether this PHP can render PNGs: ext-gd with FreeType. */
    public static function isSupported(): bool
    {
        return function_exists('imagettftext') && function_exists('imagepng');
    }

    public function open(): void
    {
        $this->grid->reset();
    }

    public function write(TokenKind $kind, string $text): void
    {
        $this->grid->write($kind, $text);
    }

    /** @return string the PNG bytes */
    public function flush(): string
    {
        $lines = $this->grid->lines();
        $columns = $this->grid->columns();
        $this->grid->reset();

        $image = $this->image;
        $scale = (float) $this->scale;
        $fontSize = $image->fontSize * $scale;
        $points = $fontSize * self::POINTS_PER_PIXEL;
        $cell = ($image->charWidth ?? $this->advance) * $fontSize;
        $lineHeight = $image->lineHeight * $fontSize;
        $padding = $image->padding * $scale;
        $first = $this->options !== null ? $this->options->firstLine : 1;
        $numbered = $this->options !== null && $this->options->lineNumbers;

        $gutterColumns = $numbered ? strlen((string) ($first + count($lines) - 1)) : 0;
        $codeX = $padding + ($numbered ? ($gutterColumns + 2) * $cell : 0.0);
        $top = $image->windowTitle !== null ? $image->titleBarHeight() * $scale : $padding;
        $width = (int) ceil($codeX + ($columns * $cell) + $padding);
        $height = (int) ceil($top + (count($lines) * $lineHeight) + $padding);
        $baseline = (($lineHeight - (($this->ascent + $this->descent) * $fontSize)) / 2) + ($this->ascent * $fontSize);

        if (($width * $height) > $this->maxPixels) {
            throw ImageRenderException::tooLarge($width, $height, $this->maxPixels);
        }

        $canvas = imagecreatetruecolor(max(1, $width), max(1, $height));
        $colors = [];
        /** @param array{int, int, int, float} $rgba */
        $color = static function (array $rgba) use ($canvas, &$colors): int {
            $key = implode(',', $rgba);

            return $colors[$key] ??= (int) imagecolorallocatealpha($canvas, $rgba[0], $rgba[1], $rgba[2], 127 - (int) round($rgba[3] * 127));
        };

        // The background replaces the transparent canvas instead of blending into it,
        // so overlapping corner pieces of a translucent background do not darken.
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefilledrectangle($canvas, 0, 0, $width - 1, $height - 1, $color([0, 0, 0, 0.0]));
        self::roundedRectangle($canvas, $width, $height, (int) round($image->cornerRadius() * $scale), $color($this->palette->background));
        imagealphablending($canvas, true);

        if ($image->windowTitle !== null) {
            $this->titleBar($canvas, $color, $image->windowTitle, $width, $points);
        }

        $gutterColor = $this->palette->fade($this->palette->foreground, ImagePalette::GUTTER);
        foreach ($lines as $index => $segments) {
            $number = $first + $index;
            $y = $top + ($index * $lineHeight);
            $decoration = CellGrid::decoration($this->options, $number);
            $opacity = $decoration['dim'] ? ImagePalette::DIM : 1.0;

            if ($decoration['band'] !== null) {
                imagefilledrectangle($canvas, 0, (int) round($y), $width - 1, (int) round($y + $lineHeight) - 1, $color(ImagePalette::BANDS[$decoration['band']]));
            }
            $baselineY = (int) round($y + $baseline);

            if ($numbered) {
                $digits = (string) $number;
                $ink = $color($this->palette->fade($gutterColor, $opacity));
                foreach (str_split($digits) as $offset => $digit) {
                    $x = $padding + (($gutterColumns - strlen($digits) + $offset) * $cell);
                    imagettftext($canvas, $points, 0, (int) round($x), $baselineY, $ink, $this->fontPath, $digit);
                }
            }

            foreach ($segments as $segment) {
                $style = $this->styles[$segment['kind']->value];
                $ink = $color($this->palette->fade($style['color'], $opacity));
                $column = $segment['column'];
                foreach (CellGrid::clusters($segment['text']) as [$cluster, $cells]) {
                    if ($cluster !== ' ') {
                        $cluster = self::forGd($cluster);
                        $x = (int) round($codeX + ($column * $cell));
                        imagettftext($canvas, $points, 0, $x, $baselineY, $ink, $style['font'], $cluster);
                        if ($style['fakeBold']) {
                            imagettftext($canvas, $points, 0, $x + $this->scale, $baselineY, $ink, $style['font'], $cluster);
                        }
                    }
                    $column += $cells;
                }
            }
        }

        $stream = fopen('php://memory', 'w+b');
        if ($stream === false || ! imagepng($canvas, $stream)) {
            throw ImageRenderException::encodingFailed();
        }
        rewind($stream);
        $png = (string) stream_get_contents($stream);
        fclose($stream);

        return $png;
    }

    /** @param callable(array{int, int, int, float}): int $color */
    private function titleBar(GdImage $canvas, callable $color, string $title, int $width, float $points): void
    {
        $scale = (float) $this->scale;
        $unit = ($this->image->fontSize * $scale) / 7;
        $centre = ($this->image->titleBarHeight() * $scale) / 2;
        $padding = $this->image->padding * $scale;

        foreach (ImagePalette::DOTS as $index => $dot) {
            $diameter = (int) round(6 * $unit);
            imagefilledellipse($canvas, (int) round($padding + (3 * $unit) + ($index * 10 * $unit)), (int) round($centre), $diameter, $diameter, $color($dot));
        }

        $title = CellGrid::clean($title);
        if ($title === '') {
            return;
        }
        $title = self::forGd($title);
        $box = self::box($this->fontPath, $points / self::POINTS_PER_PIXEL, $title);
        $x = (int) round(($width - ($box[2] - $box[0])) / 2) - $box[0];
        $y = (int) round($centre + ((($this->ascent - $this->descent) * $this->image->fontSize * $scale) / 2));
        imagettftext($canvas, $points, 0, $x, $y, $color($this->palette->fade($this->palette->foreground, ImagePalette::TITLE)), $this->fontPath, $title);
    }

    /**
     * Text as GD reads it. GD expands numeric character references (`&#65;` draws
     * "A"), so `&` is passed as a reference itself. GD decodes UTF-8 only up to three
     * bytes and draws a longer sequence as Latin-1 garbage, and it ignores references
     * above U+FFFF, so a character beyond the Basic Multilingual Plane (most emoji)
     * cannot be drawn at all: it becomes U+FFFD.
     */
    private static function forGd(string $text): string
    {
        if (strcspn($text, "&\xF0\xF1\xF2\xF3\xF4") === strlen($text)) {
            return $text;
        }

        return (string) preg_replace_callback('/&|[\x{10000}-\x{10FFFF}]/u', static fn (array $match): string => $match[0] === '&' ? '&#38;' : "\u{FFFD}", $text);
    }

    private static function roundedRectangle(GdImage $canvas, int $width, int $height, int $radius, int $color): void
    {
        $radius = min($radius, intdiv($width, 2), intdiv($height, 2));
        if ($radius <= 0) {
            imagefilledrectangle($canvas, 0, 0, $width - 1, $height - 1, $color);

            return;
        }
        imagefilledrectangle($canvas, $radius, 0, $width - 1 - $radius, $height - 1, $color);
        imagefilledrectangle($canvas, 0, $radius, $width - 1, $height - 1 - $radius, $color);
        $diameter = $radius * 2;
        foreach ([[$radius, $radius], [$width - 1 - $radius, $radius], [$radius, $height - 1 - $radius], [$width - 1 - $radius, $height - 1 - $radius]] as [$x, $y]) {
            imagefilledellipse($canvas, $x, $y, $diameter, $diameter, $color);
        }
    }

    /**
     * The bounding box of text in a font at a pixel size, turning GD's warning for an
     * unreadable font into an exception.
     *
     * @return array<int, int>
     */
    private static function box(string $font, float $pixels, string $text): array
    {
        if (! is_file($font) || ! is_readable($font)) {
            throw ImageRenderException::unreadableFont($font, 'no readable file at that path');
        }
        $error = '';
        set_error_handler(static function (int $level, string $message) use (&$error): bool {
            $error = $message;

            return true;
        });
        try {
            /** @var array<int, int>|false $box */
            $box = imagettfbbox($pixels * self::POINTS_PER_PIXEL, 0, $font, $text);
        } finally {
            restore_error_handler();
        }
        if ($box === false || $error !== '') {
            throw ImageRenderException::unreadableFont($font, $error);
        }

        return $box;
    }
}
