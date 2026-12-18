<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for R.
 *
 * A keyword table cannot express what R's lexical grammar needs:
 *
 *   - `.` and `_` belong to names (`data.frame`, `is.na`, `..1`, `...`), and a leading
 *     dot followed by a digit is a number (`.5`), not a name;
 *   - `%…%` is one operator, whatever stands between the percent signs (`%in%`, `%>%`,
 *     `%o%`), as long as it stays on one line;
 *   - raw strings `r"(…)"`, `R'[…]'` and `r"--{…}--"` have no escapes and end at the
 *     matching bracket, the same number of dashes and the quote;
 *   - a name after `$` or `@` is a member, a name directly before `=` inside a call's
 *     parentheses is an argument name, and `\(x)` opens a lambda;
 *   - the names in the parentheses of `function(…)` and `\(…)` are parameters (their
 *     defaults are not), and a name that `<-`, `<<-` or `=` binds to such a function is
 *     a definition. `obj$f <- function()` and `f = function()` as a call's argument stay
 *     a member and an argument name: what they define is not a name in scope;
 *   - backticks quote any name: `my var`.
 *
 * Single pass; every byte is emitted once. A failed lookahead is bounded: `%…%` looks at
 * most {@see MAX_OPERATOR} bytes ahead, an unclosed string or raw string runs to the end
 * of the input, and an unclosed backtick name ends at the line break.
 */
final class RLexer implements Grammar
{
    private const int MAX_OPERATOR = 64;

    private const array KEYWORDS = [
        'function' => true,
        'if' => true,
        'else' => true,
        'for' => true,
        'while' => true,
        'repeat' => true,
        'in' => true,
        'next' => true,
        'break' => true,
    ];

    private const array CONSTANTS = [
        'TRUE' => true,
        'FALSE' => true,
        'NULL' => true,
        'NA' => true,
        'NA_integer_' => true,
        'NA_real_' => true,
        'NA_character_' => true,
        'NA_complex_' => true,
        'Inf' => true,
        'NaN' => true,
    ];

    private const string DIGITS = '0123456789';

    private const string HEX = '0123456789abcdefABCDEF';

    private const string OPERATOR_BYTES = '+-*/^<>=!&|~?:$@\\';

    private const string PUNCTUATION = '()[]{},;';

    private const array THREE_BYTE_OPERATORS = ['<<-' => true, '->>' => true, ':::' => true];

    private const array TWO_BYTE_OPERATORS = [
        '<-' => true,
        '->' => true,
        '|>' => true,
        '==' => true,
        '!=' => true,
        '<=' => true,
        '>=' => true,
        '&&' => true,
        '||' => true,
        '::' => true,
        ':=' => true,
        '**' => true,
    ];

    /** The bytes of a name after its first: letters, digits, `.`, `_` and every non-ASCII byte. */
    private readonly string $nameBytes;

    public function __construct()
    {
        $bytes = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789._';
        for ($b = 128; $b < 256; $b++) {
            $bytes .= chr($b);
        }
        $this->nameBytes = $bytes;
    }

