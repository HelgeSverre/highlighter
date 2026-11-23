<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Cli;

/**
 * The parsed command line. Values are given as `--name=value` only: a separate
 * `--name value` would make `--lang js file` ambiguous with two files.
 *
 * @internal
 */
final readonly class Options
{
    /** Options that take no value. */
    private const array FLAGS = ['help', 'list', 'html-page', 'line-numbers', 'recursive', 'pager', 'wrap', 'bracket-pairs', 'indent-guides', 'diff-stats'];

    /** Options that need `=value`. */
    private const array VALUES = [
        'lang',
        'renderer',
        'theme',
        'color',
        'output',
        'title',
        'first-line',
        'highlight-lines',
        'add-lines',
        'remove-lines',
        'focus-lines',
        'out-dir',
        'tab-size',
        'font',
    ];

    /** The line flags, which the ansi, span and image renderers take. */
    private const array LINE_FLAGS = ['line-numbers', 'first-line', 'highlight-lines', 'add-lines', 'remove-lines', 'focus-lines'];

    /** Flags that only an HTML block can show. */
    private const array HTML_FLAGS = ['wrap', 'bracket-pairs', 'indent-guides', 'diff-stats'];

    /** The widest tab {@see \HelgeSverre\Highlighter\Renderer\RenderOptions} accepts. */
    private const int MAX_TAB_SIZE = 16;

    private const array SHORT = ['-h' => 'help', '-p' => 'pager', '-r' => 'recursive'];

    /**
     * @param array<string, string|true> $given every option on the command line, by name
     * @param list<string>               $files the positional arguments, `-` for stdin
     */
    private function __construct(
        private array $given,
        public array $files,
        public BlockOptions $block,
    ) {}

    /**
     * @param list<string> $args the arguments after the program name
     * @throws UsageError
     */
    public static function parse(array $args): self
    {
        $given = [];
        $files = [];
        $positionalOnly = false;
        foreach ($args as $arg) {
            if ($positionalOnly || $arg === '-' || ! str_starts_with($arg, '-')) {
                $files[] = $arg;
                continue;
            }
            if ($arg === '--') {
                $positionalOnly = true;
                continue;
            }
            if (array_key_exists($arg, self::SHORT)) {
                $given[self::SHORT[$arg]] = true;
                continue;
            }
            if (! str_starts_with($arg, '--')) {
                throw new UsageError("unknown option '{$arg}' (see --help)");
            }

            [$name, $value] = [...explode('=', substr($arg, 2), 2), null];
            if (in_array($name, self::FLAGS, true)) {
                if ($value !== null) {
                    throw new UsageError("option --{$name} takes no value");
                }
            } elseif (in_array($name, self::VALUES, true)) {
                if ($value === null || $value === '') {
                    throw new UsageError("option --{$name} needs a value: --{$name}=<value>");
                }
            } else {
                throw new UsageError("unknown option '--{$name}' (see --help)");
            }
            $given[$name] = $value ?? true;
        }

        $firstLine = 1;
        if (array_key_exists('first-line', $given)) {
            $firstLine = LineRanges::number((string) $given['first-line']) ?? throw new UsageError("invalid --first-line '{$given['first-line']}': expected a whole number from 1");
        }
        $tabSize = null;
        if (array_key_exists('tab-size', $given)) {
            $tabSize = LineRanges::number((string) $given['tab-size']);
            if ($tabSize === null || $tabSize > self::MAX_TAB_SIZE) {
                throw new UsageError("invalid --tab-size '{$given['tab-size']}': expected a whole number from 1 to " . self::MAX_TAB_SIZE);
            }
        }
        $ranges = static fn (string $name): LineRanges => array_key_exists($name, $given) ? LineRanges::parse($name, (string) $given[$name]) : LineRanges::none();

        return new self($given, $files, new BlockOptions(
            lineNumbers: array_key_exists('line-numbers', $given),
            firstLine: $firstLine,
            highlight: $ranges('highlight-lines'),
            add: $ranges('add-lines'),
            remove: $ranges('remove-lines'),
            focus: $ranges('focus-lines'),
            wrap: array_key_exists('wrap', $given),
            bracketPairs: array_key_exists('bracket-pairs', $given),
            indentGuides: array_key_exists('indent-guides', $given),
            tabSize: $tabSize,
            diffStats: array_key_exists('diff-stats', $given),
        ));
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->given);
    }

    public function value(string $name, string $default = ''): string
    {
        $value = $this->given[$name] ?? $default;

        return $value === true ? $default : $value;
    }

    /** @return string|null the value of $name, or null when it was not given */
    public function optional(string $name): ?string
    {
        return $this->has($name) ? $this->value($name) : null;
    }

    /**
     * The line options that were given, for error messages.
     *
     * @return list<string>
     */
    public function lineFlags(): array
    {
        return array_values(array_filter(self::LINE_FLAGS, $this->has(...)));
    }

    /**
     * The HTML-only block flags that were given, for error messages.
     *
     * @return list<string>
     */
    public function htmlFlags(): array
    {
        return array_values(array_filter(self::HTML_FLAGS, $this->has(...)));
    }
}
