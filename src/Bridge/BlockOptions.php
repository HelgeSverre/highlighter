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
 *  - flags as a bool, `1`/`0`, or `'true'`/`'false'`/`'1'`/`'0'`;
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
 * Every problem with an option, including one {@see RenderOptions} itself finds
 * (an id prefix it rejects, collapse ranges that overlap, a tab size out of
 * range), is an {@see InvalidOptionException}.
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
        $parameters = self::parameters();
        $firstLine = 1;
        if (($options['firstLine'] ?? null) !== null) {
            $firstLine = self::positive('firstLine', $options['firstLine']);
        }
        $lastLine = $firstLine + $lineCount - 1;

        $arguments = [];
        foreach ($options as $name => $value) {
            $name = (string) $name;
            $parameter = $parameters[$name] ?? throw InvalidOptionException::unknown($name);
            if ($value === null) {
                continue;
            }

            $value = match (true) {
                in_array($name, self::LINE_LISTS, true) => self::lines($name, $value, $firstLine, $lastLine),
                $name === 'collapse' => self::collapse($name, $value, $firstLine, $lastLine),
                $parameter['type'] === 'bool' => self::bool($name, $value),
                $parameter['type'] === 'int' => self::positive($name, $value),
                $parameter['type'] === 'string' => self::string($name, $value),
                default => self::boolOrString($name, $value),
            };
            if ($value !== $parameter['default']) {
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

    /**
     * Fail on anything {@see resolve()} would reject, for options set once in
     * configuration and applied to every block later.
     *
     * @param array<array-key, mixed> $options
     * @throws InvalidOptionException
     */
    public static function validate(array $options): void
    {
        self::resolve($options, 0);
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
        return match ($value) {
            true, 1, '1', 'true' => true,
            false, 0, '0', 'false' => false,
            default => throw InvalidOptionException::value($name, $value, 'true or false'),
        };
    }

    private static function boolOrString(string $name, mixed $value): bool|string
    {
        return match ($value) {
            true, 'true' => true,
            false, 'false' => false,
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
    private static function lines(string $name, mixed $value, int $first, int $last): array
    {
        $ranges = [];
        foreach (self::items($name, $value) as $item) {
            if (! is_string($item) || ! str_contains($item, '-')) {
                $line = self::positive($name, $item);
                $ranges[] = [$line, $line];
                continue;
            }

            [$from, $to] = explode('-', $item, 2);
            $ranges[] = self::range($name, $from, $to);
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
    private static function collapse(string $name, mixed $value, int $first, int $last): array
    {
        $ranges = [];
        foreach (self::items($name, $value) as $item) {
            $ends = match (true) {
                is_string($item) && substr_count($item, '-') === 1 => explode('-', $item),
                is_array($item) && array_is_list($item) && count($item) === 2 => $item,
                default => throw InvalidOptionException::value($name, $item, "ranges: 'from-to' strings or [from, to] pairs, or a string like '3-5,9-12'"),
            };
            $ranges[] = self::range($name, $ends[0], $ends[1]);
        }
        sort($ranges);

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

    /** @return array{int, int} the range between two line numbers, read forwards */
    private static function range(string $name, mixed $from, mixed $to): array
    {
        $from = self::positive($name, $from);
        $to = self::positive($name, $to);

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
