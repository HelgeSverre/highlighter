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
 * Values are read in the forms templates, content fields and query strings produce:
 *  - flags as a bool, `1`/`0`, or `'true'`/`'false'`/`'1'`/`'0'`/`'yes'`/`'no'`/
 *    `'on'`/`'off'` in any case; a flag that also takes a label (`languageBadge`)
 *    reads `true`, `false`, `1` and `0` as the flag and anything else as the label;
 *  - numbers as an int or a digit string, up to {@see MAX_NUMBER};
 *  - text as a string, a Stringable, an int or a float;
 *  - `lineAnchors` as an id prefix, or a flag word: on is the prefix `L`;
 *  - `highlight`, `add`, `remove` and `focus` as an int, a string such as
 *    `'1,3-5'`, or a list whose items are any of those;
 *  - `collapse` as a string such as `'3-5,9-12'`, or a list of such strings and
 *    `[from, to]` pairs.
 * `null`, and a string of only whitespace, mean "not set".
 *
 * Line numbers are the ones in the gutter, as in RenderOptions: with
 * `firstLine: 10`, `highlight: '10-11'` marks the first two lines. A range written
 * backwards is read forwards. Ranges are clamped to the lines the block has, so
 * `'1-999999'` costs one entry per line, not a million, however often it repeats.
 *
 * {@see resolve()} reads the options of one block, which often come from content: a
 * field an editor typed into, a query parameter, a CMS field that turned `true`
 * into a boolean. So a value never throws there, whatever its type. What cannot be
 * read is dropped, and "dropped" means "as if not given": the default stays. A
 * list keeps the items that can be read (`'3-4,6,-8'` marks 3, 4 and 6), and
 * collapse ranges are merged where they overlap.
 *
 * {@see validate()} reads options set once in configuration the same way, and
 * throws an {@see InvalidOptionException} for anything it cannot read instead, so a
 * typo fails at boot. An unknown option name throws there, and in {@see resolve()}
 * only when asked to: a name is written by a developer, never typed by an editor.
 */
final class BlockOptions
{
    /** The largest line number, first line or range end read; anything larger is dropped. */
    public const int MAX_NUMBER = 999_999_999;

    /** The prefix `lineAnchors` takes when it is given as a flag that is on. */
    public const string DEFAULT_ANCHOR_PREFIX = 'L';

    /** The line lists, whose ranges expand to the lines they cover. */
    private const array LINE_LISTS = ['highlight', 'add', 'remove', 'focus'];

    /** The whole-number options: [least, greatest]. */
    private const array NUMBERS = [
        'firstLine' => [1, self::MAX_NUMBER],
        'bracketLevels' => [1, RenderOptions::MAX_BRACKET_LEVELS],
        'tabSize' => [1, RenderOptions::MAX_TAB_SIZE],
    ];

    /** The words a flag reads, lower-cased. */
    private const array FLAG_WORDS = [
        'true' => true,
        '1' => true,
        'yes' => true,
        'on' => true,
        'false' => false,
        '0' => false,
        'no' => false,
        'off' => false,
    ];

    /** @var array<string, array{type: string, default: mixed}>|null */
    private static ?array $parameters = null;

    /** @return list<string> every option name */
    public static function names(): array
    {
        return array_keys(self::parameters());
    }

    /**
     * The options of one block. A value that cannot be read never throws: the
     * value in $defaults is used instead, or the built-in default.
     *
     * @param array<array-key, mixed> $options  the block's own options
     * @param int                     $lineCount lines in the code, which bounds every line-list range
     * @param array<array-key, mixed> $defaults options for every block, already {@see validate()}d
     * @param bool                    $strict   whether an unknown name in $options throws rather than being ignored
     * @throws InvalidOptionException for an unknown name, when $strict
     */
    public static function resolve(array $options, int $lineCount, array $defaults = [], bool $strict = false): ?RenderOptions
    {
        $parameters = self::parameters();
        foreach (array_keys($options) as $name) {
            if (array_key_exists((string) $name, $parameters)) {
                continue;
            }
            if ($strict) {
                throw InvalidOptionException::unknown((string) $name);
            }
            unset($options[$name]);
        }

        return self::read($options, $defaults, $lineCount, false);
    }

