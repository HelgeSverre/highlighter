<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for Laravel Blade: HTML with echoes (`{{ }}`, `{!! !!}`),
 * comments (`{{-- --}}`), directives (`@if(...)`, `@csrf`, custom ones), `@php`
 * blocks and raw PHP tags embedded in it.
 *
 * One linear pass finds the Blade constructs; {@see RegionSplicer} then lets
 * {@see MarkupLexer} tokenize the whole document around them, so a construct inside
 * an attribute value or a `<script>` does not end the value or the script. Given a
 * {@see LanguageRegistry}, expressions are handed to the `php` grammar.
 *
 * What counts as a directive follows Blade's compiler where a highlighter can: an
 * `@` after a word character is text (`mail@example.com`), `@@name` and `@{{ }}`
 * are escapes, and `@verbatim` bodies are left alone. Blade only compiles directives
 * it knows; this lexer cannot know the custom ones, so every `@name` is a directive
 * unless it is a CSS at-rule (`@media`) or is written like an attribute or a JSON
 * key (`@click="…"`, `@keydown.enter`, `"@context"`).
 */
final class BladeLexer implements Grammar
{
    private const string WORD = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_';

    private const string DIGITS = '0123456789';

    /** Region types, the third element of a region. */
    private const int COMMENT = 0;

    private const int ECHO = 1; // [start, end, ECHO, delimiter length]

    private const int DIRECTIVE = 2; // [start, end, DIRECTIVE, name end, '(' offset or -1, ')' offset or -1]

    private const int PHP = 3;

    /** Blade's own directives. Only these may have whitespace before their argument: `@if ($a)`. */
    private const string DIRECTIVES =
        'if elseif else endif unless endunless isset endisset empty endempty auth endauth guest endguest '
            . 'production endproduction env endenv hasSection sectionMissing switch case break default endswitch '
            . 'for endfor foreach endforeach forelse endforelse while endwhile continue php endphp verbatim '
            . 'endverbatim include includeIf includeWhen includeUnless includeFirst includeIsolated each once endonce '
            . 'push endpush pushOnce endPushOnce pushIf endPushIf prepend endprepend prependOnce endPrependOnce stack '
            . 'hasstack extends section endsection show stop append overwrite yield parent component endcomponent '
            . 'componentFirst endComponentFirst slot endslot props aware class style checked selected disabled '
            . 'readonly required json js csrf method error enderror dd dump lang choice can endcan cannot endcannot '
            . 'canany endcanany elsecan elsecannot elsecanany inject use session endsession '
            . 'fragment endfragment vite viteReactRefresh bool when '
            // Livewire and Volt
            . 'livewire livewireStyles livewireScripts livewireScriptConfig persist endpersist teleport endteleport '
            . 'script endscript assets endassets entangle this island endisland placeholder endplaceholder volt endvolt';

    /** `@name` that is CSS, not Blade — a `<style>` block or a Tailwind file keeps its at-rules. */
    private const string CSS_AT_RULES =
        'media import keyframes supports charset namespace page layer container property scope document '
            . 'tailwind apply screen theme source utility variant plugin config reference';

    /** After an unknown name these mean an attribute or a quoted key: `@click=`, `@keyup.enter`, `@font-face`, `"@type"`. */
    private const string NOT_A_DIRECTIVE = '=.:-"\'';

    private readonly Grammar $markup;

    /** @var array<string, true> */
    private readonly array $directives;

    /** @var array<string, true> */
    private readonly array $atRules;

    /** @var array<string, int> needle => offset from which it no longer occurs, so a failed search is never repeated */
    private array $missingFrom = [];

    public function __construct(
        private readonly ?LanguageRegistry $embedded = null,
    ) {
        $this->markup = new MarkupLexer($embedded);
        $this->directives = array_fill_keys(explode(' ', self::DIRECTIVES), true);
        $this->atRules = array_fill_keys(explode(' ', self::CSS_AT_RULES), true);
    }

    public function tokenize(string $code, Renderer $out): void
    {
        RegionSplicer::tokenize(
            $this->markup,
            $code,
            $this->scan($code),
            function (array $region, Renderer $out) use ($code): void {
                $this->emit($code, $region, $out);
            },
            $out,
        );
    }

