<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge;

use HelgeSverre\Highlighter\Exception\InvalidRenderOptionsException;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionUnionType;
use Stringable;

/**
 * Turns the options array a template or config file passes into
 * {@see RenderOptions}. The names are exactly the RenderOptions constructor
 * parameters (`lineNumbers`, `firstLine`, `highlight`, `title`, `copyButton`, …),
 * read from the class itself, so every bridge accepts every option it has.
 *
 * Values are accepted in the forms templates produce:
 *  - flags as a bool, `1`/`0`, or `'true'`/`'false'`/`'1'`/`'0'`, and also
 *    `'yes'`/`'no'`/`'on'`/`'off'`; a flag that also takes a label
 *    (`languageBadge`) reads those four words as the label;
 *  - `firstLine` as an int or a digit string;
 *  - `highlight`, `add`, `remove` and `focus` as an int, a list, or a string such as
 *    `'1,3-5'`, where list items may be ranges too;
 *  - `collapse` as a list of `'from-to'` strings or `[from, to]` pairs, or a string
 *    such as `'3-5,9-12'`;
 *  - text options as strings.
 * `null` means "not set", so a component can pass every property it has.
 *
 * Line numbers are the ones in the gutter, as in RenderOptions: with
 * `firstLine: 10`, `highlight: '10-11'` marks the first two lines. A range written
 * backwards is read forwards. Ranges are clamped to the lines the block has, so
 * `'1-999999'` costs one entry per line, not a million, however often it repeats.
 *
 * A string is treated as content: it usually comes from a field an editor typed
 * into, and a typo there must not take the page down. So the part of a string
 * that cannot be read is dropped (`'3-4,6,-8'` marks lines 3, 4 and 6), a string
 * no option can take leaves the option unset, and collapse ranges written in a
 * string are merged where they overlap. {@see validate()} is strict, for options
 * set in configuration.
 *
 * A mistake only a developer can make is an {@see InvalidOptionException}: an
 * unknown option name, or a value of a type the option cannot take (an array for
 * a flag, a negative int, a float), including what {@see RenderOptions} itself
 * rejects for such a value.
 */
final class BlockOptions
{
    /** The line lists, whose ranges expand to the lines they cover. */
    private const array LINE_LISTS = ['highlight', 'add', 'remove', 'focus'];

    /** @var array<string, array{type: string, default: mixed}>|null */
    private static ?array $parameters = null;

    /** @return list<string> every option name */
    public static function names(): array
    {
        return array_keys(self::parameters());
    }

    /**
     * @param array<array-key, mixed> $options
     * @param int                     $lineCount lines in the code, which bounds every line-list range
     * @throws InvalidOptionException
     */
    public static function resolve(array $options, int $lineCount): ?RenderOptions
    {
        return self::read($options, $lineCount, false);
    }

    /**
     * Fail on anything wrong with options set once in configuration and applied to
     * every block later, strings included.
     *
     * @param array<array-key, mixed> $options
     * @throws InvalidOptionException
     */
    public static function validate(array $options): void
    {
        self::read($options, 0, true);
    }

    /**
     * @param array<array-key, mixed> $options
     * @param bool                    $strict whether a string that cannot be read throws rather than being dropped
     * @throws InvalidOptionException
     */
    private static function read(array $options, int $lineCount, bool $strict): ?RenderOptions
    {
        $parameters = self::parameters();
        $firstLine = 1;
        if (($options['firstLine'] ?? null) !== null) {
            $firstLine = self::lenient($options['firstLine'], $strict, static fn (mixed $v): int => self::positive('firstLine', $v)) ?? 1;
        }
        $lastLine = $firstLine + $lineCount - 1;

        $arguments = [];
        foreach ($options as $name => $value) {
            $name = (string) $name;
            $parameter = $parameters[$name] ?? throw InvalidOptionException::unknown($name);
            if ($value === null) {
                continue;
            }

            $given = $value;
            $value = match (true) {
                in_array($name, self::LINE_LISTS, true) => self::lines($name, $value, $firstLine, $lastLine, $strict),
                $name === 'collapse' => self::collapse($name, $value, $firstLine, $lastLine, $strict),
                $parameter['type'] === 'bool' => self::lenient($value, $strict, static fn (mixed $v): bool => self::bool($name, $v)),
                $parameter['type'] === 'int' => self::lenient($value, $strict, static fn (mixed $v): int => self::positive($name, $v)),
                $parameter['type'] === 'string' => self::string($name, $value),
                default => self::boolOrString($name, $value),
            };
            // A string RenderOptions would reject (a tab size of '99') is dropped like any other unreadable string.
            if (! $strict && $value !== null && self::isText($given) && ! self::accepted($name, $value)) {
                $value = null;
            }
            if ($value !== null && $value !== $parameter['default']) {
                $arguments[$name] = $value;
            }
        }

        // Any options at all switch a block into line mode, so none set means none
        // passed. A first line on its own changes nothing visible: it only numbers
        // lines for the other options, so a default of it alone is not a reason.
        if ($arguments === [] || array_keys($arguments) === ['firstLine']) {
            return null;
        }

        try {
            return new RenderOptions(...$arguments);
        } catch (InvalidRenderOptionsException $e) {
            throw InvalidOptionException::rejected($e);
        }
    }

