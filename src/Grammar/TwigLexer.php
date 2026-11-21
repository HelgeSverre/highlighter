<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for Twig: HTML with `{{ expressions }}`, `{% tags %}` and
 * `{# comments #}` embedded in it.
 *
 * One linear pass finds the Twig constructs; {@see RegionSplicer} then lets
 * {@see MarkupLexer} tokenize the whole document around them, so a construct inside
 * an attribute value or a `<script>` does not end the value or the script.
 *
 * Inside a construct this follows Twig's own lexer — a `}}` inside a string or a
 * hash literal does not close an expression — and adds position: the first word of
 * a tag is its name, the name after `|` is a filter, after `is` a test, after `.`
 * a property, before `(` a function. Any other name is a variable.
 */
final class TwigLexer implements Grammar
{
    private const string LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    private const string DIGITS = '0123456789';

    private const string NAME = self::LETTERS . self::DIGITS . '_';

    private const string WHITESPACE = " \t\n\r\f\v";

    /** Every byte the expression scanner gives a meaning to; a run of anything else is plain. */
    private const string SIGNIFICANT = self::NAME . self::WHITESPACE . '"\'()[]{},:.|?~+-*/%=<>!';

    /** Region types, the third element of a region. */
    private const int COMMENT = 0;

    private const int CONSTRUCT = 1;

    /** What ends an expression: `}}`, `%}`, or the `}` of a `#{…}` interpolation. */
    private const int VARIABLE = 0;

    private const int TAG = 1;

    private const int INTERPOLATION = 2;

    private const array CONSTANTS = ['true' => true, 'false' => true, 'null' => true, 'none' => true];

    /** Operators spelled as words, in any expression. */
    private const array WORD_OPERATORS = ['in' => true, 'is' => true, 'not' => true, 'and' => true, 'or' => true, 'xor' => true, 'matches' => true];

    /** Words that are syntax in a `{% tag %}` only: `{% include 'a' with b only %}`. */
    private const array TAG_WORDS = ['as' => true, 'with' => true, 'only' => true, 'if' => true, 'else' => true, 'import' => true, 'from' => true];

    /** Two-word operators: the first word is only a keyword when the second follows. */
    private const array WORD_PAIRS = ['starts' => ['with'], 'ends' => ['with'], 'has' => ['some', 'every'], 'ignore' => ['missing']];

    /** Tests of two words, `is same as(x)` and `is divisible by(3)`: the second word is still the test. */
    private const array LONG_TESTS = ['same' => true, 'divisible' => true];

    private const array OPERATORS = [
        '===' => true,
        '!==' => true,
        '<=>' => true,
        '...' => true,
        '**' => true,
        '//' => true,
        '==' => true,
        '!=' => true,
        '<=' => true,
        '>=' => true,
        '=>' => true,
        '??' => true,
        '?:' => true,
        '?.' => true,
        '..' => true,
    ];

    private const string OPERATOR_CHARS = '~+-*/%=<>!?|';

    /** Tags whose body is not Twig, up to their end tag. */
    private const array RAW_TAGS = ['verbatim' => 'endverbatim', 'raw' => 'endraw'];

    /** How deep `"#{ "#{ … }" }"` may nest before an interpolation is left as string text. */
    private const int MAX_DEPTH = 20;

    private readonly Grammar $markup;

    /** @var array<string, int> needle => offset from which it no longer occurs, so a failed search is never repeated */
    private array $missingFrom = [];

    public function __construct(?LanguageRegistry $embedded = null)
    {
        $this->markup = new MarkupLexer($embedded);
    }

    public function tokenize(string $code, Renderer $out): void
    {
        RegionSplicer::tokenize(
            $this->markup,
            $code,
            $this->scan($code),
            function (array $region, Renderer $out) use ($code): void {
                if ($region[2] === self::COMMENT) {
                    $out->write(TokenKind::Comment, substr($code, $region[0], $region[1] - $region[0]));

                    return;
                }

                $this->construct($code, $region[0], $out);
            },
            $out,
        );
    }

