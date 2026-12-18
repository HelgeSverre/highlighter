<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge;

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
 * merged) is ignored or repaired by {@see BlockOptions::resolve()}, never an error:
 * an info string is author text and must not break a page.
 *
 * Line numbers in ranges are the numbers in the gutter, as everywhere in the
 * bridges and in RenderOptions: with `showLineNumbers{10}`, `{12}` marks the line
 * labelled 12, and `{3}` marks nothing.
 */
final readonly class FenceInfo
{
    /** Markdown fence aliases (normalised) => canonical {@see RenderOptions} option name. */
    private const array ALIASES = [
        'mark' => 'highlight',
        'hl' => 'highlight',
        'ins' => 'add',
        'del' => 'remove',
        'file' => 'fileName',
        'showlinenumbers' => 'lineNumbers',
    ];

    /** Options that accumulate comma-separated line/range lists across repeated keys. */
    private const array RANGE_OPTIONS = ['highlight', 'add', 'remove', 'focus', 'collapse'];

    /** Boolean flag options where a bare key means true and any value other than `false` means true. */
    private const array FLAG_OPTIONS = ['wrap', 'bracketPairs', 'indentGuides', 'diffStats', 'copyButton'];

    /**
     * @param array<string, mixed> $options raw options ready for {@see BlockOptions::resolve()}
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

        $keyMap = self::keyMap();
        $options = [];
        /** @var array<string, list<string>> $ranges */
        $ranges = [];

        while ($at < $length) {
            $at += strspn($info, " \t", $at);
            if ($at >= $length) {
                break;
            }

            if ($info[$at] === '{') {
                [$value, $at] = self::braced($info, $at);
                if (trim($value) !== '') {
                    $ranges['highlight'][] = $value;
                }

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

            if ($key === 'startlinenumber' || $key === 'start') {
                if ($value !== null && self::isLineNumber($value)) {
                    $options['lineNumbers'] = true;
                    $options['firstLine'] = $value;
                }

                continue;
            }

            $option = $keyMap[$key] ?? null;
            if ($option === null) {
                continue;
            }

            if ($option === 'lineNumbers') {
                $options['lineNumbers'] = self::flag($value);
                if ($value !== null && self::isLineNumber($value)) {
                    $options['firstLine'] = $value;
                }
            } elseif (in_array($option, self::RANGE_OPTIONS, true)) {
                if ($value !== null && trim($value) !== '') {
                    $ranges[$option][] = $option === 'collapse' ? self::collapseItems($value) : $value;
                }
            } elseif (in_array($option, self::FLAG_OPTIONS, true)) {
                $options[$option] = self::flag($value);
            } elseif ($option === 'languageBadge' || $option === 'lineAnchors') {
                $options[$option] = $value === null || $value === '' || in_array(strtolower($value), ['true', 'false'], true) ? self::flag($value) : $value;
            } elseif ($value !== null && $value !== '') {
                $options[$option] = $value;
            }
        }

        foreach ($ranges as $name => $list) {
            $options[$name] = $list;
        }

        return new self(language: $language === '' ? null : $language, options: $options);
    }

    /** @return array<string, string> */
    private static function keyMap(): array
    {
        /** @var array<string, string>|null $keyMap */
        static $keyMap = null;
        if ($keyMap !== null) {
            return $keyMap;
        }

        $map = self::ALIASES;
        foreach (BlockOptions::names() as $name) {
            $map[strtolower($name)] = $name;
        }

        return $keyMap = $map;
    }

    private static function flag(?string $value): bool
    {
        return $value === null || strtolower($value) !== 'false';
    }

    private static function isLineNumber(string $value): bool
    {
        if ($value === '' || strspn($value, '0123456789') !== strlen($value)) {
            return false;
        }
        $trimmed = ltrim($value, '0');

        return $trimmed !== '' && strlen($trimmed) <= 9;
    }

    /** Turn single-line entries in a fence `collapse` list (`12`) into `12-12` ranges for {@see BlockOptions}. */
    private static function collapseItems(string $list): string
    {
        $parts = [];
        foreach (explode(',', $list) as $part) {
            $part = trim($part, " \t");
            if ($part === '') {
                continue;
            }
            $parts[] = str_contains($part, '-') ? $part : $part . '-' . $part;
        }

        return implode(',', $parts);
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
}