    private static function isText(mixed $value): bool
    {
        return is_string($value) || $value instanceof Stringable;
    }

    /**
     * What $read makes of a value, or null when the value is a string it cannot
     * read and strings are forgiven.
     *
     * @template T
     * @param callable(mixed): T $read
     * @return T|null
     */
    private static function lenient(mixed $value, bool $strict, callable $read): mixed
    {
        if ($strict || ! self::isText($value)) {
            return $read($value);
        }

        try {
            return $read($value);
        } catch (InvalidOptionException) {
            return null;
        }
    }

    /** Whether RenderOptions takes this one option on its own. */
    private static function accepted(string $name, mixed $value): bool
    {
        try {
            new RenderOptions(...[$name => $value]);

            return true;
        } catch (InvalidRenderOptionsException) {
            return false;
        }
    }

    /**
     * Each RenderOptions parameter with a simplified type: 'bool', 'int', 'string',
     * 'iterable', or 'bool|string'.
     *
     * @return array<string, array{type: string, default: mixed}>
     */
    private static function parameters(): array
    {
        if (self::$parameters !== null) {
            return self::$parameters;
        }

        $parameters = [];
        foreach (new ReflectionClass(RenderOptions::class)->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            $names = match (true) {
                $type instanceof ReflectionNamedType => [$type->getName()],
                $type instanceof ReflectionUnionType => array_map(static fn ($t): string => $t instanceof ReflectionNamedType ? $t->getName() : 'mixed', $type->getTypes()),
                default => ['mixed'],
            };
            $names = array_values(array_diff($names, ['null']));
            sort($names);
            $parameters[$parameter->getName()] = [
                'type' => implode('|', $names),
                'default' => $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null,
            ];
        }

        return self::$parameters = $parameters;
    }

    private static function bool(string $name, mixed $value): bool
    {
        if (self::isText($value)) {
            $value = strtolower(trim((string) $value));
        }

        return match ($value) {
            true, 1, '1', 'true', 'yes', 'on' => true,
            false, 0, '0', 'false', 'no', 'off' => false,
            default => throw InvalidOptionException::value($name, $value, 'true or false'),
        };
    }

    /**
     * A flag that may instead carry a label, as `languageBadge`. It takes the
     * values every flag takes for true and false, except the words yes, no, on and
     * off, which stay labels: a badge may well read "on".
     */
    private static function boolOrString(string $name, mixed $value): bool|string
    {
        return match ($value) {
            true, 1, '1', 'true' => true,
            false, 0, '0', 'false' => false,
            default => self::string($name, $value),
        };
    }

    private static function string(string $name, mixed $value): string
    {
        if (is_string($value) || $value instanceof Stringable) {
            return (string) $value;
        }

        throw InvalidOptionException::value($name, $value, 'a string');
    }

    private static function positive(string $name, mixed $value): int
    {
        if (is_string($value)) {
            $value = trim($value);
            if ($value !== '' && strlen($value) <= 9 && strspn($value, '0123456789') === strlen($value)) {
                $value = (int) $value;
            }
        }
        if (! is_int($value) || $value < 1) {
            throw InvalidOptionException::value($name, $value, 'a whole number of 1 or more');
        }

        return $value;
    }