    /**
     * The Blade constructs of $code, in order. Everything between them is HTML.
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
            $pos += strcspn($code, '{@<', $pos);
            if ($pos >= $len) {
                break;
            }

            $region = match ($code[$pos]) {
                '{' => $this->scanEcho($code, $pos),
                '<' => $this->scanPhpTag($code, $pos, $len),
                default => null,
            };
            if ($region !== null) {
                $regions[] = $region;
                $pos = $region[1];
                continue;
            }
            if ($code[$pos] !== '@') {
                $pos++;
                continue;
            }

            $pos = $this->scanAt($code, $pos, $len, $regions);
        }

        return $regions;
    }

    /**
     * `{{-- comment --}}`, `{{{ e }}}`, `{{ e }}` or `{!! e !!}` at $pos. Like the compiler,
     * each ends at the first closer — and without one it is text, not a construct.
     *
     * @return ?list<int>
     */
    private function scanEcho(string $code, int $pos): ?array
    {
        if (substr_compare($code, '{{', $pos, 2) === 0) {
            if (substr_compare($code, '{{--', $pos, 4) === 0) {
                $close = $this->find($code, '--}}', $pos + 4);
                if ($close >= 0) {
                    return [$pos, $close + 4, self::COMMENT];
                }
            }
            if (substr_compare($code, '{{{', $pos, 3) === 0) {
                $close = $this->find($code, '}}}', $pos + 3);
                if ($close >= 0) {
                    return [$pos, $close + 3, self::ECHO, 3];
                }
            }
            $close = $this->find($code, '}}', $pos + 2);

            return $close >= 0 ? [$pos, $close + 2, self::ECHO, 2] : null;
        }
        if (substr_compare($code, '{!!', $pos, 3) === 0) {
            $close = $this->find($code, '!!}', $pos + 3);

            return $close >= 0 ? [$pos, $close + 3, self::ECHO, 3] : null;
        }

        return null;
    }

    /**
     * A raw `<?php … ?>` or `<?= … ?>` at $pos, through its close tag or the end of input.
     * A bare `<?` is left to the markup lexer, as the PHP grammar leaves it.
     *
     * @return ?list<int>
     */
    private function scanPhpTag(string $code, int $pos, int $len): ?array
    {
        if (substr_compare($code, '<?=', $pos, 3) === 0) {
            $body = $pos + 3;
        } elseif (substr_compare($code, '<?php', $pos, 5, true) === 0 && strspn($code, self::WORD, $pos + 5, 1) === 0) {
            $body = $pos + 5;
        } else {
            return null;
        }

        // The first close tag ends it, also one inside a PHP string: finding the real end would mean lexing the PHP here.
        $close = $this->find($code, '?>', $body);

        return [$pos, $close >= 0 ? $close + 2 : $len, self::PHP];
    }

