<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * What MDX adds to the Markdown of one document: `import`/`export` blocks, JSX tags
 * and `{expressions}`. {@see MarkdownLexer} keeps the Markdown structure and calls in
 * here where MDX differs; the script itself goes to the `jsx` grammar.
 *
 * Offsets are into the whole document, because a tag or an expression may run over
 * several lines while Markdown is read a line at a time. The lexer asks about ever
 * later offsets, which is what lets a failed search be remembered instead of repeated:
 * one instance serves one call to tokenize.
 *
 * @internal
 */
final class MdxSyntax
{
    private const string LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    /** What a tag or attribute name is made of: `Chart`, `motion.div`, `aria-label`, `xlink:href`. */
    private const string NAME = self::LETTERS . '0123456789_$.-:';

    /** What a quote follows when it is an apostrophe in text, not the start of a string. */
    private const string WORD = self::LETTERS . '0123456789_$';

    private const string WHITESPACE = " \t\r\n";

    private readonly int $len;

    /** @var array<int, int> each `{` seen by a brace search => the offset of its `}`, or -1 */
    private array $closers = [];

    /** Braces before this offset were all seen by an earlier search, or sit inside its strings. */
    private int $searchedTo = 0;

    /** No tag starts before this offset: an earlier search covered it and failed. */
    private int $noTagBefore = 0;

    public function __construct(
        private readonly string $code,
        private readonly ?Grammar $script,
    ) {
        $this->len = strlen($code);
    }

    /**
     * Write an `import`/`export` block starting at $pos if $line opens one.
     *
     * @return int the end offset of the written ESM block, or -1 when $line is not ESM
     */
    public function writeEsm(int $pos, string $line, Renderer $out): int
    {
        if (preg_match('/^(?:import|export)(?=[ \t{*]|\r?$)/', $line) !== 1) {
            return -1;
        }

        $end = $this->esmEnd($pos);
        $this->script(substr($this->code, $pos, $end - $pos), $out);

        return $end;
    }

    /**
     * The end of the MDX expression (`{…}`) or JSX tag (`<…>`) starting at $at if a
     * complete one ends by $limit, or -1. Nothing is written.
     */
    public function inlineEnd(int $at, int $limit): int
    {
        return $this->code[$at] === '{' ? $this->expressionEnd($at, $limit) : $this->tagEnd($at, $limit);
    }

    /**
     * Write an MDX expression (`{…}`) or JSX tag (`<…>`) starting at $at if a
     * complete one ends by $limit.
     *
     * @return int the end offset after the construct, or -1 when none starts at $at
     */
    public function writeInline(int $at, int $limit, Renderer $out): int
    {
        $end = $this->inlineEnd($at, $limit);
        if ($end >= 0) {
            $this->writeConstruct($at, $end, $out);
        }

        return $end;
    }

    /** The expression or tag from $at to $end, as {@see inlineEnd()} found it. */
    private function writeConstruct(int $at, int $end, Renderer $out): void
    {
        if ($this->code[$at] === '{') {
            $this->writeExpression($at, $end, $out);
        } else {
            $this->writeTag($at, $end, $out);
        }
    }

    /**
     * Where the ESM block starting at $pos ends: after its last line before a blank
     * one. A blank line inside a function body does not end it, so a line after blank
     * ones that is indented or closes a bracket still belongs to it.
     */
    private function esmEnd(int $pos): int
    {
        $code = $this->code;
        $end = $pos + strcspn($code, "\n", $pos);
        $blank = false;
        $line = $end + 1;
        while ($line < $this->len) {
            $lineEnd = $line + strcspn($code, "\n", $line);
            $content = $line + strspn($code, " \t\r", $line);
            if ($content >= $lineEnd) {
                $blank = true;
            } elseif ($blank && $content === $line && ! str_contains('})]', $code[$line])) {
                break;
            } else {
                $end = $lineEnd;
                $blank = false;
            }
            $line = $lineEnd + 1;
        }

        return $end;
    }

