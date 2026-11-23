<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\DiffRenderer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for unified and git diffs.
 *
 * A diff is read a line at a time and the first bytes of a line say what it is:
 *
 *   - `diff …` starts a file; it and the extended header lines after it (`index …`,
 *     the mode, similarity, rename and copy lines, `Binary files …`) are file header
 *     lines;
 *   - `--- a/file` and `+++ b/file` are file header lines too, their path a token of
 *     its own — but only outside a hunk. Inside one, a line starting with `---`
 *     deletes a line that starts with `--`;
 *   - `\ No newline at end of file` belongs to neither file and is a comment;
 *   - `@@ -1,5 +1,7 @@` (or `@@@ … @@@` in a combined diff) opens a hunk; whatever
 *     follows the closing marker is the enclosing section;
 *   - `+` inserts and `-` deletes; every other line is context.
 *
 * A hunk ends at the next metadata line, or — when its header gave line counts —
 * after that many old and new lines, so the file header of the next file in a plain
 * `diff -u` is recognized too.
 *
 * Written to a {@see DiffRenderer} that draws line states, a two-way hunk with line
 * counts is read whole before it is written, and so is a diff with no file or hunk
 * header at all (only `+`, `-` and context lines, as documentation shows a change),
 * which is read as one hunk. Such a hunk gets two things more:
 *
 *   - when a run of deleted lines is followed by a run of inserted lines, the first
 *     deleted line is paired with the first inserted one and so on, and the parts of
 *     each pair that changed are bracketed as inline changes ({@see InlineDiff});
 *   - when the file's language is known — given to the constructor, or detected from
 *     the path of its `---` and `+++` lines — the old and the new side of the hunk are
 *     each tokenized in that language, so a comment or string that spans lines is
 *     read as one, and every line is written as its marker (an inserted or deleted
 *     run, which gives the line its state) followed by its own tokens. The section
 *     after the hunk header is tokenized in that language too.
 *
 * Every other renderer gets the plain diff, whose changed lines are one inserted or
 * deleted run each: a renderer that cannot show a line state would otherwise lose
 * the difference between an added and a removed line.
 *
 * Every line is emitted in input order and every byte once. A hunk read whole costs
 * memory in proportion to the hunk, and the work per line pair is bounded.
 */
final class DiffLexer implements Grammar
{
    /** How a metadata line begins. */
    private const array META = [
        'diff ',
        'index ',
        'old mode ',
        'new mode ',
        'new file mode ',
        'deleted file mode ',
        'similarity index ',
        'dissimilarity index ',
        'rename from ',
        'rename to ',
        'copy from ',
        'copy to ',
        'Binary files ',
    ];

    /** The line counts of a two-way hunk header; a count left out is 1. */
    private const string COUNTS = '/^@@ -[0-9]{1,9}(?:,([0-9]{1,9}))? \+[0-9]{1,9}(?:,([0-9]{1,9}))? @@/';

    /**
     * @param LanguageRegistry|null $languages where the language of each file is looked up; without it every diff is plain
     * @param string|null           $language  the language of every file, as an id or alias, instead of detecting it per file
     */
    public function __construct(
        private readonly ?LanguageRegistry $languages = null,
        private readonly ?string $language = null,
    ) {}

