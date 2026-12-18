<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * What a component flavor of {@see MarkupLexer} adds to HTML: script expressions in
 * text and attributes, `lang` on `<script>` and `<style>`, and Astro's front matter.
 * The markup lexer keeps the structure and calls in here where a flavor differs, so
 * plain HTML never pays for any of it.
 *
 * Expressions go to the `js` grammar (`jsx` in Astro, where they may contain markup)
 * and the front matter to `ts`, each only when the registry has it.
 *
 * @internal
 */
final class ComponentSyntax
{
    /** What the value of an attribute is, by its name. */
    private const int TEXT = 0;

    private const int SCRIPT = 1; // a Vue directive: `v-if`, `:prop`, `@event`, `#slot`, `.prop`

    private const int LANG = 2; // `lang`, which picks the grammar of a `<script>` or `<style>` body

    private const string LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    private const string WORD = self::LETTERS . '0123456789_$';

    private const string NAME_CHARS = self::LETTERS . '0123456789_:-.';

    private const string NAME_STOPS = " \t\r\n=>\"'/";

    private const string WHITESPACE = " \t\r\n";

    /** How a Vue directive name may begin. */
    private const string DIRECTIVE_SIGILS = ':@#.';

    /** How a Svelte block tag may begin: `{#if}`, `{:else}`, `{/if}`, `{@html}`. */
    private const string BLOCK_SIGILS = '#:/@';

    private readonly bool $bracesInTags;

    private readonly bool $bracesInQuotes;

    /** Bytes that end an attribute name; in Svelte and Astro `{` too, as in `<Card {...props}>`. */
    private readonly string $nameStops;

    /** The `lang` attribute of the tag {@see consumeTag()} read last. */
    private ?string $lang = null;

    /** Default script language for template expressions (`ts` when a Vue/Svelte document has `<script lang="ts">`). */
    private string $expressionLang = 'js';

    /** @var int offset from which Vue's `}}` no longer occurs, so a failed search is never repeated */
    private int $noCloserFrom = PHP_INT_MAX;

    public function __construct(
        private readonly MarkupFlavor $flavor,
        private readonly ?LanguageRegistry $embedded = null,
    ) {
        $this->bracesInTags = $flavor === MarkupFlavor::Svelte || $flavor === MarkupFlavor::Astro;
        $this->bracesInQuotes = $flavor === MarkupFlavor::Svelte;
        $this->nameStops = $this->bracesInTags ? self::NAME_STOPS . '{' : self::NAME_STOPS;
    }

    /**
     * Whether a `<script lang="ts">` (or `typescript`) is anywhere in the document: then
     * Vue and Svelte read template expressions as TypeScript too. Each tag is read to
     * its `>` once and the search goes on after it, so the scan stays linear.
     */
    private static function hasTypeScriptScript(string $code): bool
    {
        $at = stripos($code, '<script');
        while ($at !== false) {
            $end = strpos($code, '>', $at);
            if ($end === false) {
                return false; // no tag after this one closes either
            }
            if (preg_match('/^<script\b[^>]*\blang\s*=\s*["\']?(?:ts|typescript)\b/i', substr($code, $at, $end - $at)) === 1) {
                return true;
            }
            $at = stripos($code, '<script', $end);
        }

        return false;
    }