    /**
     * Fail on anything wrong with options set once in configuration and applied to
     * every block later: an unknown name, or a value that cannot be read.
     *
     * @param array<array-key, mixed> $options
     * @throws InvalidOptionException
     */
    public static function validate(array $options): void
    {
        foreach (array_keys($options) as $name) {
            if (! array_key_exists((string) $name, self::parameters())) {
                throw InvalidOptionException::unknown((string) $name);
            }
        }

        self::read($options, [], 0, true);
    }

    /**
     * @param array<array-key, mixed> $options  known names only
     * @param array<array-key, mixed> $defaults known names only, every value readable
     * @param bool                    $strict   whether a value that cannot be read throws rather than being dropped
     * @throws InvalidOptionException
     */
    private static function read(array $options, array $defaults, int $lineCount, bool $strict): ?RenderOptions
    {
        $parameters = self::parameters();
        $firstLine = self::pick('firstLine', $options, $defaults, $strict, static fn (mixed $v): int => self::number('firstLine', $v))[0] ?? 1;
        $lastLine = $firstLine + $lineCount - 1;

        $arguments = [];
        foreach ($parameters as $name => $parameter) {
            if ($name === 'firstLine') {
                continue;
            }
            $read = match (true) {
                in_array($name, self::LINE_LISTS, true) => static fn (mixed $v): array => self::lines($name, $v, $firstLine, $lastLine, $strict),
                $name === 'collapse' => static fn (mixed $v): array => self::collapse($v, $firstLine, $lastLine, $strict),
                $name === 'lineAnchors' => static fn (mixed $v): ?string => self::anchors($v),
                array_key_exists($name, self::NUMBERS) => static fn (mixed $v): int => self::number($name, $v),
                $parameter['type'] === 'bool' => static fn (mixed $v): bool => self::flag($name, $v),
                $parameter['type'] === 'bool|string' => static fn (mixed $v): bool|string => self::flagOrText($name, $v),
                default => static fn (mixed $v): string => self::text($name, $v),
            };
            $picked = self::pick($name, $options, $defaults, $strict, $read);
            if ($picked !== null && $picked[0] !== $parameter['default']) {
                $arguments[$name] = $picked[0];
            }
        }
        if ($firstLine !== 1) {
            $arguments['firstLine'] = $firstLine;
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
            // Every value was checked above; this is only reached if RenderOptions
            // gains a rule the readers do not know yet.
            throw InvalidOptionException::rejected($e);
        }
    }

    /**
     * The value of option $name: the block's own when it can be read, else the
     * default's. Null when neither is set; otherwise a one-item list, since null is
     * itself a value (`lineAnchors` switched off).
     *
     * @param array<array-key, mixed> $options
     * @param array<array-key, mixed> $defaults
     * @param callable(mixed): mixed  $read     throws InvalidOptionException for a value it cannot read
     * @return array{mixed}|null
     * @throws InvalidOptionException when $strict and the block's value cannot be read
     */
    private static function pick(string $name, array $options, array $defaults, bool $strict, callable $read): ?array
    {
        foreach ([$options, $defaults] as $layer) {
            $value = $layer[$name] ?? null;
            if (self::isUnset($value)) {
                continue;
            }
            try {
                return [$read($value)];
            } catch (InvalidOptionException $e) {
                if ($strict) {
                    throw $e;
                }
            }
        }

        return null;
    }

    /** Null, or text that is only whitespace: "not set", as a blank form field is. */
    private static function isUnset(mixed $value): bool
    {
        return $value === null || self::isText($value) && trim((string) $value) === '';
    }

