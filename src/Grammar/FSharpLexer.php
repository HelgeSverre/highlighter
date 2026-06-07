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
    private const string IDENT_PART = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_'";

    private const string OPERATOR_CHARS = '|<>=+-*/%&^~!?.:@$';

    private const string PUNCTUATION_CHARS = '(){}[];,';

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

            // Line comment // … (before the '/' operator).
            if ($char === '/' && $next === '/') {
                $end = $pos + strcspn($code, "\r\n", $pos);
                $out->write(TokenKind::Comment, substr($code, $pos, $end - $pos));
                $pos = $end;
                continue;
            }

            // Nested block comment (* … *) (before the '(' punctuation).
            if ($char === '(' && $next === '*') {
                $pos = $this->consumeNestedComment($code, $pos, $len, $out);
                continue;
            }

            // Compiler directive: #light, #if, #r, #load …
            if ($char === '#' && (ctype_alpha($next) || $next === '!')) {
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
                    ? $this->consumeDelimited($code, $pos, $len, '"""', '"""', $out)
                    : $this->consumeQuoted($code, $pos, $len, $out);
                continue;
            }
            if ($char === '@' && $next === '"') {
                $pos = $this->consumeVerbatim($code, $pos, $len, $out);
                continue;
            }
            if ($char === '$' && $next === '"') {
                $pos = $this->consumeInterpolated($code, $pos, $len, $out);
                continue;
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
            if (ctype_alpha($char) || $char === '_') {
                $wordLen = strspn($code, self::IDENT_PART, $pos);
                $word = substr($code, $pos, $wordLen);
                $out->write($this->classifyIdent($word), $word);
                $pos += $wordLen;
                continue;
            }

            // Number.
            if (ctype_digit($char)) {
                $numLen = $this->scanNumber($code, $pos, $len);
                $out->write(TokenKind::Number, substr($code, $pos, $numLen));
                $pos += $numLen;
                continue;
            }

            // Operator run (|>, <|, ->, ::, …).
            if (str_contains(self::OPERATOR_CHARS, $char)) {
                $opLen = strspn($code, self::OPERATOR_CHARS, $pos);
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

            $out->write(TokenKind::Plain, $char);
            $pos++;
        }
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
            $closeAt = strpos($code, "'", $pos + 2);
            if ($closeAt !== false && ($closeAt - $pos) <= 8) {
                $out->write(TokenKind::String, substr($code, $pos, $closeAt - $pos + 1));

                return $closeAt + 1;
            }
        }

        // Simple char literal: 'x' (a single byte immediately closed).
        if ($next !== '' && ($code[$pos + 2] ?? '') === "'") {
            $out->write(TokenKind::String, substr($code, $pos, 3));

            return $pos + 3;
        }

        // Generic type variable: 'a, 'T, 'TKey — quote followed by an identifier, no close.
        if (ctype_alpha($next) || $next === '_') {
            $varLen = 1 + strspn($code, self::IDENT_PART, $pos + 1);
            $out->write(TokenKind::Type, substr($code, $pos, $varLen));

            return $pos + $varLen;
        }

        $out->write(TokenKind::Punctuation, "'");

        return $pos + 1;
    }

    private function consumeNestedComment(string $code, int $pos, int $len, Renderer $out): int
    {
        $i = $pos + 2;
        $depth = 1;
        while ($i < $len && $depth > 0) {
            if ($code[$i] === '(' && ($code[$i + 1] ?? '') === '*') {
                $depth++;
                $i += 2;
            } elseif ($code[$i] === '*' && ($code[$i + 1] ?? '') === ')') {
                $depth--;
                $i += 2;
            } else {
                $i++;
            }
        }
        $out->write(TokenKind::Comment, substr($code, $pos, $i - $pos));

        return $i;
    }

    /** Plain `"…"` with backslash escapes split out as StringEscape runs. */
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
            if ($char === "\n") {
                break; // left open; stop so we never run away.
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
    private function consumeVerbatim(string $code, int $pos, int $len, Renderer $out): int
    {
        $i = $pos + 2;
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
            if ($char === "\n") {
                break;
            }
            $i++;
        }
        $end = min($i, $len);
        $out->write(TokenKind::String, substr($code, $pos, $end - $pos));

        return $end;
    }

    private function consumeDelimited(string $code, int $pos, int $len, string $open, string $close, Renderer $out): int
    {
        $at = strpos($code, $close, $pos + strlen($open));
        $end = $at === false ? $len : $at + strlen($close);
        $out->write(TokenKind::String, substr($code, $pos, $end - $pos));

        return $end;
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
        if ($i < $len && $code[$i] === '.' && ctype_digit($code[$i + 1] ?? '')) {
            $i++;
            $i += strspn($code, '0123456789_', $i);
        }
        if ($i < $len && ($code[$i] === 'e' || $code[$i] === 'E')) {
            $j = $i + 1;
            if (($code[$j] ?? '') === '+' || ($code[$j] ?? '') === '-') {
                $j++;
            }
            if (ctype_digit($code[$j] ?? '')) {
                $i = $j + strspn($code, '0123456789_', $j);
            }
        }
        $i += strspn($code, 'fFmMlLuUsyn', $i); // F# numeric suffixes

        return $i - $pos;
    }
}
