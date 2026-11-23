<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for Apache httpd configuration and `.htaccess` files.
 *
 * A line is a comment (`#` as the first non-blank byte, and only there: further in it is
 * part of a pattern), a section tag (`<VirtualHost *:80>`, `</VirtualHost>`) or a directive
 * with arguments. A backslash at the end of a line continues it; the next line is then
 * arguments, never a new directive. httpd joins continued lines before it reads the
 * arguments, so a quoted string carries on across a continuation too.
 *
 * Arguments are read word by word: quoted strings, `${VAR}`, `%{VAR}` and `$1` / `%1`
 * references (also inside quotes), rewrite flags `[L,R=301]` after a blank, and bare words
 * that are numbers or one of On / Off / None / All. The patterns and substitutions of
 * RewriteRule and the pattern of RewriteCond are regular expressions and read as strings,
 * as are the arguments of a section tag.
 *
 * Single pass; every byte is emitted once, and each lookahead is bounded by the end of
 * the word, string or line it starts in.
 */
final class ApacheLexer implements Grammar
{
    /** ASCII letters: `ctype_alpha()` follows the locale, which may call a byte of a UTF-8 character one. */
    private const string LETTERS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

    private const string ALNUM = self::LETTERS . '0123456789';

    /** What a section tag name or the name inside `${...}` may hold. */
    private const string NAME = self::ALNUM . '_:.-';

    /** What a rewrite flag list may hold between its brackets. */
    private const string FLAG = self::ALNUM . '=,;:_-.%/+$|{}!*';

    private const array CONSTANTS = [
        'on' => true,
        'off' => true,
        'none' => true,
        'all' => true,
        'any' => true,
        'true' => true,
        'false' => true,
        'granted' => true,
        'denied' => true,
    ];

    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;
        $lineStart = true;
        $tag = false;
        $continued = false;
        $directive = '';
        $index = 0;

