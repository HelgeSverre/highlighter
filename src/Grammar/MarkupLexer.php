<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for HTML and XML. A keyword table can't express markup —
 * the meaning of a name depends on whether it sits in tag position, attribute
 * position, or text — so this walks the structure directly: comments, CDATA,
 * doctype/processing-instructions, tags with their attributes, entities, and text.
 *
 * Given a {@see LanguageRegistry} (the HTML flavor), the bodies of `<script>` and
 * `<style>` are raw text handed to the `js` and `css` grammars, so a `<` inside a
 * script is never mistaken for a tag. The XML flavor hands them over too, but there
 * the body is parsed text: a `<![CDATA[ … ]]>` section in it stays markup around the
 * code, and a closing tag inside one does not end the element.
 *
 * A component flavor ({@see MarkupFlavor}) adds what Vue, Svelte and Astro put into
 * HTML, through {@see ComponentSyntax}: expressions in text and attributes, a `lang`
 * attribute that picks the grammar of a `<script>` or `<style>` body, front matter.
 *
 * Single pass; `strcspn`/`strpos` consume whole runs straight into the renderer.
 */
final class MarkupLexer implements Grammar
{
    private const string LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    /** Tag names may be namespaced or dotted: svg:rect, my-element, androidx.widget.Layout. */
    private const string NAME_CHARS = self::LETTERS . '0123456789_:-.';

    /** Elements whose content is not markup, and the language it is written in. */
    private const array RAW_TEXT = ['script' => 'js', 'style' => 'css'];

    private readonly ?ComponentSyntax $component;

    /** Bytes that interrupt text. */
    private readonly string $textStops;

    /** The `type` attribute of the tag {@see consumeTag()} read last (for `<script type="application/json">`). */
    private ?string $scriptType = null;

    /** XML: names are case-sensitive and raw-text bodies may hold CDATA sections. */
    private readonly bool $xml;

    public function __construct(
        private readonly ?LanguageRegistry $embedded = null,
        MarkupFlavor $flavor = MarkupFlavor::Html,
    ) {
        $this->xml = $flavor === MarkupFlavor::Xml;
        $this->component = $flavor === MarkupFlavor::Html || $this->xml ? null : new ComponentSyntax($flavor, $embedded);
        $this->textStops = $this->component === null ? '<&' : '<&{';
    }

    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $component = $this->component;
        $pos = $component?->begin($code, $out) ?? 0;
        $unclosed = false; // no "?" + ">" terminator from here to the end of input
        $stops = $this->textStops;

