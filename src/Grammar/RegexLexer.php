<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for regular expressions in the PCRE / JavaScript family.
 *
 * As a language, the input is one expression per line, optionally in the delimited
 * form `/pattern/flags`. {@see self::pattern()} is the entry point for embedding: it
 * lexes the bytes of one pattern body inside a larger string, with no line or
 * delimiter handling, and writes every byte of that range exactly once.
 *
 * What is coloured:
 *   - escapes (`\d`, `\x41`, `\u{1F600}`, `\p{L}`, `\n`, `\Q…\E`) are string escapes;
 *   - `\b \B \A \z \Z \G`, `^` and `$` are keywords (anchors);
 *   - back and subroutine references (`\1`, `\k<name>`, `\g{-1}`, `(?P=name)`, `(?R)`) are variables;
 *   - quantifiers, with their lazy or possessive mark, and `|` are operators;
 *   - group openers (`(?:`, `(?=`, `(?<!`, `(?<name>`, `(?i)`) are an annotation after a punctuation `(`,
 *     and the name of a group is a property;
 *   - a character class is punctuation around its members, a `^` negation and a range `-` are
 *     operators, and a POSIX class such as `[:alpha:]` is a constant.
 *
 * Nothing is looked up past the end of the pattern, and every name or number that is
 * searched for is bounded, so an opener repeated without its closer stays linear.
 */
final class RegexLexer implements Grammar
{
    private const string FLAGS = 'dgimsuvyxXUAJSDn';

    /** Bytes that end a run of literal text outside a character class. */
    private const string SPECIAL = '\\[()|*+?{^$';

    /** Longest group, property or reference name that is looked for. */
    private const int NAME = 48;

    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;

