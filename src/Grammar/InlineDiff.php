<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

/**
 * Finds the parts of a changed line that actually changed: given the old and the new
 * version of a line, the byte ranges of each that the other does not share.
 *
 * Lines are compared word by word, the way a reader sees them: a word is a run of
 * letters, digits, `_`, `$` (so `$name` is one word, as in PHP, shell and
 * JavaScript) and non-ASCII bytes (so a UTF-8 character is never split),
 * a run of spaces and tabs is one token, and every other byte is a token of its own.
 *
 * The work is bounded per line pair, so a diff of any shape stays linear:
 *
 *  - the common leading and trailing words are stripped first, in one pass each;
 *  - what is left in between is aligned by a longest common subsequence only while
 *    the two middles together have at most {@see MAX_CELLS} word pairs; past that the
 *    whole middle counts as changed;
 *  - a line longer than {@see MAX_LINE} bytes is not compared at all.
 *
 * Changed words that only whitespace separates are joined into one range, so a
 * rewritten phrase reads as one change rather than a row of fragments. A pair that
 * shares less than a quarter of its non-blank text is a rewrite, not an edit, and
 * gets no ranges: marking nearly everything would say nothing.
 */
final class InlineDiff
{
    /** Longest line, in bytes, that is compared. */
    public const int MAX_LINE = 1000;

    /** Most word pairs the alignment of two middles may look at. */
    public const int MAX_CELLS = 2500;

    private const string WORD = '/[A-Za-z0-9_$\x80-\xff]+|[ \t]+|[^A-Za-z0-9_$\x80-\xff \t]/';

    /**
     * The changed byte ranges of $old and of $new, each as `[start, end)` pairs in
     * order, neither empty nor overlapping. Two empty lists when the lines are equal,
     * too long or too different.
     *
     * @return array{list<array{int, int}>, list<array{int, int}>}
     */
    public static function ranges(string $old, string $new): array
    {
        if ($old === $new || strlen($old) > self::MAX_LINE || strlen($new) > self::MAX_LINE) {
            return [[], []];
        }

        $a = self::words($old);
        $b = self::words($new);
        $n = count($a);
        $m = count($b);

        $prefix = 0;
        while ($prefix < $n && $prefix < $m && $a[$prefix][0] === $b[$prefix][0]) {
            $prefix++;
        }
        $suffix = 0;
        while ($suffix < ($n - $prefix) && $suffix < ($m - $prefix) && $a[$n - 1 - $suffix][0] === $b[$m - 1 - $suffix][0]) {
            $suffix++;
        }

        $middleA = $n - $prefix - $suffix;
        $middleB = $m - $prefix - $suffix;
        [$keepA, $keepB] =
            $middleA > 0 && $middleB > 0 && ($middleA * $middleB) <= self::MAX_CELLS
                ? self::common($a, $b, $prefix, $middleA, $middleB)
                : [[], []];

        $rangesA = self::changed($old, $a, $prefix, $prefix + $middleA, $keepA);
        $rangesB = self::changed($new, $b, $prefix, $prefix + $middleB, $keepB);

        $unchanged = self::solid($old) - self::solidIn($old, $rangesA);
        if (($unchanged * 4) < max(self::solid($old), self::solid($new))) {
            return [[], []];
        }

        return [$rangesA, $rangesB];
    }

    /**
     * @return list<array{0: string, 1: int}> each word and its offset
     */
    private static function words(string $line): array
    {
        $matches = [];
        preg_match_all(self::WORD, $line, $matches, PREG_OFFSET_CAPTURE);
        $words = [];
        foreach ($matches[0] as [$word, $offset]) {
            $words[] = [(string) $word, (int) $offset];
        }

        return $words;
    }

    /**
     * The words of both middles that a longest common subsequence keeps, as index sets.
     *
     * @param list<array{0: string, 1: int}> $a
     * @param list<array{0: string, 1: int}> $b
     * @return array{array<int, true>, array<int, true>}
     */
    private static function common(array $a, array $b, int $from, int $n, int $m): array
    {
        // $length[$i * $width + $j]: the longest common subsequence of a[i..] and b[j..].
        $width = $m + 1;
        $length = array_fill(0, max(1, ($n + 1) * $width), 0);
        for ($i = $n - 1; $i >= 0; $i--) {
            $word = $a[$from + $i][0];
            for ($j = $m - 1; $j >= 0; $j--) {
                $length[($i * $width) + $j] = $word === $b[$from + $j][0]
                    ? $length[(($i + 1) * $width) + $j + 1] + 1
                    : max($length[(($i + 1) * $width) + $j], $length[($i * $width) + $j + 1]);
            }
        }

        $keepA = [];
        $keepB = [];
        $i = 0;
        $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$from + $i][0] === $b[$from + $j][0]) {
                $keepA[$from + $i] = true;
                $keepB[$from + $j] = true;
                $i++;
                $j++;
            } elseif ($length[(($i + 1) * $width) + $j] >= $length[($i * $width) + $j + 1]) {
                $i++;
            } else {
                $j++;
            }
        }

        return [$keepA, $keepB];
    }

    /**
     * The byte ranges of the words in [$from, $to) that are not kept, with ranges that
     * only whitespace separates joined.
     *
     * @param list<array{0: string, 1: int}> $words
     * @param array<int, true>                $keep
     * @return list<array{int, int}>
     */
    private static function changed(string $line, array $words, int $from, int $to, array $keep): array
    {
        $ranges = [];
        $start = -1; // the open range, if $start is not -1
        $end = -1;
        for ($index = $from; $index < $to; $index++) {
            if (array_key_exists($index, $keep)) {
                continue;
            }
            [$word, $at] = $words[$index];
            if ($start >= 0 && ($at === $end || strspn($line, " \t", $end, $at - $end) === ($at - $end))) {
                $end = $at + strlen($word);
                continue;
            }
            if ($start >= 0) {
                $ranges[] = [$start, $end];
            }
            $start = $at;
            $end = $at + strlen($word);
        }
        if ($start >= 0) {
            $ranges[] = [$start, $end];
        }

        return $ranges;
    }

    /** Bytes that are not spaces or tabs. */
    private static function solid(string $text): int
    {
        return strlen($text) - substr_count($text, ' ') - substr_count($text, "\t");
    }

    /**
     * @param list<array{int, int}> $ranges
     */
    private static function solidIn(string $text, array $ranges): int
    {
        $bytes = 0;
        foreach ($ranges as [$start, $end]) {
            $bytes += self::solid(substr($text, $start, $end - $start));
        }

        return $bytes;
    }
}
