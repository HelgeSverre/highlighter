<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for Markdown. Markdown is structural — the meaning of a
 * line depends on its prefix (`#`, `>`, `-`, ```` ``` ````) and inline spans nest
 * inside text — so a keyword table doesn't fit.
 *
 * Block constructs are matched line by line; inline spans (emphasis, code, links)
 * are scanned within a line. Fenced code blocks delegate to the language named in
 * their info string: ```` ```php ```` is tokenized by the PHP lexer and streamed
 * into the same renderer. That embedded highlighting is the whole architecture in
 * miniature — one renderer, many grammars.
 */
final class MarkdownLexer implements Grammar
{
    /** Markdown's backslash-escapable characters (ASCII punctuation). */
    private const string ESCAPABLE = '!"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~';

    private const string WORD_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    /** How deep fenced markdown-in-markdown blocks may nest before the body is left as a string. */
    private const int MAX_DEPTH = 3;

    private int $depth = 0;

    public function __construct(
        private readonly ?LanguageRegistry $languages = null,
    ) {}

    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;

        while ($pos < $len) {
            $lineEnd = $pos + strcspn($code, "\n", $pos);
            $line = substr($code, $pos, $lineEnd - $pos);

            // A fence opener: up to three spaces, then ``` or ~~~. A backtick fence whose
            // line has more backticks is inline code (```like this```), not a fence.
            // The first byte after the indent decides which block constructs are even
            // possible, so most lines never reach a regex.
            $first = $line[strspn($line, " \t")] ?? '';

            if (
                ($first === '`' || $first === '~')
                && preg_match('/^( {0,3})(`{3,}|~{3,})[ \t]*([\w+#.-]*)/', $line, $m) === 1
                && ($m[2][0] === '~' || ! str_contains(substr($line, strlen($m[1]) + strlen($m[2])), '`'))
            ) {
                $pos = $this->consumeFence($code, $pos, $len, $m, $out);

                continue;
            }

            $this->emitLine($line, $first, $out);

            if ($lineEnd < $len) {
                $out->write(TokenKind::Plain, "\n");
                $pos = $lineEnd + 1;
            } else {
                $pos = $lineEnd;
            }
        }
    }

    /** @param string $first the first byte after leading spaces and tabs, or '' */
    private function emitLine(string $line, string $first, Renderer $out): void
    {
        if ($first === '' || ! str_contains('#>-*_+0123456789', $first)) {
            $this->emitInline($line, $out);

            return;
        }

        // ATX heading: marker as punctuation, the heading text as a keyword run.
        if ($first === '#' && preg_match('/^(#{1,6})((?:[ \t].*)?)$/', $line, $m) === 1) {
            $out->write(TokenKind::Punctuation, $m[1]);
            if ($m[2] !== '') {
                $out->write(TokenKind::Keyword, $m[2]);
            }

            return;
        }

        // Thematic break: ---, ***, ___ (checked before list markers).
        if (($first === '-' || $first === '*' || $first === '_') && $this->isThematicBreak($line, $first)) {
            $out->write(TokenKind::Punctuation, $line);

            return;
        }

        // Blockquote: the > prefix is punctuation, the remainder is inline markdown.
        if ($first === '>' && preg_match('/^([ \t]*>+ ?)(.*)$/', $line, $m) === 1) {
            $out->write(TokenKind::Punctuation, $m[1]);
            $this->emitInline($m[2], $out);

            return;
        }

        // List item: indent, marker, spaces, then inline content.
        if ($first !== '>' && $first !== '#' && $first !== '_' && preg_match('/^([ \t]*)([-*+]|\d{1,9}[.)])( +)(.*)$/', $line, $m) === 1) {
            if ($m[1] !== '') {
                $out->write(TokenKind::Plain, $m[1]);
            }
            $out->write(TokenKind::Punctuation, $m[2]);
            $out->write(TokenKind::Plain, $m[3]);
            $this->emitInline($m[4], $out);

            return;
        }

        $this->emitInline($line, $out);
    }

    /** Three or more of the same marker, optionally spaced, and nothing else; indent of at most three spaces. */
    private function isThematicBreak(string $line, string $marker): bool
    {
        if (strspn($line, ' ') > 3 || strspn($line, $marker . " \t") !== strlen($line)) {
            return false;
        }

        return substr_count($line, $marker) >= 3 && ! str_contains(substr($line, 0, (int) strpos($line, $marker)), "\t");
    }

    private function emitInline(string $text, Renderer $out): void
    {
        $len = strlen($text);
        $pos = 0;
        // Markers known to have no closer in the rest of $text, and the offset before
        // which no link can close — so a failed search is never repeated.
        $unclosed = [];
        $noLinkBefore = 0;

        while ($pos < $len) {
            $plain = strcspn($text, "`*_[!<\\", $pos);
            if ($plain !== 0) {
                $out->write(TokenKind::Plain, substr($text, $pos, $plain));
                $pos += $plain;
                if ($pos >= $len) {
                    break;
                }
            }

            $char = $text[$pos];
            $pos = match (true) {
                $char === '`' => $this->inlineCode($text, $pos, $unclosed, $out),
                $char === '*' || $char === '_' => $this->emphasis($text, $pos, $char, $unclosed, $out),
                $char === '[' => $this->link($text, $pos, $noLinkBefore, $out),
                $char === '!' && ($text[$pos + 1] ?? '') === '[' => $this->emit(TokenKind::Punctuation, '!', $pos, $out),
                $char === '<' => $this->autolink($text, $pos, $out),
                // A backslash escape is the backslash plus one ASCII punctuation byte.
                $char === '\\' && strspn($text, self::ESCAPABLE, $pos + 1, 1) === 1 => $this->emit(TokenKind::Plain, substr($text, $pos, 2), $pos, $out),
                default => $this->emit(TokenKind::Plain, $char, $pos, $out),
            };
        }
    }

    /** Inline `code` / ``code`` — content (incl. the backtick fences) is a string. */
    /** @param array<string, true> $unclosed */
    private function inlineCode(string $text, int $pos, array &$unclosed, Renderer $out): int
    {
        $fence = strspn($text, '`', $pos);
        $marker = substr($text, $pos, $fence);
        $closeAt = array_key_exists($marker, $unclosed) ? false : strpos($text, $marker, $pos + $fence);
        if ($closeAt === false) {
            $unclosed[$marker] = true;
            $out->write(TokenKind::Plain, $marker);

            return $pos + $fence;
        }
        $end = $closeAt + $fence;
        $out->write(TokenKind::String, substr($text, $pos, $end - $pos));

        return $end;
    }

    /**
     * `*em*`, `**strong**`, `***both***` and the `_` forms. Markers must hug their
     * text (`2 * 3 * 4` is arithmetic) and `_` does not work inside a word
     * (`snake_case_name` is a name).
     */
    /** @param array<string, true> $unclosed */
    private function emphasis(string $text, int $pos, string $char, array &$unclosed, Renderer $out): int
    {
        $size = strspn($text, $char, $pos, 3);
        $marker = str_repeat($char, $size);
        $opens =
            ! array_key_exists($marker, $unclosed)
            && strspn($text, " \t", $pos + $size, 1) === 0
            && ($char === '*' || $pos === 0 || strspn($text, self::WORD_CHARS, $pos - 1, 1) === 0);

        $from = $pos + $size + 1;
        while ($opens && ($closeAt = strpos($text, $marker, min($from, strlen($text)))) !== false) {
            $end = $closeAt + $size;
            $closes = strspn($text, " \t", $closeAt - 1, 1) === 0 && ($char === '*' || strspn($text, self::WORD_CHARS, $end, 1) === 0);
            if ($closes) {
                // Bold reads as a type accent, italic as a constant accent — both stand out.
                $out->write($size === 1 ? TokenKind::Constant : TokenKind::Type, substr($text, $pos, $end - $pos));

                return $end;
            }
            $from = $closeAt + 1;
        }
        if ($opens) {
            $unclosed[$marker] = true; // every later candidate was just rejected
        }

        $out->write(TokenKind::Plain, $marker);

        return $pos + $size;
    }

    /** [text](url) — brackets/parens are punctuation, text is inline, url is a string. */
    private function link(string $text, int $pos, int &$noLinkBefore, Renderer $out): int
    {
        if ($pos < $noLinkBefore) {
            return $this->emit(TokenKind::Plain, '[', $pos, $out);
        }
        $closeBracket = strpos($text, ']', $pos + 1);
        if ($closeBracket === false || ($text[$closeBracket + 1] ?? '') !== '(') {
            // Every "[" up to that "]" would find the same one.
            $noLinkBefore = $closeBracket === false ? PHP_INT_MAX : $closeBracket;

            return $this->emit(TokenKind::Plain, '[', $pos, $out);
        }
        $closeParen = strpos($text, ')', $closeBracket + 2);
        if ($closeParen === false) {
            $noLinkBefore = PHP_INT_MAX;

            return $this->emit(TokenKind::Plain, '[', $pos, $out);
        }

        $out->write(TokenKind::Punctuation, '[');
        $this->emitInline(substr($text, $pos + 1, $closeBracket - $pos - 1), $out);
        $out->write(TokenKind::Punctuation, '](');
        if ($closeParen > ($closeBracket + 2)) {
            $out->write(TokenKind::String, substr($text, $closeBracket + 2, $closeParen - $closeBracket - 2));
        }
        $out->write(TokenKind::Punctuation, ')');

        return $closeParen + 1;
    }

    /** <https://…> or <a@b.c> autolinks: no spaces inside, so the search stays local. */
    private function autolink(string $text, int $pos, Renderer $out): int
    {
        $closeAt = $pos + 1 + strcspn($text, " \t<>", $pos + 1);
        if (($text[$closeAt] ?? '') === '>') {
            $inner = substr($text, $pos + 1, $closeAt - $pos - 1);
            if (preg_match('/^([a-z][a-z0-9+.-]*:\/\/|mailto:|[^@]+@)/i', $inner) === 1) {
                $out->write(TokenKind::String, substr($text, $pos, $closeAt - $pos + 1));

                return $closeAt + 1;
            }
        }

        return $this->emit(TokenKind::Plain, '<', $pos, $out);
    }

    /**
     * @param array{string, string, string, string} $m  [full, indent, fence, infoString] from the opener match
     */
    private function consumeFence(string $code, int $pos, int $len, array $m, Renderer $out): int
    {
        $indent = $m[1];
        $fence = $m[2];
        $info = $m[3];
        $fenceChar = $fence[0];
        $minLen = strlen($fence);

        // Opening line: indent, fence, optional language info string.
        $openEnd = $pos + strcspn($code, "\n", $pos);
        if ($indent !== '') {
            $out->write(TokenKind::Plain, $indent);
        }
        $out->write(TokenKind::Punctuation, $fence);
        $tail = substr($code, $pos + strlen($indent) + $minLen, $openEnd - $pos - strlen($indent) - $minLen);
        if ($info !== '') {
            $spaces = strspn($tail, " \t");
            if ($spaces !== 0) {
                $out->write(TokenKind::Plain, substr($tail, 0, $spaces));
            }
            $out->write(TokenKind::Type, $info);
            $rest = substr($tail, $spaces + strlen($info));
            if ($rest !== '') {
                $out->write(TokenKind::Plain, $rest);
            }
        } elseif ($tail !== '') {
            $out->write(TokenKind::Plain, $tail);
        }
        if ($openEnd >= $len) {
            return $len;
        }
        $out->write(TokenKind::Plain, "\n");

        // Body runs until a closing fence line of the same char and at least as long.
        $bodyStart = $openEnd + 1;
        $scan = $bodyStart;
        $closeStart = null;
        while ($scan < $len) {
            $lineEnd = $scan + strcspn($code, "\n", $scan);
            $line = substr($code, $scan, $lineEnd - $scan);
            if (preg_match('/^\s*' . preg_quote($fenceChar, '/') . '{' . $minLen . ',}\s*$/', $line) === 1) {
                $closeStart = $scan;
                $closeEnd = $lineEnd;
                break;
            }
            $scan = $lineEnd < $len ? $lineEnd + 1 : $lineEnd;
        }

        $body = substr($code, $bodyStart, ($closeStart ?? $len) - $bodyStart);
        if ($body !== '') {
            // An unknown language — or markdown nested too deep — is left as a string.
            $embedded = $info !== '' && $this->depth < self::MAX_DEPTH ? $this->languages?->tryGet($info) : null;
            if ($embedded !== null) {
                $this->depth++;
                try {
                    $embedded->tokenize($body, $out); // highlight the fenced code in its own language
                } finally {
                    $this->depth--;
                }
            } else {
                $out->write(TokenKind::String, $body);
            }
        }

        if ($closeStart === null) {
            return $len;
        }

        // Closing fence line.
        $closeLine = substr($code, $closeStart, $closeEnd - $closeStart);
        preg_match('/^(\s*)(' . preg_quote($fenceChar, '/') . '+)(\s*)$/', $closeLine, $cm);
        if (($cm[1] ?? '') !== '') {
            $out->write(TokenKind::Plain, $cm[1]);
        }
        $out->write(TokenKind::Punctuation, $cm[2] ?? $fence);
        if (($cm[3] ?? '') !== '') {
            $out->write(TokenKind::Plain, $cm[3]);
        }
        if ($closeEnd < $len) {
            $out->write(TokenKind::Plain, "\n");

            return $closeEnd + 1;
        }

        return $len;
    }

    /** Emit one run and return the new position. */
    private function emit(TokenKind $kind, string $text, int $pos, Renderer $out): int
    {
        $out->write($kind, $text);

        return $pos + strlen($text);
    }
}