    /**
     * Start of a document: Astro's `---` front matter, written whole, or nothing.
     *
     * @return int where the markup begins
     */
    public function begin(string $code, Renderer $out): int
    {
        $this->noCloserFrom = PHP_INT_MAX;
        $this->lang = null;
        if ($this->flavor !== MarkupFlavor::Astro) {
            $this->expressionLang = self::hasTypeScriptScript($code) ? 'ts' : 'js';

            return 0;
        }

        $open = strspn($code, self::WHITESPACE);
        if (substr_compare($code, '---', $open, 3) !== 0 || ! $this->restOfLineIsBlank($code, $open + 3)) {
            return 0;
        }

        // The fence closes on a line of its own; without one the dashes are text.
        $line = $open + 3;
        while (($newline = strpos($code, "\n", $line)) !== false) {
            $line = $newline + 1;
            if (substr_compare($code, '---', $line, 3) === 0 && $this->restOfLineIsBlank($code, $line + 3)) {
                if ($open > 0) {
                    $out->write(TokenKind::Plain, substr($code, 0, $open));
                }
                $out->write(TokenKind::Punctuation, '---');
                $this->code(substr($code, $open + 3, $line - $open - 3), 'ts', $out);
                $out->write(TokenKind::Punctuation, '---');

                return $line + 3;
            }
        }

        return 0;
    }

    /**
     * A component tag from its `<` through its `>` (or the end of input), with
     * expressions, Vue directive scripts, and its `lang` attribute remembered.
     *
     * @return int the offset after the tag
     */
    public function consumeTag(string $code, int $pos, int $len, Renderer $out): int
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

        $expectValue = false;
        $valueKind = self::TEXT;
        $this->lang = null;
        while ($pos < $len) {
            $ws = strspn($code, self::WHITESPACE, $pos);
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
            if ($char === '{' && $this->bracesInTags) {
                $pos = $this->expression($code, $pos, $len, $out);
                $expectValue = false;
                continue;
            }
            if ($expectValue) {
                $valueAt = $pos;
                $pos = match (true) {
                    $valueKind === self::SCRIPT => $this->scriptValue($code, $pos, $len, $out),
                    $this->bracesInQuotes && ($char === '"' || $char === "'") => $this->quotedValue($code, $pos, $len, $out),
                    default => $this->consumeValue($code, $pos, $len, $out),
                };
                if ($valueKind === self::LANG) {
                    $this->lang = strtolower(trim(substr($code, $valueAt, $pos - $valueAt), '"\''));
                }
                $expectValue = false;
                continue;
            }
            if ($char === '"' || $char === "'") {
                $pos = $this->consumeValue($code, $pos, $len, $out);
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
            $run = strcspn($code, $this->nameStops, $pos);
            $name = substr($code, $pos, $run);
            $out->write(TokenKind::AttributeName, $name);
            $valueKind = $this->attributeKind($name);
            $pos += $run;
        }

        return $pos;
    }

    /** The grammar of a `<script>` or `<style>` body, by the last tag's `lang` attribute when the registry knows it. */
    public function rawTextLanguage(string $element): string
    {
        if ($this->lang !== null && $this->lang !== '' && $this->embedded?->has($this->lang) === true) {
            return $this->lang;
        }
        if ($element !== 'script') {
            return 'css';
        }

        // Astro compiles its scripts as TypeScript.
        return $this->flavor === MarkupFlavor::Astro ? 'ts' : 'js';
    }

    /** {@see TEXT}, {@see SCRIPT} or {@see LANG}. */
    private function attributeKind(string $name): int
    {
        if (strcasecmp($name, 'lang') === 0) {
            return self::LANG;
        }
        if ($this->flavor === MarkupFlavor::Vue && $name !== '' && (str_contains(self::DIRECTIVE_SIGILS, $name[0]) || str_starts_with($name, 'v-') && strlen($name) > 2)) {
            return self::SCRIPT;
        }

        return self::TEXT;
    }

    /** A quoted or bare attribute value at $pos, as one run. */
    private function consumeValue(string $code, int $pos, int $len, Renderer $out): int
    {
        $char = $code[$pos];
        if ($char === '"' || $char === "'") {
            $closeAt = strpos($code, $char, $pos + 1);
            $end = $closeAt === false ? $len : $closeAt + 1;
        } else {
            $end = $pos + strcspn($code, " \t\r\n>", $pos);
        }
        $out->write(TokenKind::AttributeValue, substr($code, $pos, $end - $pos));

        return $end;
    }

