<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

use HelgeSverre\Highlighter\TokenKind;

/**
 * The line-mode half of {@see SpanRenderer}: it takes the inner HTML of each finished
 * line and wraps it in the line element, with its line-state classes, line anchor
 * and line number, folding collapsible ranges into `<details>`. The names follow `docs/block-anatomy.md`.
 *
 * @internal
 */
final class LineBuffer
{
    /** @var array<int, int> first line => last line of each collapsible range */
    private readonly array $collapse;

    /** Finished lines. */
    private string $buffer = '';

    /** The number of the next line. */
    private int $line;

    /** Last line of the collapsible range being filled, or 0 outside one. */
    private int $rangeEnd = 0;

    /** Lines of the open collapsible range, and how many. */
    private string $range = '';

    private int $rangeLines = 0;

    /** The kind of the current line's first run, which gives the line its state; set by the renderer, null before that run. */
    public ?TokenKind $firstKind = null;

    /** Whether the renderer has an inline change open on the current line. */
    public bool $inChange = false;

    public function __construct(
        private readonly RenderOptions $options,
        private readonly string $classPrefix,
    ) {
        $this->line = $options->firstLine;
        $this->collapse = $options->collapsedRanges();
    }

    public function reset(): void
    {
        $this->buffer = '';
        $this->line = $this->options->firstLine;
        $this->rangeEnd = 0;
        $this->range = '';
        $this->rangeLines = 0;
        $this->firstKind = null;
        $this->inChange = false;
    }

    /**
     * Finish the current line, given its inner HTML and any extra attributes.
     *
     * The kind of the line's first run can give it a state of its own, which joins
     * the states the options give it and comes first: an `inserted` run makes an
     * added line, `deleted` a removed line, `diff-header` a file header line and
     * `diff-range` a hunk header line. That is how a diff marks its own lines.
     *
     * Lines are inline and separated by real newlines: blank lines keep their height,
     * copied text keeps its line breaks, and no per-line box is laid out.
     */
    public function close(string $html, string $attributes = ''): void
    {
        $options = $this->options;
        $p = $this->classPrefix;
        $classes = $options->lineClasses($this->line, $p);
        $state = match ($this->firstKind) {
            TokenKind::Inserted => 'added',
            TokenKind::Deleted => 'removed',
            TokenKind::DiffHeader => 'file-header',
            TokenKind::DiffRange => 'hunk-header',
            default => '',
        };
        $this->firstKind = null;
        if ($state !== '' && ! str_contains($classes . ' ', ' ' . $p . $state . ' ')) {
            $classes = $p . 'line ' . $p . $state . substr($classes, strlen($p) + 4);
        }
        $line =
            '<span class="'
            . $classes
            . '"'
            . ($options->lineAnchors !== null ? ' id="' . $options->lineAnchors . $this->line . '"' : '')
            . ($options->lineNumbers ? ' data-line="' . $this->line . '"' : '')
            . $attributes
            . '>'
            . $html
            . '</span>';
        $separator = $this->line !== $options->firstLine ? "\n" : '';

        if ($this->collapse !== []) {
            if ($this->rangeEnd !== 0 && $this->line > $this->rangeEnd) {
                // The newline that ends a range's last line goes inside the <details>:
                // a newline just after a block box would render as an empty line.
                $this->closeRange("\n");
                $separator = '';
            }
            if ($this->rangeEnd === 0 && array_key_exists($this->line, $this->collapse)) {
                $this->buffer .= $separator;
                $separator = '';
                $this->rangeEnd = $this->collapse[$this->line];
            }
        }
        if ($this->rangeEnd !== 0) {
            $this->range .= $separator . $line;
            $this->rangeLines++;
        } else {
            $this->buffer .= $separator . $line;
        }
        $this->line++;
    }

    /** The finished lines; the buffer is reset for the next document. */
    public function finish(): string
    {
        if ($this->rangeEnd !== 0) {
            $this->closeRange(''); // the input ended inside a collapsible range
        }
        $out = $this->buffer;
        $this->reset();

        return $out;
    }

    /**
     * Emit the open collapsible range. Its line count is known only now, since the
     * input may end before the range does.
     */
    private function closeRange(string $trailingNewline): void
    {
        $p = $this->classPrefix;
        $this->buffer .=
            '<details class="'
            . $p
            . 'collapsible"><summary class="'
            . $p
            . 'collapsible-summary" data-line-count="'
            . $this->rangeLines
            . '"></summary>'
            . $this->range
            . $trailingNewline
            . '</details>';
        $this->rangeEnd = 0;
        $this->range = '';
        $this->rangeLines = 0;
    }
}
