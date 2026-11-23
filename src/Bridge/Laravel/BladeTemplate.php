<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Laravel;

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\Snippet;

/**
 * Makes the body of `@highlight(…)…@endhighlight` and of
 * `<x-highlight …>…</x-highlight>` literal code before Blade compiles the template.
 *
 * Blade templates are PHP: left to Blade, a `<?php` line inside a code sample would
 * run, and `{{ }}` or `@if` would be compiled. So the body is cut out, dedented
 * (see {@see Snippet::dedent()}) and carried into the compiled view base64-encoded,
 * which Blade has no syntax in. The directive becomes one PHP echo statement; the
 * component tag becomes a self-closing tag with the code as its `:code` property.
 *
 * `{{-- comments --}}` and `@verbatim` blocks are left alone, as is `@@highlight`,
 * which Blade prints as the text `@highlight`. A body cannot contain its own closing
 * `@endhighlight` or `</x-highlight>`.
 */
final class BladeTemplate
{
    /**
     * The longest `(…)` argument list after `@highlight`, or attribute list in
     * `<x-highlight …>`, that is looked for. Neither may contain the next opener of
     * its kind either: together, the two bound the work a stray opener costs.
     */
    private const int MAX_ARGUMENTS = 2000;

    private const string OPENERS = '/\{\{--|(?<!@)@verbatim|(?<![\w@])@highlight(?!\w)|<x-highlight(?=[\s>\/])/';

    /** @var array<string, array{0: int, 1: int|false}> needle => [searched from, found at] */
    private array $found = [];

    private function __construct(
        private readonly string $template,
    ) {}

    /** $template with every highlight block's body made literal. */
    public static function compile(string $template): string
    {
        if (! str_contains($template, '@highlight') && ! str_contains($template, '<x-highlight')) {
            return $template;
        }

        return new self($template)->rewrite();
    }

    private function rewrite(): string
    {
        $template = $this->template;
        $out = '';
        $copied = 0;
        $position = 0;

        while (preg_match(self::OPENERS, $template, $match, PREG_OFFSET_CAPTURE, $position) === 1) {
            [$opener, $at] = $match[0];
            $after = $at + strlen($opener);

            [$replacement, $end] = match ($opener) {
                '{{--' => [null, $this->after('--}}', $after)],
                '@verbatim' => [null, $this->after('@endverbatim', $after)],
                '@highlight' => $this->directive($after),
                default => $this->component($after),
            };

            if ($end === null) {
                $position = $after;
                continue;
            }
            if ($replacement !== null) {
                $out .= substr($template, $copied, $at - $copied) . $replacement;
                $copied = $end;
            }
            $position = $end;
        }

        return $out . substr($template, $copied);
    }

    /**
     * `@highlight(<arguments>)<body>@endhighlight`, starting after `@highlight`.
     *
     * @return array{0: string|null, 1: int|null} the PHP that replaces it, and where it ends
     */
    private function directive(int $position): array
    {
        $open = $position + strspn($this->template, " \t", $position);
        $endTag = $this->find('@endhighlight', $open);
        if ($endTag === false) {
            return [null, null];
        }
        $close = $this->closingParenthesis($open, min($endTag, $this->limit('@highlight', $position)));
        if ($close === null) {
            return [null, null];
        }

        $arguments = substr($this->template, $open + 1, $close - $open - 1);
        $body = substr($this->template, $close + 1, $endTag - $close - 1);
        $end = $endTag + strlen('@endhighlight');

        $php = '<?php echo $__env->getContainer()->make(\\' . CodeBlocks::class . '::class)->block(' . self::literal($body) . ', ' . $arguments . '); ?>';
        // PHP drops the newline right after a closing tag; doubling it keeps the template's line break.
        if (($this->template[$end] ?? '') === "\n") {
            $php .= "\n";
        }

        return [$php, $end];
    }

