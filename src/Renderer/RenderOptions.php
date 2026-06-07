<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

/**
 * Per-render presentation options for line-aware renderers (e.g. {@see SpanRenderer}).
 * Passing this to a renderer switches it into line mode: each source line is wrapped
 * so it can carry a gutter number and decoration classes.
 *
 * Line numbers are 1-based and counted from {@see $firstLine}. Diff and focus are
 * expressed as plain line-number lists — the renderer turns them into CSS classes,
 * so the engine and grammars never learn about presentation.
 */
final readonly class RenderOptions
{
    /**
     * @param list<int> $highlight lines to emphasize
     * @param list<int> $add       lines marked as additions (diff +)
     * @param list<int> $remove    lines marked as removals (diff -)
     * @param list<int> $focus     lines to keep sharp; all others are dimmed
     */
    public function __construct(
        public bool $lineNumbers = false,
        public int $firstLine = 1,
        public array $highlight = [],
        public array $add = [],
        public array $remove = [],
        public array $focus = [],
    ) {}

    /** The full `class` attribute value for a given 1-based line number. */
    public function lineClasses(int $line, string $prefix = 'hl-'): string
    {
        $classes = [$prefix . 'line'];
        if (in_array($line, $this->highlight, true)) {
            $classes[] = $prefix . 'highlight';
        }
        if (in_array($line, $this->add, true)) {
            $classes[] = $prefix . 'add';
        }
        if (in_array($line, $this->remove, true)) {
            $classes[] = $prefix . 'del';
        }
        if ($this->focus !== []) {
            // The renderer knows every line, so non-focused lines are dimmed directly —
            // no wrapping container class needed.
            $classes[] = in_array($line, $this->focus, true) ? $prefix . 'focus' : $prefix . 'dim';
        }

        return implode(' ', $classes);
    }

    /**
     * Structural CSS for line features (block lines, gutter numbers, highlight/diff
     * tints, dim). Theme-agnostic — tints use neutral translucent colors that read on
     * any background. Pair it with the token stylesheet from {@see \HelgeSverre\Highlighter\Theme\Theme::$css}.
     */
    public static function css(string $prefix = 'hl-'): string
    {
        return <<<CSS
            .{$prefix}line {
                display: flex;
                align-items: flex-start;
                padding: 0 .35em;
            }
            .{$prefix}line > .{$prefix}content {
                display: block;
                flex: 1 1 auto;
                min-width: 0;
                white-space: inherit;
            }
            .{$prefix}line[data-line]::before {
                content: attr(data-line);
                display: inline-block;
                flex: 0 0 2.5em;
                width: 2.5em;
                margin-right: 1em;
                text-align: right;
                opacity: .4;
                user-select: none;
                -webkit-user-select: none;
                line-height: inherit;
            }
            .{$prefix}highlight { background: rgba(127, 127, 127, .18); }
            .{$prefix}add { background: rgba(46, 160, 67, .18); }
            .{$prefix}del { background: rgba(248, 81, 73, .18); }
            .{$prefix}dim { opacity: .45; }
            CSS;
    }
}
