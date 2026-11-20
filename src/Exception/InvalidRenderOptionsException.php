<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Exception;

use InvalidArgumentException;

/**
 * Thrown when {@see \HelgeSverre\Highlighter\Renderer\RenderOptions} is given a
 * line number that cannot exist: a first line below 1, or a list entry that is not
 * a positive whole number.
 */
final class InvalidRenderOptionsException extends InvalidArgumentException implements HighlighterException
{
    public static function firstLine(int $firstLine): self
    {
        return new self("firstLine must be 1 or greater, got {$firstLine}.");
    }

    public static function lineNumber(string $option, mixed $value): self
    {
        return new self("'{$option}' takes line numbers (positive whole numbers), got " . get_debug_type($value) . (is_scalar($value) ? ' ' . var_export($value, true) : '') . '.');
    }
}