    public function tokenize(string $code, Renderer $out): void
    {
        $rich = $out instanceof DiffRenderer && $out->drawsLineStates() ? $out : null;
        $fixed = $this->language !== null ? $this->languages?->tryGet($this->language) : null;
        $grammar = $fixed; // the language of the current file, if known

        $len = strlen($code);
        $pos = 0;
        if ($rich !== null && $this->isHeaderless($code)) {
            // A snippet of changed lines, as documentation shows them, is one hunk whose end is the end of the input.
            $pos = $this->body($code, 0, PHP_INT_MAX, PHP_INT_MAX, $grammar, $rich);
        }

        $inHunk = false; // between a hunk header and the end of its body
        $counted = false; // the hunk header gave line counts, so the end of the body is known
        $old = 0; // lines of the old file the hunk still has to show
        $new = 0; // lines of the new file the hunk still has to show

        while ($pos < $len) {
            $run = strcspn($code, "\n", $pos);
            $next = min($len, $pos + $run + 1);
            if ($run > 0 && $code[$pos + $run - 1] === "\r") {
                $run--; // the line break is "\r\n"
            }

            $line = substr($code, $pos, $run);
            $first = $line[0] ?? '';
            $kind = TokenKind::Plain;

            if ($first === '@') {
                $header = $this->hunkHeaderLength($line);
                if ($header > 0) {
                    $out->write(TokenKind::DiffRange, substr($line, 0, $header));

                    $counts = [];
                    $counted = preg_match(self::COUNTS, $line, $counts) === 1;
                    $old = (int) (($counts[1] ?? '') === '' ? '1' : $counts[1]);
                    $new = (int) (($counts[2] ?? '') === '' ? '1' : $counts[2]);
                    if ($rich !== null && $counted) {
                        $pos = $this->hunk($code, $pos, $run, $next, $header, $old, $new, $grammar, $rich);
                        $inHunk = false;
                        continue;
                    }

                    if (($pos + $header) < $next) {
                        $out->write(TokenKind::Plain, substr($code, $pos + $header, $next - $pos - $header));
                    }
                    $inHunk = ! $counted || $old > 0 || $new > 0;
                    $pos = $next;
                    continue;
                }
            } elseif ($first === '\\') {
                $kind = TokenKind::Comment; // "\ No newline at end of file" belongs to neither file
            } elseif ($this->isMeta($line)) {
                $kind = TokenKind::DiffHeader;
                $inHunk = false;
                if (str_starts_with($line, 'diff ')) {
                    $grammar = $fixed; // a new file, whose language its --- and +++ lines tell
                }
            } elseif (($first === '+' || $first === '-') && ! $inHunk && $this->isFileHeader($line)) {
                $path = $this->fileHeader($line, $out);
                if ($fixed === null) {
                    $detected = $this->detect($path);
                    // The new path decides, unless it is /dev/null or names no language.
                    if ($first === '-' || $detected !== null) {
                        $grammar = $detected;
                    }
                }
                if (($pos + $run) < $next) {
                    $out->write(TokenKind::Plain, substr($code, $pos + $run, $next - $pos - $run));
                }
                $pos = $next;
                continue;
            } elseif ($first === '+') {
                $kind = TokenKind::Inserted;
            } elseif ($first === '-') {
                $kind = TokenKind::Deleted;
            }

            if ($inHunk && $counted && $first !== '\\') {
                // A context line counts for both files; so does a blank or a malformed one.
                $old -= $first === '+' ? 0 : 1;
                $new -= $first === '-' ? 0 : 1;
                $inHunk = $old > 0 || $new > 0;
            }

            if ($kind === TokenKind::Plain) {
                $out->write(TokenKind::Plain, substr($code, $pos, $next - $pos));
            } else {
                $out->write($kind, $line);
                if (($pos + $run) < $next) {
                    $out->write(TokenKind::Plain, substr($code, $pos + $run, $next - $pos - $run));
                }
            }
            $pos = $next;
        }
    }

    /**
     * Write the rest of a hunk header line and the hunk body after it, the body with
     * inline changes and, given a grammar, in its language. The `@@ … @@` part is
     * already written. Returns the offset after the body.
     */
    private function hunk(string $code, int $pos, int $run, int $next, int $header, int $old, int $new, ?Grammar $grammar, DiffRenderer $out): int
    {
        $sectionStart = $pos + $header;
        $sectionEnd = $pos + $run;
        $section = $grammar !== null && $sectionStart < $sectionEnd ? $this->runsOf($grammar, substr($code, $sectionStart, $sectionEnd - $sectionStart)) : null;
        if ($section !== null) {
            foreach ($section as [$kind, $text]) {
                $out->write($kind, $text);
            }
            $sectionStart = $sectionEnd;
        }
        if ($sectionStart < $next) {
            $out->write(TokenKind::Plain, substr($code, $sectionStart, $next - $sectionStart));
        }

        return $this->body($code, $next, $old, $new, $grammar, $out);
    }

