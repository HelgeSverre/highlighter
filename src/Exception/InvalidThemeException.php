<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Exception;

use InvalidArgumentException;

/**
 * Thrown when a theme value cannot be rendered safely: a color that is not a hex
 * color, or a CSS class prefix that is not a valid identifier. Both end up inside
 * HTML attributes, CSS rules and ANSI escapes, so they are rejected at construction.
 */
final class InvalidThemeException extends InvalidArgumentException implements HighlighterException
{
    public static function color(string $color): self
    {
        return new self("'{$color}' is not a hex color (#rgb, #rgba, #rrggbb or #rrggbbaa).");
    }

    public static function classPrefix(string $prefix): self
    {
        return new self("'{$prefix}' is not a valid CSS class prefix (letters, digits, '-' and '_', starting with a letter or '_').");
    }
}