    /**
     * An `@` at $pos: a directive (appended to $regions), an escape, or text.
     *
     * @param list<list<int>> $regions
     * @return int where scanning goes on
     */
    private function scanAt(string $code, int $pos, int $len, array &$regions): int
    {
        if ($pos > 0 && strspn($code, self::WORD, $pos - 1, 1) === 1) {
            return $pos + 1; // mail@example.com
        }

        $next = $code[$pos + 1] ?? '';
        if ($next === '@') {
            return $pos + 2 + strspn($code, self::WORD, $pos + 2); // @@if prints "@if"
        }
        if ($next === '{') {
            // @{{ x }} prints "{{ x }}" for a JavaScript framework to read: it is text up to its closer.
            $closer = match (true) {
                substr_compare($code, '{{', $pos + 1, 2) === 0 => '}}',
                substr_compare($code, '{!!', $pos + 1, 3) === 0 => '!!}',
                default => null,
            };
            if ($closer === null) {
                return $pos + 1;
            }
            $close = $this->find($code, $closer, $pos + 3);

            return $close >= 0 ? $close + strlen($closer) : $pos + 3;
        }

        $nameAt = $pos + 1;
        $nameLen = strspn($code, self::WORD, $nameAt);
        if ($nameLen === 0 || strspn($code, self::DIGITS, $nameAt, 1) === 1) {
            return $pos + 1;
        }
        $name = substr($code, $nameAt, $nameLen);
        $nameEnd = $nameAt + $nameLen;
        if (substr_compare($code, '::', $nameEnd, 2) === 0 && strspn($code, self::WORD, $nameEnd + 2, 1) === 1) {
            $nameEnd += 2 + strspn($code, self::WORD, $nameEnd + 2); // a package directive: @datatable::scripts
        }

        $known = array_key_exists($name, $this->directives);
        if (! $known && (array_key_exists(strtolower($name), $this->atRules) || strspn($code, self::NOT_A_DIRECTIVE, $nameEnd, 1) === 1)) {
            return $nameEnd;
        }

        $open = $known ? $nameEnd + strspn($code, " \t", $nameEnd) : $nameEnd;
        if (($code[$open] ?? '') === '(') {
            // Without its ')' the argument is the rest of the input. Taking all of it is what keeps
            // this linear: a later directive never searches the same bytes for a closer again.
            $close = $this->closingParen($code, $open, $len);
            $regions[] = [$pos, $close >= 0 ? $close + 1 : $len, self::DIRECTIVE, $nameEnd, $open, $close];

            return $close >= 0 ? $close + 1 : $len;
        }

        $regions[] = [$pos, $nameEnd, self::DIRECTIVE, $nameEnd, -1, -1];
        if ($name === 'php') {
            $end = $this->find($code, '@endphp', $nameEnd);
            if ($end > $nameEnd) {
                $regions[] = [$nameEnd, $end, self::PHP];
            }

            return $end >= 0 ? $end : $nameEnd; // @endphp is the next directive
        }
        if ($name === 'verbatim') {
            $end = $this->find($code, '@endverbatim', $nameEnd);

            return $end >= 0 ? $end : $nameEnd; // nothing in between is Blade
        }

        return $nameEnd;
    }

    /**
     * The offset of the ')' that balances the '(' at $open, or -1. Parentheses inside
     * quoted strings do not count.
     */
    private function closingParen(string $code, int $open, int $len): int
    {
        $depth = 0;
        $pos = $open;
        while ($pos < $len) {
            $pos += strcspn($code, '()\'"', $pos);
            if ($pos >= $len) {
                break;
            }

            $char = $code[$pos];
            $pos++;
            if ($char === '(') {
                $depth++;
                continue;
            }
            if ($char === ')') {
                $depth--;
                if ($depth === 0) {
                    return $pos - 1;
                }
                continue;
            }

            // A string: skip to its closing quote, stepping over escaped characters.
            while ($pos < $len) {
                $pos += strcspn($code, '\\' . $char, $pos);
                if ($pos >= $len || $code[$pos] === $char) {
                    $pos++;
                    break;
                }
                $pos += 2;
            }
        }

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

    /** @param list<int> $region */
    private function emit(string $code, array $region, Renderer $out): void
    {
        [$start, $end, $type] = $region;

        if ($type === self::COMMENT) {
            $out->write(TokenKind::Comment, substr($code, $start, $end - $start));

            return;
        }
        if ($type === self::PHP) {
            $this->php(substr($code, $start, $end - $start), $out);

            return;
        }
        if ($type === self::ECHO) {
            $delimiter = $region[3];
            $out->write(TokenKind::Punctuation, substr($code, $start, $delimiter));
            $this->php(substr($code, $start + $delimiter, $end - $start - (2 * $delimiter)), $out);
            $out->write(TokenKind::Punctuation, substr($code, $end - $delimiter, $delimiter));

            return;
        }

        [, , , $nameEnd, $open, $close] = $region;
        $out->write(TokenKind::Keyword, substr($code, $start, $nameEnd - $start));
        if ($open < 0) {
            return;
        }
        if ($open > $nameEnd) {
            $out->write(TokenKind::Plain, substr($code, $nameEnd, $open - $nameEnd));
        }
        $out->write(TokenKind::Punctuation, '(');
        $this->php(substr($code, $open + 1, ($close >= 0 ? $close : $end) - $open - 1), $out);
        if ($close >= 0) {
            $out->write(TokenKind::Punctuation, ')');
        }
    }

    /** An expression or a block of PHP: to the `php` grammar when there is one, else plain. */
    private function php(string $text, Renderer $out): void
    {
        if ($text === '') {
            return;
        }

        $php = $this->embedded?->tryGet('php');
        if ($php === null) {
            $out->write(TokenKind::Plain, $text);

            return;
        }

        $php->tokenize($text, $out);
    }
}
