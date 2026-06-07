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
 * Single pass; `strcspn`/`strpos`/`substr_compare` consume whole runs straight
 * into the renderer. No intermediate token objects.
 */
final class JsonLexer implements Grammar
{
    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;

        // Context: are we expecting a property key (after { or , in an object)?
        $expectKey = false;
        // Stack: track nesting to know if we're in an object or array
        $stack = [];

        while ($pos < $len) {
            $char = $code[$pos];

            // Whitespace
            if (ctype_space($char)) {
                $ws = strspn($code, " \t\r\n", $pos);
                $out->write(TokenKind::Plain, substr($code, $pos, $ws));
                $pos += $ws;
                continue;
            }

            // Strings (double-quoted only in JSON)
            if ($char === '"') {
                // Determine if this is a key or a value based on context
                $kind = $expectKey ? TokenKind::Property : TokenKind::String;
                $pos = $this->consumeString($code, $pos, $len, $out, $kind);

                // After a string key, we expect a colon
                if ($expectKey) {
                    $expectKey = false;
                }
                continue;
            }

            // Numbers
            if (ctype_digit($char) || $char === '-' || $char === '.') {
                $numLen = $this->scanNumber($code, $pos, $len);
                if ($numLen > 0) {
                    $out->write(TokenKind::Number, substr($code, $pos, $numLen));
                    $pos += $numLen;
                    $expectKey = false;
                    continue;
                }
            }

            // Constants: true, false, null
            if ($char === 't' && substr_compare($code, 'true', $pos, 4) === 0) {
                $out->write(TokenKind::Constant, 'true');
                $pos += 4;
                $expectKey = false;
                continue;
            }
            if ($char === 'f' && substr_compare($code, 'false', $pos, 5) === 0) {
                $out->write(TokenKind::Constant, 'false');
                $pos += 5;
                $expectKey = false;
                continue;
            }
            if ($char === 'n' && substr_compare($code, 'null', $pos, 4) === 0) {
                $out->write(TokenKind::Constant, 'null');
                $pos += 4;
                $expectKey = false;
                continue;
            }

            // Punctuation and structure
            switch ($char) {
                case '{':
                    $out->write(TokenKind::Punctuation, '{');
                    $pos++;
                    array_push($stack, 'object');
                    $expectKey = true;
                    continue 2;

                case '}':
                    $out->write(TokenKind::Punctuation, '}');
                    $pos++;
                    if (! empty($stack) && end($stack) === 'object') {
                        array_pop($stack);
                        $expectKey = ! empty($stack) && end($stack) === 'object';
                    }
                    continue 2;

                case '[':
                    $out->write(TokenKind::Punctuation, '[');
                    $pos++;
                    array_push($stack, 'array');
                    $expectKey = false;
                    continue 2;

                case ']':
                    $out->write(TokenKind::Punctuation, ']');
                    $pos++;
                    if (! empty($stack) && end($stack) === 'array') {
                        array_pop($stack);
                        $expectKey = ! empty($stack) && end($stack) === 'object';
                    }
                    continue 2;

                case ':':
                    $out->write(TokenKind::Operator, ':');
                    $pos++;
                    // After a colon, we're expecting a value
                    $expectKey = false;
                    continue 2;

                case ',':
                    $out->write(TokenKind::Punctuation, ',');
                    $pos++;
                    // After a comma in an object, we expect a key
                    if (! empty($stack) && end($stack) === 'object') {
                        $expectKey = true;
                    }
                    continue 2;

                // Single punctuation characters
                case ')':
                case '(':
                case ';':
                case '.':
                    // These shouldn't appear in valid JSON, but handle them
                    $out->write(TokenKind::Punctuation, $char);
                    $pos++;
                    continue 2;

                default:
                    // Unknown character, emit as plain
                    $out->write(TokenKind::Plain, $char);
                    $pos++;
                    continue 2;
            }
        }
    }

    private function consumeString(string $code, int $pos, int $len, Renderer $out, TokenKind $kind): int
    {
        $i = $pos + 1;
        while ($i < $len) {
            $char = $code[$i];
            if ($char === '\\') {
                // Escape sequence
                if (($i + 1) < $len) {
                    // Check for unicode escape \uXXXX
                    if ($code[$i + 1] === 'u') {
                        $hexStart = $i + 2;
                        if (($hexStart + 4) <= $len) {
                            $hex = substr($code, $hexStart, 4);
                            if (ctype_xdigit($hex)) {
                                $out->write($kind, substr($code, $pos, $hexStart - $pos));
                                $out->write(TokenKind::StringEscape, '\\u' . $hex);
                                $i = $hexStart + 4;
                                $pos = $i;
                                continue;
                            }
                        }
                    }
                    // Simple escape: \", \\, \/, \b, \f, \n, \r, \t
                    $esc = substr($code, $i, 2);
                    $out->write($kind, substr($code, $pos, $i - $pos));
                    $out->write(TokenKind::StringEscape, $esc);
                    $i += 2;
                    $pos = $i;
                } else {
                    // Lone backslash at end
                    $out->write($kind, substr($code, $pos, $i - $pos));
                    $i++;
                    $pos = $i;
                }
                continue;
            }
            if ($char === '"') {
                $i++;
                break;
            }
            if ($char === "\n" || $char === "\r") {
                // Unterminated string, stop at newline
                break;
            }
            $i++;
        }

        $out->write($kind, substr($code, $pos, $i - $pos));
        return $i;
    }

    private function scanNumber(string $code, int $pos, int $len): int
    {
        $i = $pos;
        $first = $code[$i];

        // Handle negative sign
        if ($first === '-') {
            $i++;
            if ($i >= $len) {
                return 0;
            }
            $first = $code[$i];
        }

        // Integer part
        if ($first === '0') {
            $i++;
            // Check for fractional part
            if ($i < $len && $code[$i] === '.') {
                $i++;
                if ($i < $len && ctype_digit($code[$i])) {
                    $i += strspn($code, '0123456789', $i);
                } else {
                    return 0; // Just "0." is invalid
                }
            }
        } elseif (ctype_digit($first)) {
            $i += strspn($code, '0123456789', $i);
            // Check for fractional part
            if ($i < $len && $code[$i] === '.') {
                $i++;
                if ($i < $len && ctype_digit($code[$i])) {
                    $i += strspn($code, '0123456789', $i);
                } else {
                    return 0; // Digit followed by "." but no more digits
                }
            }
        } elseif ($first === '.') {
            // Leading dot: .123
            $i++;
            if ($i < $len && ctype_digit($code[$i])) {
                $i += strspn($code, '0123456789', $i);
            } else {
                return 0; // Just "." is invalid
            }
        } else {
            return 0;
        }

        // Exponent part
        if ($i < $len && ($code[$i] === 'e' || $code[$i] === 'E')) {
            $i++;
            if ($i < $len && ($code[$i] === '+' || $code[$i] === '-')) {
                $i++;
            }
            if ($i < $len && ctype_digit($code[$i])) {
                $i += strspn($code, '0123456789', $i);
            } else {
                return 0; // 'e' without digits
            }
        }

        return $i - $pos;
    }
}
