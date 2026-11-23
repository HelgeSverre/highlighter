<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

use HelgeSverre\Highlighter\Exception\InvalidImageOptionsException;

/**
 * Layout options shared by the image renderers ({@see SvgRenderer}, {@see PngRenderer}).
 * Line numbers, highlighted lines, diff marks and focus come from {@see RenderOptions};
 * this class only covers what a picture needs on top of that.
 *
 * Lengths are in CSS pixels. The PNG renderer multiplies them by its scale factor.
 *
 * Text is laid out on a grid of character cells, which assumes a monospace font
 * whose every glyph advances by the same width: {@see $charWidth} em. Wide (East
 * Asian, emoji) characters take two cells and combining marks none.
 */
final readonly class ImageOptions
{
    /**
     * @param float       $fontSize    font size in pixels
     * @param float       $lineHeight  line box height as a multiple of the font size
     * @param float|null  $charWidth   the advance of one cell in em; null means 0.6 for SVG (most
     *                                 monospace fonts are 0.6 em wide) and the measured advance of the
     *                                 font for PNG
     * @param int         $tabWidth    columns between tab stops
     * @param float       $padding     space around the code, in pixels
     * @param string|null $windowTitle non-null draws a window title bar with three dots and this title
     *                                 ('' for the bar without a title)
     * @param float|null  $radius      corner radius; null means 8 with a title bar and 0 without
     */
    public function __construct(
        public float $fontSize = 14.0,
        public float $lineHeight = 1.5,
        public ?float $charWidth = null,
        public int $tabWidth = 4,
        public float $padding = 16.0,
        public ?string $windowTitle = null,
        public ?float $radius = null,
    ) {
        self::positive('fontSize', $fontSize);
        self::positive('lineHeight', $lineHeight);
        if ($charWidth !== null) {
            self::positive('charWidth', $charWidth);
        }
        if ($tabWidth < 1) {
            throw InvalidImageOptionsException::positive('tabWidth', $tabWidth);
        }
        self::notNegative('padding', $padding);
        if ($radius !== null) {
            self::notNegative('radius', $radius);
        }
    }

    /** The corner radius after applying the default. */
    public function cornerRadius(): float
    {
        return $this->radius ?? ($this->windowTitle !== null ? 8.0 : 0.0);
    }

    /** Height of the title bar: 0 without one. */
    public function titleBarHeight(): float
    {
        return $this->windowTitle !== null ? ($this->fontSize * 18) / 7 : 0.0;
    }

    private static function positive(string $option, float $value): void
    {
        if (! is_finite($value) || $value <= 0) {
            throw InvalidImageOptionsException::positive($option, $value);
        }
    }

    private static function notNegative(string $option, float $value): void
    {
        if (! is_finite($value) || $value < 0) {
            throw InvalidImageOptionsException::notNegative($option, $value);
        }
    }
}
