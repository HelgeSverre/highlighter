<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge;

use HelgeSverre\Highlighter\Exception\HighlighterException;
use HelgeSverre\Highlighter\Exception\InvalidRenderOptionsException;
use HelgeSverre\Highlighter\Theme\Themes;
use InvalidArgumentException;

/**
 * Thrown when a template or framework configuration passes an option the bridges
 * do not know, or a value an option cannot take. Options come from developers
 * (templates, config files), so a typo fails loudly instead of being ignored.
 */
final class InvalidOptionException extends InvalidArgumentException implements HighlighterException
{
    public static function unknown(string $name): self
    {
        return new self("Unknown highlighter option '{$name}'; the options are " . implode(', ', BlockOptions::names()) . '.');
    }

    public static function value(string $name, mixed $value, string $expected): self
    {
        $shown = match (true) {
            is_scalar($value) => ' ' . var_export($value, true),
            is_array($value) => ' ' . (json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: ''),
            default => '',
        };

        return new self("Highlighter option '{$name}' takes {$expected}, got " . get_debug_type($value) . rtrim($shown) . '.');
    }

    /**
     * @param array{int, int} $first
     * @param array{int, int} $second
     */
    public static function overlap(string $name, array $first, array $second): self
    {
        return new self("Highlighter option '{$name}' takes ranges that do not overlap, got {$first[0]}-{$first[1]} and {$second[0]}-{$second[1]}.");
    }

    /** A value {@see \HelgeSverre\Highlighter\Renderer\RenderOptions} itself rejected, such as an id prefix. */
    public static function rejected(InvalidRenderOptionsException $e): self
    {
        return new self('Invalid highlighter option: ' . $e->getMessage(), 0, $e);
    }

    public static function theme(string $name): self
    {
        return new self("Unknown highlighter theme '{$name}'; the built-in themes are " . implode(', ', Themes::names()) . '.');
    }

    public static function language(mixed $language): self
    {
        return new self('The highlighter language must be a string, got ' . get_debug_type($language) . '.');
    }
}