    /**
     * The Twig constructs of $code, in order. Everything between them is HTML. A
     * construct is lexed here to find its end and again, with a renderer, to emit it.
     *
     * @return list<list<int>>
     */
    private function scan(string $code): array
    {
        $this->missingFrom = [];
        $regions = [];
        $len = strlen($code);
        $pos = 0;

        while ($pos < $len) {
            $at = strpos($code, '{', $pos);
            if ($at === false) {
                break;
            }
            $pos = $at;
            $next = $code[$pos + 1] ?? '';

            if ($next === '#') {
                $close = $this->find($code, '#}', $pos + 2);
                if ($close >= 0) {
                    $regions[] = [$pos, $close + 2, self::COMMENT];
                    $pos = $close + 2;
                    continue;
                }
            }

            // Without a closer anywhere after it, a delimiter is text rather than the rest of the document.
            if ($next === '{' && $this->find($code, '}}', $pos + 2) >= 0) {
                $end = $this->construct($code, $pos, null);
                $regions[] = [$pos, $end, self::CONSTRUCT];
                $pos = $end;
                continue;
            }
            if ($next === '%' && $this->find($code, '%}', $pos + 2) >= 0) {
                $end = $this->construct($code, $pos, null);
                $regions[] = [$pos, $end, self::CONSTRUCT];

                $endTag = self::RAW_TAGS[$this->tagName($code, $pos)] ?? null;
                $resume = $endTag === null ? -1 : $this->findEndTag($code, $endTag, $end);
                $pos = $resume >= 0 ? $resume : $end; // nothing before `{% endverbatim %}` is Twig
                continue;
            }

            $pos++;
        }

        return $regions;
    }

    /** The first word of the `{% tag %}` at $pos. */
    private function tagName(string $code, int $pos): string
    {
        $at = $pos + 2 + strspn($code, '-~', $pos + 2, 1);
        $at += strspn($code, self::WHITESPACE, $at);

        return substr($code, $at, strspn($code, self::NAME, $at));
    }

    /** Where the `{% endverbatim %}` (spelled $name) after $from starts, or -1. */
    private function findEndTag(string $code, string $name, int $from): int
    {
        $memo = '{%' . $name;
        if ($from >= ($this->missingFrom[$memo] ?? PHP_INT_MAX)) {
            return -1;
        }

        // Each candidate is checked outwards from the word. The whitespace walked over
        // belongs to that candidate alone, so all checks together stay linear.
        $at = $from;
        while (($at = $this->find($code, $name, $at)) >= 0) {
            $after = $at + strlen($name);
            $after += strspn($code, self::WHITESPACE, $after);
            $after += strspn($code, '-~', $after, 1);
            if (substr_compare($code, '%}', $after, 2) === 0) {
                $before = $at;
                while ($before > $from && str_contains(self::WHITESPACE, $code[$before - 1])) {
                    $before--;
                }
                if ($before > $from && ($code[$before - 1] === '-' || $code[$before - 1] === '~')) {
                    $before--;
                }
                if (($before - 2) >= $from && substr_compare($code, '{%', $before - 2, 2) === 0) {
                    return $before - 2;
                }
            }
            $at += strlen($name);
        }

        $this->missingFrom[$memo] = $from;

        return -1;
    }

    /**
     * {@see strpos()} as an offset or -1, remembering where a needle stops occurring: a
     * document of a thousand unclosed `{{` searches for `}}` once, not a thousand times.
     */
    private function find(string $code, string $needle, int $from): int
    {
        if ($from >= ($this->missingFrom[$needle] ?? PHP_INT_MAX)) {
            return -1;
        }

        $at = strpos($code, $needle, $from);
        if ($at === false) {
            $this->missingFrom[$needle] = $from;

            return -1;
        }

        return $at;
    }

    /**
     * A `{{ … }}` or `{% … %}` from its opening delimiter at $pos through its closing
     * one (or the end of input). Without a renderer it only measures.
     *
     * @return int the offset after the construct
     */
    private function construct(string $code, int $pos, ?Renderer $out): int
    {
        // `{{-` and `{%~` trim the whitespace before the construct; the mark belongs to the delimiter.
        $open = 2 + strspn($code, '-~', $pos + 2, 1);
        $out?->write(TokenKind::Punctuation, substr($code, $pos, $open));

        return $this->expression($code, $pos + $open, $code[$pos + 1] === '%' ? self::TAG : self::VARIABLE, $out, 0);
    }

