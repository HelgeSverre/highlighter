<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

use HelgeSverre\Highlighter\TokenKind;

/**
 * Lays token runs out on a grid of monospace character cells, the shared front half
 * of the image renderers. It knows nothing about fonts: it assumes every glyph
 * advances by one cell, except wide characters (East Asian Wide/Fullwidth, most
 * emoji: two cells) and zero-width ones (combining marks, format characters, the
 * character after a zero-width joiner: no cell of their own).
 *
 * The output is a list of lines, each a list of segments. A segment is a stretch of
 * one kind that starts at a known column. A wide character always gets a segment to
 * itself, and text after a tab starts a new one, so a renderer that positions every
 * segment explicitly stays on the grid even when the font's wide glyphs or tab
 * handling disagree with the assumption.
 *
 * Text is made safe for any target here, once: invalid UTF-8 becomes U+FFFD, C0
 * controls and DEL become their visible control pictures (ESC is shown as U+241B),
 * C1 controls, noncharacters and bidirectional overrides or isolates become U+FFFD
 * (so the picture shows the bytes in the order they are stored), and carriage
 * returns are dropped.
 *
 * @internal
 *
 * @phpstan-type Segment array{kind: TokenKind, text: string, column: int, width: int, wide: bool}
 */
final class CellGrid
{
    /** Printable ASCII: the bytes that need no per-character work. */
    private const string PRINTABLE = " !\"#$%&'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~";

    /** @var list<list<Segment>> */
    private array $lines = [];

    /** @var list<Segment> */
    private array $line = [];

    private int $column = 0;

    private int $columns = 0;

    /** The next code point joins the previous cluster (it follows a zero-width joiner). */
    private bool $joined = false;

    public function __construct(
        private readonly int $tabWidth = 4,
    ) {}

    public function reset(): void
    {
        $this->lines = [];
        $this->line = [];
        $this->column = 0;
        $this->columns = 0;
        $this->joined = false;
    }

    public function write(TokenKind $kind, string $text): void
    {
        if ($text === '') {
            return;
        }
        if (str_contains($text, "\r")) {
            $text = str_replace("\r", '', $text);
        }
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = self::scrub($text);
        }