    /**
     * The lines from $first to $last that a line list covers. The ranges are sorted
     * and walked once, so overlapping ones cost nothing extra.
     *
     * @return list<int>
     */
    private static function lines(string $name, mixed $value, int $first, int $last, bool $strict): array
    {
        $ranges = [];
        foreach (self::items($name, $value) as $item) {
            $range = self::lenient($item, $strict, static function (mixed $item) use ($name): array {
                if (! is_string($item) || ! str_contains($item, '-')) {
                    $line = self::positive($name, $item);

                    return [$line, $line];
                }

                [$from, $to] = explode('-', $item, 2);

                return self::range($name, $from, $to, $item);
            });
            if ($range !== null) {
                $ranges[] = $range;
            }
        }
        sort($ranges);

        $lines = [];
        $next = $first;
        foreach ($ranges as [$from, $to]) {
            for ($line = max($from, $next), $end = min($to, $last); $line <= $end; $line++) {
                $lines[] = $line;
            }
            $next = max($next, $to + 1);
        }

        return $lines;
    }

    /**
     * Collapsible ranges, clamped to the lines from $first to $last. They stay
     * ranges, so a long one costs nothing. Overlap is checked before clamping, so
     * {@see validate()} finds it without any code to clamp to.
     *
     * @return list<array{int, int}>
     */
    private static function collapse(string $name, mixed $value, int $first, int $last, bool $strict): array
    {
        // Ranges an editor typed are merged where they overlap; ranges a developer passed must not overlap.
        $merge = ! $strict && self::isText($value);
        $ranges = [];
        foreach (self::items($name, $value) as $item) {
            $range = self::lenient($item, $strict, static function (mixed $item) use ($name): array {
                $ends = match (true) {
                    is_string($item) && substr_count($item, '-') === 1 => explode('-', $item),
                    is_array($item) && array_is_list($item) && count($item) === 2 => $item,
                    default => throw InvalidOptionException::value($name, $item, "ranges: 'from-to' strings or [from, to] pairs, or a string like '3-5,9-12'"),
                };

                return self::range($name, $ends[0], $ends[1], $item);
            });
            if ($range !== null) {
                $ranges[] = $range;
            }
        }
        sort($ranges);

        if ($merge) {
            $merged = [];
            foreach ($ranges as $range) {
                $top = array_key_last($merged);
                if ($top !== null && $range[0] <= $merged[$top][1]) {
                    $merged[$top][1] = max($merged[$top][1], $range[1]);
                } else {
                    $merged[] = $range;
                }
            }
            $ranges = $merged;
        }

        $kept = [];
        $previous = null;
        foreach ($ranges as $range) {
            if ($previous !== null && $range[0] <= $previous[1]) {
                throw InvalidOptionException::overlap($name, $previous, $range);
            }
            $previous = $range;
            $from = max($range[0], $first);
            $to = min($range[1], $last);
            if ($from <= $to) {
                $kept[] = [$from, $to];
            }
        }

        return $kept;
    }

    /**
     * @param mixed $item the range as written, for the message when an end is not a line number
     * @return array{int, int} the range between two line numbers, read forwards
     */
    private static function range(string $name, mixed $from, mixed $to, mixed $item): array
    {
        try {
            $from = self::positive($name, $from);
            $to = self::positive($name, $to);
        } catch (InvalidOptionException) {
            throw InvalidOptionException::value($name, $item, "a range of two whole numbers of 1 or more, such as '3-5'");
        }

        return $from <= $to ? [$from, $to] : [$to, $from];
    }

    /**
     * The entries of a list option: a comma-separated string, one number, or a list.
     *
     * @return list<mixed>
     */
    private static function items(string $name, mixed $value): array
    {
        if (is_int($value)) {
            return [$value];
        }
        if (is_string($value)) {
            return array_values(array_filter(array_map(trim(...), explode(',', $value)), static fn (string $item): bool => $item !== ''));
        }
        if (! is_iterable($value)) {
            throw InvalidOptionException::value($name, $value, "lines: an int, a list, or a string like '1,3-5'");
        }

        $items = [];
        foreach ($value as $item) {
            if (is_string($item)) {
                $item = trim($item);
                if ($item === '') {
                    continue;
                }
            }
            $items[] = $item;
        }

        return $items;
    }
}
