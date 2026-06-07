<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Support;

/**
 * Small source-text helpers. The scanners assume `\n` line endings, so input is
 * normalized before tokenizing.
 */
final class Source
{
    /**
     * Normalize input for highlighting: unify line endings, then trim trailing
     * whitespace. Written with the PHP 8.5 pipe operator so the transform reads
     * top-to-bottom in the order it happens.
     */
    public static function normalize(string $code): string
    {
        return $code |> self::unifyNewlines(...) |> rtrim(...);
    }

    public static function unifyNewlines(string $code): string
    {
        return str_replace(["\r\n", "\r"], "\n", $code);
    }
}
