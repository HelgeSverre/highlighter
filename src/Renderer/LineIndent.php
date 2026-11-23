<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

/**
 * Measures the leading whitespace of each line in wrap mode, so wrapped rows hang
 * from the line's own indent rather than from the edge of the code.
 *
 * @internal
 */
final class LineIndent
{
    private int $spaces = 0;

    private int $tabs = 0;

    /** Whether the current line has shown text, which ends its indent. */
    private bool $ended = false;

    public function __construct(
        private readonly string $classPrefix,
    ) {}

    /** Add the leading whitespace of a segment of the current line. */
    public function measure(string $segment): void
    {
        if ($this->ended) {
            return;
        }
        $length = strspn($segment, " \t");
        if ($length > 0) {
            $tabs = substr_count($segment, "\t", 0, $length);
            $this->tabs += $tabs;
            $this->spaces += $length - $tabs;
        }
        if ($length < strlen($segment)) {
            $this->ended = true;
        }
    }

    /**
     * The current line's indent as a `style` attribute, and start the next line. The
     * width is in `ch`, with tabs as wide as the scroll area's tab size. A line that
     * is blank or not indented needs none.
     *
     * Wrap mode pulls the first row back with a negative text-indent, which moves
     * the tab stops with it. For a line indented with tabs only, the indent is set
     * so indent plus hanging indent is one tab more than the line's tabs: the stops
     * stay where they are, and wrapped rows hang exactly one tab deeper.
     */
    public function take(): string
    {
        $spaces = $this->spaces;
        $tabs = $this->tabs;
        $ended = $this->ended;
        $this->reset();
        if (! $ended || ($spaces + $tabs) === 0) {
            return '';
        }
        $p = $this->classPrefix;
        $width = match (true) {
            $tabs === 0 => "{$spaces}ch",
            $spaces === 0 => 'calc(' . ($tabs + 1) . "ch*var(--{$p}scroll-tab-size) - var(--{$p}hanging-indent))",
            default => "calc({$spaces}ch + {$tabs}ch*var(--{$p}scroll-tab-size))",
        };

        return ' style="--' . $p . 'line-indent:' . $width . '"';
    }

    public function reset(): void
    {
        $this->spaces = 0;
        $this->tabs = 0;
        $this->ended = false;
    }
}
