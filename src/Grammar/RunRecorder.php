<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Keeps the runs written to it, in order. A grammar writes a string here when
 * only the finished string tells which of its runs are interpolated code: those
 * runs are then handed to {@see EmbeddedCode::write()} as the string's holes.
 */
final class RunRecorder implements Renderer
{
    /** @var list<array{TokenKind, string}> */
    public array $runs = [];

    /**
     * How many strings are being recorded for their interpolations, one inside
     * another's (`` sql`${sql`…`}` ``). Each recording keeps the runs of all those
     * inside it, so a host stops recording past a few.
     */
    private static int $nested = 0;

    /** How many recordings are open, one inside another. */
    public static function nested(): int
    {
        return self::$nested;
    }

    /**
     * Run $read, which records a string's runs, counted as one more recording open.
     *
     * @template T
     * @param callable(): T $read
     * @return T
     */
    public static function nest(callable $read): mixed
    {
        self::$nested++;
        try {
            return $read();
        } finally {
            self::$nested--;
        }
    }

    public function open(): void {}

    public function write(TokenKind $kind, string $text): void
    {
        $this->runs[] = [$kind, $text];
    }

    public function flush(): string
    {
        return '';
    }

    /**
     * The recorded runs that fall in each span, as holes for {@see EmbeddedCode::write()}.
     * The runs start at offset $at of the code, and every span starts and ends where
     * a run does.
     *
     * @param list<array{int, int}> $spans [start, end] in code offsets, in order and not overlapping
     * @return list<array{int, int, list<array{TokenKind, string}>}>
     */
    public function holes(int $at, array $spans): array
    {
        $holes = [];
        $run = 0;
        $count = count($this->runs);
        foreach ($spans as [$start, $end]) {
            while ($run < $count && $at < $start) {
                $at += strlen($this->runs[$run][1]);
                $run++;
            }
            $runs = [];
            while ($run < $count && $at < $end) {
                $runs[] = $this->runs[$run];
                $at += strlen($this->runs[$run][1]);
                $run++;
            }
            $holes[] = [$start, $end, $runs];
        }

        return $holes;
    }
}
