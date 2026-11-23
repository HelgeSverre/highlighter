<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\CommonMark;

use HelgeSverre\Highlighter\Bridge\BlockOptions;
use HelgeSverre\Highlighter\Renderer\RenderOptions;

/**
 * The info string of a fenced code block (the text after the opening fence), read
 * in the overlapping notations of rehype-pretty-code, Expressive Code and VitePress:
 *
 *     php {3-5} title="Create a user" filename="app/User.php" showLineNumbers
 *     php{1,4} ins={6} del={7} collapse={20-40} wrap showLineNumbers{10}
 *     ts:line-numbers=5 {6}
 *
 * The first word is the language (a leading `language-` is dropped). After it:
 *
 *  - `{1,3-5}` highlights lines; `mark=`, `highlight=`, `ins=`/`add=`,
 *    `del=`/`remove=`, `focus=` and `collapse=` take the same list, braced, quoted
 *    or bare;
 *  - `showLineNumbers`, `lineNumbers` or `:line-numbers` turn the gutter on, and
 *    `showLineNumbers{10}`, `:line-numbers=10` or `startLineNumber=10` start it at 10;
 *  - `title="…"` sets the title, `filename="…"` (or `file=`) the file name;
 *  - `wrap` turns wrap mode on;
 *  - every other {@see RenderOptions} option by its own name: the flags
 *    `bracketPairs`, `indentGuides`, `diffStats`, `copyButton` and `languageBadge`
 *    (which also takes a label, `languageBadge="PHP"`), and `firstLine=`,
 *    `lineAnchors=`, `copyLabel=`, `bracketLevels=` and `tabSize=`; `lineAnchors`
 *    alone (or `=true`) uses the prefix `L`.
 *
 * A flag is on when it stands alone or has any value but `false`. Keys compare
 * case-insensitively, ignoring `-`, `_` and a leading `:`, so `bracket-pairs` and
 * `tab_size=4` work too. Anything else (word highlights like `/needle/`, unknown
 * keys, values an option cannot take, collapse ranges that overlap, which are
 * merged) is ignored or repaired, never an error: an info string is author text
 * and must not break a page.
 *
 * Line numbers in ranges are the numbers in the gutter, as everywhere in the
 * bridges and in RenderOptions: with `showLineNumbers{10}`, `{12}` marks the line
 * labelled 12, and `{3}` marks nothing.
 */