    public function tokenize(string $code, Renderer $out): void
    {
        $n = strlen($code);
        $i = 0;
        $plain = 0; // start of the plain text not written yet
        $brackets = []; // the open brackets, innermost last
        $prev = ' '; // '(' or ',' when the last token was one, else any other byte
        $member = false; // the last token was `$` or `@`
        $callable = false; // the last token can be called: a function name, `)`, `]`, `function`, `\`
        $defines = false; // the last token was `function` or `\`, so `(` opens a parameter list

        $emit = static function (TokenKind $kind, int $from, int $to) use ($out, $code, &$plain): void {
            if ($from > $plain) {
                $out->write(TokenKind::Plain, substr($code, $plain, $from - $plain));
            }
            $out->write($kind, substr($code, $from, $to - $from));
            $plain = $to;
        };

        while ($i < $n) {
            $b = $code[$i];

            if ($b === ' ' || $b === "\t" || $b === "\n" || $b === "\r") {
                $i += strspn($code, " \t\n\r", $i);

                continue;
            }

            $wasMember = $member;
            $member = false;
            $wasCallable = $callable;
            $callable = false;
            $wasDefines = $defines;
            $defines = false;

            if ($b === '#') {
                $end = $i + strcspn($code, "\n", $i);
                if ($i > $plain) {
                    $out->write(TokenKind::Plain, substr($code, $plain, $i - $plain));
                }
                // roxygen2: `#' @param x`.
                CommentScan::write($out, substr($code, $i, $end - $i), ($code[$i + 1] ?? '') === "'" ? TokenKind::DocComment : TokenKind::Comment, DocDialect::Javadoc);
                $plain = $end;
                $i = $end;

                continue;
            }

            if ($b === '"' || $b === "'") {
                $i = $this->string($code, $n, $i, $i, $b, $emit);
                $prev = ' ';

                continue;
            }

            $raw = $b === 'r' || $b === 'R' ? $this->rawStringAt($code, $i) : null;
            if ($raw !== null) {
                $end = $raw === false ? $n : $raw;
                $emit(TokenKind::String, $i, $end);
                $i = $end;
                $prev = ' ';

                continue;
            }

            if ($b === '`') {
                $j = $i + 1;
                while ($j < $n) {
                    $j += strcspn($code, "`\\\n", $j);
                    if ($j >= $n || $code[$j] === "\n") {
                        break;
                    }
                    if ($code[$j] === '`') {
                        $j++;

                        break;
                    }
                    $j += 2;
                }
                $j = min($j, $n);
                $kind = $wasMember ? TokenKind::Property : TokenKind::Variable;
                if (! $wasMember && $this->definesFunction($code, $n, $j)) {
                    $kind = TokenKind::FunctionDefinition;
                } elseif ($this->calledAt($code, $n, $j)) {
                    $kind = TokenKind::Function;
                    $callable = true;
                }
                $emit($kind, $i, $j);
                $i = $j;
                $prev = ' ';

                continue;
            }

            $isDigit = str_contains(self::DIGITS, $b);
            if ($isDigit || $b === '.' && ($i + 1) < $n && str_contains(self::DIGITS, $code[$i + 1])) {
                $end = $this->numberEnd($code, $n, $i);
                $emit(TokenKind::Number, $i, $end);
                $i = $end;
                $prev = ' ';

                continue;
            }

            if ($b === '.' || $b === '_' || ctype_alpha($b) || $b >= "\x80") {
                $end = $i + strspn($code, $this->nameBytes, $i);
                $word = substr($code, $i, $end - $i);
                $after = $end + strspn($code, " \t", $end);
                $kind = null;
                $bracket = $brackets === [] ? '' : $brackets[array_key_last($brackets)];
                if ($wasMember) {
                    $kind = ($code[$after] ?? '') === '(' ? TokenKind::Function : TokenKind::Property;
                } elseif ($bracket === 'p' && ($prev === '(' || $prev === ',')) {
                    $kind = TokenKind::Parameter;
                } elseif ($bracket === 'f' && ($prev === '(' || $prev === ',') && ($code[$after] ?? '') === '=' && ($code[$after + 1] ?? '') !== '=') {
                    $kind = TokenKind::Property;
                } elseif (array_key_exists($word, self::KEYWORDS)) {
                    $kind = TokenKind::Keyword;
                } elseif (array_key_exists($word, self::CONSTANTS)) {
                    $kind = TokenKind::Constant;
                } elseif ($this->definesFunction($code, $n, $end)) {
                    $kind = TokenKind::FunctionDefinition;
                } elseif (($code[$after] ?? '') === '(') {
                    $kind = TokenKind::Function;
                } elseif ($word === '...' || preg_match('/^\.\.[0-9]+$/', $word) === 1) {
                    $kind = TokenKind::Variable;
                }
                if ($kind !== null) {
                    $emit($kind, $i, $end);
                    $callable = $kind === TokenKind::Function || $word === 'function';
                    $defines = $word === 'function' && $kind === TokenKind::Keyword;
                }
                $i = $end;
                $prev = ' ';

                continue;
            }

            if ($b === '%') {
                $len = strcspn($code, "%\n", $i + 1, self::MAX_OPERATOR);
                $close = $i + 1 + $len;
                if (($code[$close] ?? '') === '%') {
                    $emit(TokenKind::Operator, $i, $close + 1);
                    $i = $close + 1;
                } else {
                    $emit(TokenKind::Operator, $i, $i + 1);
                    $i++;
                }
                $prev = ' ';

                continue;
            }

            if ($b === '\\' && ($code[$i + 1] ?? '') === '(') {
                $emit(TokenKind::Keyword, $i, $i + 1);
                $callable = true;
                $defines = true;
                $i++;
                $prev = ' ';

                continue;
            }

            if (str_contains(self::OPERATOR_BYTES, $b)) {
                $three = substr($code, $i, 3);
                $two = substr($three, 0, 2);
                $width = 1;
                if (array_key_exists($three, self::THREE_BYTE_OPERATORS)) {
                    $width = 3;
                } elseif (array_key_exists($two, self::TWO_BYTE_OPERATORS)) {
                    $width = 2;
                }
                $emit(TokenKind::Operator, $i, $i + $width);
                $i += $width;
                $prev = ' ';
                $member = $width === 1 && ($b === '$' || $b === '@');

                continue;
            }

            if (str_contains(self::PUNCTUATION, $b)) {
                $emit(TokenKind::Punctuation, $i, $i + 1);
                if ($b === '(') {
                    $brackets[] = match (true) {
                        $wasDefines => 'p',
                        $wasCallable => 'f',
                        default => '(',
                    };
                } elseif ($b === '[' || $b === '{') {
                    $brackets[] = $b;
                } elseif ($b !== ',' && $b !== ';') {
                    array_pop($brackets);
                    $callable = $b !== '}';
                }
                $prev = $b === '(' || $b === ',' ? $b : ' ';
                $i++;

                continue;
            }

            $i++;
            $prev = ' ';
        }

        if ($plain < $n) {
            $out->write(TokenKind::Plain, substr($code, $plain));
        }
    }

