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
 * component tag becomes a self-closing tag with the code as a property.
 *
 * How a template is read:
 *  - `@highlight` takes an argument list in parentheses, which may start on the
 *    next line; without one the body is plain text.
 *  - Blocks nest: a body may show `@highlight … @endhighlight` or
 *    `<x-highlight>…</x-highlight>` itself, and the block ends at the closer that
 *    balances its opener.
 *  - In a body, `@@endhighlight` and `@@highlight` are the literal text
 *    `@endhighlight` and `@highlight`, as `@@` is everywhere in Blade.
 *  - Blade comments, `@verbatim` and `@php` blocks, echoes (`{{ }}`, `{!! !!}`),
 *    PHP blocks and `@@highlight` are left alone.
 *
 * A body is never left to Blade. Whatever would let part of one be compiled fails
 * the compile with an {@see UnreadableHighlightException} that names the line: an
 * argument list or tag that cannot be read while a closer follows, an opener that
 * no closer balances, a closer that no opener claims (which is how a body that
 * ends early shows itself), a component tag that is never closed, and a block in
 * an HTML attribute value, where its markup cannot go.
 */
final class BladeTemplate
{
    /**
     * The longest `(…)` argument list after `@highlight`, or attribute list in
     * `<x-highlight …>`, that is looked for. It bounds the work a stray opener costs:
     * an opener with no closer after it is not scanned at all, and the first one that
     * has a closer and cannot be read ends the compile.
     */
    private const int MAX_ARGUMENTS = 2000;

    /** Everything the rewrite acts on or steps over, in the order it appears. */
    private const string TOKENS = '/\{\{--|@?\{\{|\{!!|(?<!@)@verbatim|(?<!@)@php(?!\w)|<\?(?:(?i)php|=)|(?<![\w@])@highlight(?!\w)|(?<!@)@endhighlight(?!\w)|<\s*x[-:]highlight(?=[\s>\/])|<\/\s*x[-:]highlight\s*>/';

    /** The directive's opener and closer, as they count for nesting. */
    private const string DIRECTIVES = '/(?<![\w@])@highlight(?!\w)|(?<!@)@endhighlight(?!\w)/';

    /** The component's opener and closer, as they count for nesting. */
    private const string COMPONENTS = '/<\s*x[-:]highlight(?=[\s>\/])|<\/\s*x[-:]highlight\s*>/';

    /** The regions Blade or PHP read on their own: opener => what ends them. */
    private const array REGIONS = [
        '{{--' => '--}}',
        '{{' => '}}',
        '@{{' => '}}',
        '{!!' => '!!}',
        '@verbatim' => '@endverbatim',
        '@php' => '@endphp',
        '<?php' => '?>',
        '<?=' => '?>',
    ];

    /** @var array<string, array{0: int, 1: int|false}> needle => [searched from, found at] */
    private array $found = [];

    private function __construct(
        private readonly string $template,
    ) {}

