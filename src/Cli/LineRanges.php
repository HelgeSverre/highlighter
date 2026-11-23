<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Cli;

/**
 * A set of line numbers written as `3-5,9`. Kept as ranges, not expanded, so
 * `1-999999999` costs nothing until it is clamped to the lines a file really has.
 *
 * @internal
 */
final readonly class LineRanges
{
    /** Longest accepted number, so a typo cannot overflow an int. */
    private const int MAX_DIGITS = 9;

    /** @param list<array{int, int}> $ranges inclusive, each from <= to */
    private function __construct(
        private array $ranges,
    ) {}

    public static function none(): self
    {
        return new self([]);
    }

    /** @throws UsageError when $value is not a comma-separated list of numbers and ranges */
    public static function parse(string $option, string $value): self
    {
        $ranges = [];
        foreach (explode(',', $value) as $part) {
            $bounds = explode('-', trim($part));
            $from = self::number($bounds[0]);
            $to = count($bounds) === 2 ? self::number($bounds[1]) : $from;
            if (count($bounds) > 2 || $from === null || $to === null || $to < $from) {
                throw new UsageError("invalid --{$option} '{$value}': expected line numbers and ranges such as 3-5,9");
            }
            $ranges[] = [$from, $to];
        }

        return new self($ranges);
    }

    /** @return int|null a positive whole number, or null */
    public static function number(string $text): ?int
    {
        $text = trim($text);
        if ($text === '' || strlen($text) > self::MAX_DIGITS || strspn($text, '0123456789') !== strlen($text) || (int) $text < 1) {
            return null;
        }

        return (int) $text;
    }

    public function isEmpty(): bool
    {
        return $this->ranges === [];
    }

    public function contains(int $line): bool
    {
        foreach ($this->ranges as [$from, $to]) {
            if ($line >= $from && $line <= $to) {
                return true;
            }
        }

        return false;
    }

    /**
     * The line numbers inside [$first, $last], each once.
     *
     * @return list<int>
     */
    public function within(int $first, int $last): array
    {
        $lines = [];
        foreach ($this->ranges as [$from, $to]) {
            for ($line = max($from, $first), $end = min($to, $last); $line <= $end; $line++) {
                $lines[$line] = $line;
            }
        }
        ksort($lines);

        return array_values($lines);
    }
}