    /**
     * Whether the name that ends at $pos is bound to a function: `<-`, `<<-` or `=` (not
     * `==`), then `function` or `\(`, with blanks between and a line break after the arrow.
     * The look covers only the blanks after the name, so it costs what the name does.
     */
    private function definesFunction(string $code, int $n, int $pos): bool
    {
        $pos += strspn($code, " \t", $pos);
        if (($code[$pos] ?? '') === '=' && ($code[$pos + 1] ?? '') !== '=') {
            $pos++;
        } elseif (substr_compare($code, '<-', $pos, 2) === 0) {
            $pos += 2;
        } elseif (substr_compare($code, '<<-', $pos, 3) === 0) {
            $pos += 3;
        } else {
            return false;
        }

        $pos += strspn($code, " \t\r\n", $pos);
        if (($code[$pos] ?? '') === '\\') {
            return ($code[$pos + 1] ?? '') === '(';
        }

        return substr_compare($code, 'function', $pos, 8) === 0 && (($pos + 8) >= $n || strspn($code, $this->nameBytes, $pos + 8, 1) === 0);
    }

    private function calledAt(string $code, int $n, int $pos): bool
    {
        $pos += strspn($code, " \t", $pos);

        return $pos < $n && $code[$pos] === '(';
    }

    /**
     * Where the number at $i ends: hex with an optional binary exponent (`0x1.8p3`), or
     * decimal with fraction and exponent, and an `L` or `i` suffix.
     */
    private function numberEnd(string $code, int $n, int $i): int
    {
        if ($code[$i] === '0' && ($code[$i + 1] ?? '') !== '' && ($code[$i + 1] === 'x' || $code[$i + 1] === 'X')) {
            $j = $i + 2;
            $j += strspn($code, self::HEX, $j);
            // A hex fraction counts only with the `p` exponent that makes it a hex float.
            $k = $j;
            if (($code[$k] ?? '') === '.') {
                $k++;
                $k += strspn($code, self::HEX, $k);
            }
            if (($code[$k] ?? '') === 'p' || ($code[$k] ?? '') === 'P') {
                $k++;
                if (($code[$k] ?? '') === '+' || ($code[$k] ?? '') === '-') {
                    $k++;
                }
                $digits = strspn($code, self::DIGITS, $k);
                if ($digits > 0) {
                    $j = $k + $digits;
                }
            }
        } else {
            $j = $i + strspn($code, self::DIGITS, $i);
            if (($code[$j] ?? '') === '.') {
                $j++;
                $j += strspn($code, self::DIGITS, $j);
            }
            if (($code[$j] ?? '') === 'e' || ($code[$j] ?? '') === 'E') {
                $k = $j + 1;
                if (($code[$k] ?? '') === '+' || ($code[$k] ?? '') === '-') {
                    $k++;
                }
                $digits = strspn($code, self::DIGITS, $k);
                if ($digits > 0) {
                    $j = $k + $digits;
                }
            }
        }
        if (($code[$j] ?? '') === 'L' || ($code[$j] ?? '') === 'i') {
            $j++;
        }

        return min($j, $n);
    }