    private static function isText(mixed $value): bool
    {
        return is_string($value) || $value instanceof Stringable;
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

    /** @throws InvalidOptionException */
    private static function flag(string $name, mixed $value): bool
    {
        $flag = self::flagWord($value);

        return $flag ?? throw InvalidOptionException::value($name, $value, "true or false (also 1/0, 'yes'/'no', 'on'/'off')");
    }

    /** What $value means as a flag, or null when it is not one. */
    private static function flagWord(mixed $value): ?bool
    {
        return match (true) {
            is_bool($value) => $value,
            $value === 1 => true,
            $value === 0 => false,
            self::isText($value) => self::FLAG_WORDS[strtolower(trim((string) $value))] ?? null,
            default => null,
        };
    }

    /**
     * A flag that may instead carry a label, as `languageBadge`. It takes `true`,
     * `false`, `1` and `0` as the flag, and other text as the label: a badge may
     * well read "on" or "yes".
     *
     * @throws InvalidOptionException
     */
    private static function flagOrText(string $name, mixed $value): bool|string
    {
        if (is_bool($value)) {
            return $value;
        }

        return match (self::isText($value) ? strtolower(trim((string) $value)) : $value) {
            1, '1', 'true' => true,
            0, '0', 'false' => false,
            default => self::text($name, $value),
        };
    }

    /**
     * Text as given; a number is written out. A boolean is not text: printing it
     * would show "1" or nothing.
     *
     * @throws InvalidOptionException
     */
    private static function text(string $name, mixed $value): string
    {
        return match (true) {
            self::isText($value) => (string) $value,
            is_int($value), is_float($value) && is_finite($value) => (string) $value,
            default => throw InvalidOptionException::value($name, $value, 'text'),
        };
    }

    /**
     * An id prefix, or a flag: on is {@see DEFAULT_ANCHOR_PREFIX}, off is none.
     *
     * @throws InvalidOptionException
     */
    private static function anchors(mixed $value): ?string
    {
        $flag = self::flagWord($value);
        if ($flag !== null) {
            return $flag ? self::DEFAULT_ANCHOR_PREFIX : null;
        }
        $prefix = self::isText($value) ? trim((string) $value) : null;
        // The rule RenderOptions applies: the prefix goes into an id and a URL fragment.
        if ($prefix === null || preg_match(RenderOptions::LINE_ANCHOR_PATTERN, $prefix) !== 1) {
            throw InvalidOptionException::value(
                'lineAnchors',
                $value,
                'an id prefix (a letter or underscore, then letters, digits, _ : . -), or true for the prefix ' . self::DEFAULT_ANCHOR_PREFIX,
            );
        }

        return $prefix;
    }

    /** @throws InvalidOptionException */
    private static function number(string $name, mixed $value): int
    {
        [$least, $greatest] = self::NUMBERS[$name];
        $number = self::wholeNumber($value);
        if ($number === null || $number < $least || $number > $greatest) {
            throw InvalidOptionException::value($name, $value, "a whole number from {$least} to " . number_format($greatest));
        }

        return $number;
    }

    /** An int, or a string of digits, as a number up to {@see MAX_NUMBER}; null for anything else. */
    private static function wholeNumber(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (! self::isText($value)) {
            return null;
        }
        $digits = trim((string) $value);
        if ($digits === '' || strspn($digits, '0123456789') !== strlen($digits)) {
            return null;
        }
        $digits = ltrim($digits, '0');

        // Longer than MAX_NUMBER: too large for any block, and for an int.
        return strlen($digits) > 9 ? PHP_INT_MAX : (int) $digits;
    }

    /** A line number of 1 to {@see MAX_NUMBER}, or null. */
    private static function line(mixed $value): ?int
    {
        $number = self::wholeNumber($value);

        return $number !== null && $number >= 1 && $number <= self::MAX_NUMBER ? $number : null;
    }

    /**
     * The lines from $first to $last that a line list covers. The ranges are sorted
     * and walked once, so overlapping ones cost nothing extra.
     *
     * @return list<int>
     * @throws InvalidOptionException
     */
    private static function lines(string $name, mixed $value, int $first, int $last, bool $strict): array
    {
        $ranges = self::ranges(
            $name,
            $value,
            $strict,
            static function (mixed $item): ?array {
                if (! is_string($item) || ! str_contains($item, '-')) {
                    $line = self::line($item);

                    return $line === null ? null : [$line, $line];
                }
                [$from, $to] = explode('-', $item, 2);

                return self::range($from, $to);
            },
            "line numbers and ranges, such as '1,3-5'",
        );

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
     * ranges, so a long one costs nothing. Ranges that overlap are merged; in
     * configuration they are an error instead, found before clamping, so
     * {@see validate()} finds it without any code to clamp to.
     *
     * @return list<array{int, int}>
     * @throws InvalidOptionException
     */
    private static function collapse(mixed $value, int $first, int $last, bool $strict): array
    {
        $ranges = self::ranges(
            'collapse',
            $value,
            $strict,
            static fn (mixed $item): ?array => match (true) {
                is_string($item) && substr_count($item, '-') === 1 => self::range(...explode('-', $item)),
                is_array($item) && array_is_list($item) && count($item) === 2 => self::range($item[0], $item[1]),
                default => null,
            },
            "ranges: a string such as '3-5,9-12', or a list of 'from-to' strings and [from, to] pairs",
        );

        $merged = [];
        foreach ($ranges as $range) {
            $top = array_key_last($merged);
            if ($top !== null && $range[0] <= $merged[$top][1]) {
                if ($strict) {
                    throw InvalidOptionException::overlap('collapse', $merged[$top], $range);
                }
                $merged[$top][1] = max($merged[$top][1], $range[1]);
            } else {
                $merged[] = $range;
            }
        }

        $kept = [];
        foreach ($merged as [$from, $to]) {
            $from = max($from, $first);
            $to = min($to, $last);
            if ($from <= $to) {
                $kept[] = [$from, $to];
            }
        }

        return $kept;
    }

    /** @return array{int, int}|null the range between two line numbers, read forwards */
    private static function range(mixed $from, mixed $to): ?array
    {
        $from = self::line($from);
        $to = self::line($to);
        if ($from === null || $to === null) {
            return null;
        }

        return $from <= $to ? [$from, $to] : [$to, $from];
    }

    /**
     * The ranges a list option holds, sorted. An item $range cannot read is
     * dropped; a value with items of which none can be read cannot be read at all.
     *
     * @param callable(mixed): (array{int, int}|null) $range
     * @return list<array{int, int}>
     * @throws InvalidOptionException
     */
    private static function ranges(string $name, mixed $value, bool $strict, callable $range, string $expected): array
    {
        $items = self::items($value);
        if ($items === null) {
            throw InvalidOptionException::value($name, $value, $expected);
        }

        $ranges = [];
        foreach ($items as $item) {
            $read = $range($item);
            if ($read === null) {
                if ($strict) {
                    throw count($items) === 1 ? InvalidOptionException::value($name, $value, $expected) : InvalidOptionException::item($name, $value, $item, $expected);
                }
                continue;
            }
            $ranges[] = $read;
        }
        if ($ranges === [] && $items !== []) {
            throw InvalidOptionException::value($name, $value, $expected);
        }
        sort($ranges);

        return $ranges;
    }

    /**
     * The entries of a list option: an int, a comma-separated string, or a list of
     * those, so a list item may hold several entries itself. Text is trimmed and
     * empty entries are left out. Null when $value is no list at all.
     *
     * @return list<mixed>|null
     */
    private static function items(mixed $value): ?array
    {
        if (is_int($value) || self::isText($value)) {
            $value = [$value];
        }
        if (! is_iterable($value)) {
            return null;
        }

        $items = [];
        foreach ($value as $item) {
            if (! self::isText($item)) {
                $items[] = $item;
                continue;
            }
            foreach (explode(',', (string) $item) as $part) {
                $part = trim($part);
                if ($part !== '') {
                    $items[] = $part;
                }
            }
        }

        return $items;
    }
}