    /**
     * $template with every highlight block's body made literal.
     *
     * @throws UnreadableHighlightException
     */
    public static function compile(string $template): string
    {
        if (! str_contains($template, 'highlight')) {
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

        while (preg_match(self::TOKENS, $template, $match, PREG_OFFSET_CAPTURE, $position) === 1) {
            [$found, $at] = $match[0];
            $after = $at + strlen($found);

            $closing = self::REGIONS[strtolower($found)] ?? null;
            if ($closing !== null) {
                $end = $this->after($closing, $after);
                // PHP runs to the end of the file when it is not closed; Blade leaves other openers as text.
                $position = $end ?? (str_starts_with($found, '<?') ? strlen($template) : $after);
                continue;
            }

            [$replacement, $end] = match (true) {
                $found === '@highlight' => $this->directive($at, $after),
                self::isCloser($found) => throw UnreadableHighlightException::strayCloser($this->line($at), $found === '@endhighlight' ? '@endhighlight' : '</x-highlight>'),
                default => $this->component($at, $after),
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
     * `@highlight(<arguments>)<body>@endhighlight` at $at, or `@highlight<body>@endhighlight`.
     *
     * The argument list is read as PHP is: strings, comments and heredocs are
     * skipped, so an argument may hold the text `@highlight`, `@endhighlight` or
     * `)`. An argument list that cannot be read while an `@endhighlight` follows is
     * an error, since the body would otherwise be compiled as Blade.
     *
     * @return array{0: string|null, 1: int|null} the PHP that replaces it, and where it ends
     * @throws UnreadableHighlightException
     */
    private function directive(int $at, int $position): array
    {
        if ($this->find('@endhighlight', $position) === false) {
            return [null, null];
        }

        $open = $position + strspn($this->template, " \t\r\n", $position);
        $arguments = 'null';
        $bodyStart = $position;
        if (($this->template[$open] ?? '') === '(') {
            $close = $this->closingParenthesis($open);
            if ($close === null) {
                throw UnreadableHighlightException::arguments($this->line($open), self::MAX_ARGUMENTS);
            }
            $arguments = substr($this->template, $open + 1, $close - $open - 1);
            $bodyStart = $close + 1;
        }

        $endTag = $this->balancingCloser(self::DIRECTIVES, $bodyStart, null);
        if ($endTag === null) {
            throw UnreadableHighlightException::unbalanced($this->line($at), '@highlight', '@endhighlight');
        }
        if ($this->inAttribute($at)) {
            throw UnreadableHighlightException::inAttribute($this->line($at), '@highlight');
        }

        $body = str_replace(['@@endhighlight', '@@highlight'], ['@endhighlight', '@highlight'], substr($this->template, $bodyStart, $endTag - $bodyStart));
        $end = $endTag + strlen('@endhighlight');

        // A line comment at the end of the arguments must not swallow the closing parenthesis.
        $close = str_contains($arguments, '//') || str_contains($arguments, '#') ? "\n)" : ')';
        $php = '<?php echo $__env->getContainer()->make(\\' . CodeBlocks::class . '::class)->block(' . self::literal($body) . ', ' . $arguments . $close . '; ?>';
        // PHP drops the newline right after a closing tag; doubling it keeps the template's line break.
        if (($this->template[$end] ?? '') === "\n") {
            $php .= "\n";
        }

        return [$php, $end];
    }

    /**
     * `<x-highlight <attributes>><body></x-highlight>` at $at, with $position after
     * the tag name. A self-closing tag, or one with only whitespace inside, is left
     * to Blade.
     *
     * Blade's component compiler finds tags in the raw text, attribute values
     * included, so an attribute that holds `<` outside quotes, `<x-highlight` or
     * `</x-highlight` cannot work; with a body to protect, that and a tag that does
     * not end are errors.
     *
     * @return array{0: string|null, 1: int|null}
     * @throws UnreadableHighlightException
     */
    private function component(int $at, int $position): array
    {
        $tagEnd = $this->tagEnd($position);
        if ($tagEnd === null) {
            if (preg_match(self::COMPONENTS, $this->template, $match, 0, $position) !== 1) {
                return [null, null];
            }

            throw UnreadableHighlightException::tag($this->line($at), self::MAX_ARGUMENTS);
        }
        $attributes = substr($this->template, $position, $tagEnd - $position);
        if (str_ends_with($attributes, '/')) {
            return [null, $tagEnd + 1];
        }
        if (str_contains($attributes, 'x-highlight') || str_contains($attributes, 'x:highlight')) {
            throw UnreadableHighlightException::nested($this->line($at));
        }

        $closeTag = $this->balancingCloser(self::COMPONENTS, $tagEnd + 1, $this->tagEnd(...));
        if ($closeTag === null) {
            throw UnreadableHighlightException::unbalanced($this->line($at), '<x-highlight>', '</x-highlight>');
        }
        if ($this->inAttribute($at)) {
            throw UnreadableHighlightException::inAttribute($this->line($at), '<x-highlight>');
        }

        $body = substr($this->template, $tagEnd + 1, $closeTag - $tagEnd - 1);
        $end = (int) strpos($this->template, '>', $closeTag) + 1;
        if (trim($body) === '') {
            return [null, $end];
        }

        return ['<x-highlight' . rtrim($attributes) . ' :highlight-body="' . self::literal($body) . '" />', $end];
    }

    /**
     * Where the closer that balances an opener ends its body, scanning from $from:
     * each opener $pattern finds on the way opens a nested block, each closer closes
     * one. Null when no closer balances.
     *
     * @param (callable(int): ?int)|null $tagEnd for components: where a nested opener's tag
     *                                           ends, to tell a self-closing one
     */
    private function balancingCloser(string $pattern, int $from, ?callable $tagEnd): ?int
    {
        $depth = 1;
        $position = $from;
        while (preg_match($pattern, $this->template, $match, PREG_OFFSET_CAPTURE, $position) === 1) {
            [$found, $at] = $match[0];
            $position = $at + strlen($found);
            if (self::isCloser($found)) {
                if (--$depth === 0) {
                    return $at;
                }
                continue;
            }
            // In a body, only `@highlight(` opens a nested block: the bare word is far more
            // often prose or a string in the sample (`echo "@highlight directive";`).
            if ($tagEnd === null && ($this->template[$position + strspn($this->template, " \t\r\n", $position)] ?? '') !== '(') {
                continue;
            }
            $nestedEnd = $tagEnd !== null ? $tagEnd($position) : null;
            if ($nestedEnd !== null && $this->template[$nestedEnd - 1] === '/') {
                $position = $nestedEnd + 1;
                continue;
            }
            $depth++;
        }

        return null;
    }

    /** Whether a token {@see TOKENS} matched is `@endhighlight` or a closing component tag. */
    private static function isCloser(string $text): bool
    {
        return $text === '@endhighlight' || $text[1] === '/';
    }

    /**
     * Whether the opener at $at stands inside a quoted attribute value of an HTML
     * tag, looking back as far as {@see MAX_ARGUMENTS}. A tag is `<` and a letter;
     * a `>` after it ends it.
     */
    private function inAttribute(int $at): bool
    {
        $from = max(0, $at - self::MAX_ARGUMENTS);
        $before = substr($this->template, $from, $at - $from);
        $open = strrpos($before, '<');
        if ($open === false || ! ctype_alpha($before[$open + 1] ?? '') || strpos($before, '>', $open) !== false) {
            return false;
        }

        $quote = null;
        $length = strlen($before);
        for ($i = $open + 1; $i < $length; $i++) {
            $i += strcspn($before, $quote ?? '"\'', $i);
            if ($i >= $length) {
                break;
            }
            $quote = $quote === null ? $before[$i] : null;
        }

        return $quote !== null;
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

    /** The line of the template $position is on, for error messages. */
    private function line(int $position): int
    {
        return substr_count($this->template, "\n", 0, $position) + 1;
    }

    /** Where a scan that starts at $position gives up: MAX_ARGUMENTS on, or the end of the template. */
    private function limit(int $position): int
    {
        return min(strlen($this->template), $position + self::MAX_ARGUMENTS);
    }

    /**
     * The `)` that closes the `(` at $open, skipping quoted strings, comments and
     * heredocs; null when an `@endhighlight` outside them, or the limit, comes first.
     */
    private function closingParenthesis(int $open): ?int
    {
        $limit = $this->limit($open);
        $depth = 0;
        for ($i = $open; $i < $limit; $i++) {
            $i += strcspn($this->template, "()'\"@/#<", $i, $limit - $i);
            if ($i >= $limit) {
                return null;
            }
            $char = $this->template[$i];
            if ($char === '(') {
                $depth++;
                continue;
            }
            if ($char === ')') {
                if (--$depth === 0) {
                    return $i;
                }
                continue;
            }
            $skipped = match ($char) {
                '@' => substr_compare($this->template, '@endhighlight', $i, 13) === 0 ? null : $i,
                '/' => $this->commentEnd($i, $limit),
                '#' => $this->lineEnd($i, $limit),
                '<' => $this->heredocEnd($i, $limit),
                default => $this->stringEnd($i, $limit),
            };
            if ($skipped === null) {
                return null;
            }
            $i = $skipped;
        }

        return null;
    }

    /** The last byte of a `//` or `/*` comment at $at, or $at itself when it is a division. */
    private function commentEnd(int $at, int $limit): ?int
    {
        $next = $this->template[$at + 1] ?? '';
        if ($next === '/') {
            return $this->lineEnd($at, $limit);
        }
        if ($next !== '*') {
            return $at;
        }
        $end = strpos(substr($this->template, $at + 2, max(0, $limit - $at - 2)), '*/');

        return $end === false ? null : $at + 2 + $end + 1;
    }

    /** The newline that ends a `#` or `//` comment at $at, or null before the limit. */
    private function lineEnd(int $at, int $limit): ?int
    {
        $end = $at + strcspn($this->template, "\n", $at, $limit - $at);

        return $end < $limit ? $end : null;
    }

    /**
     * The last byte of the closing identifier of a heredoc or nowdoc at $at, or $at
     * itself when this `<` starts none.
     */
    private function heredocEnd(int $at, int $limit): ?int
    {
        $head = substr($this->template, $at, min(200, $limit - $at));
        if (preg_match('/\A<<<[ \t]*([\'"]?)([A-Za-z_][A-Za-z0-9_]*)\1\r?\n/', $head, $match) !== 1) {
            return $at;
        }
        $bodyStart = $at + strlen($match[0]);
        $rest = substr($this->template, $bodyStart, max(0, $limit - $bodyStart));
        if (preg_match('/^[ \t]*' . $match[2] . '(?![A-Za-z0-9_])/m', $rest, $closing, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        return $bodyStart + $closing[0][1] + strlen($closing[0][0]) - 1;
    }

    /**
     * The `>` that ends a tag whose attributes start at $position, skipping quoted
     * values; null when a `<` outside a value, or the limit, comes first.
     */
    private function tagEnd(int $position): ?int
    {
        $limit = $this->limit($position);
        for ($i = $position; $i < $limit; $i++) {
            $i += strcspn($this->template, "<>'\"", $i, $limit - $i);
            if ($i >= $limit) {
                return null;
            }
            $char = $this->template[$i];
            if ($char === '>') {
                return $i;
            }
            if ($char === '<') {
                return null;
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