    /**
     * The end of the raw string that starts at $i (`r"(…)"`), `false` when it never closes,
     * or `null` when no raw string starts here.
     */
    private function rawStringAt(string $code, int $i): int|false|null
    {
        $quote = $code[$i + 1] ?? '';
        if ($quote !== '"' && $quote !== "'") {
            return null;
        }
        $j = $i + 2;
        $dashes = strspn($code, '-', $j);
        $j += $dashes;
        $open = $code[$j] ?? '';
        $close = match ($open) {
            '(' => ')',
            '[' => ']',
            '{' => '}',
            default => null,
        };
        if ($close === null) {
            return null;
        }
        $end = strpos($code, $close . str_repeat('-', $dashes) . $quote, $j + 1);

        return $end === false ? false : $end + 2 + $dashes;
    }

    /**
     * Writes the string whose opening quote is at $quote, with its escapes, and returns where it ends.
     *
     * @param callable(TokenKind, int, int): void $emit
     */
    private function string(string $code, int $n, int $from, int $quote, string $delimiter, callable $emit): int
    {
        $i = $quote + 1;
        $start = $from;
        while (true) {
            $i += strcspn($code, $delimiter . '\\', $i);
            if ($i >= $n) {
                $emit(TokenKind::String, $start, $n);

                return $n;
            }
            if ($code[$i] === $delimiter) {
                $emit(TokenKind::String, $start, $i + 1);

                return $i + 1;
            }
            if ($i > $start) {
                $emit(TokenKind::String, $start, $i);
            }
            $end = $this->escapeEnd($code, $n, $i);
            $emit(TokenKind::StringEscape, $i, $end);
            $i = $end;
            $start = $i;
            if ($i >= $n) {
                return $n;
            }
        }
    }

    private function escapeEnd(string $code, int $n, int $i): int
    {
        $next = $code[$i + 1] ?? '';
        $j = $i + 2;
        if ($next === 'x') {
            $j += min(2, strspn($code, self::HEX, $j));
        } elseif ($next === 'u' || $next === 'U') {
            if (($code[$j] ?? '') === '{') {
                $length = min(8, strspn($code, self::HEX, $j + 1));
                $j += 1 + $length;
                if (($code[$j] ?? '') === '}') {
                    $j++;
                }
            } else {
                $j += min($next === 'u' ? 4 : 8, strspn($code, self::HEX, $j));
            }
        } elseif ($next !== '' && $next >= '0' && $next <= '7') {
            $j += min(2, strspn($code, '01234567', $j));
        }

        return min($j, $n);
    }
}
