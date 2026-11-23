<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Cli;

use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Support\Source;

/**
 * The block flags of the command line. The line flags (numbers, the first number,
 * and the lines to highlight, mark as added or removed, or keep in focus) reach
 * HTML and images as {@see RenderOptions}; the ANSI renderer has no line mode, so
 * they are drawn here as a gutter in front of each line of its output. The other
 * flags (wrap, bracket pairs, indent guides, tab size, diff stats) exist only in
 * HTML, apart from the tab size, which images take as their tab width.
 *
 * Line numbers in every list are the displayed ones, counted from $firstLine, the
 * same as {@see RenderOptions}.
 *
 * @internal
 */
final readonly class BlockOptions
{
    private const string RESET = "\e[0m";

    public function __construct(
        public bool $lineNumbers,
        public int $firstLine,
        public LineRanges $highlight,
        public LineRanges $add,
        public LineRanges $remove,
        public LineRanges $focus,
        public bool $wrap = false,
        public bool $bracketPairs = false,
        public bool $indentGuides = false,
        public ?int $tabSize = null,
        public bool $diffStats = false,
    ) {}

    /** Whether any line flag is given, so output stays byte-identical without them. */
    public function hasLineFlags(): bool
    {
        return $this->lineNumbers || $this->hasMarkers() || ! $this->focus->isEmpty();
    }

    /** Whether any flag changes an HTML block, so a plain block stays in flat mode without them. */
    public function active(): bool
    {
        return $this->hasLineFlags() || $this->wrap || $this->bracketPairs || $this->indentGuides || $this->tabSize !== null || $this->diffStats;
    }

    /**
     * The options for the span and image renderers, with every list clamped to the
     * lines $code has. $title and $fileName fill the block header.
     */
    public function forSource(string $code, ?string $title = null, ?string $fileName = null): RenderOptions
    {
        $last = $this->firstLine + substr_count(Source::normalize($code), "\n");

        return new RenderOptions(
            lineNumbers: $this->lineNumbers,
            firstLine: $this->firstLine,
            highlight: $this->highlight->within($this->firstLine, $last),
            add: $this->add->within($this->firstLine, $last),
            remove: $this->remove->within($this->firstLine, $last),
            focus: $this->focus->within($this->firstLine, $last),
            wrap: $this->wrap,
            title: $title,
            fileName: $fileName,
            bracketPairs: $this->bracketPairs,
            indentGuides: $this->indentGuides,
            tabSize: $this->tabSize,
            diffStats: $this->diffStats,
        );
    }

    /**
     * Put a gutter in front of each line of ANSI output: a marker column (`>` highlighted,
     * `+` added, `-` removed) when any line is marked, then the line number. With color,
     * the gutter is tinted and lines outside the focus are dimmed.
     *
     * This relies on {@see \HelgeSverre\Highlighter\Renderer\AnsiRenderer} closing every
     * color before a newline, so each line can be decorated on its own.
     */
    public function decorateAnsi(string $ansi, bool $color): string
    {
        $markers = $this->hasMarkers();
        $dimming = $color && ! $this->focus->isEmpty();
        if (! $this->lineNumbers && ! $markers && ! $dimming) {
            return $ansi;
        }

        $lines = explode("\n", $ansi);
        $width = strlen((string) ($this->firstLine + count($lines) - 1));
        foreach ($lines as $index => $line) {
            $number = $this->firstLine + $index;
            [$marker, $sgr] = match (true) {
                $this->remove->contains($number) => ['-', '31'],
                $this->add->contains($number) => ['+', '32'],
                $this->highlight->contains($number) => ['>', '1'],
                default => [' ', '2'],
            };
            $gutter = ($markers ? $marker . ' ' : '') . ($this->lineNumbers ? str_pad((string) $number, $width, ' ', STR_PAD_LEFT) . " \u{2502} " : '');
            if ($dimming && ! $this->focus->contains($number)) {
                // A reset inside the line would end the dimming, so each one dims again.
                $line = "\e[2m" . str_replace(self::RESET, "\e[0;2m", $line) . self::RESET;
            }
            $lines[$index] = ($color && $gutter !== '' ? "\e[{$sgr}m{$gutter}" . self::RESET : $gutter) . $line;
        }

        return implode("\n", $lines);
    }

    private function hasMarkers(): bool
    {
        return ! $this->highlight->isEmpty() || ! $this->add->isEmpty() || ! $this->remove->isEmpty();
    }
}
