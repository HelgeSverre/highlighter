<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for JSON. JSON's object keys are syntactically identical
 * to string values, so we need context tracking: after "{" or "," we expect either
 * a key (string followed by ":") or "}"; after ":" we expect a value.
 *
 * Single pass; `strspn`/`strcspn`/`substr_compare` consume whole runs straight
 * into the renderer. No intermediate token objects. Lenient: anything that is not
 * JSON passes through as plain text, so every input byte is emitted exactly once.
 */
final class JsonLexer implements Grammar
{
    /** Bytes that can begin a JSON token; anything else is skipped as a plain run. */
    private const string TOKEN_START = " \t\r\n\"{}[]:,-.0123456789tfn";

    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;

        // Are we expecting a property key (after "{" or "," inside an object)?
        $expectKey = false;
        // Nesting, innermost last: true for an object, false for an array.
        $stack = [];

        while ($pos < $len) {
            $ws = strspn($code, " \t\r\n", $pos);
            if ($ws !== 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $ws));
                $pos += $ws;
                continue;
            }

            $char = $code[$pos];

            if ($char === '"') {
                $pos = $this->consumeString($code, $pos, $len, $out, $expectKey ? TokenKind::Property : TokenKind::String);
                $expectKey = false;
                continue;
            }

            if ($char >= '0' && $char <= '9' || $char === '-' || $char === '.') {
                $numLen = $this->scanNumber($code, $pos, $len);
                if ($numLen > 0) {
                    $out->write(TokenKind::Number, substr($code, $pos, $numLen));
                    $pos += $numLen;
                    $expectKey = false;
                    continue;
                }
            }

            foreach (['true', 'false', 'null'] as $constant) {
                if (! ($char === $constant[0] && substr_compare($code, $constant, $pos, strlen($constant)) === 0)) {
                    continue;
                }

                $out->write(TokenKind::Constant, $constant);
                $pos += strlen($constant);
                $expectKey = false;
                continue 2;
            }

            switch ($char) {
                case '{':
                case '[':
                    $stack[] = $char === '{';
                    $expectKey = $char === '{';
                    break;

                case '}':
                case ']':
                    if ($stack !== [] && array_last($stack) === ($char === '}')) {
                        array_pop($stack);
                    }
                    $expectKey = false;
                    break;

                case ',':
                    $expectKey = $stack !== [] && array_last($stack);
                    break;

                case ':':
                    $out->write(TokenKind::Operator, ':');
                    $pos++;
                    $expectKey = false;
                    continue 2;

                default:
                    // Not JSON (a comment, a stray word, non-ASCII text): one plain run
                    // up to the next byte that could start a token. Always advances.
                    $run = 1 + strcspn($code, self::TOKEN_START, $pos + 1);
                    $out->write(TokenKind::Plain, substr($code, $pos, $run));
                    $pos += $run;
                    continue 2;
            }

            $out->write(TokenKind::Punctuation, $char);
            $pos++;
        }
    }

    /** A string from its opening quote, with escapes split out as StringEscape runs. */
    private function consumeString(string $code, int $pos, int $len, Renderer $out, TokenKind $kind): int
    {
        $start = $pos;
        $i = $pos + 1;
        while ($i < $len) {
            $i += strcspn($code, "\"\\\r\n", $i);
            if ($i >= $len) {
                break;
            }
            $char = $code[$i];
            if ($char === '"') {
                $i++;
                break;
            }
            if ($char !== '\\') {
                break; // unterminated: stop at the newline so we never run away.
            }

            $next = $code[$i + 1] ?? "\n";
            if ($next === "\n" || $next === "\r") {
                $i++; // a backslash with nothing to escape is just part of the string.
                continue;
            }

            // \uXXXX, or a two-byte escape: \" \\ \/ \b \f \n \r \t
            $escape = $next === 'u' && strspn($code, '0123456789abcdefABCDEF', $i + 2, 4) === 4 ? 6 : 2;
            if ($i > $start) {
                $out->write($kind, substr($code, $start, $i - $start));
            }
            $out->write(TokenKind::StringEscape, substr($code, $i, $escape));
            $i += $escape;
            $start = $i;
        }

        if ($i > $start) {
            $out->write($kind, substr($code, $start, $i - $start));
        }

        return $i;
    }

    /**
     * Length of the number at $pos, or 0 if there is none. Lenient about leading
     * zeros and a leading dot; a trailing "." or "e" without digits is left out.
     */
    private function scanNumber(string $code, int $pos, int $len): int
    {
        $i = $pos;
        if ($code[$i] === '-') {
            $i++;
        }

        $integer = strspn($code, '0123456789', $i);
        $i += $integer;

        $fraction = ($code[$i] ?? '') === '.' ? strspn($code, '0123456789', $i + 1) : 0;
        if ($fraction > 0) {
            $i += 1 + $fraction;
        }
        if ($integer === 0 && $fraction === 0) {
            return 0;
        }

        if ($i < $len && ($code[$i] === 'e' || $code[$i] === 'E')) {
            $j = $i + 1;
            if ($j < $len && ($code[$j] === '+' || $code[$j] === '-')) {
                $j++;
            }
            $exponent = strspn($code, '0123456789', $j);
            if ($exponent > 0) {
                $i = $j + $exponent;
            }
        }

        return $i - $pos;
    }
}
