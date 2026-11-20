<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

use HelgeSverre\Highlighter\Exception\InvalidRenderOptionsException;

/**
 * Per-render presentation options for line-aware renderers (e.g. {@see SpanRenderer}).
 * Passing this to a renderer switches it into line mode: each source line is wrapped
 * so it can carry a gutter number and decoration classes.
 *
 * Line numbers are 1-based and counted from {@see $firstLine}. Diff and focus are
 * expressed as plain line-number lists — the renderer turns them into CSS classes,
 * so the engine and grammars never learn about presentation. The matching CSS is
 * part of {@see \HelgeSverre\Highlighter\Theme\Theme::$css}.
 */
final readonly class RenderOptions
{
    /** @var array<int, true> */
    private array $highlight;

    /** @var array<int, true> */
    private array $add;

    /** @var array<int, true> */
    private array $remove;

    /** @var array<int, true> */
    private array $focus;

    /**
     * @param iterable<int|string> $highlight lines to emphasize
     * @param iterable<int|string> $add       lines marked as additions (diff +)
     * @param iterable<int|string> $remove    lines marked as removals (diff -)
     * @param iterable<int|string> $focus     lines to keep sharp; all others are dimmed
     */
    public function __construct(
        public bool $lineNumbers = false,
        public int $firstLine = 1,
        iterable $highlight = [],
        iterable $add = [],
        iterable $remove = [],
        iterable $focus = [],
    ) {
        if ($firstLine < 1) {
            throw InvalidRenderOptionsException::firstLine($firstLine);
        }
        $this->highlight = self::set('highlight', $highlight);
        $this->add = self::set('add', $add);
        $this->remove = self::set('remove', $remove);
        $this->focus = self::set('focus', $focus);
    }

    /** The full `class` attribute value for a given line number. */
    public function lineClasses(int $line, string $prefix = 'hl-'): string
    {
        $classes = $prefix . 'line';
        if (array_key_exists($line, $this->highlight)) {
            $classes .= ' ' . $prefix . 'highlight';
        }
        if (array_key_exists($line, $this->add)) {
            $classes .= ' ' . $prefix . 'add';
        }
        if (array_key_exists($line, $this->remove)) {
            $classes .= ' ' . $prefix . 'del';
        }
        if ($this->focus !== []) {
            // The renderer knows every line, so non-focused lines are dimmed directly —
            // no wrapping container class needed.
            $classes .= ' ' . $prefix . (array_key_exists($line, $this->focus) ? 'focus' : 'dim');
        }

        return $classes;
    }

    /**
     * Line numbers as a lookup set. Numeric strings are accepted so values taken
     * from a query string or an attribute work without casting.
     *
     * @param iterable<int|string> $lines
     * @return array<int, true>
     */
    private static function set(string $option, iterable $lines): array
    {
        $set = [];
        foreach ($lines as $line) {
            $number = match (true) {
                is_int($line) => $line,
                is_string($line) && $line !== '' && strspn($line, '0123456789') === strlen($line) => (int) $line,
                default => 0,
            };
            if ($number < 1) {
                throw InvalidRenderOptionsException::lineNumber($option, $line);
            }
            $set[$number] = true;
        }

        return $set;
    }
}
