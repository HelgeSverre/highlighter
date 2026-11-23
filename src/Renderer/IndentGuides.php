<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

/**
 * Indent guides: {@see SpanRenderer} wraps the leading whitespace of each line in one
 * indent element, and the stylesheet draws a guide at every multiple of the indent
 * unit inside it. The unit is a custom property on the block, so the markup does not
 * depend on it: {@see unit()} detects it from the source for
 * {@see \HelgeSverre\Highlighter\Highlighter::block()} to set.
 *
 * Only whitespace becomes the indent element, and it keeps its text, so the text
 * content of the code stays the source.
 */
final class IndentGuides
{
    /** Indent steps wider than this are alignment, not an indent level. */
    private const int MAX_UNIT = 8;

    private const int DEFAULT_UNIT = 4;

    public readonly string $tag;

    /** Whether the current line has shown nothing but whitespace yet. */
    private bool $lineStart = true;

    public function __construct(string $classPrefix = 'hl-')
    {
        $this->tag = '<span class="' . $classPrefix . 'indent">';
    }

    /** Start a line. */
    public function reset(): void
    {
        $this->lineStart = true;
    }

    /**
     * How many leading bytes of a segment of the current line belong to its indent:
     * its leading spaces and tabs while the line has shown only whitespace, else 0.
     */
    public function split(string $segment): int
    {
        if (! $this->lineStart) {
            return 0;
        }
        $length = strspn($segment, " \t");
        if ($length < strlen($segment)) {
            $this->lineStart = false;
        }

        return $length;
    }

    /**
     * The indent unit of some source code, as the value for the `--{prefix}indent-unit`
     * custom property: a number of columns, or the scroll area's tab size when most
     * indented lines start with a tab.
     *
     * For space indentation the unit is the most frequent step by which one line is
     * indented deeper than the line before, the way editors guess it; ties go to the
     * smaller step. Blank lines and the `*` lines inside block comments are skipped,
     * since their indent is alignment. Code with no indented line gets 4.
     */
    public static function unit(string $code, string $classPrefix = 'hl-'): string
    {
        /** @var array<int, int> $steps step => how often */
        $steps = [];
        $tabLines = 0;
        $spaceLines = 0;
        $previous = 0;
        foreach (explode("\n", $code) as $line) {
            $length = strspn($line, " \t");
            if ($length === strlen($line) || $line[$length] === '*' || $line[$length] === "\r") {
                continue;
            }
            if ($length > 0 && $line[0] === "\t") {
                $tabLines++;
                $previous = -1;

                continue;
            }
            if ($length > 0) {
                $spaceLines++;
            }
            $step = $length - $previous;
            if ($previous >= 0 && $step > 0 && $step <= self::MAX_UNIT) {
                $steps[$step] = ($steps[$step] ?? 0) + 1;
            }
            $previous = $length;
        }

        if ($tabLines > $spaceLines) {
            return "var(--{$classPrefix}scroll-tab-size)";
        }
        if ($steps === []) {
            return (string) self::DEFAULT_UNIT;
        }
        ksort($steps);

        return (string) array_search(max($steps), $steps, true);
    }
}