    /**
     * Write a hunk body that starts at $next and shows $old lines of the old file
     * and $new of the new one, with inline changes and, given a grammar, in its
     * language. The body also ends at a hunk header or metadata line. Returns the
     * offset after the body.
     */
    private function body(string $code, int $next, int $old, int $new, ?Grammar $grammar, DiffRenderer $out): int
    {
        // The body, as the same rules as the line loop read it: each line's type
        // (+, -, a space for context, \ for the no-newline marker), its start, where
        // its content starts (after the marker), ends (before the line break) and the next line starts.
        $types = [];
        $starts = [];
        $contents = [];
        $ends = [];
        $nexts = [];
        $len = strlen($code);
        $at = $next;
        while (($old > 0 || $new > 0) && $at < $len) {
            $length = strcspn($code, "\n", $at);
            $lineNext = min($len, $at + $length + 1);
            if ($length > 0 && $code[$at + $length - 1] === "\r") {
                $length--;
            }
            $first = $length > 0 ? $code[$at] : '';
            if ($first === '@' && $this->hunkHeaderLength(substr($code, $at, $length)) > 0) {
                break;
            }
            if ($first !== '\\') {
                if ($this->isMeta(substr($code, $at, min($length, 20)))) {
                    break;
                }
                $old -= $first === '+' ? 0 : 1;
                $new -= $first === '-' ? 0 : 1;
            }
            $types[] = $first === '+' || $first === '-' || $first === '\\' ? $first : ' ';
            $starts[] = $at;
            $contents[] = $first === '+' || $first === '-' || $first === ' ' ? $at + 1 : $at;
            $ends[] = $at + $length;
            $nexts[] = $lineNext;
            $at = $lineNext;
        }
        $count = count($types);

        $runs = $grammar !== null ? $this->sides($code, $grammar, $types, $contents, $nexts) : [];

        $changes = [];
        $index = 0;
        while ($index < $count) {
            if ($types[$index] !== '-') {
                $index++;
                continue;
            }
            $deleted = [];
            while ($index < $count && ($types[$index] === '-' || $types[$index] === '\\')) {
                if ($types[$index] === '-') {
                    $deleted[] = $index;
                }
                $index++;
            }
            $inserted = [];
            while ($index < $count && ($types[$index] === '+' || $types[$index] === '\\')) {
                if ($types[$index] === '+') {
                    $inserted[] = $index;
                }
                $index++;
            }
            $pairs = min(count($deleted), count($inserted));
            for ($pair = 0; $pair < $pairs; $pair++) {
                $d = $deleted[$pair];
                $i = $inserted[$pair];
                [$changes[$d], $changes[$i]] = InlineDiff::ranges(
                    substr($code, $contents[$d], $ends[$d] - $contents[$d]),
                    substr($code, $contents[$i], $ends[$i] - $contents[$i]),
                );
            }
        }

        for ($index = 0; $index < $count; $index++) {
            $type = $types[$index];
            $start = $starts[$index];
            $content = $contents[$index];
            $end = $ends[$index];
            $lineNext = $nexts[$index];
            if ($type === '\\') {
                $out->write(TokenKind::Comment, substr($code, $start, $end - $start));
                if ($end < $lineNext) {
                    $out->write(TokenKind::Plain, substr($code, $end, $lineNext - $end));
                }
                continue;
            }

            $kind = match ($type) {
                '+' => TokenKind::Inserted,
                '-' => TokenKind::Deleted,
                default => TokenKind::Plain,
            };
            if ($content > $start) {
                $out->write($kind, $code[$start]);
            }
            $pieces = $runs[$index] ?? null;
            if ($pieces === null) {
                $pieces = [];
                if ($kind !== TokenKind::Plain && $end > $content) {
                    $pieces[] = [$kind, substr($code, $content, $end - $content)];
                    $content = $end;
                }
                if ($lineNext > $content) {
                    $pieces[] = [TokenKind::Plain, substr($code, $content, $lineNext - $content)];
                }
            }
            $this->emit($out, $pieces, $changes[$index] ?? []);
        }

        return $count > 0 ? $nexts[$count - 1] : $next;
    }