        while ($pos < $len) {
            $blank = strspn($code, " \t\r", $pos);
            if ($blank !== 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $blank));
                $pos += $blank;
                continue;
            }

            $char = $code[$pos];
            if ($char === "\n") {
                $out->write(TokenKind::Plain, "\n");
                $pos++;
                if ($continued) {
                    $continued = false;
                } else {
                    $lineStart = true;
                    $tag = false;
                    $directive = '';
                    $index = 0;
                }
                continue;
            }
            if ($this->continues($code, $pos)) {
                $out->write(TokenKind::StringEscape, '\\');
                $continued = true;
                $pos++;
                continue;
            }

            if ($lineStart) {
                $lineStart = false;
                if ($char === '#') {
                    $pos = $this->restOfLine($code, $pos, $out);
                    $lineStart = true;
                    continue;
                }
                if ($char === '<') {
                    $slash = ($code[$pos + 1] ?? '') === '/' ? 1 : 0;
                    $name = strspn($code, self::NAME, $pos + 1 + $slash);
                    if ($name === 0) {
                        $out->write(TokenKind::Plain, '<');
                        $pos++;
                        continue;
                    }
                    $out->write(TokenKind::Punctuation, substr($code, $pos, 1 + $slash));
                    $out->write(TokenKind::Tag, substr($code, $pos + 1 + $slash, $name));
                    $directive = strtolower(substr($code, $pos + 1 + $slash, $name));
                    $tag = true;
                    $index = 0;
                    $pos += 1 + $slash + $name;
                    continue;
                }
                if (strspn($char, self::LETTERS) === 1) {
                    $word = strcspn($code, " \t\r\n\\", $pos);
                    $out->write(TokenKind::Keyword, substr($code, $pos, $word));
                    $directive = strtolower(substr($code, $pos, $word));
                    $index = 0;
                    $pos += $word;
                    continue;
                }
            }

            if ($tag && $char === '>') {
                $out->write(TokenKind::Punctuation, '>');
                $tag = false;
                $pos++;
                continue;
            }

            if ($char === '"' || $char === "'") {
                $pos = $this->quoted($code, $pos, $len, $out);
            } elseif ($char === '[' && $index >= 2 && $this->flags($code, $pos, $directive, $out)) {
                $pos += 2 + strspn($code, self::FLAG, $pos + 1);
            } else {
                $pos = $this->word($code, $pos, $out, $tag, $directive, $index);
            }
            $index++;
        }
    }

    /** Whether the backslash at $pos ends its line. */
    private function continues(string $code, int $pos): bool
    {
        if ($code[$pos] !== '\\') {
            return false;
        }
        $next = $code[$pos + 1] ?? '';

        return $next === "\n" || $next === "\r" && ($code[$pos + 2] ?? '') === "\n";
    }

    /**
     * Writes `[L,R=301]` as an annotation when it follows a blank, closes before the next
     * blank and belongs to a rewrite directive. Returns whether it did.
     */
    private function flags(string $code, int $pos, string $directive, Renderer $out): bool
    {
        if ($directive !== 'rewriterule' && $directive !== 'rewritecond' || ! str_contains(" \t", $code[$pos - 1])) {
            return false;
        }
        $inner = strspn($code, self::FLAG, $pos + 1);
        $close = $pos + 1 + $inner;
        if (($code[$close] ?? '') !== ']' || ! str_contains(" \t\r\n\\", $code[$close + 1] ?? "\n")) {
            return false;
        }
        $this->text($code, $pos, $close + 1, TokenKind::Annotation, false, $out);

        return true;
    }

    /**
     * A quoted string from its opening quote to the closing quote, or to a line break that
     * no backslash continues. A continuation inside it is marked and the string goes on
     * on the next line.
     */
    private function quoted(string $code, int $pos, int $len, Renderer $out): int
    {
        $quote = $code[$pos];
        $stops = $quote . "\\\n";
        $from = $pos;
        $i = $pos + 1;
        while ($i < $len) {
            $i += strcspn($code, $stops, $i);
            $char = $code[$i] ?? "\n";
            if ($char === $quote) {
                $i++;
                break;
            }
            if ($char === "\n") {
                break;
            }
            if ($this->continues($code, $i)) {
                $this->text($code, $from, $i, TokenKind::String, true, $out);
                $out->write(TokenKind::StringEscape, '\\');
                $break = $code[$i + 1] === "\r" ? 2 : 1;
                $out->write(TokenKind::Plain, substr($code, $i + 1, $break));
                $i += 1 + $break;
                $from = $i;
                continue;
            }
            $i += 2;
        }
        $end = min($i, $len);
        $this->text($code, $from, $end, TokenKind::String, true, $out);

        return $end;
    }

    /** A bare word, up to the next blank. */
    private function word(string $code, int $pos, Renderer $out, bool $tag, string $directive, int $index): int
    {
        $stops = $tag ? " \t\r\n\\>" : " \t\r\n\\";
        $i = $pos;
        while (true) {
            $i += strcspn($code, $stops, $i);
            if (($code[$i] ?? '') !== '\\' || $this->continues($code, $i)) {
                break;
            }
            $i += 2;
        }
        $end = min($i, strlen($code));
        if ($end === $pos) {
            $end = $pos + 1;
        }

        $pattern = $tag || $directive === 'rewriterule' && $index < 2 || $directive === 'rewritecond' && $index === 1;
        $kind = $pattern ? TokenKind::String : TokenKind::Plain;
        $word = substr($code, $pos, $end - $pos);
        if (! $pattern) {
            if (array_key_exists(strtolower($word), self::CONSTANTS)) {
                $kind = TokenKind::Constant;
            } elseif (ctype_digit($word)) {
                $kind = TokenKind::Number;
            }
        }

        if ($kind === TokenKind::Constant || $kind === TokenKind::Number) {
            $out->write($kind, $word);
        } else {
            $this->text($code, $pos, $end, $kind, false, $out);
        }

        return $end;
    }

    /** Writes $a..$b as $base runs with its references as variables, and in strings its `\"`, `\'` and `\\` escapes; any other backslash is regular expression text. */
    private function text(string $code, int $a, int $b, TokenKind $base, bool $escapes, Renderer $out): void
    {
        $stops = $escapes ? '$%}\\' : '$%}';
        $depth = 0;
        $i = $a;
        $from = $a;
        while (true) {
            $i += strcspn($code, $stops, $i, $b - $i);
            if ($i >= $b) {
                break;
            }
            if ($code[$i] === '}') {
                $n = $depth > 0 ? 1 : 0;
                $depth -= $n;
                $kind = TokenKind::Variable;
            } elseif ($code[$i] === '\\') {
                $n = ($i + 1) < $b && str_contains('"\'\\', $code[$i + 1]) ? 2 : 0;
                $kind = TokenKind::StringEscape;
            } else {
                $n = $this->referenceLength($code, $i, $b);
                $kind = TokenKind::Variable;
                if ($n < 0) {
                    $n = -$n;
                    $depth++;
                }
            }
            if ($n === 0) {
                $i++;
                continue;
            }
            if ($i > $from) {
                $out->write($base, substr($code, $from, $i - $from));
            }
            $out->write($kind, substr($code, $i, $n));
            $i += $n;
            $from = $i;
        }
        if ($b > $from) {
            $out->write($base, substr($code, $from, $b - $from));
        }
    }

    /**
     * Length of the `${NAME}`, `%{NAME}`, `$1` or `%1` at $i, or 0. The opening `${map:` of a
     * RewriteMap lookup that holds further references is returned negated; its `}` closes it.
     */
    private function referenceLength(string $code, int $i, int $b): int
    {
        $next = $code[$i + 1] ?? '';
        if ($next === '{') {
            $room = max(0, $b - $i - 2);
            $name = strspn($code, self::NAME, $i + 2, $room);
            if ($code[$i] === '$') {
                $lookup = strspn($code, self::NAME . '|', $i + 2, $room);
                if ($lookup > $name && str_contains(substr($code, $i + 2, $lookup), ':')) {
                    $name = $lookup;
                }
            }
            $after = $i + 2 + $name;
            if ($name === 0 || $after >= $b) {
                return 0;
            }
            if ($code[$after] === '}') {
                return $name + 3;
            }

            return $code[$i] === '$' && str_contains(substr($code, $i + 2, $name), ':') && ($code[$after] === '$' || $code[$after] === '%') ? -($name + 2) : 0;
        }

        return $next >= '0' && $next <= '9' && ($i + 1) < $b ? 2 : 0;
    }

    private function restOfLine(string $code, int $pos, Renderer $out): int
    {
        $run = strcspn($code, "\n", $pos);
        CommentScan::write($out, substr($code, $pos, $run));

        return $pos + $run;
    }
}