    /** Script text: to the `jsx` grammar when there is one, else plain. */
    private function script(string $text, Renderer $out): void
    {
        if ($text === '') {
            return;
        }
        if ($this->script === null) {
            $out->write(TokenKind::Plain, $text);

            return;
        }

        $this->script->tokenize($text, $out);
    }

    /**
     * The end of the expression whose `{` is at $open, or -1 when it has no `}` or the
     * `}` lies beyond $limit.
     */
    private function expressionEnd(int $open, int $limit): int
    {
        $close = $this->closingBrace($open);

        return $close >= 0 && $close < $limit ? $close + 1 : -1;
    }

    /** The expression from $open to $end, as {@see expressionEnd()} found it. */
    private function writeExpression(int $open, int $end, Renderer $out): void
    {
        $out->write(TokenKind::Punctuation, '{');
        $this->script(substr($this->code, $open + 1, $end - $open - 2), $out);
        $out->write(TokenKind::Punctuation, '}');
    }

    /**
     * The end of the JSX tag whose `<` is at $lt — `<Chart data={x} />`, `<Note>`,
     * `</Note>`, `<>` — or -1 when there is none that ends by $limit. Attributes may
     * run over lines; a `<` among them, or anything that is no attribute, means this
     * is no tag.
     */
    private function tagEnd(int $lt, int $limit): int
    {
        $code = $this->code;
        $at = $lt + 1;
        if (($code[$at] ?? '') === '/') {
            $at++;
        }
        $next = $code[$at] ?? '';
        if ($lt < $this->noTagBefore || $next !== '>' && strspn($next, self::LETTERS . '_$') === 0) {
            return -1;
        }

        $at += strspn($code, self::NAME, $at);
        $end = -1;
        while ($at < $this->len) {
            $at += strspn($code, self::WHITESPACE, $at);
            $char = $code[$at] ?? '';
            if ($char === '>' || $char === '/' && ($code[$at + 1] ?? '') === '>') {
                $end = $at + ($char === '>' ? 1 : 2);
                break;
            }
            if ($char === '{') {
                $close = $this->closingBrace($at);
                if ($close < 0) {
                    break;
                }
                $at = $close + 1;
            } elseif ($char === '"' || $char === "'") {
                $close = strpos($code, $char, $at + 1);
                if ($close === false) {
                    $at = $this->len;
                    break;
                }
                $at = $close + 1;
            } elseif ($char === '=') {
                $at++;
            } else {
                $name = strspn($code, self::NAME, $at);
                if ($name === 0) {
                    break;
                }
                $at += $name;
            }
        }

        if ($end < 0 || $end > $limit) {
            $this->noTagBefore = max($this->noTagBefore, $end < 0 ? $at : $end);

            return -1;
        }

        return $end;
    }

    /** The tag from $lt to $end, as {@see tagEnd()} found it, in the colours the `jsx` grammar gives its tags. */
    private function writeTag(int $lt, int $end, Renderer $out): void
    {
        $code = $this->code;
        $closing = $code[$lt + 1] === '/';
        $out->write(TokenKind::Punctuation, $closing ? '</' : '<');
        $at = $lt + ($closing ? 2 : 1);
        $name = strspn($code, self::NAME, $at, $end - $at);
        if ($name > 0) {
            $out->write(TokenKind::Tag, substr($code, $at, $name));
            $at += $name;
        }

        while ($at < $end) {
            $char = $code[$at];
            $space = strspn($code, self::WHITESPACE, $at, $end - $at);
            if ($space > 0) {
                $out->write(TokenKind::Plain, substr($code, $at, $space));
                $at += $space;
            } elseif ($char === '{') {
                $close = $this->closingBrace($at) + 1;
                $this->writeExpression($at, $close, $out);
                $at = $close;
            } elseif ($char === '"' || $char === "'") {
                $close = (int) strpos($code, $char, $at + 1) + 1;
                $out->write(TokenKind::AttributeValue, substr($code, $at, $close - $at));
                $at = $close;
            } elseif ($char === '=') {
                $out->write(TokenKind::Operator, '=');
                $at++;
            } elseif ($char === '>' || $char === '/') {
                $out->write(TokenKind::Punctuation, substr($code, $at, $end - $at));
                $at = $end;
            } else {
                $name = max(1, strspn($code, self::NAME, $at, $end - $at));
                $out->write(TokenKind::AttributeName, substr($code, $at, $name));
                $at += $name;
            }
        }
    }