    /**
     * Tokenize the old side (context and deleted lines) and the new side (context and
     * inserted lines) of a hunk body in $grammar, and cut the runs back into lines:
     * each line's content and line break, without its marker. A context line takes its
     * runs from the new side. Empty when the grammar did not give back its input.
     *
     * @param list<string> $types
     * @param list<int>    $contents
     * @param list<int>    $nexts
     * @return array<int, list<array{TokenKind, string}>> line index => runs
     */
    private function sides(string $code, Grammar $grammar, array $types, array $contents, array $nexts): array
    {
        $lines = [];
        foreach (['-', '+'] as $side) {
            $text = '';
            $indexes = [];
            $lengths = [];
            foreach ($types as $index => $type) {
                if ($type === '\\' || $type === ($side === '-' ? '+' : '-')) {
                    continue;
                }
                $indexes[] = $index;
                $lengths[] = $nexts[$index] - $contents[$index];
                $text .= substr($code, $contents[$index], $nexts[$index] - $contents[$index]);
            }
            $runs = $text !== '' ? $this->runsOf($grammar, $text) : [];
            if ($runs === null) {
                return [];
            }
            foreach ($this->cut($runs, $lengths) as $at => $pieces) {
                $index = $indexes[$at];
                if ($side === '+' || $types[$index] === '-') {
                    $lines[$index] = $pieces;
                }
            }
        }

        return $lines;
    }

    /**
     * Every run $grammar writes for $text, or null when they do not add up to it.
     *
     * @return list<array{TokenKind, string}>|null
     */
    private function runsOf(Grammar $grammar, string $text): ?array
    {
        $collector = new class implements Renderer {
            /** @var list<array{TokenKind, string}> */
            public array $runs = [];

            public int $bytes = 0;

            public function open(): void {}

            public function write(TokenKind $kind, string $text): void
            {
                if ($text !== '') {
                    $this->runs[] = [$kind, $text];
                    $this->bytes += strlen($text);
                }
            }

            public function flush(): string
            {
                return '';
            }
        };
        $grammar->tokenize($text, $collector);

        return $collector->bytes === strlen($text) ? $collector->runs : null;
    }

    /**
     * Cut a list of runs into consecutive pieces of the given lengths, which add up to
     * the length of the runs.
     *
     * @param list<array{TokenKind, string}> $runs
     * @param list<int>                      $lengths
     * @return list<list<array{TokenKind, string}>>
     */
    private function cut(array $runs, array $lengths): array
    {
        $out = [];
        $index = 0;
        $offset = 0; // into the current run
        foreach ($lengths as $want) {
            $pieces = [];
            while ($want > 0) {
                [$kind, $text] = $runs[$index];
                $size = strlen($text);
                $take = min($size - $offset, $want);
                $pieces[] = [$kind, $offset === 0 && $take === $size ? $text : substr($text, $offset, $take)];
                $want -= $take;
                $offset += $take;
                if ($offset === $size) {
                    $index++;
                    $offset = 0;
                }
            }
            $out[] = $pieces;
        }

        return $out;
    }