        $pieces = explode("\n", $text);
        $last = count($pieces) - 1;
        foreach ($pieces as $index => $piece) {
            if ($piece !== '') {
                $this->place($kind, $piece);
            }
            if ($index !== $last) {
                $this->endLine();
            }
        }
    }

    /**
     * The laid-out lines. A trailing newline does not produce an empty last line,
     * matching {@see SpanRenderer}; empty input is one empty line.
     *
     * @return list<list<Segment>>
     */
    public function lines(): array
    {
        $lines = $this->lines;
        if ($this->line !== [] || $lines === []) {
            $lines[] = self::filled($this->line);
        }

        return $lines;
    }

    /** The width of the widest line, in cells. */
    public function columns(): int
    {
        return max($this->columns, $this->column);
    }

    /**
     * Split a segment's text into clusters, each a character with the zero-width
     * characters that follow it, and the cells it takes. Only a segment that starts
     * with a zero-width character has a cluster of width 0, its first.
     *
     * @return list<array{string, int}>
     */
    public static function clusters(string $text): array
    {
        if (strspn($text, self::PRINTABLE) === strlen($text)) {
            return array_map(static fn (string $char): array => [$char, 1], str_split($text));
        }
        /** @var list<array{string, int}> $clusters */
        $clusters = [];
        $joined = false;
        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            $width = $joined ? 0 : self::width($char);
            $joined = $char === "\u{200D}";
            $last = array_key_last($clusters);
            if ($width === 0 && $last !== null) {
                $clusters[$last] = [$clusters[$last][0] . $char, $clusters[$last][1]];

                continue;
            }
            $clusters[] = [$char, $width];
        }

        return $clusters;
    }

    /** Make caller-supplied text (a window title) safe the same way as code. */
    public static function clean(string $text): string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = self::scrub($text);
        }
        if (strspn($text, self::PRINTABLE) === strlen($text)) {
            return $text;
        }
        $out = '';
        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            $out .= self::visible($char === "\t" || $char === "\n" || $char === "\r" ? ' ' : $char);
        }

        return $out;
    }

    /**
     * Shared canvas, gutter and title-bar geometry for the image renderers.
     *
     * @return array{
     *     fontSize: float,
     *     cell: float,
     *     lineHeight: float,
     *     padding: float,
     *     firstLine: int,
     *     numbered: bool,
     *     gutterColumns: int,
     *     codeX: float,
     *     top: float,
     *     width: int,
     *     height: int,
     *     cornerRadius: float,
     *     titleBarCentre: float,
     *     dotRadius: float,
     *     dotCenters: list<float>,
     *     title: string,
     * }
     */
    public static function layout(int $lineCount, int $columns, ImageOptions $image, ?RenderOptions $options, float $defaultCharWidth, float $scale = 1.0): array
    {
        $fontSize = $image->fontSize * $scale;
        $cell = ($image->charWidth ?? $defaultCharWidth) * $fontSize;
        $lineHeight = $image->lineHeight * $fontSize;
        $padding = $image->padding * $scale;
        $firstLine = $options !== null ? $options->firstLine : 1;
        $numbered = $options !== null && $options->lineNumbers;

        $gutterColumns = $numbered ? strlen((string) ($firstLine + $lineCount - 1)) : 0;
        $codeX = $padding + ($numbered ? ($gutterColumns + 2) * $cell : 0.0);
        $titleBarHeight = $image->titleBarHeight() * $scale;
        $top = $image->windowTitle !== null ? $titleBarHeight : $padding;
        $width = (int) ceil($codeX + ($columns * $cell) + $padding);
        $height = (int) ceil($top + ($lineCount * $lineHeight) + $padding);

        $unit = $fontSize / 7;
        $dotCenters = [];
        for ($index = 0; $index < count(ImagePalette::DOTS); $index++) {
            $dotCenters[] = $padding + (3 * $unit) + ($index * 10 * $unit);
        }

        return [
            'fontSize' => $fontSize,
            'cell' => $cell,
            'lineHeight' => $lineHeight,
            'padding' => $padding,
            'firstLine' => $firstLine,
            'numbered' => $numbered,
            'gutterColumns' => $gutterColumns,
            'codeX' => $codeX,
            'top' => $top,
            'width' => $width,
            'height' => $height,
            'cornerRadius' => $image->cornerRadius() * $scale,
            'titleBarCentre' => $titleBarHeight / 2,
            'dotRadius' => 3 * $unit,
            'dotCenters' => $dotCenters,
            'title' => $image->windowTitle !== null ? self::clean($image->windowTitle) : '',
        ];
    }

    /** Lay one newline-free piece of text out from the current column. */
    private function place(TokenKind $kind, string $piece): void
    {
        if (strspn($piece, self::PRINTABLE) === strlen($piece)) {
            $this->joined = false;
            $this->append($kind, $piece, strlen($piece));

            return;
        }

        foreach (mb_str_split($piece, 1, 'UTF-8') as $char) {
            if ($char === "\t") {
                $this->joined = false;
                $this->column += $this->tabWidth - ($this->column % $this->tabWidth);
                // Close the open segment: what follows must be positioned on its own.
                $this->line[] = ['kind' => $kind, 'text' => '', 'column' => $this->column, 'width' => 0, 'wide' => false];

                continue;
            }

            $char = self::visible($char);
            $width = $this->joined ? 0 : self::width($char);
            $this->joined = $char === "\u{200D}";

            if ($width === 2) {
                $this->line[] = ['kind' => $kind, 'text' => $char, 'column' => $this->column, 'width' => 2, 'wide' => true];
                $this->column += 2;

                continue;
            }
            if ($width === 0) {
                $this->attach($kind, $char);

                continue;
            }
            $this->append($kind, $char, 1);
        }
    }

    /** Append narrow text, extending the open segment when it can be. */
    private function append(TokenKind $kind, string $text, int $width): void
    {
        $last = array_key_last($this->line);
        if ($last !== null) {
            $segment = $this->line[$last];
            if ($segment['kind'] === $kind && ! $segment['wide'] && ($segment['column'] + $segment['width']) === $this->column) {
                $this->line[$last]['text'] .= $text;
                $this->line[$last]['width'] += $width;
                $this->column += $width;

                return;
            }
        }
        $this->line[] = ['kind' => $kind, 'text' => $text, 'column' => $this->column, 'width' => $width, 'wide' => false];
        $this->column += $width;
    }

    /** A zero-width character joins whatever cell it follows, wide or not. */
    private function attach(TokenKind $kind, string $char): void
    {
        $last = array_key_last($this->line);
        if ($last !== null && ($this->line[$last]['column'] + $this->line[$last]['width']) === $this->column && $this->line[$last]['text'] !== '') {
            $this->line[$last]['text'] .= $char;

            return;
        }
        $this->line[] = ['kind' => $kind, 'text' => $char, 'column' => $this->column, 'width' => 0, 'wide' => false];
    }

    private function endLine(): void
    {
        $this->columns = max($this->columns, $this->column);
        $this->lines[] = self::filled($this->line);
        $this->line = [];
        $this->column = 0;
        $this->joined = false;
    }

    /**
     * The segments that carry text (a tab leaves an empty one to break the run).
     *
     * @param list<Segment> $line
     * @return list<Segment>
     */
    private static function filled(array $line): array
    {
        return array_values(array_filter($line, static fn (array $segment): bool => $segment['text'] !== ''));
    }

    /** Cells a single code point takes: 0, 1 or 2. */
    private static function width(string $char): int
    {
        if (strlen($char) === 1) {
            return 1;
        }
        // Hangul medial vowels and final consonants combine with the leading syllable.
        $code = mb_ord($char, 'UTF-8');
        if ($code >= 0x1160 && $code <= 0x11FF) {
            return 0;
        }
        if (preg_match('/^[\p{Mn}\p{Me}\p{Cf}]$/u', $char) === 1) {
            return 0;
        }

        return mb_strwidth($char, 'UTF-8') === 2 ? 2 : 1;
    }

    /** Replace a code point no image should draw as-is with something visible. */
    private static function visible(string $char): string
    {
        if (strlen($char) === 1) {
            $byte = ord($char);
            if ($byte < 0x20) {
                return mb_chr(0x2400 + $byte, 'UTF-8');
            }

            return $byte === 0x7F ? "\u{2421}" : $char;
        }
        $code = mb_ord($char, 'UTF-8');

        return match (true) {
            $code >= 0x80 && $code <= 0x9F,
            $code >= 0xFDD0 && $code <= 0xFDEF,
            ($code & 0xFFFE) === 0xFFFE,
            $code >= 0x202A && $code <= 0x202E,
            $code >= 0x2066 && $code <= 0x2069,
                => "\u{FFFD}",
            default => $char,
        };
    }

    /** Invalid UTF-8 sequences, one U+FFFD per maximal invalid subpart. */
    private static function scrub(string $text): string
    {
        $previous = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        try {
            return mb_scrub($text, 'UTF-8');
        } finally {
            mb_substitute_character($previous);
        }
    }
}
