<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for HTML and XML. A keyword table can't express markup —
 * the meaning of a name depends on whether it sits in tag position, attribute
 * position, or text — so this walks the structure directly: comments, CDATA,
 * doctype/processing-instructions, tags with their attributes, entities, and text.
 *
 * Single pass; `strcspn`/`strpos` consume whole runs straight into the renderer.
 */
final class MarkupLexer implements Grammar
{
    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;

        while ($pos < $len) {
            // Text up to the next markup-significant byte, in one run.
            $text = strcspn($code, '<&', $pos);
            if ($text !== 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $text));
                $pos += $text;
                if ($pos >= $len) {
                    break;
                }
            }

            $char = $code[$pos];

            if ($char === '&') {
                $pos = $this->consumeEntity($code, $pos, $len, $out);
                continue;
            }

            // From here $char === '<'.
            if (substr_compare($code, '<!--', $pos, 4) === 0) {
                $pos = $this->consumeUntil($code, $pos, $len, '-->', TokenKind::Comment, $out);
                continue;
            }
            if (substr_compare($code, '<![CDATA[', $pos, 9) === 0) {
                $pos = $this->consumeUntil($code, $pos, $len, ']]>', TokenKind::String, $out);
                continue;
            }
            if (($code[$pos + 1] ?? '') === '!' || ($code[$pos + 1] ?? '') === '?') {
                // Doctype declarations and processing instructions: the whole thing is one annotation.
                $pos = $this->consumeUntil($code, $pos, $len, '>', TokenKind::Annotation, $out);
                continue;
            }

            $pos = $this->consumeTag($code, $pos, $len, $out);
        }
    }

    private function consumeTag(string $code, int $pos, int $len, Renderer $out): int
    {
        // '<' and an optional '/'.
        $out->write(TokenKind::Punctuation, '<');
        $pos++;
        if (($code[$pos] ?? '') === '/') {
            $out->write(TokenKind::Punctuation, '/');
            $pos++;
        }

        // Tag name (may be namespaced: svg:rect, my-element).
        $nameLen = strspn($code, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_:-', $pos);
        if ($nameLen > 0) {
            $out->write(TokenKind::Tag, substr($code, $pos, $nameLen));
            $pos += $nameLen;
        }

        // Attributes until '>' (or end). $expectValue is set right after '=' so the
        // next run (quoted or bare) is colored as a value rather than a name.
        $expectValue = false;
        while ($pos < $len) {
            $ws = strspn($code, " \t\r\n", $pos);
            if ($ws > 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $ws));
                $pos += $ws;
                continue;
            }
            $char = $code[$pos] ?? '';
            if ($char === '>' || $char === '') {
                if ($char === '>') {
                    $out->write(TokenKind::Punctuation, '>');
                    $pos++;
                }
                break;
            }
            if ($char === '/') {
                $out->write(TokenKind::Punctuation, '/');
                $pos++;
                continue;
            }
            if ($char === '=') {
                $out->write(TokenKind::Operator, '=');
                $pos++;
                $expectValue = true;
                continue;
            }
            if ($char === '"' || $char === "'") {
                $closeAt = strpos($code, $char, $pos + 1);
                $end = $closeAt === false ? $len : $closeAt + 1;
                $out->write(TokenKind::AttributeValue, substr($code, $pos, $end - $pos));
                $pos = $end;
                $expectValue = false;
                continue;
            }
            // A bare run up to whitespace/=/>/quote — an attribute name, or an unquoted value.
            $run = strcspn($code, " \t\r\n=>\"'/", $pos);
            if ($run === 0) {
                $out->write(TokenKind::Plain, $char);
                $pos++;
                continue;
            }
            $out->write($expectValue ? TokenKind::AttributeValue : TokenKind::AttributeName, substr($code, $pos, $run));
            $pos += $run;
            $expectValue = false;
        }

        return $pos;
    }

    private function consumeEntity(string $code, int $pos, int $len, Renderer $out): int
    {
        // &name; or &#123; or &#x1F600; — up to ';' within a sane window.
        $semi = strpos($code, ';', $pos);
        $name = strspn($code, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789#', $pos + 1);
        if ($semi !== false && $semi === ($pos + 1 + $name) && $name > 0) {
            $out->write(TokenKind::Constant, substr($code, $pos, $semi - $pos + 1));

            return $semi + 1;
        }

        $out->write(TokenKind::Plain, '&'); // a bare ampersand, not an entity.

        return $pos + 1;
    }

    private function consumeUntil(string $code, int $pos, int $len, string $terminator, TokenKind $kind, Renderer $out): int
    {
        $at = strpos($code, $terminator, $pos);
        $end = $at === false ? $len : $at + strlen($terminator);
        $out->write($kind, substr($code, $pos, $end - $pos));

        return $end;
    }
}