        while ($pos < $len) {
            // Text up to the next markup-significant byte, in one run.
            $text = strcspn($code, $stops, $pos);
            if ($text !== 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $text));
                $pos += $text;
                if ($pos >= $len) {
                    break;
                }
            }

            $char = $code[$pos];
            if ($char === '&') {
                $pos = $this->consumeEntity($code, $pos, $out);
                continue;
            }
            if ($char === '{' && $component !== null) {
                $pos = $component->text($code, $pos, $len, $out);
                continue;
            }

            // From here the byte is '<'.
            $next = $code[$pos + 1] ?? '';
            if ($next === '!') {
                $pos = match (true) {
                    substr_compare($code, '<!--', $pos, 4) === 0 => $this->consumeUntil($code, $pos, $len, '-->', TokenKind::Comment, $out),
                    substr_compare($code, '<![CDATA[', $pos, 9) === 0 => $this->consumeUntil($code, $pos, $len, ']]>', TokenKind::String, $out),
                    default => $this->consumeUntil($code, $pos, $len, '>', TokenKind::Annotation, $out), // doctype
                };
                continue;
            }
            if ($next === '?') {
                // Processing instruction or embedded server code: runs to its question-mark close tag,
                // which may come after a '>' (falls back to '>' when there is none).
                $unclosed = $unclosed || strpos($code, '?>', $pos) === false; // searched at most once to the end
                $pos = $this->consumeUntil($code, $pos, $len, $unclosed ? '>' : '?>', TokenKind::Annotation, $out);
                continue;
            }

            $nameAt = $next === '/' ? $pos + 2 : $pos + 1;
            if (strspn($code, self::LETTERS . '_', $nameAt, 1) === 0) {
                // "a < b", "<3": a bare less-than is text, not the start of a tag.
                $out->write(TokenKind::Plain, '<');
                $pos++;
                continue;
            }

            $name = substr($code, $nameAt, strspn($code, self::NAME_CHARS, $nameAt));
            $name = $this->xml ? $name : strtolower($name);
            $pos = $component === null ? $this->consumeTag($code, $pos, $len, $out) : $component->consumeTag($code, $pos, $len, $out);

            $language = self::RAW_TEXT[$name] ?? null;
            if ($language !== null && ($this->embedded !== null || $component !== null) && $next !== '/' && substr_compare($code, '/>', $pos - 2, 2) !== 0) {
                $language = $component?->rawTextLanguage($name) ?? ($name === 'script' && $this->isJsonScriptType() ? 'json' : $language);
                $pos = $this->xml ? $this->consumeXmlText($code, $pos, $len, $name, $language, $out) : $this->consumeRawText($code, $pos, $len, $name, $language, $out);
            }
        }
    }

    /** The body of a `<script>`/`<style>` element, up to (not including) its closing tag. */
    private function consumeRawText(string $code, int $pos, int $len, string $name, string $language, Renderer $out): int
    {
        $closeAt = $this->closingTag($code, $pos, $name);
        $end = $closeAt === false ? $len : $closeAt;
        if ($end === $pos) {
            return $pos;
        }

        $body = substr($code, $pos, $end - $pos);
        $grammar = $this->embedded?->tryGet($language);
        if ($grammar !== null) {
            $grammar->tokenize($body, $out);
        } else {
            $out->write(TokenKind::Plain, $body);
        }

        return $end;
    }

    /**
     * The body of an XML `<script>`/`<style>` element, up to (not including) its closing
     * tag: the text around CDATA sections and the content of each section are code in
     * $language, the section markers are strings as anywhere else in XML. Both searches
     * only move forward, so the body is read once however many sections it has.
     */
    private function consumeXmlText(string $code, int $pos, int $len, string $name, string $language, Renderer $out): int
    {
        $grammar = $this->embedded?->tryGet($language);
        $closeAt = $this->closingTag($code, $pos, $name);
        $cdataAt = strpos($code, '<![CDATA[', $pos);
        while (true) {
            $end = $closeAt === false ? $len : $closeAt;
            $stop = $cdataAt !== false && $cdataAt < $end ? $cdataAt : $end;
            $this->writeCode($grammar, substr($code, $pos, $stop - $pos), $out);
            if ($stop === $end) {
                return $end;
            }

            $out->write(TokenKind::String, '<![CDATA[');
            $from = $stop + 9;
            $sectionEnd = strpos($code, ']]>', $from);
            $to = $sectionEnd === false ? $len : $sectionEnd;
            $this->writeCode($grammar, substr($code, $from, $to - $from), $out);
            if ($sectionEnd === false) {
                return $len;
            }
            $out->write(TokenKind::String, ']]>');
            $pos = $to + 3;

            // A closing tag inside the section was text; look past it.
            if ($closeAt !== false && $closeAt < $pos) {
                $closeAt = $this->closingTag($code, $pos, $name);
            }
            $cdataAt = $cdataAt === false ? false : strpos($code, '<![CDATA[', $pos);
        }
    }

    /** Code in $grammar, or plain text without one. */
    private function writeCode(?Grammar $grammar, string $body, Renderer $out): void
    {
        if ($body === '') {
            return;
        }
        if ($grammar !== null) {
            $grammar->tokenize($body, $out);
        } else {
            $out->write(TokenKind::Plain, $body);
        }
    }

    /** Where the first `</name` from $pos that ends the name stands; case-insensitive outside XML. */
    private function closingTag(string $code, int $pos, string $name): int|false
    {
        $needle = '</' . $name;
        $needleLen = strlen($needle);
        while (($found = $this->xml ? strpos($code, $needle, $pos) : stripos($code, $needle, $pos)) !== false) {
            $after = $code[$found + $needleLen] ?? '';
            if ($after === '' || strspn($after, self::NAME_CHARS) === 0) {
                return $found;
            }
            $pos = $found + $needleLen;
        }

        return false;
    }

    /** A tag from its '<' through its '>' (or the end of input). */
    private function consumeTag(string $code, int $pos, int $len, Renderer $out): int
    {
        $out->write(TokenKind::Punctuation, '<');
        $pos++;
        if ($code[$pos] === '/') {
            $out->write(TokenKind::Punctuation, '/');
            $pos++;
        }

        $nameLen = strspn($code, self::NAME_CHARS, $pos);
        $out->write(TokenKind::Tag, substr($code, $pos, $nameLen));
        $pos += $nameLen;

        // Attributes until '>' (or end). $expectValue is set right after '=' so the
        // next run (quoted or bare) is colored as a value rather than a name.
        $expectValue = false;
        $isType = false;
        $this->scriptType = null;
        while ($pos < $len) {
            $ws = strspn($code, " \t\r\n", $pos);
            if ($ws > 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $ws));
                $pos += $ws;
                continue;
            }
            $char = $code[$pos];
            if ($char === '>') {
                $out->write(TokenKind::Punctuation, '>');

                return $pos + 1;
            }
            if ($char === '"' || $char === "'") {
                $closeAt = strpos($code, $char, $pos + 1);
                $end = $closeAt === false ? $len : $closeAt + 1;
                $raw = substr($code, $pos, $end - $pos);
                $out->write(TokenKind::AttributeValue, $raw);
                if ($expectValue && $isType) {
                    $this->scriptType = strtolower(trim($raw, "\"' \t\r\n"));
                }
                $pos = $end;
                $expectValue = false;
                $isType = false;
                continue;
            }
            if ($expectValue) {
                // An unquoted value runs to whitespace or '>' — it may contain '/' and '='.
                $run = strcspn($code, " \t\r\n>", $pos);
                $raw = substr($code, $pos, $run);
                $out->write(TokenKind::AttributeValue, $raw);
                if ($isType) {
                    $this->scriptType = strtolower($raw);
                }
                $pos += $run;
                $expectValue = false;
                $isType = false;
                continue;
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
            $run = strcspn($code, " \t\r\n=>\"'/", $pos);
            $attrName = substr($code, $pos, $run);
            $out->write(TokenKind::AttributeName, $attrName);
            $isType = strcasecmp($attrName, 'type') === 0;
            $pos += $run;
        }

        return $pos;
    }

    private function isJsonScriptType(): bool
    {
        return (
            $this->scriptType === 'application/json'
            || $this->scriptType === 'application/ld+json'
            || $this->scriptType === 'importmap'
            || $this->scriptType === 'speculationrules'
            || $this->scriptType !== null
            && str_ends_with($this->scriptType, '+json')
        );
    }

    /** `&name;`, `&#123;` or `&#x1F600;` — otherwise a bare ampersand. */
    private function consumeEntity(string $code, int $pos, Renderer $out): int
    {
        $name = strspn($code, self::LETTERS . '0123456789#', $pos + 1);
        if ($name > 0 && ($code[$pos + 1 + $name] ?? '') === ';') {
            $out->write(TokenKind::Constant, substr($code, $pos, $name + 2));

            return $pos + $name + 2;
        }

        $out->write(TokenKind::Plain, '&');

        return $pos + 1;
    }

    private function consumeUntil(string $code, int $pos, int $len, string $terminator, TokenKind $kind, Renderer $out): int
    {
        $at = strpos($code, $terminator, $pos);
        $end = $at === false ? $len : $at + strlen($terminator);
        if ($kind === TokenKind::Comment) {
            CommentScan::write($out, substr($code, $pos, $end - $pos));
        } else {
            $out->write($kind, substr($code, $pos, $end - $pos));
        }

        return $end;
    }
}
