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
 *
 * The relaxed dialect reads JSON5 and JSONC with one lexer: comments, single-quoted
 * strings, bare identifier keys, hex numbers, signed and dotted numbers, Infinity
 * and NaN, and line continuations in strings. It runs its own loop so the strict
 * loop stays exactly as it was.
 */
final class JsonLexer implements Grammar
{
    /** Bytes that can begin a JSON token; anything else is skipped as a plain run. */
    private const string TOKEN_START = " \t\r\n\"{}[]:,-.0123456789tfn";

    /** Bytes that can begin or continue a relaxed token; the rest is skipped as a plain run. */
    private const string RELAXED_TOKEN_START = " \t\r\n\"'{}[]:,+-./0123456789";

    private const string HEX_DIGITS = '0123456789abcdefABCDEF';

    private const string IDENT_START = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ_$';

    /** Bytes 0x80 and up belong to identifiers so a UTF-8 name is never split. */
    private readonly string $identStart;

    private readonly string $identPart;

    private readonly string $relaxedStop;

    public function __construct(
        private readonly bool $relaxed = false,
    ) {
        $high = '';
        for ($byte = 0x80; $byte <= 0xFF; $byte++) {
            $high .= chr($byte);
        }

        $this->identStart = self::IDENT_START . $high;
        $this->identPart = $this->identStart . '0123456789';
        $this->relaxedStop = self::RELAXED_TOKEN_START . $this->identStart;
    }

    public function tokenize(string $code, Renderer $out): void
    {
        if ($this->relaxed) {
            $this->tokenizeRelaxed($code, $out);

            return;
        }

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

    private function tokenizeRelaxed(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;
        $expectKey = false;
        $stack = [];

        while ($pos < $len) {
            $ws = strspn($code, " \t\r\n", $pos);
            if ($ws !== 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $ws));
                $pos += $ws;
                continue;
            }

            $char = $code[$pos];

            if ($char === '"' || $char === "'") {
                $pos = $this->consumeRelaxedString($code, $pos, $len, $out, $char, $expectKey ? TokenKind::Property : TokenKind::String);
                $expectKey = false;
                continue;
            }

            if ($char === '/') {
                $next = $code[$pos + 1] ?? '';
                if ($next === '/') {
                    $end = $pos + 2 + strcspn($code, "\r\n", $pos + 2);
                    $out->write(TokenKind::Comment, substr($code, $pos, $end - $pos));
                    $pos = $end;
                    continue;
                }
                if ($next === '*') {
                    $close = strpos($code, '*/', $pos + 2);
                    $end = $close === false ? $len : $close + 2;
                    $out->write(TokenKind::Comment, substr($code, $pos, $end - $pos));
                    $pos = $end;
                    continue;
                }
            }

            if (strspn($code, $this->identStart, $pos, 1) === 1) {
                $wordLen = strspn($code, $this->identPart, $pos);
                $word = substr($code, $pos, $wordLen);
                $kind = match (true) {
                    $expectKey => TokenKind::Property,
                    $word === 'true', $word === 'false', $word === 'null', $word === 'Infinity', $word === 'NaN' => TokenKind::Constant,
                    default => TokenKind::Plain,
                };
                $out->write($kind, $word);
                $pos += $wordLen;
                $expectKey = false;
                continue;
            }

            if ($char === '+' || $char === '-') {
                $wordLen = strspn($code, $this->identPart, $pos + 1);
                if ($wordLen > 0) {
                    $word = substr($code, $pos + 1, $wordLen);
                    if ($word === 'Infinity' || $word === 'NaN') {
                        $out->write(TokenKind::Constant, $char . $word);
                        $pos += 1 + $wordLen;
                        $expectKey = false;
                        continue;
                    }
                }
            }

            if ($char >= '0' && $char <= '9' || $char === '-' || $char === '+' || $char === '.') {
                $numLen = $this->scanRelaxedNumber($code, $pos, $len);
                if ($numLen > 0) {
                    $out->write(TokenKind::Number, substr($code, $pos, $numLen));
                    $pos += $numLen;
                    $expectKey = false;
                    continue;
                }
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
                    $run = 1 + strcspn($code, $this->relaxedStop, $pos + 1);
                    $out->write(TokenKind::Plain, substr($code, $pos, $run));
                    $pos += $run;
                    continue 2;
            }

            $out->write(TokenKind::Punctuation, $char);
            $pos++;
        }
    }

    /**
     * A string from its opening quote. Escapes are split out as StringEscape runs,
     * and a backslash before a line break is a continuation, not text.
     */
    private function consumeRelaxedString(string $code, int $pos, int $len, Renderer $out, string $quote, TokenKind $kind): int
    {
        $start = $pos;
        $i = $pos + 1;
        while ($i < $len) {
            $i += strcspn($code, $quote . "\\\r\n", $i);
            if ($i >= $len) {
                break;
            }
            $char = $code[$i];
            if ($char === $quote) {
                $i++;
                break;
            }
            if ($char !== '\\') {
                break; // unterminated: stop at the line break so we never run away.
            }

            $next = $code[$i + 1] ?? '';
            // A backslash at the end, or before a multi-byte character, stays text so no character is cut in half.
            if ($next === '' || $next >= "\x80") {
                $i++;
                continue;
            }

            $escape = match (true) {
                $next === "\r" => ($code[$i + 2] ?? '') === "\n" ? 3 : 2,
                $next === 'u' && strspn($code, self::HEX_DIGITS, $i + 2, 4) === 4 => 6,
                $next === 'x' && strspn($code, self::HEX_DIGITS, $i + 2, 2) === 2 => 4,
                default => 2,
            };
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
     * Length of the JSON5 number at $pos, or 0 if there is none: an optional sign,
     * hex, or decimal digits with a leading or trailing dot and an exponent.
     */
    private function scanRelaxedNumber(string $code, int $pos, int $len): int
    {
        $i = $pos;
        if ($code[$i] === '-' || $code[$i] === '+') {
            $i++;
        }

        if (($code[$i] ?? '') === '0' && (($code[$i + 1] ?? '') === 'x' || ($code[$i + 1] ?? '') === 'X')) {
            $hex = strspn($code, self::HEX_DIGITS, $i + 2);
            if ($hex > 0) {
                return $i + 2 + $hex - $pos;
            }
        }

        $integer = strspn($code, '0123456789', $i);
        $i += $integer;

        $dot = ($code[$i] ?? '') === '.';
        $fraction = $dot ? strspn($code, '0123456789', $i + 1) : 0;
        if ($integer === 0 && $fraction === 0) {
            return 0;
        }
        if ($dot) {
            $i += 1 + $fraction;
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
