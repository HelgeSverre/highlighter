<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

use HelgeSverre\Highlighter\Exception\InvalidRenderOptionsException;

/**
 * Per-render presentation options for {@see SpanRenderer} and
 * {@see \HelgeSverre\Highlighter\Highlighter::block()}. The names follow
 * `docs/block-anatomy.md`, which defines every part of a rendered block.
 *
 * Passing any options switches the renderer into line mode: each source line is
 * wrapped so it can carry a line number, an anchor and line-state classes. The line
 * options are plain line-number lists that the renderer turns into classes, so the
 * engine and grammars never learn about presentation. The header options (title,
 * file name, diff stats, language badge, copy button) are rendered by `block()` only; a renderer
 * on its own ignores them.
 *
 * Line numbers are 1-based and counted from {@see $firstLine}. The matching CSS is
 * part of {@see \HelgeSverre\Highlighter\Theme\Theme::$css}.
 */
final readonly class RenderOptions
{
    /** The number of bracket depth colours every stylesheet declares, as many as editors offer, and so the most levels. */
    public const int MAX_BRACKET_LEVELS = 6;

    /** The widest tab size accepted, in columns. */
    public const int MAX_TAB_SIZE = 16;

    /** Pattern every line-anchor id prefix must match (safe as an HTML id and URL fragment). */
    public const string LINE_ANCHOR_PATTERN = '/^[A-Za-z_][A-Za-z0-9_:.-]*$/D';

    /** @var array<int, true> */
    private array $highlight;

    /** @var array<int, true> */
    private array $add;

    /** @var array<int, true> */
    private array $remove;

    /** @var array<int, true> */
    private array $focus;

    /** @var array<int, int> first line => last line of each collapsible range, in line order */
    private array $collapse;

    /**
     * @param iterable<int|string>                           $highlight     lines to highlight
     * @param iterable<int|string>                           $add           lines a diff adds
     * @param iterable<int|string>                           $remove        lines a diff removes
     * @param iterable<int|string>                           $focus         lines to focus; all others are dimmed
     * @param iterable<string|array{0: int|string, 1: int|string}> $collapse ranges to fold, as `[from, to]` or `'from-to'`, both ends included
     * @param string|null                                    $lineAnchors   id prefix for a line anchor on every line (`'L'` gives `id="L1"`, …)
     * @param bool                                           $wrap          wrap long lines with a hanging indent instead of scrolling
     * @param string|null                                    $title         header title
     * @param string|null                                    $fileName      header file name
     * @param bool|string                                    $languageBadge true for a badge with the language id, or the badge text
     * @param bool                                           $copyButton    a copy button in the header toolbar, hidden until a script wires it up
     * @param string                                         $copyLabel     the copy button's text
     * @param bool                                           $bracketPairs  colour (), [] and {} punctuation by nesting depth
     * @param int                                            $bracketLevels how many depth colours bracket pairs cycle through, 1 to 6
     * @param bool                                           $indentGuides  wrap each line's leading whitespace so CSS draws a guide per indent level
     * @param int|null                                       $tabSize       columns per tab, 1 to 16; null keeps the stylesheet's tab size
     * @param bool                                           $diffStats     the number of added and removed lines in the header
     */
    public function __construct(
        public bool $lineNumbers = false,
        public int $firstLine = 1,
        iterable $highlight = [],
        iterable $add = [],
        iterable $remove = [],
        iterable $focus = [],
        iterable $collapse = [],
        public ?string $lineAnchors = null,
        public bool $wrap = false,
        public ?string $title = null,
        public ?string $fileName = null,
        public bool|string $languageBadge = false,
        public bool $copyButton = false,
        public string $copyLabel = 'Copy',
        public bool $bracketPairs = false,
        public int $bracketLevels = 3,
        public bool $indentGuides = false,
        public ?int $tabSize = null,
        public bool $diffStats = false,
    ) {
        if ($firstLine < 1) {
            throw InvalidRenderOptionsException::firstLine($firstLine);
        }
        if ($bracketLevels < 1 || $bracketLevels > self::MAX_BRACKET_LEVELS) {
            throw new InvalidRenderOptionsException('bracketLevels must be 1 to ' . self::MAX_BRACKET_LEVELS . ", got {$bracketLevels}.");
        }
        if ($tabSize !== null && ($tabSize < 1 || $tabSize > self::MAX_TAB_SIZE)) {
            throw new InvalidRenderOptionsException('tabSize must be 1 to ' . self::MAX_TAB_SIZE . ", got {$tabSize}.");
        }
        // The prefix becomes part of an id and of a URL fragment, so it is kept to
        // characters that need no escaping in either, and never starts with a digit.
        if ($lineAnchors !== null && preg_match(self::LINE_ANCHOR_PATTERN, $lineAnchors) !== 1) {
            throw new InvalidRenderOptionsException(
                'lineAnchors takes an id prefix (a letter or underscore, then letters, digits, _ : . -), got ' . var_export($lineAnchors, true) . '.',
            );
        }
        $this->highlight = self::set('highlight', $highlight);
        $this->add = self::set('add', $add);
        $this->remove = self::set('remove', $remove);
        $this->focus = self::set('focus', $focus);
        $this->collapse = self::ranges($collapse);
    }

    /** The full `class` attribute value for a given line number. */
    public function lineClasses(int $line, string $prefix = 'hl-'): string
    {
        $classes = $prefix . 'line';
        if ($this->isHighlighted($line)) {
            $classes .= ' ' . $prefix . 'highlighted';
        }
        if ($this->isAdded($line)) {
            $classes .= ' ' . $prefix . 'added';
        }
        if ($this->isRemoved($line)) {
            $classes .= ' ' . $prefix . 'removed';
        }
        if ($this->hasFocus()) {
            // The renderer knows every line, so unfocused lines are dimmed directly:
            // no class on a container is needed.
            $classes .= ' ' . $prefix . ($this->isFocused($line) ? 'focused' : 'dimmed');
        }

        return $classes;
    }

    /** Whether $line, counted from {@see $firstLine}, is a highlighted line. */
    public function isHighlighted(int $line): bool
    {
        return array_key_exists($line, $this->highlight);
    }

    /** Whether $line is an added line through `add`. A diff's own added lines are found by the renderer, not here. */
    public function isAdded(int $line): bool
    {
        return array_key_exists($line, $this->add);
    }

    /** Whether $line is a removed line through `remove`. A diff's own removed lines are found by the renderer, not here. */
    public function isRemoved(int $line): bool
    {
        return array_key_exists($line, $this->remove);
    }

    /** Whether any line is focused, which dims every line that is not. */
    public function hasFocus(): bool
    {
        return $this->focus !== [];
    }

    /** Whether $line is a focused line. */
    public function isFocused(int $line): bool
    {
        return array_key_exists($line, $this->focus);
    }

    /** Whether $line is a dimmed line: some line is focused and this one is not. */
    public function isDimmed(int $line): bool
    {
        return $this->hasFocus() && ! $this->isFocused($line);
    }

    /**
     * The collapsible ranges, as first line => last line, in line order.
     *
     * @return array<int, int>
     */
    public function collapsedRanges(): array
    {
        return $this->collapse;
    }

    /**
     * Whether `block()` may render a header: any of title, file name, diff stats,
     * language badge or copy button. Text that is empty or only whitespace is not
     * set. Diff stats show only when the block has added or removed lines, so a
     * header of diff stats alone may still come out empty, and then is left out.
     */
    public function hasHeader(): bool
    {
        $set = static fn (?string $text): bool => $text !== null && trim($text) !== '';

        return (
            $set($this->title)
            || $set($this->fileName)
            || $this->diffStats
            || $this->languageBadge === true
            || is_string($this->languageBadge) && $set($this->languageBadge)
            || $this->copyButton
        );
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
            $set[self::lineNumber($option, $line)] = true;
        }

        return $set;
    }

    /**
     * @param iterable<mixed> $ranges
     * @return array<int, int>
     */
    private static function ranges(iterable $ranges): array
    {
        $byStart = [];
        foreach ($ranges as $range) {
            $ends = match (true) {
                is_string($range) && substr_count($range, '-') === 1 => explode('-', $range),
                is_array($range) && array_is_list($range) && count($range) === 2 => $range,
                default => throw new InvalidRenderOptionsException(
                    "'collapse' takes ranges as [from, to] or 'from-to', got " . get_debug_type($range) . (is_scalar($range) ? ' ' . var_export($range, true) : '') . '.',
                ),
            };
            $from = self::lineNumber('collapse', $ends[0]);
            $to = self::lineNumber('collapse', $ends[1]);
            if ($from > $to) {
                throw new InvalidRenderOptionsException("'collapse' ranges run forwards, got {$from}-{$to}.");
            }
            if (array_key_exists($from, $byStart)) {
                throw new InvalidRenderOptionsException("'collapse' ranges must not overlap, got two starting at {$from}.");
            }
            $byStart[$from] = $to;
        }
        ksort($byStart);

        $previousEnd = 0;
        foreach ($byStart as $from => $to) {
            if ($from <= $previousEnd) {
                throw new InvalidRenderOptionsException("'collapse' ranges must not overlap, got one starting at {$from} inside one ending at {$previousEnd}.");
            }
            $previousEnd = $to;
        }

        return $byStart;
    }

    private static function lineNumber(string $option, mixed $line): int
    {
        $number = match (true) {
            is_int($line) => $line,
            is_string($line) && $line !== '' && strspn($line, '0123456789') === strlen($line) => (int) $line,
            default => 0,
        };
        if ($number < 1) {
            throw InvalidRenderOptionsException::lineNumber($option, $line);
        }

        return $number;
    }
}