    /**
     * Write the runs of one line's content, splitting them where an inline change
     * starts or ends.
     *
     * @param list<array{TokenKind, string}> $runs
     * @param list<array{int, int}>          $changes offsets into the content, in order
     */
    private function emit(DiffRenderer $out, array $runs, array $changes): void
    {
        if ($changes === []) {
            foreach ($runs as [$kind, $text]) {
                $out->write($kind, $text);
            }

            return;
        }

        $count = count($changes);
        $change = 0;
        $inside = false;
        $at = 0;
        foreach ($runs as [$kind, $text]) {
            $size = strlen($text);
            $offset = 0;
            while ($offset < $size) {
                $boundary = match (true) {
                    $inside => $changes[$change][1],
                    $change < $count => $changes[$change][0],
                    default => PHP_INT_MAX,
                };
                if ($boundary <= $at) {
                    if ($inside) {
                        $out->closeInlineChange();
                        $change++;
                    } else {
                        $out->openInlineChange();
                    }
                    $inside = ! $inside;
                    continue;
                }
                $take = min($size - $offset, $boundary - $at);
                $out->write($kind, $offset === 0 && $take === $size ? $text : substr($text, $offset, $take));
                $offset += $take;
                $at += $take;
            }
        }
        if ($inside) {
            $out->closeInlineChange();
        }
    }

    /**
     * Write a `---` or `+++` file header line, its path apart, and return the path:
     * what follows the marker and its space, up to a tab (before a timestamp) or the
     * end of the line.
     */
    private function fileHeader(string $line, Renderer $out): string
    {
        $length = strlen($line);
        $path = $length > 4 ? strcspn($line, "\t", 4) : 0;
        if ($path === 0) {
            $out->write(TokenKind::DiffHeader, $line);

            return '';
        }

        $out->write(TokenKind::DiffHeader, substr($line, 0, 4));
        $out->write(TokenKind::DiffPath, substr($line, 4, $path));
        if ((4 + $path) < $length) {
            $out->write(TokenKind::DiffHeader, substr($line, 4 + $path));
        }

        return substr($line, 4, $path);
    }

    /** The grammar for a path from a file header, if the registry knows its language. */
    private function detect(string $path): ?Grammar
    {
        $path = trim($path, '"');
        if ($this->languages === null || $path === '' || $path === '/dev/null') {
            return null;
        }
        $id = $this->languages->detect($path);

        return $id !== null ? $this->languages->tryGet($id) : null;
    }

    /**
     * Length of the `@@ … @@` part of a hunk header line, or 0 if the line is not one.
     * The closing marker has as many `@` as the opening one: two, or one more per
     * extra parent in a combined diff.
     */
    private function hunkHeaderLength(string $line): int
    {
        $marker = strspn($line, '@', 0, 9);
        if ($marker < 2 || $marker > 8) {
            return 0;
        }

        $close = strpos($line, ' ' . substr($line, 0, $marker), $marker);

        return $close === false ? 0 : $close + 1 + $marker;
    }

    /**
     * Whether $code is only the lines of a change, with no file or hunk header: no
     * line opens a hunk or starts a file, and the first line is no `---` or `+++`
     * file header line.
     */
    private function isHeaderless(string $code): bool
    {
        if (str_starts_with($code, '@@') || str_contains($code, "\n@@") || str_starts_with($code, 'diff ') || str_contains($code, "\ndiff ")) {
            return false;
        }
        $first = substr($code, 0, strcspn($code, "\r\n"));

        return ! (($first[0] ?? '') === '+' || ($first[0] ?? '') === '-') || ! $this->isFileHeader($first);
    }

    private function isMeta(string $line): bool
    {
        foreach (self::META as $prefix) {
            if (str_starts_with($line, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** `---` or `+++` followed by a space or by the end of the line. */
    private function isFileHeader(string $line): bool
    {
        $marker = strspn($line, $line[0], 0, 4);
        $after = $line[3] ?? ' ';

        return $marker === 3 && ($after === ' ' || $after === "\t");
    }
}