    /**
     * Expression tokens from $pos until what closes $mode, which is consumed too.
     *
     * @return int the offset after the closer, or the length of $code when there is none
     */
    private function expression(string $code, int $pos, int $mode, ?Renderer $out, int $depth): int
    {
        $len = strlen($code);
        $braces = 0; // open `{` of hash literals: their `}}` does not close the expression
        $tagName = $mode === self::TAG; // the next name is the name of the tag
        $after = ''; // what the next name follows: '.', '|', 'is', or the first word of a pair

        while ($pos < $len) {
            $ws = strspn($code, self::WHITESPACE, $pos);
            if ($ws !== 0) {
                $out?->write(TokenKind::Plain, substr($code, $pos, $ws));
                $pos += $ws;
                continue;
            }

            $char = $code[$pos];

            // The closer, with its whitespace-control mark: `-}}`, `~%}`.
            $trim = $char === '-' || $char === '~' ? 1 : 0;
            $closer = match (true) {
                $mode === self::TAG => '%}',
                $braces !== 0 => null,
                $mode === self::VARIABLE => '}}',
                default => '}',
            };
            if ($closer !== null && ($mode !== self::INTERPOLATION || $trim === 0) && substr_compare($code, $closer, $pos + $trim, strlen($closer)) === 0) {
                $out?->write(TokenKind::Punctuation, substr($code, $pos, $trim + strlen($closer)));

                return $pos + $trim + strlen($closer);
            }

            if (strspn($code, self::LETTERS . '_', $pos, 1) === 1) {
                $length = strspn($code, self::NAME, $pos);
                $word = substr($code, $pos, $length);
                $pos += $length;
                [$kind, $after] = $this->classifyName($code, $pos, $word, $after, $tagName, $mode === self::TAG);
                $tagName = false;
                $out?->write($kind, $word);
                continue;
            }

            $tagName = false;
            $after = '';

            if (strspn($code, self::DIGITS, $pos, 1) === 1) {
                $length = $this->numberLength($code, $pos);
                $out?->write(TokenKind::Number, substr($code, $pos, $length));
                $pos += $length;
                continue;
            }

            if ($char === '"' || $char === "'") {
                $pos = $this->string($code, $pos, $len, $char, $out, $depth);
                continue;
            }

            if (str_contains('()[]{},:', $char)) {
                $braces = match ($char) {
                    '{' => $braces + 1,
                    '}' => max(0, $braces - 1),
                    default => $braces,
                };
                $out?->write(TokenKind::Punctuation, $char);
                $pos++;
                continue;
            }

            if ($char === '.' && ($code[$pos + 1] ?? '') !== '.') {
                $out?->write(TokenKind::Punctuation, '.');
                $after = '.';
                $pos++;
                continue;
            }

            if ($char === '.' || str_contains(self::OPERATOR_CHARS, $char)) {
                $length = match (true) {
                    array_key_exists(substr($code, $pos, 3), self::OPERATORS) => 3,
                    array_key_exists(substr($code, $pos, 2), self::OPERATORS) => 2,
                    default => 1,
                };
                $operator = substr($code, $pos, $length);
                $out?->write(TokenKind::Operator, $operator);
                $pos += $length;
                // A filter name follows `|`, a property `?.`; `is not` may be written `is not`, never `is !`.
                $after = match ($operator) {
                    '|' => '|',
                    '?.' => '.',
                    default => '',
                };
                continue;
            }

            // Anything else — `#`, `$`, a backslash, non-ASCII text — in one run.
            $length = max(1, strcspn($code, self::SIGNIFICANT, $pos));
            $out?->write(TokenKind::Plain, substr($code, $pos, $length));
            $pos += $length;
        }

        return $pos;
    }