    /**
     * Text from $base that Markdown colours as one run of $kind — an ATX heading, an
     * emphasis span — broken only where an expression or a tag sits in it. An escaped
     * `\{` stays text.
     */
    public function writeRun(string $text, int $base, TokenKind $kind, Renderer $out): void
    {
        $len = strlen($text);
        $from = 0; // start of the text not yet written
        $at = 0;
        while (true) {
            $at += strcspn($text, '{<', $at);
            if ($at >= $len) {
                break;
            }
            $end = $at > 0 && $text[$at - 1] === '\\' ? -1 : $this->inlineEnd($base + $at, $base + $len);
            if ($end < 0) {
                $at++;
                continue;
            }
            if ($at > $from) {
                $out->write($kind, substr($text, $from, $at - $from));
            }
            $this->writeConstruct($base + $at, $end, $out);
            $at = $end - $base;
            $from = $at;
        }
        if ($from < $len) {
            $out->write($kind, substr($text, $from));
        }
    }

    /**
     * The offset of the `}` that balances the `{` at $open, or -1. Braces in strings,
     * template literals and block comments do not count; those in a template's `${…}`
     * do. A quote after a letter is an apostrophe in JSX text (`<p>it's</p>`), and a
     * quoted string ends at its line, so a stray quote cannot hide every later brace.
     *
     * One search records the closer of every brace it meets, so a later question about
     * any of them is answered without searching again.
     */
    private function closingBrace(int $open): int
    {
        if (array_key_exists($open, $this->closers)) {
            return $this->closers[$open];
        }
        if ($open < $this->searchedTo) {
            return -1; // inside a string or comment of an earlier search
        }

        $code = $this->code;
        $len = $this->len;
        $stack = [$open]; // the offset of each open brace, or -1 for a template literal
        $pos = $open + 1;
        while ($pos < $len && $stack !== []) {
            $top = $stack[count($stack) - 1];
            if ($top < 0) {
                $pos += strcspn($code, '`\\$', $pos);
                $char = $code[$pos] ?? '';
                if ($char === '`') {
                    array_pop($stack);
                    $pos++;
                } elseif ($char === '\\') {
                    $pos += 2;
                } elseif ($char === '$' && ($code[$pos + 1] ?? '') === '{') {
                    $stack[] = $pos + 1;
                    $pos += 2;
                } else {
                    $pos++;
                }
                continue;
            }

            $pos += strcspn($code, '{}\'"`/', $pos);
            $char = $code[$pos] ?? '';
            if ($char === '{') {
                $stack[] = $pos++;
            } elseif ($char === '}') {
                $this->closers[(int) array_pop($stack)] = $pos++;
            } elseif ($char === '`') {
                $stack[] = -1;
                $pos++;
            } elseif ($char === '/') {
                $pos = ($code[$pos + 1] ?? '') === '*' ? $this->commentEnd($pos) : $pos + 1;
            } elseif ($char === "'" && strspn($code, self::WORD, $pos - 1, 1) === 1) {
                $pos++;
            } elseif ($char !== '') {
                // A string: to its closing quote or the end of its line, stepping over escapes.
                $pos++;
                while ($pos < $len) {
                    $pos += strcspn($code, "\\\n" . $char, $pos);
                    if ($pos >= $len || $code[$pos] !== '\\') {
                        $pos++;
                        break;
                    }
                    $pos += 2;
                }
            }
        }

        foreach (array_filter($stack, static fn (int $unclosed): bool => $unclosed >= 0) as $unclosed) {
            $this->closers[$unclosed] = -1;
        }
        $this->searchedTo = max($this->searchedTo, min($pos, $len));

        return $this->closers[$open];
    }

    /** The offset after the `*\/` that closes the comment opened at $pos, or the end. */
    private function commentEnd(int $pos): int
    {
        $close = strpos($this->code, '*/', $pos + 2);

        return $close === false ? $this->len : $close + 2;
    }
}