final readonly class FenceInfo
{
    /** Normalised key => the option it sets, for the options that take line ranges. */
    private const array RANGE_KEYS = [
        'mark' => 'highlight',
        'highlight' => 'highlight',
        'hl' => 'highlight',
        'ins' => 'add',
        'add' => 'add',
        'del' => 'remove',
        'remove' => 'remove',
        'focus' => 'focus',
        'collapse' => 'collapse',
    ];

    /** Normalised key => the flag it sets. */
    private const array FLAG_KEYS = [
        'wrap' => 'wrap',
        'bracketpairs' => 'bracketPairs',
        'indentguides' => 'indentGuides',
        'diffstats' => 'diffStats',
        'copybutton' => 'copyButton',
    ];

    /** Normalised key => the text option it sets. */
    private const array TEXT_KEYS = [
        'title' => 'title',
        'filename' => 'fileName',
        'file' => 'fileName',
        'copylabel' => 'copyLabel',
    ];

    /** Normalised key => [option, least, greatest] for the bounded whole numbers. */
    private const array NUMBER_KEYS = [
        'bracketlevels' => ['bracketLevels', 1, RenderOptions::MAX_BRACKET_LEVELS],
        'tabsize' => ['tabSize', 1, 16],
    ];

    /**
     * @param array<string, mixed> $options the options the info string sets, named and
     *                                      typed as {@see BlockOptions} takes them
     */
    public function __construct(
        public ?string $language = null,
        public array $options = [],
    ) {}

    public static function parse(?string $info): self
    {
        $info ??= '';
        $length = strlen($info);
        $at = strspn($info, " \t");

        $languageLength = strcspn($info, " \t{:", $at);
        $language = substr($info, $at, $languageLength);
        if (str_starts_with(strtolower($language), 'language-')) {
            $language = substr($language, 9);
        }
        $at += $languageLength;

        $options = [];
        $ranges = ['highlight' => [], 'add' => [], 'remove' => [], 'focus' => [], 'collapse' => []];

        while ($at < $length) {
            $at += strspn($info, " \t", $at);
            if ($at >= $length) {
                break;
            }

            if ($info[$at] === '{') {
                [$value, $at] = self::braced($info, $at);
                array_push($ranges['highlight'], ...self::ranges($value));

                continue;
            }

            $keyLength = strspn($info, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-_:', $at);
            if ($keyLength === 0) {
                // A word highlight (`/needle/`), a stray quote, anything else: skip the word.
                $at += max(1, strcspn($info, " \t", $at));

                continue;
            }
            $key = str_replace(['-', '_', ':'], '', strtolower(substr($info, $at, $keyLength)));
            $at += $keyLength;

            $value = null;
            $after = $at < $length ? $info[$at] : '';
            if ($after === '{') {
                [$value, $at] = self::braced($info, $at);
            } elseif ($after === '=') {
                [$value, $at] = self::value($info, $at + 1);
            }

            if (array_key_exists($key, self::RANGE_KEYS)) {
                array_push($ranges[self::RANGE_KEYS[$key]], ...self::ranges($value ?? ''));
            } elseif (array_key_exists($key, self::FLAG_KEYS)) {
                $options[self::FLAG_KEYS[$key]] = self::flag($value);
            } elseif (array_key_exists($key, self::TEXT_KEYS)) {
                if ($value !== null && $value !== '') {
                    $options[self::TEXT_KEYS[$key]] = $value;
                }
            } elseif (array_key_exists($key, self::NUMBER_KEYS)) {
                [$name, $least, $greatest] = self::NUMBER_KEYS[$key];
                if ($value !== null && self::isNumber($value) && self::number($value) >= $least && self::number($value) <= $greatest) {
                    $options[$name] = self::number($value);
                }
            } else {
                self::special($key, $value, $options);
            }
        }

        // Collapsible ranges must not overlap, so they are merged here; the line
        // lists may, and BlockOptions walks them once however they overlap.
        $ranges['collapse'] = self::merged($ranges['collapse']);
        foreach (array_filter($ranges) as $name => $list) {
            $options[$name] = self::format($list);
        }

        return new self(language: $language === '' ? null : $language, options: $options);
    }

    /**
     * The render options for a block of $lineCount lines, or null when the info
     * string asks for nothing beyond the language (the block then renders without
     * line spans). Ranges are clamped to the lines that exist.
     */
    public function renderOptions(int $lineCount): ?RenderOptions
    {
        return BlockOptions::resolve($this->options, $lineCount);
    }

    /**
     * The keys whose value decides which option they set, or whether they set one.
     *
     * @param array<string, mixed> $options
     */
    private static function special(string $key, ?string $value, array &$options): void
    {
        switch ($key) {
            case 'showlinenumbers':
            case 'linenumbers':
                $options['lineNumbers'] = self::flag($value);
                if ($value !== null && self::isNumber($value)) {
                    $options['firstLine'] = max(1, self::number($value));
                }
                break;
            case 'startlinenumber':
            case 'start':
                if ($value !== null && self::isNumber($value)) {
                    $options['lineNumbers'] = true;
                    $options['firstLine'] = max(1, self::number($value));
                }
                break;
            case 'firstline':
                if ($value !== null && self::isNumber($value)) {
                    $options['firstLine'] = max(1, self::number($value));
                }
                break;
            case 'languagebadge':
                if ($value === null || $value === '' || in_array(strtolower($value), ['true', 'false'], true)) {
                    $options['languageBadge'] = self::flag($value);
                } else {
                    $options['languageBadge'] = $value;
                }
                break;
            case 'lineanchors':
                // Standing alone, or as true, it is on with BlockOptions' default prefix.
                // Otherwise the rule RenderOptions applies: the prefix goes into an id and a URL fragment.
                if ($value === null || $value === '' || in_array(strtolower($value), ['true', 'false'], true)) {
                    $options['lineAnchors'] = self::flag($value);
                } elseif (preg_match('/^[A-Za-z_][A-Za-z0-9_:.-]*$/D', $value) === 1) {
                    $options['lineAnchors'] = $value;
                }
                break;
        }
    }

    private static function flag(?string $value): bool
    {
        return $value === null || strtolower($value) !== 'false';
    }

    /**
     * The text inside `{…}` starting at $at, and the offset after the closing brace
     * (or the end of the string when it is missing).
     *
     * @return array{string, int}
     */
    private static function braced(string $info, int $at): array
    {
        $close = strpos($info, '}', $at + 1);
        if ($close === false) {
            return [substr($info, $at + 1), strlen($info)];
        }

        return [substr($info, $at + 1, $close - $at - 1), $close + 1];
    }

    /**
     * A value after `=`: quoted with `"` or `'`, braced, or bare up to whitespace.
     *
     * @return array{string, int}
     */
    private static function value(string $info, int $at): array
    {
        $length = strlen($info);
        if ($at >= $length) {
            return ['', $at];
        }

        $quote = $info[$at];
        if ($quote === '"' || $quote === "'") {
            $close = strpos($info, $quote, $at + 1);
            if ($close === false) {
                return [substr($info, $at + 1), $length];
            }

            return [substr($info, $at + 1, $close - $at - 1), $close + 1];
        }
        if ($quote === '{') {
            return self::braced($info, $at);
        }

        $valueLength = strcspn($info, " \t", $at);

        return [substr($info, $at, $valueLength), $at + $valueLength];
    }

    /**
     * `1,3-5, 8` as inclusive ranges of line numbers from 1. Malformed parts and
     * zero are dropped; a reversed range (`5-3`) is read forwards.
     *
     * @return list<array{int, int}>
     */
    private static function ranges(string $list): array
    {
        $ranges = [];
        foreach (explode(',', $list) as $part) {
            $part = trim($part, " \t");
            $dash = strpos($part, '-');
            if ($dash === false) {
                if (self::isNumber($part) && self::number($part) > 0) {
                    $number = self::number($part);
                    $ranges[] = [$number, $number];
                }

                continue;
            }

            $from = trim(substr($part, 0, $dash), " \t");
            $to = trim(substr($part, $dash + 1), " \t");
            if (self::isNumber($from) && self::isNumber($to)) {
                [$from, $to] = [self::number($from), self::number($to)];
                if ($from > $to) {
                    [$from, $to] = [$to, $from];
                }
                if ($to > 0) {
                    $ranges[] = [max(1, $from), $to];
                }
            }
        }

        return $ranges;
    }

    /**
     * Ranges that overlap joined into one, so collapsible ranges are always valid.
     *
     * @param list<array{int, int}> $ranges
     * @return list<array{int, int}>
     */
    private static function merged(array $ranges): array
    {
        sort($ranges);
        $merged = [];
        $last = -1;
        foreach ($ranges as [$from, $to]) {
            if ($last >= 0 && $from <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $to);
                continue;
            }
            $merged[] = [$from, $to];
            $last++;
        }

        return $merged;
    }

    /**
     * @param list<array{int, int}> $ranges
     * @return list<string>
     */
    private static function format(array $ranges): array
    {
        return array_map(static fn (array $range): string => $range[0] . '-' . $range[1], $ranges);
    }

    /**
     * Whether $text is a whole number that can be a line number, as
     * {@see BlockOptions} reads one: up to {@see BlockOptions::MAX_NUMBER}. A larger
     * one is dropped rather than clamped, which would mark a line nobody asked for.
     */
    private static function isNumber(string $text): bool
    {
        return $text !== '' && strspn($text, '0123456789') === strlen($text) && strlen(ltrim($text, '0')) <= 9;
    }

    private static function number(string $digits): int
    {
        return (int) ltrim($digits, '0');
    }
}