    /**
     * What the name $word that ends at $end is, and what the next name will follow.
     *
     * @return array{TokenKind, string}
     */
    private function classifyName(string $code, int $end, string $word, string $after, bool $tagName, bool $inTag): array
    {
        if ($tagName) {
            return [TokenKind::Keyword, ''];
        }

        $called = ($code[$end + strspn($code, " \t", $end)] ?? '') === '(';
        if ($after === '.') {
            return [$called ? TokenKind::Function : TokenKind::Property, ''];
        }
        if ($after === '|') {
            return [TokenKind::Function, ''];
        }

        $lower = strtolower($word);
        if ($after === 'is') {
            // `is not defined`, `is null`, `is same as(x)`: the test reads as a function of the value.
            return match (true) {
                $word === 'not' => [TokenKind::Keyword, 'is'],
                array_key_exists($lower, self::CONSTANTS) => [TokenKind::Constant, ''],
                default => [TokenKind::Function, array_key_exists($word, self::LONG_TESTS) ? 'is' : ''],
            };
        }
        if ($after !== '' && in_array($word, self::WORD_PAIRS[$after] ?? [], true)) {
            return [TokenKind::Keyword, '']; // the `with` of `starts with`
        }

        if (array_key_exists($lower, self::CONSTANTS)) {
            return [TokenKind::Constant, ''];
        }
        if (array_key_exists($word, self::WORD_OPERATORS)) {
            return [TokenKind::Keyword, $word === 'is' ? 'is' : ''];
        }
        if (array_key_exists($word, self::WORD_PAIRS) && ($inTag || $word !== 'ignore')) {
            $at = $end + strspn($code, self::WHITESPACE, $end);
            if ($at > $end && in_array(substr($code, $at, strspn($code, self::NAME, $at)), self::WORD_PAIRS[$word], true)) {
                return [TokenKind::Keyword, $word];
            }
        }
        if ($inTag && array_key_exists($word, self::TAG_WORDS)) {
            return [TokenKind::Keyword, ''];
        }

        return [$called ? TokenKind::Function : TokenKind::Variable, ''];
    }

    /** `42`, `1_000`, `3.14`, `1e-3` — but in `1..5` the dots are the range operator. */
    private function numberLength(string $code, int $pos): int
    {
        $end = $pos + strspn($code, self::DIGITS . '_', $pos);
        if (($code[$end] ?? '') === '.' && strspn($code, self::DIGITS, $end + 1, 1) === 1) {
            $end += 1 + strspn($code, self::DIGITS . '_', $end + 1);
        }
        if (($code[$end] ?? '') === 'e' || ($code[$end] ?? '') === 'E') {
            $sign = strspn($code, '+-', $end + 1, 1);
            $exponent = strspn($code, self::DIGITS, $end + 1 + $sign);
            if ($exponent !== 0) {
                $end += 1 + $sign + $exponent;
            }
        }

        return $end - $pos;
    }

    /**
     * The string whose opening quote is at $pos: escapes split out, and in a
     * double-quoted string each `#{…}` handed back to {@see expression()}.
     *
     * @return int the offset after the closing quote, or $len when the string never closes
     */
    private function string(string $code, int $pos, int $len, string $quote, ?Renderer $out, int $depth): int
    {
        // A quote with no partner anywhere after it ("it's") is one character, not the rest of the document.
        if ($this->find($code, $quote, $pos + 1) < 0) {
            $out?->write(TokenKind::String, $quote);

            return $pos + 1;
        }

        $stops = $quote === '"' ? '\\"#' : "\\'";
        $start = $pos; // of the string text not yet written
        $pos++;
        while ($pos < $len) {
            $pos += strcspn($code, $stops, $pos);
            if ($pos >= $len) {
                break;
            }

            $char = $code[$pos];
            if ($char === $quote) {
                $pos++;
                $out?->write(TokenKind::String, substr($code, $start, $pos - $start));

                return $pos;
            }
            if ($char === '#' && (($code[$pos + 1] ?? '') !== '{' || $depth >= self::MAX_DEPTH)) {
                $pos++;
                continue;
            }

            if ($pos > $start) {
                $out?->write(TokenKind::String, substr($code, $start, $pos - $start));
            }
            if ($char === '\\') {
                $out?->write(TokenKind::StringEscape, substr($code, $pos, 2));
                $pos = min($len, $pos + 2);
            } else {
                $out?->write(TokenKind::Punctuation, '#{');
                $pos = $this->expression($code, $pos + 2, self::INTERPOLATION, $out, $depth + 1);
            }
            $start = $pos;
        }

        if ($len > $start) {
            $out?->write(TokenKind::String, substr($code, $start, $len - $start));
        }

        return $len;
    }
}