    /**
     * `<x-highlight <attributes>><body></x-highlight>`, starting after `<x-highlight`.
     * A self-closing tag, or one with only whitespace inside, is left to Blade.
     *
     * @return array{0: string|null, 1: int|null}
     */
    private function component(int $position): array
    {
        $tagEnd = $this->tagEnd($position, $this->limit('<x-highlight', $position));
        if ($tagEnd === null) {
            return [null, null];
        }
        $attributes = substr($this->template, $position, $tagEnd - $position);
        if (str_ends_with($attributes, '/')) {
            return [null, $tagEnd + 1];
        }
        $closeTag = $this->find('</x-highlight>', $tagEnd + 1);
        if ($closeTag === false) {
            return [null, $tagEnd + 1];
        }

        $body = substr($this->template, $tagEnd + 1, $closeTag - $tagEnd - 1);
        $end = $closeTag + strlen('</x-highlight>');
        if (trim($body) === '') {
            return [null, $end];
        }

        return ['<x-highlight' . rtrim($attributes) . ' :code="' . self::literal($body) . '" />', $end];
    }

    /** The dedented body as a PHP expression free of any Blade or PHP syntax. */
    private static function literal(string $body): string
    {
        return "base64_decode('" . base64_encode(Snippet::dedent($body)) . "')";
    }

    /** The end of a `$needle` found at or after $position, or null. */
    private function after(string $needle, int $position): ?int
    {
        $at = $this->find($needle, $position);

        return $at === false ? null : $at + strlen($needle);
    }

    /**
     * The first $needle at or after $position. The answer is remembered, so a
     * template full of openers that are never closed is still searched once.
     */
    private function find(string $needle, int $position): int|false
    {
        if (array_key_exists($needle, $this->found)) {
            [$from, $at] = $this->found[$needle];
            if ($at === false ? $from <= $position : $from <= $position && $at >= $position) {
                return $at;
            }
        }

        $at = strpos($this->template, $needle, $position);
        $this->found[$needle] = [$position, $at];

        return $at;
    }

    /**
     * Where a scan that starts at $position must stop: MAX_ARGUMENTS on, at the
     * next $opener, or at the end of the template, whichever comes first.
     */
    private function limit(string $opener, int $position): int
    {
        $next = $this->find($opener, $position);

        return min($next === false ? strlen($this->template) : $next, strlen($this->template), $position + self::MAX_ARGUMENTS);
    }

    /** The `)` that closes the `(` at $open, skipping quoted strings; null when there is none before $limit. */
    private function closingParenthesis(int $open, int $limit): ?int
    {
        if (($this->template[$open] ?? '') !== '(') {
            return null;
        }

        $depth = 0;
        for ($i = $open; $i < $limit; $i++) {
            $i += strcspn($this->template, "()'\"", $i, $limit - $i);
            if ($i >= $limit) {
                return null;
            }
            $char = $this->template[$i];
            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            } else {
                $i = $this->stringEnd($i, $limit);
                if ($i === null) {
                    return null;
                }
            }
        }

        return null;
    }

    /** The `>` that ends a tag whose attributes start at $position, skipping quoted values; null when there is none before $limit. */
    private function tagEnd(int $position, int $limit): ?int
    {
        for ($i = $position; $i < $limit; $i++) {
            $i += strcspn($this->template, ">'\"", $i, $limit - $i);
            if ($i >= $limit) {
                return null;
            }
            if ($this->template[$i] === '>') {
                return $i;
            }
            $i = $this->stringEnd($i, $limit);
            if ($i === null) {
                return null;
            }
        }

        return null;
    }

    /** The closing quote of the string opened at $open, honouring backslash escapes. */
    private function stringEnd(int $open, int $limit): ?int
    {
        $quote = $this->template[$open];
        for ($i = $open + 1; $i < $limit; $i++) {
            $i += strcspn($this->template, $quote . '\\', $i, $limit - $i);
            if ($i >= $limit) {
                return null;
            }
            if ($this->template[$i] === $quote) {
                return $i;
            }
            $i++;
        }

        return null;
    }
}
