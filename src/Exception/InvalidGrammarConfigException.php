<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Exception;

use InvalidArgumentException;

/**
 * Thrown when a {@see \HelgeSverre\Highlighter\Grammar\GrammarConfig} is built from
 * malformed data (unknown keys, wrong shapes) — failing loudly at the boundary
 * instead of deep inside the scanner. Extends {@see InvalidArgumentException}.
 */
final class InvalidGrammarConfigException extends InvalidArgumentException implements HighlighterException
{
    public static function unknownKeys(array $keys): self
    {
        return new self('Unknown GrammarConfig key(s): ' . implode(', ', $keys) . '.');
    }

    public static function wrongType(string $key, string $expected): self
    {
        return new self("GrammarConfig key '{$key}' must be {$expected}.");
    }
}