    /**
     * A Vue directive value from $pos: quoted, its quotes are attribute values around
     * the script; bare, it runs to whitespace or `>` like any unquoted value.
     *
     * @return int the offset after the value
     */
    private function scriptValue(string $code, int $pos, int $len, Renderer $out): int
    {
        $quote = $code[$pos];
        if ($quote !== '"' && $quote !== "'") {
            $end = $pos + strcspn($code, " \t\r\n>", $pos);
            $this->code(substr($code, $pos, $end - $pos), $this->expressionLang, $out);

            return $end;
        }

        $out->write(TokenKind::AttributeValue, $quote);
        $close = strpos($code, $quote, $pos + 1);
        $end = $close === false ? $len : $close;
        $this->code(substr($code, $pos + 1, $end - $pos - 1), $this->expressionLang, $out);
        if ($close === false) {
            return $len;
        }
        $out->write(TokenKind::AttributeValue, $quote);

        return $close + 1;
    }

    /**
     * A quoted Svelte value from its opening quote at $pos, with every `{…}` in it an
     * expression; the quote inside an expression does not end the value.
     *
     * @return int the offset after the closing quote, or $len
     */
    private function quotedValue(string $code, int $pos, int $len, Renderer $out): int
    {
        $stops = $code[$pos] . '{';
        $start = $pos; // of the value text not yet written
        $at = $pos + 1;
        while (true) {
            $at += strcspn($code, $stops, $at);
            if ($at >= $len) {
                if ($len > $start) {
                    $out->write(TokenKind::AttributeValue, substr($code, $start, $len - $start));
                }

                return $len;
            }
            if ($code[$at] !== '{') {
                $out->write(TokenKind::AttributeValue, substr($code, $start, $at + 1 - $start));

                return $at + 1;
            }
            if ($at > $start) {
                $out->write(TokenKind::AttributeValue, substr($code, $start, $at - $start));
            }
            $at = $this->expression($code, $at, $len, $out);
            $start = $at;
        }
    }

    /**
     * A `{` met in text: Vue's `{{ }}` interpolation, a Svelte or Astro expression, or
     * — a single brace in Vue, or `{{` that never closes — text.
     *
     * @return int the offset after what was written
     */
    public function text(string $code, int $pos, int $len, Renderer $out): int
    {
        if ($this->flavor !== MarkupFlavor::Vue) {
            return $this->expression($code, $pos, $len, $out);
        }

        // Like Vue's own parser, the first `}}` closes it, also one inside a string.
        $close = ($code[$pos + 1] ?? '') === '{' && $pos < $this->noCloserFrom ? strpos($code, '}}', $pos + 2) : false;
        if ($close === false) {
            if (($code[$pos + 1] ?? '') === '{') {
                $this->noCloserFrom = min($this->noCloserFrom, $pos);
            }
            $out->write(TokenKind::Plain, '{');

            return $pos + 1;
        }

        $out->write(TokenKind::Punctuation, '{{');
        $this->code(substr($code, $pos + 2, $close - $pos - 2), $this->expressionLang, $out);
        $out->write(TokenKind::Punctuation, '}}');

        return $close + 2;
    }

    /**
     * The Svelte or Astro expression whose `{` is at $pos, through its balancing `}`.
     * Without one it is the rest of the input: the compiler would reject the file, and
     * taking all of it means no later brace searches the same bytes again.
     *
     * @return int the offset after the expression
     */
    private function expression(string $code, int $pos, int $len, Renderer $out): int
    {
        $close = $this->closingBrace($code, $pos, $len);
        $end = $close >= 0 ? $close : $len;
        $out->write(TokenKind::Punctuation, '{');

        $at = $pos + 1;
        if ($this->flavor === MarkupFlavor::Svelte && strspn($code, self::BLOCK_SIGILS, $at, 1) === 1 && strspn($code, self::LETTERS, $at + 1, 1) === 1) {
            $at = $this->blockTag($code, $at, $end, $out);
        }
        $this->code(substr($code, $at, $end - $at), $this->flavor === MarkupFlavor::Astro ? 'jsx' : $this->expressionLang, $out);

        if ($close < 0) {
            return $len;
        }
        $out->write(TokenKind::Punctuation, '}');

        return $close + 1;
    }

