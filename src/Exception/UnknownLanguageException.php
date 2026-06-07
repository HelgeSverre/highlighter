<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Exception;

use InvalidArgumentException;

/**
 * Thrown when a language id/alias has no registered grammar. Extends
 * {@see InvalidArgumentException} so existing catches keep working.
 */
final class UnknownLanguageException extends InvalidArgumentException implements HighlighterException
{
    public static function forId(string $idOrAlias): self
    {
        return new self("No grammar registered for language '{$idOrAlias}'.");
    }
}
