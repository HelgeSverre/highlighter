<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Exception;

use InvalidArgumentException;

/**
 * Thrown when {@see \HelgeSverre\Highlighter\Renderer\RenderOptions} is given a
 * value it cannot render:
 *
 * - a first line below 1;
 * - an entry of a line list (`highlight`, `add`, `remove`, `focus`, `collapse`) that
 *   is not a positive whole number or numeric string;
 * - a collapsible range that is not `[from, to]` or `'from-to'`, that runs
 *   backwards, or that overlaps another range;
 * - a line anchor prefix that is not a letter or underscore followed by letters,
 *   digits, `_`, `:`, `.` or `-`;
 * - a bracket level count outside 1 to 6, or a tab size outside 1 to 16.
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
