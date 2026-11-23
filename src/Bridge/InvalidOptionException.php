<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge;

use HelgeSverre\Highlighter\Exception\HighlighterException;
use HelgeSverre\Highlighter\Exception\InvalidRenderOptionsException;
use HelgeSverre\Highlighter\Theme\Themes;
use InvalidArgumentException;
use Stringable;

/**
 * Thrown when configuration passes an option the bridges do not know or a value an
 * option cannot take, so a typo there fails at boot; and, in strict mode
 * ({@see CodeBlocks::$strict}), when a template names an option that does not
 * exist. A block's option values never throw: what cannot be read is dropped.
 */
final class InvalidOptionException extends InvalidArgumentException implements HighlighterException
{
    public static function unknown(string $name): self
    {
        return new self("Unknown highlighter option '{$name}'; the options are " . implode(', ', BlockOptions::names()) . '.');
    }

    public static function value(string $name, mixed $value, string $expected): self
    {
        return new self("Highlighter option '{$name}' takes {$expected}, got " . self::shown($value) . '.');
    }

    /** One entry of a list that cannot be read, shown inside the whole value. */
    public static function item(string $name, mixed $value, mixed $item, string $expected): self
    {
        return new self("Highlighter option '{$name}' takes {$expected}, got " . self::shown($value) . ', in which ' . self::shown($item) . ' is not one.');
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

    /** A theme given to one block, which takes none: a theme's stylesheet styles every block on the page. */
    public static function blockTheme(string $block, string $instead): self
    {
        return new self(
            "{$block} takes no theme: every theme renders the same markup, and the theme's stylesheet, printed once per page, styles every block. Set the theme there: {$instead}.",
        );
    }

    /** A default language the registry does not know, set by a developer. */
    public static function defaultLanguage(string $language): self
    {
        return new self("Unknown default language '{$language}' for highlighted code; give a language the highlighter knows, or null for none.");
    }

    /** The type of $value, and the value itself when it is short enough to read in a message. */
    private static function shown(mixed $value): string
    {
        $shown = match (true) {
            is_scalar($value) => var_export($value, true),
            is_array($value) => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '',
            $value instanceof Stringable => var_export((string) $value, true),
            default => '',
        };
        if (strlen($shown) > 200) {
            $shown = substr($shown, 0, 200) . '…';
        }

        return rtrim(get_debug_type($value) . ' ' . $shown);
    }
}
