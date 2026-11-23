<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for F# — the stress test that justifies the whole "real
 * lexer" path. A keyword/quote table gets F# wrong in ways that cascade:
 *
 *   - `'a'` is a char literal, but `'a` / `'T` is a generic type variable. A naive
 *     "a quote opens a string" scanner treats `'a` as an unterminated string and
 *     miscolors the rest of the file. We disambiguate by lookahead.
 *   - `(* … *)` block comments nest: `(* outer (* inner *) still-comment *)`.
 *   - strings come in plain, triple-quoted `"""…"""`, verbatim `@"…"`, and
 *     interpolated `$"…"` flavors, each with different escaping rules.
 *   - `|>`, `<|`, `>>`, `->`, `<-`, `::` are operators, not punctuation.
 *
 * Single pass; runs stream straight to the renderer.
 */
final class FSharpLexer implements Grammar
{
    private const string IDENT_START = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_';

    private const string IDENT_PART = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_'";

    private const string OPERATOR_CHARS = '|<>=+-*/%&^~!?.:@$';

    private const string PUNCTUATION_CHARS = '(){}[];,';

    private const string NON_ASCII = "\x80\x81\x82\x83\x84\x85\x86\x87\x88\x89\x8a\x8b\x8c\x8d\x8e\x8f\x90\x91\x92\x93\x94\x95\x96\x97\x98\x99\x9a\x9b\x9c\x9d\x9e\x9f\xa0\xa1\xa2\xa3\xa4\xa5\xa6\xa7\xa8\xa9\xaa\xab\xac\xad\xae\xaf\xb0\xb1\xb2\xb3\xb4\xb5\xb6\xb7\xb8\xb9\xba\xbb\xbc\xbd\xbe\xbf\xc0\xc1\xc2\xc3\xc4\xc5\xc6\xc7\xc8\xc9\xca\xcb\xcc\xcd\xce\xcf\xd0\xd1\xd2\xd3\xd4\xd5\xd6\xd7\xd8\xd9\xda\xdb\xdc\xdd\xde\xdf\xe0\xe1\xe2\xe3\xe4\xe5\xe6\xe7\xe8\xe9\xea\xeb\xec\xed\xee\xef\xf0\xf1\xf2\xf3\xf4\xf5\xf6\xf7\xf8\xf9\xfa\xfb\xfc\xfd\xfe\xff";

    private const string KEYWORD_LIST =
        'abstract and as assert base begin class default delegate do done '
            . 'downcast downto elif else end exception extern finally fixed for fun function global if in inherit '
            . 'inline interface internal lazy let match member module mutable namespace new not of open or override '
            . 'private public rec return sig static struct then to try type upcast use val void when while with yield';

    private const string TYPE_LIST = 'int int8 int16 int32 int64 uint uint8 uint16 uint32 uint64 byte sbyte nativeint unativeint float float32 double single decimal bigint char string bool unit obj exn';

    /** @var array<string, true> */
    private readonly array $keywords;

    /** @var array<string, true> */
    private readonly array $types;

    public function __construct()
    {
        $this->keywords = array_fill_keys((array) preg_split('/\s+/', self::KEYWORD_LIST), true);
        $this->types = array_fill_keys((array) preg_split('/\s+/', self::TYPE_LIST), true);
    }

    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;

