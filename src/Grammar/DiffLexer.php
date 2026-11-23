<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for unified and git diffs.
 *
 * A diff is read a line at a time and the first bytes of a line say what it is:
 *
 *   - `diff …`, `index …`, the mode, similarity, rename and copy lines, `Binary files …`
 *     and `\ No newline at end of file` are metadata, shown as comments;
 *   - `--- a/file` and `+++ b/file` name the two files — but only outside a hunk.
 *     Inside one, a line starting with `---` deletes a line that starts with `--`;
 *   - `@@ -1,5 +1,7 @@` (or `@@@ … @@@` in a combined diff) opens a hunk; whatever
 *     follows the closing marker is the enclosing section and stays plain;
 *   - `+` inserts and `-` deletes; every other line is context.
 *
 * A hunk ends at the next metadata line, or — when its header gave line counts —
 * after that many old and new lines, so the file header of the next file in a plain
 * `diff -u` is recognized too.
 *
 * Single pass; every line is written as it is read and every byte is emitted once.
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

    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;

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
                    $out->write(TokenKind::Annotation, substr($line, 0, $header));
                    if (($pos + $header) < $next) {
                        $out->write(TokenKind::Plain, substr($code, $pos + $header, $next - $pos - $header));
                    }

                    $counts = [];
                    $counted = preg_match(self::COUNTS, $line, $counts) === 1;
                    $old = (int) (($counts[1] ?? '') === '' ? '1' : $counts[1]);
                    $new = (int) (($counts[2] ?? '') === '' ? '1' : $counts[2]);
                    $inHunk = ! $counted || $old > 0 || $new > 0;
                    $pos = $next;
                    continue;
                }
            } elseif ($first === '\\') {
                $kind = TokenKind::Comment; // "\ No newline at end of file" belongs to neither file
            } elseif ($this->isMeta($line)) {
                $kind = TokenKind::Comment;
                $inHunk = false;
            } elseif ($first === '+' || $first === '-') {
                $kind = match (true) {
                    ! $inHunk && $this->isFileHeader($line) => TokenKind::Keyword,
                    $first === '+' => TokenKind::Inserted,
                    default => TokenKind::Deleted,
                };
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
