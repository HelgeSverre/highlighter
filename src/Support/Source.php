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
     * Normalize input for highlighting: unify line endings, trim trailing
     * whitespace, and turn NUL bytes into U+FFFD, the replacement character, which
     * is what an HTML parser makes of one; no output format has a use for NUL.
     * Written with the PHP 8.5 pipe operator so the transform reads top-to-bottom
     * in the order it happens.
     */
    public static function normalize(string $code): string
    {
        return $code |> self::unifyNewlines(...) |> rtrim(...) |> self::replaceNul(...);
    }

    /** One search over the whole input, so code without NUL bytes, nearly all of it, pays nothing more. */
    private static function replaceNul(string $code): string
    {
        return str_contains($code, "\0") ? str_replace("\0", "\u{FFFD}", $code) : $code;
    }

    public static function unifyNewlines(string $code): string
    {
        return str_replace(["\r\n", "\r"], "\n", $code);
    }
}
