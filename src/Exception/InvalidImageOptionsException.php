<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Exception;

use InvalidArgumentException;

/**
 * Thrown when {@see \HelgeSverre\Highlighter\Renderer\ImageOptions} gets a size
 * that cannot be laid out (a font size, line height or cell width that is not a
 * positive finite number, a negative padding or radius, or a tab width below 1),
 * or {@see \HelgeSverre\Highlighter\Renderer\PngRenderer} a scale outside 1 to 8.
 */
final class InvalidImageOptionsException extends InvalidArgumentException implements HighlighterException
{
    public static function positive(string $option, float|int $value): self
    {
        return new self("'{$option}' must be greater than 0, got {$value}.");
    }

    public static function notNegative(string $option, float|int $value): self
    {
        return new self("'{$option}' must be 0 or greater, got {$value}.");
    }

    public static function scale(int $scale): self
    {
        return new self("scale must be between 1 and 8, got {$scale}.");
    }
}