    /**
     * The keyword of a Svelte block tag at $at (`#if`, `:else if`, `/each`, `@html`), and
     * the keywords that split its expression (`as` in `#each`, `then` and `catch` in `#await`).
     *
     * @return int where the rest of the expression starts
     */
    private function blockTag(string $code, int $at, int $end, Renderer $out): int
    {
        $wordEnd = $at + 1 + strspn($code, self::LETTERS, $at + 1);
        $keyword = substr($code, $at, $wordEnd - $at);
        $out->write(TokenKind::Keyword, $keyword);
        $at = $wordEnd;

        $splitter = match ($keyword) {
            ':else' => '/^(\s+)(if)(?=\s|$)/',
            '#each' => '/^(.*?\s)(as)(?=[\s{\[])/s',
            '#await' => '/^(.*?\s)(then|catch)(?=\s|$)/s',
            default => null,
        };
        if ($splitter === null || preg_match($splitter, substr($code, $at, $end - $at), $m) !== 1) {
            return $at;
        }

        $this->code($m[1], $this->expressionLang, $out);
        $out->write(TokenKind::Keyword, $m[2]);

        return $at + strlen($m[1]) + strlen($m[2]);
    }

    /**
     * The offset of the `}` that balances the `{` at $open, or -1. Braces inside strings
     * and template literals do not count, and those inside a template's `${…}` do. A
     * quote after a letter is an apostrophe in markup text (`<p>it's</p>` in an Astro
     * expression), and a quoted string ends at a line break, so a stray quote cannot
     * hide the closing brace of the whole document.
     */
    private function closingBrace(string $code, int $open, int $len): int
    {
        $stack = [false]; // one entry per open brace (false) or template literal (true)
        $pos = $open + 1;
        while ($pos < $len) {
            if ($stack[count($stack) - 1]) {
                $pos += strcspn($code, '`\\$', $pos);
                if ($pos >= $len) {
                    break;
                }
                $char = $code[$pos];
                if ($char === '`') {
                    array_pop($stack);
                    $pos++;
                } elseif ($char === '\\') {
                    $pos += 2;
                } elseif (($code[$pos + 1] ?? '') === '{') {
                    $stack[] = false;
                    $pos += 2;
                } else {
                    $pos++;
                }
                continue;
            }

            $pos += strcspn($code, '{}\'"`', $pos);
            if ($pos >= $len) {
                break;
            }
            $char = $code[$pos];
            if ($char === '{') {
                $stack[] = false;
                $pos++;
                continue;
            }
            if ($char === '}') {
                array_pop($stack);
                if ($stack === []) {
                    return $pos;
                }
                $pos++;
                continue;
            }
            if ($char === '`') {
                $stack[] = true;
                $pos++;
                continue;
            }
            if ($char === "'" && strspn($code, self::WORD, $pos - 1, 1) === 1) {
                $pos++;
                continue;
            }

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

        return -1;
    }

    private function restOfLineIsBlank(string $code, int $at): bool
    {
        $at += strspn($code, " \t\r", $at);

        return $at >= strlen($code) || $code[$at] === "\n";
    }

    /** Script text: to $language when the registry has it, else plain. */
    private function code(string $text, string $language, Renderer $out): void
    {
        if ($text === '') {
            return;
        }

        $grammar = $this->embedded?->tryGet($language);
        if ($grammar === null) {
            $out->write(TokenKind::Plain, $text);

            return;
        }

        $grammar->tokenize($text, $out);
    }
}