        while ($pos < $len) {
            $end = $pos + strcspn($code, "\n", $pos);
            $stop = $end > $pos && $code[$end - 1] === "\r" ? $end - 1 : $end;

            $this->line($code, $pos, $stop, $out);
            if ($stop < $end) {
                $out->write(TokenKind::Plain, "\r");
            }
            if ($end < $len) {
                $out->write(TokenKind::Plain, "\n");
            }
            $pos = $end + 1;
        }
    }

    /**
     * Lexes the pattern body in `$code[$from, $to)`, writing every byte of it once.
     * `$to` is clamped to the length of the string.
     */
    public function pattern(string $code, Renderer $out, int $from = 0, ?int $to = null): void
    {
        $to = min($to ?? strlen($code), strlen($code));
        $from = max($from, 0);
        if ($from < $to) {
            $this->body($code, $from, $to, $out);
        }
    }

    private function line(string $code, int $from, int $to, Renderer $out): void
    {
        if ($from >= $to) {
            return;
        }

        if ($code[$from] === '/') {
            $slash = $this->lastSlash($code, $from + 1, $to);
            if ($slash > $from && ($slash + 1 + strspn($code, self::FLAGS, $slash + 1, $to - $slash - 1)) === $to) {
                $out->write(TokenKind::Punctuation, '/');
                if (($from + 1) < $slash) {
                    $this->body($code, $from + 1, $slash, $out);
                }
                $out->write(TokenKind::Punctuation, '/');
                if (($slash + 1) < $to) {
                    $out->write(TokenKind::Annotation, substr($code, $slash + 1, $to - $slash - 1));
                }

                return;
            }
        }

        $this->body($code, $from, $to, $out);
    }

    /** Index of the last `/` in `$code[$from, $to)`, or -1. */
    private function lastSlash(string $code, int $from, int $to): int
    {
        for ($i = $to - 1; $i >= $from; $i--) {
            if ($code[$i] === '/') {
                return $i;
            }
        }

        return -1;
    }

    private function body(string $code, int $from, int $to, Renderer $out): void
    {
        $i = $from;
        $lit = $from; // start of the literal text not written yet

        while ($i < $to) {
            $i += strcspn($code, self::SPECIAL, $i, $to - $i);
            if ($i >= $to) {
                break;
            }

            $c = $code[$i];
            if ($lit < $i && $c !== '{') {
                $out->write(TokenKind::Plain, substr($code, $lit, $i - $lit));
                $lit = $i;
            }

            switch ($c) {
                case '\\':
                    $i = $this->escape($code, $i, $to, false, $out);
                    break;
                case '[':
                    $i = $this->charClass($code, $i, $to, $out);
                    break;
                case '(':
                    $i = $this->group($code, $i, $to, $out);
                    break;
                case ')':
                    $out->write(TokenKind::Punctuation, ')');
                    $i++;
                    break;
                case '|':
                    $out->write(TokenKind::Operator, '|');
                    $i++;
                    break;
                case '^':
                case '$':
                    $out->write(TokenKind::Keyword, $c);
                    $i++;
                    break;
                case '{':
                    $width = $this->braceQuantifier($code, $i, $to);
                    if ($width === 0) {
                        $i++; // a literal brace stays in the pending plain run
                        continue 2;
                    }
                    if ($lit < $i) {
                        $out->write(TokenKind::Plain, substr($code, $lit, $i - $lit));
                    }
                    $lit = $i;
                    $i += $width;
                    $i += $this->quantifierMark($code, $i, $to);
                    $out->write(TokenKind::Operator, substr($code, $lit, $i - $lit));
                    break;
                default: // * + ?
                    $i++;
                    $i += $this->quantifierMark($code, $i, $to);
                    $out->write(TokenKind::Operator, substr($code, $lit, $i - $lit));
                    break;
            }
            $lit = $i;
        }

        if ($lit < $to) {
            $out->write(TokenKind::Plain, substr($code, $lit, $to - $lit));
        }
    }

    /** 1 when a lazy `?` or possessive `+` mark follows at `$i`. */
    private function quantifierMark(string $code, int $i, int $to): int
    {
        return $i < $to && ($code[$i] === '?' || $code[$i] === '+') ? 1 : 0;
    }

    /** Length of `{n}`, `{n,}`, `{n,m}` or `{,m}` at `$i`, or 0 when the brace is a literal. */
    private function braceQuantifier(string $code, int $i, int $to): int
    {
        $limit = min($to, $i + 24);
        $j = $i + 1;
        $low = strspn($code, '0123456789', $j, $limit - $j);
        $j += $low;
        $high = 0;
        if ($j < $limit && $code[$j] === ',') {
            $j++;
            $high = strspn($code, '0123456789', $j, $limit - $j);
            $j += $high;
        }

        if ($j >= $limit || $code[$j] !== '}' || $low === 0 && $high === 0) {
            return 0;
        }

        return $j + 1 - $i;
    }

    /**
     * Writes the escape starting at `$i` (a backslash) and returns the index after it.
     */
    private function escape(string $code, int $i, int $to, bool $inClass, Renderer $out): int
    {
        $j = $i + 2;
        if ($j > $to) {
            $out->write(TokenKind::StringEscape, '\\');

            return $i + 1;
        }

        $d = $code[$i + 1];
        $kind = TokenKind::StringEscape;

        switch (true) {
            case $d === 'Q' && ! $inClass:
                return $this->quoted($code, $i, $to, $out);
            case $d >= '1' && $d <= '9' && ! $inClass:
                $j += strspn($code, '0123456789', $j, min(2, $to - $j));
                $kind = TokenKind::Variable;
                break;
            case $d === '0':
                $j += strspn($code, '01234567', $j, min(2, $to - $j));
                break;
            case ($d === 'b' || $d === 'B' || $d === 'A' || $d === 'z' || $d === 'Z' || $d === 'G') && ! $inClass:
                $kind = TokenKind::Keyword;
                break;
            case $d === 'k' && ! $inClass:
                $close = $this->namedClose($code, $j, $to);
                if ($close > 0) {
                    $j = $close;
                    $kind = TokenKind::Variable;
                }
                break;
            case $d === 'g' && ! $inClass:
                $close = $this->namedClose($code, $j, $to);
                if ($close > 0) {
                    $j = $close;
                    $kind = TokenKind::Variable;
                } else {
                    $digits = $j < $to && $code[$j] === '-' ? 1 : 0;
                    $digits += strspn($code, '0123456789', $j + $digits, min(3, $to - $j - $digits));
                    if ($digits > 0 && ($digits > 1 || $code[$j] !== '-')) {
                        $j += $digits;
                        $kind = TokenKind::Variable;
                    }
                }
                break;
            case $d === 'x':
                $j = $this->braced($code, $j, $to, '{', '}', 8) ?: $j + strspn($code, '0123456789abcdefABCDEF', $j, min(2, $to - $j));
                break;
            case $d === 'u':
                $j = $this->braced($code, $j, $to, '{', '}', 8) ?: $j + $this->hexRun($code, $j, $to, 4);
                break;
            case $d === 'p' || $d === 'P':
                $j = $this->braced($code, $j, $to, '{', '}', 40) ?: ($j < $to && strspn($code, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz', $j, 1) === 1 ? $j + 1 : $j);
                break;
            case $d === 'N' || $d === 'o':
                $j = $this->braced($code, $j, $to, '{', '}', 40) ?: $j;
                break;
            case $d === 'c':
                $j += $j < $to ? 1 : 0;
                break;
            default:
                // Take a whole UTF-8 character so a run never ends inside one.
                while ($j < $to && (ord($code[$j]) & 0xC0) === 0x80) {
                    $j++;
                }
        }

        $out->write($kind, substr($code, $i, $j - $i));

        return $j;
    }

    /** `\Q … \E`: literal text up to `\E` or the end of the pattern. */
    private function quoted(string $code, int $i, int $to, Renderer $out): int
    {
        $j = $i + 2;
        while ($j < $to) {
            $j += strcspn($code, '\\', $j, $to - $j);
            if (($j + 1) < $to && $code[$j + 1] === 'E') {
                $j += 2;
                break;
            }
            $j++;
        }
        $j = min($j, $to);

        $out->write(TokenKind::StringEscape, '\\Q');
        if (($i + 2) < $j) {
            $out->write(TokenKind::String, substr($code, $i + 2, $j - $i - 2));
        }

        return $j;
    }

    /** Hex digits at `$j`, at most `$max`, exactly that many or none. */
    private function hexRun(string $code, int $j, int $to, int $max): int
    {
        $n = strspn($code, '0123456789abcdefABCDEF', $j, min($max, $to - $j));

        return $n === $max ? $n : 0;
    }

    /** End index of `{…}` (or another bracket pair) at `$j` holding at most `$max` bytes, else 0. */
    private function braced(string $code, int $j, int $to, string $open, string $close, int $max): int
    {
        if ($j >= $to || $code[$j] !== $open) {
            return 0;
        }

        $stop = strcspn($code, $close, $j + 1, min($max, $to - $j - 1));
        $end = $j + 1 + $stop;

        return $end < $to && $code[$end] === $close && $stop < $max ? $end + 1 : 0;
    }

    /** End index of a `<name>`, `{name}` or `'name'` reference at `$j`, else 0. */
    private function namedClose(string $code, int $j, int $to): int
    {
        if ($j >= $to) {
            return 0;
        }

        $close = match ($code[$j]) {
            '<' => '>',
            '{' => '}',
            "'" => "'",
            default => '',
        };

        return $close === '' ? 0 : $this->braced($code, $j, $to, $code[$j], $close, self::NAME);
    }

    private function charClass(string $code, int $i, int $to, Renderer $out): int
    {
        $out->write(TokenKind::Punctuation, '[');
        $j = $i + 1;
        if ($j < $to && $code[$j] === '^') {
            $out->write(TokenKind::Operator, '^');
            $j++;
        }

        $start = $j;
        $lit = $j;
        if ($j < $to && $code[$j] === ']') {
            $j++; // a leading `]` is a member
        }

        while ($j < $to) {
            $j += strcspn($code, '\\[]-', $j, $to - $j);
            if ($j >= $to) {
                break;
            }

            $c = $code[$j];
            if ($c === ']') {
                break;
            }

            if ($c === '-') {
                $isRange = $j > $start && ($j + 1) < $to && $code[$j + 1] !== ']';
                if ($isRange) {
                    if ($lit < $j) {
                        $out->write(TokenKind::Plain, substr($code, $lit, $j - $lit));
                    }
                    $out->write(TokenKind::Operator, '-');
                    $lit = ++$j;
                } else {
                    $j++;
                }
                continue;
            }

            if ($c === '[') {
                $width = $this->posixClass($code, $j, $to);
                if ($width === 0) {
                    $j++;
                    continue;
                }
                if ($lit < $j) {
                    $out->write(TokenKind::Plain, substr($code, $lit, $j - $lit));
                }
                $out->write(TokenKind::Constant, substr($code, $j, $width));
                $j += $width;
                $lit = $j;
                continue;
            }

            if ($lit < $j) {
                $out->write(TokenKind::Plain, substr($code, $lit, $j - $lit));
            }
            $j = $this->escape($code, $j, $to, true, $out);
            $lit = $j;
        }

        if ($lit < $j) {
            $out->write(TokenKind::Plain, substr($code, $lit, min($j, $to) - $lit));
        }

        if ($j < $to) {
            $out->write(TokenKind::Punctuation, ']');
            $j++;
        }

        return $j;
    }

    /** Length of `[:name:]` or `[:^name:]` at `$j`, or 0. */
    private function posixClass(string $code, int $j, int $to): int
    {
        if (($j + 1) >= $to || $code[$j + 1] !== ':') {
            return 0;
        }

        $k = $j + 2;
        $k += strspn($code, '^abcdefghijklmnopqrstuvwxyz', $k, min(12, $to - $k));

        return ($k + 1) < $to && $code[$k] === ':' && $code[$k + 1] === ']' && $k > ($j + 2) ? $k + 2 - $j : 0;
    }

    /** Writes the group opener at `$i` (a parenthesis) and returns the index after what was written. */
    private function group(string $code, int $i, int $to, Renderer $out): int
    {
        $out->write(TokenKind::Punctuation, '(');
        $j = $i + 1;
        if ($j >= $to || $code[$j] !== '?') {
            return $j;
        }

        $k = $j + 1;
        $c = $k < $to ? $code[$k] : '';

        if ($c === ':' || $c === '=' || $c === '!' || $c === '>' || $c === '|') {
            $out->write(TokenKind::Annotation, '?' . $c);

            return $k + 1;
        }

        if ($c === '#') {
            $end = $k + strcspn($code, ')', $k, $to - $k);
            $end = min($end + 1, $to);
            CommentScan::write($out, substr($code, $j, $end - $j));

            return $end;
        }

        if ($c === '<' && ($k + 1) < $to && ($code[$k + 1] === '=' || $code[$k + 1] === '!')) {
            $out->write(TokenKind::Annotation, substr($code, $j, 3));

            return $k + 2;
        }

        $named = $this->namedGroup($code, $j, $to, $out);
        if ($named > 0) {
            return $named;
        }

        return $this->flagsOrReference($code, $j, $to, $out);
    }

    /** `(?<name>`, `(?'name'` and `(?P<name>` after the parenthesis: returns the end index, or 0. */
    private function namedGroup(string $code, int $j, int $to, Renderer $out): int
    {
        $k = $j + 1;
        if ($k < $to && $code[$k] === 'P') {
            $k++;
        }
        if ($k >= $to || $code[$k] !== '<' && $code[$k] !== "'") {
            return 0;
        }

        $close = $code[$k] === '<' ? '>' : "'";
        $end = $this->braced($code, $k, $to, $code[$k], $close, self::NAME);
        if ($end === 0) {
            return 0;
        }

        $out->write(TokenKind::Annotation, substr($code, $j, $k + 1 - $j));
        if (($k + 1) < ($end - 1)) {
            $out->write(TokenKind::Property, substr($code, $k + 1, $end - $k - 2));
        }
        $out->write(TokenKind::Annotation, $close);

        return $end;
    }

    /** Inline flags `(?i)` / `(?i-s:`, and the references `(?R)`, `(?1)`, `(?&name)`, `(?P=name)`, `(?P>name)`. */
    private function flagsOrReference(string $code, int $j, int $to, Renderer $out): int
    {
        $k = $j + 1;
        $c = $k < $to ? $code[$k] : '';

        if ($c === 'P' && ($k + 1) < $to && ($code[$k + 1] === '=' || $code[$k + 1] === '>')) {
            $name = $k + 2 + strspn($code, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_', $k + 2, min(self::NAME, $to - $k - 2));
            if ($name > ($k + 2)) {
                $out->write(TokenKind::Annotation, substr($code, $j, 3));
                $out->write(TokenKind::Variable, substr($code, $k + 2, $name - $k - 2));

                return $name;
            }
        }

        if ($c === '&' || $c === 'R' || $c >= '0' && $c <= '9' || ($c === '-' || $c === '+') && ($k + 1) < $to && ctype_digit($code[$k + 1])) {
            $name = $k + 1;
            $name += match ($c) {
                '&' => strspn($code, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_', $name, min(self::NAME, $to - $name)),
                'R' => 0,
                default => strspn($code, '0123456789', $name, min(4, $to - $name)),
            };
            if ($name < $to && $code[$name] === ')' && ($c !== '&' || $name > ($k + 1))) {
                $out->write(TokenKind::Variable, substr($code, $j, $name - $j));

                return $name;
            }
        }

        $flags = $k + strspn($code, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ-^', $k, min(16, $to - $k));
        if ($flags < $to && ($code[$flags] === ')' || $code[$flags] === ':') && ($flags > $k || $code[$flags] === ':')) {
            $out->write(TokenKind::Annotation, substr($code, $j, $flags + 1 - $j));

            return $flags + 1;
        }

        return $j; // not a construct this lexer knows: leave the `?` for the quantifier branch
    }
}