        while ($pos < $len) {
            $char = $code[$pos];
            $next = $code[$pos + 1] ?? '';

            // Whitespace run.
            $ws = strspn($code, " \t\r\n", $pos);
            if ($ws !== 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $ws));
                $pos += $ws;
                continue;
            }

            // Line comment // … (before the '/' operator); `///` is a doc comment, `////` is not.
            if ($char === '/' && $next === '/') {
                $end = $pos + strcspn($code, "\r\n", $pos);
                $doc = ($code[$pos + 2] ?? '') === '/' && ($code[$pos + 3] ?? '') !== '/';
                CommentScan::write($out, substr($code, $pos, $end - $pos), $doc ? TokenKind::DocComment : TokenKind::Comment, DocDialect::XmlDoc);
                $pos = $end;
                continue;
            }

            // Nested block comment (* … *) (before the '(' punctuation). `(*)` is the
            // multiplication operator as a function, not a comment opener.
            if ($char === '(' && $next === '*' && ($code[$pos + 2] ?? '') !== ')') {
                $pos = $this->consumeNestedComment($code, $pos, $len, $out);
                continue;
            }

            // A script's shebang line.
            if ($pos === 0 && $char === '#' && $next === '!') {
                $end = strcspn($code, "\n");
                CommentScan::write($out, substr($code, 0, $end));
                $pos = $end;
                continue;
            }

            // Compiler directive: #light, #if, #r, #load …
            if ($char === '#' && ($next === '!' || $next !== '' && str_contains(self::IDENT_START, $next) && $next !== '_')) {
                $end = $pos + 1 + strspn($code, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz!', $pos + 1);
                $out->write(TokenKind::Annotation, substr($code, $pos, $end - $pos));
                $pos = $end;
                continue;
            }

            // Attribute [< … >] (before the '[' punctuation).
            if ($char === '[' && $next === '<') {
                $at = strpos($code, '>]', $pos + 2);
                $end = $at === false ? $len : $at + 2;
                $out->write(TokenKind::Annotation, substr($code, $pos, $end - $pos));
                $pos = $end;
                continue;
            }

            // Strings.
            if ($char === '"') {
                $pos = substr_compare($code, '"""', $pos, 3) === 0
                    ? $this->consumeDelimited($code, $pos, $len, 3, '"""', $out)
                    : $this->consumeQuoted($code, $pos, $len, $out);
                continue;
            }
            if ($char === '@' || $char === '$') {
                // Prefixed strings: @"…" verbatim, $"…" interpolated, $@"…" / @$"…" both,
                // $"""…""" interpolated triple-quoted.
                $prefix = strspn($code, '@$', $pos, 2);
                if (($code[$pos + $prefix] ?? '') === '"') {
                    $pos = match (true) {
                        substr_compare($code, '"""', $pos + $prefix, 3) === 0 => $this->consumeDelimited($code, $pos, $len, $prefix + 3, '"""', $out),
                        str_contains(substr($code, $pos, $prefix), '@') => $this->consumeVerbatim($code, $pos, $len, $prefix + 1, $out),
                        default => $this->consumeInterpolated($code, $pos, $len, $out),
                    };
                    continue;
                }
            }

            // The crux: char literal vs. generic type variable.
            if ($char === "'") {
                $pos = $this->consumeQuoteForm($code, $pos, $len, $out);
                continue;
            }

            // Double-backtick identifier: ``member with spaces``.
            if ($char === '`' && $next === '`') {
                $at = strpos($code, '``', $pos + 2);
                $end = $at === false ? $len : $at + 2;
                $out->write(TokenKind::Plain, substr($code, $pos, $end - $pos));
                $pos = $end;
                continue;
            }

            // Identifier / keyword.
            if (str_contains(self::IDENT_START, $char)) {
                $wordLen = strspn($code, self::IDENT_PART, $pos);
                $word = substr($code, $pos, $wordLen);
                $out->write($this->classifyIdent($word), $word);
                $pos += $wordLen;
                continue;
            }

            // Number.
            if ($char >= '0' && $char <= '9') {
                $numLen = $this->scanNumber($code, $pos, $len);
                $out->write(TokenKind::Number, substr($code, $pos, $numLen));
                $pos += $numLen;
                continue;
            }

            // Operator run (|>, <|, ->, ::, …).
            if (str_contains(self::OPERATOR_CHARS, $char)) {
                $opLen = $this->operatorLength($code, $pos);
                $out->write(TokenKind::Operator, substr($code, $pos, $opLen));
                $pos += $opLen;
                continue;
            }

            // Punctuation.
            if (str_contains(self::PUNCTUATION_CHARS, $char)) {
                $out->write(TokenKind::Punctuation, $char);
                $pos++;
                continue;
            }

            // Anything else (non-ASCII text, stray bytes): one plain run up to the next
            // ASCII byte, so multi-byte characters stay whole. Always advances.
            $other = max(1, strspn($code, self::NON_ASCII, $pos));
            $out->write(TokenKind::Plain, substr($code, $pos, $other));
            $pos += $other;
        }
    }

    /**
     * Length of the operator run at $pos, stopping where a comment or a prefixed
     * string begins (`=// note`, `=@"…"`) so those are never swallowed.
     */
    private function operatorLength(string $code, int $pos): int
    {
        $length = strspn($code, self::OPERATOR_CHARS, $pos);
        for ($i = 1; $i < $length; $i++) {
            $char = $code[$pos + $i];
            $next = $code[$pos + $i + 1] ?? '';
            if ($char === '/' && $next === '/') {
                return $i;
            }
            if (($char === '@' || $char === '$') && ($next === '"' || ($next === '@' || $next === '$') && ($code[$pos + $i + 2] ?? '') === '"')) {
                return $i;
            }
        }

        return $length;
    }

    private function classifyIdent(string $word): TokenKind
    {
        if ($word === 'true' || $word === 'false' || $word === 'null') {
            return TokenKind::Constant;
        }
        if (array_key_exists($word, $this->keywords)) {
            return TokenKind::Keyword;
        }
        if (array_key_exists($word, $this->types)) {
            return TokenKind::Type;
        }
        // Capitalized => type, module, or union-case name.
        if ($word[0] >= 'A' && $word[0] <= 'Z') {
            return TokenKind::Type;
        }

        return TokenKind::Plain;
    }

    /** `'…'` char literal, `'\n'` escaped char literal, or `'a` generic type variable. */
    private function consumeQuoteForm(string $code, int $pos, int $len, Renderer $out): int
    {
        $next = $code[$pos + 1] ?? '';

        // Escaped char literal: '\n' '\t' '\\' 'A' …
        if ($next === '\\') {
            // Search past the escaped byte, so '\'' closes on its second quote.
            $closeAt = strpos($code, "'", min($pos + 3, $len));
            if ($closeAt !== false && ($closeAt - $pos) <= 12) {
                $out->write(TokenKind::String, substr($code, $pos, $closeAt - $pos + 1));

                return $closeAt + 1;
            }
        }

        // Simple char literal: 'x' — one character (possibly multi-byte) immediately closed.
        $charLen = max(1, strspn($code, self::NON_ASCII, $pos + 1, 4));
        if ($next !== '' && $next !== "\n" && ($code[$pos + 1 + $charLen] ?? '') === "'") {
            $out->write(TokenKind::String, substr($code, $pos, $charLen + 2));

            return $pos + $charLen + 2;
        }

        // Generic type variable: 'a, 'T, 'TKey — quote followed by an identifier, no close.
        if ($next !== '' && str_contains(self::IDENT_START, $next)) {
            $varLen = 1 + strspn($code, self::IDENT_PART, $pos + 1);
            $out->write(TokenKind::Type, substr($code, $pos, $varLen));

            return $pos + $varLen;
        }

        $out->write(TokenKind::Punctuation, "'");

        return $pos + 1;
    }

    /**
     * A `(* … *)` comment, which nests. A string inside it is skipped as a string,
     * as the F# lexer does, so a `*)` inside quotes does not end the comment.
     */
    private function consumeNestedComment(string $code, int $pos, int $len, Renderer $out): int
    {
        $i = $pos + 2;
        $depth = 1;
        $stringsCanClose = true; // false once a quote was found with no closing quote after it
        while ($i < $len && $depth > 0) {
            $i += strcspn($code, '(*"', $i);
            if ($i >= $len) {
                break;
            }
            $char = $code[$i];
            $next = $code[$i + 1] ?? '';
            if ($char === '(' && $next === '*') {
                $depth++;
                $i += 2;
            } elseif ($char === '*' && $next === ')') {
                $depth--;
                $i += 2;
            } elseif ($char === '"' && $stringsCanClose) {
                $close = $i + 1;
                while (($close = strpos($code, '"', $close)) !== false && $code[$close - 1] === '\\') {
                    $close++;
                }
                if ($close === false) {
                    $stringsCanClose = false;
                    $i++;
                } else {
                    $i = $close + 1;
                }
            } else {
                $i++;
            }
        }
        $i = min($i, $len);
        CommentScan::write($out, substr($code, $pos, $i - $pos));

        return $i;
    }

    /** Plain `"…"` (may span lines) with backslash escapes split out as StringEscape runs. */
    private function consumeQuoted(string $code, int $pos, int $len, Renderer $out): int
    {
        $segmentStart = $pos;
        $i = $pos + 1;
        while ($i < $len) {
            $char = $code[$i];
            if ($char === '\\' && ($i + 1) < $len) {
                if ($i > $segmentStart) {
                    $out->write(TokenKind::String, substr($code, $segmentStart, $i - $segmentStart));
                }
                $out->write(TokenKind::StringEscape, substr($code, $i, 2));
                $i += 2;
                $segmentStart = $i;

                continue;
            }
            if ($char === '"') {
                $i++;
                break;
            }
            $i++;
        }
        $end = min($i, $len);
        if ($end > $segmentStart) {
            $out->write(TokenKind::String, substr($code, $segmentStart, $end - $segmentStart));
        }

        return $end;
    }

    /** Verbatim `@"…"`, where `""` is an escaped quote and backslashes are literal. */
    private function consumeVerbatim(string $code, int $pos, int $len, int $openLen, Renderer $out): int
    {
        $i = $pos + $openLen;
        while ($i < $len) {
            if ($code[$i] === '"') {
                if (($code[$i + 1] ?? '') === '"') {
                    $i += 2;

                    continue;
                }
                $i++;
                break;
            }
            $i++;
        }
        $end = min($i, $len);
        $out->write(TokenKind::String, substr($code, $pos, $end - $pos));

        return $end;
    }

    /** Interpolated `$"…"` — kept as a single string run (holes not split). */
    private function consumeInterpolated(string $code, int $pos, int $len, Renderer $out): int
    {
        $i = $pos + 2;
        while ($i < $len) {
            $char = $code[$i];
            if ($char === '\\' && ($i + 1) < $len) {
                $i += 2;

                continue;
            }
            if ($char === '"') {
                $i++;
                break;
            }
            $i++;
        }
        $end = min($i, $len);
        $out->write(TokenKind::String, substr($code, $pos, $end - $pos));

        return $end;
    }

    private function consumeDelimited(string $code, int $pos, int $len, int $openLen, string $close, Renderer $out): int
    {
        $at = strpos($code, $close, min($pos + $openLen, $len));
        $end = $at === false ? $len : $at + strlen($close);
        $out->write(TokenKind::String, substr($code, $pos, $end - $pos));

        return $end;
    }

    private static function isDigit(string $char): bool
    {
        return $char !== '' && $char >= '0' && $char <= '9';
    }

    private function scanNumber(string $code, int $pos, int $len): int
    {
        $i = $pos;
        if ($code[$i] === '0' && ($i + 1) < $len) {
            $set = match ($code[$i + 1]) {
                'x', 'X' => '0123456789abcdefABCDEF_',
                'b', 'B' => '01_',
                'o', 'O' => '01234567_',
                default => null,
            };
            if ($set !== null) {
                $i += 2;
                $i += strspn($code, $set, $i);
                $i += strspn($code, 'uUlLysn', $i);

                return $i - $pos;
            }
        }

        $i += strspn($code, '0123456789_', $i);
        if ($i < $len && $code[$i] === '.' && self::isDigit($code[$i + 1] ?? '')) {
            $i++;
            $i += strspn($code, '0123456789_', $i);
        }
        if ($i < $len && ($code[$i] === 'e' || $code[$i] === 'E')) {
            $j = $i + 1;
            if (($code[$j] ?? '') === '+' || ($code[$j] ?? '') === '-') {
                $j++;
            }
            if (self::isDigit($code[$j] ?? '')) {
                $i = $j + strspn($code, '0123456789_', $j);
            }
        }
        $i += strspn($code, 'fFmMlLuUsynI', $i); // F# numeric suffixes

        return $i - $pos;
    }
}
