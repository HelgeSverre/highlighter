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

            if (preg_match('/^(\s*)(`{3,}|~{3,})[ \t]*([\w+#.-]*)/', $line, $m) === 1) {
                $pos = $this->consumeFence($code, $pos, $len, $m, $out);

                continue;
            }

            $this->emitLine($line, $out);

            if ($lineEnd < $len) {
                $out->write(TokenKind::Plain, "\n");
                $pos = $lineEnd + 1;
            } else {
                $pos = $lineEnd;
            }
        }
    }

    private function emitLine(string $line, Renderer $out): void
    {
        // ATX heading: marker as punctuation, the heading text as a keyword run.
        if (preg_match('/^(#{1,6})(.*)$/', $line, $m) === 1) {
            $out->write(TokenKind::Punctuation, $m[1]);
            if ($m[2] !== '') {
                $out->write(TokenKind::Keyword, $m[2]);
            }

            return;
        }

        // Thematic break: ---, ***, ___ (checked before list markers).
        if (preg_match('/^ {0,3}([-*_])(?:[ \t]*\1){2,}[ \t]*$/', $line) === 1) {
            $out->write(TokenKind::Punctuation, $line);

            return;
        }

        // Blockquote: the > prefix is punctuation, the remainder is inline markdown.
        if (preg_match('/^(\s*>+ ?)(.*)$/', $line, $m) === 1) {
            $out->write(TokenKind::Punctuation, $m[1]);
            $this->emitInline($m[2], $out);

            return;
        }

        // List item: indent, marker, spaces, then inline content.
        if (preg_match('/^(\s*)([-*+]|\d{1,9}[.)])( +)(.*)$/', $line, $m) === 1) {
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

    private function emitInline(string $text, Renderer $out): void
    {
        $len = strlen($text);
        $pos = 0;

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
                $char === '`' => $this->inlineCode($text, $pos, $len, $out),
                $char === '*' || $char === '_' => $this->emphasis($text, $pos, $len, $char, $out),
                $char === '[' => $this->link($text, $pos, $len, $out),
                $char === '!' && ($text[$pos + 1] ?? '') === '[' => $this->emit(TokenKind::Punctuation, '!', $pos, $out),
                $char === '<' => $this->autolink($text, $pos, $len, $out),
                $char === '\\' && ($pos + 1) < $len => $this->emit(TokenKind::Plain, substr($text, $pos, 2), $pos + 1, $out),
                default => $this->emit(TokenKind::Plain, $char, $pos, $out),
            };
        }
    }

    /** Inline `code` / ``code`` — content (incl. the backtick fences) is a string. */
    private function inlineCode(string $text, int $pos, int $len, Renderer $out): int
    {
        $fence = strspn($text, '`', $pos);
        $marker = substr($text, $pos, $fence);
        $closeAt = strpos($text, $marker, $pos + $fence);
        if ($closeAt === false) {
            $out->write(TokenKind::Plain, $marker);

            return $pos + $fence;
        }
        $end = $closeAt + $fence;
        $out->write(TokenKind::String, substr($text, $pos, $end - $pos));

        return $end;
    }

    private function emphasis(string $text, int $pos, int $len, string $char, Renderer $out): int
    {
        $double = ($text[$pos + 1] ?? '') === $char;
        $marker = $double ? $char . $char : $char;
        $closeAt = strpos($text, $marker, $pos + strlen($marker));
        if ($closeAt === false) {
            $out->write(TokenKind::Plain, $char);

            return $pos + 1;
        }
        $end = $closeAt + strlen($marker);
        // Bold reads as a type accent, italic as a constant accent — both stand out.
        $out->write($double ? TokenKind::Type : TokenKind::Constant, substr($text, $pos, $end - $pos));

        return $end;
    }

    /** [text](url) — brackets/parens are punctuation, text is inline, url is a string. */
    private function link(string $text, int $pos, int $len, Renderer $out): int
    {
        $closeBracket = strpos($text, ']', $pos + 1);
        if ($closeBracket === false || ($text[$closeBracket + 1] ?? '') !== '(') {
            return $this->emit(TokenKind::Plain, '[', $pos, $out);
        }
        $closeParen = strpos($text, ')', $closeBracket + 2);
        if ($closeParen === false) {
            return $this->emit(TokenKind::Plain, '[', $pos, $out);
        }

        $out->write(TokenKind::Punctuation, '[');
        $this->emitInline(substr($text, $pos + 1, $closeBracket - $pos - 1), $out);
        $out->write(TokenKind::Punctuation, '](');
        $out->write(TokenKind::String, substr($text, $closeBracket + 2, $closeParen - $closeBracket - 2));
        $out->write(TokenKind::Punctuation, ')');

        return $closeParen + 1;
    }

    /** <https://…> or <a@b.c> autolinks. */
    private function autolink(string $text, int $pos, int $len, Renderer $out): int
    {
        $closeAt = strpos($text, '>', $pos + 1);
        $inner = $closeAt === false ? '' : substr($text, $pos + 1, $closeAt - $pos - 1);
        if ($closeAt !== false && preg_match('/^([a-z][a-z0-9+.-]*:\/\/|mailto:|[^\s@]+@)/i', $inner) === 1) {
            $out->write(TokenKind::String, substr($text, $pos, $closeAt - $pos + 1));

            return $closeAt + 1;
        }

        return $this->emit(TokenKind::Plain, '<', $pos, $out);
    }

    /**
     * @param array{string, string, string} $m  [full, fence, infoString] from the opener match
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
            $embedded = $info !== '' ? $this->languages?->get($info) : null;
            if ($embedded !== null) {
                $embedded->tokenize($body, $out); // highlight the fenced code in its own language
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
