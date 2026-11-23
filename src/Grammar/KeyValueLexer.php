<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for the key-value configuration formats: TOML, INI and dotenv.
 *
 * All three are read a line at a time, and a line is one of four things: a comment,
 * a `[section]` header, a `key = value` pair, or — when it fits none of those —
 * plain text. The {@see KeyValueFlavor} decides the details:
 *
 *   - TOML has typed values. Strings come in four forms, two of which span lines;
 *     numbers, dates, booleans, arrays and inline tables are told apart; keys may be
 *     dotted and quoted. An open array or inline table continues on the next line,
 *     and an array that is never closed ends where the next key or table header starts.
 *   - INI has no specification, only dialects: php.ini, Python's configparser, git
 *     config, systemd units, EditorConfig, my.cnf, Java properties. This reads what
 *     they have in common and what each adds, where the additions do not contradict
 *     each other: `;` and `#` comments, also after a value when a blank precedes them;
 *     `[section]` and `[section "subsection"]`; `=` or `:` between key and value; keys
 *     without a value; quoted strings anywhere in a value; `${NAME}`, `$NAME` and
 *     `%(name)s` references; values that continue on deeper-indented lines or after a
 *     trailing backslash; `!include`. A value is a number (also `128M`, `30s`), a
 *     boolean word or a constant expression (`E_ALL & ~E_NOTICE`) only as a whole.
 *   - dotenv is shell assignment: `NAME=value`, optionally after `export`, with
 *     `$NAME` and `${NAME}` interpolated everywhere but inside single quotes.
 *
 * Single pass; runs stream straight to the renderer and every byte is emitted once.
 * A key is looked at twice — once to see that a `=` follows, once to write it —
 * and a line that turns out to be nothing is consumed whole, so no byte is rescanned
 * more than a fixed number of times.
 */
final class KeyValueLexer implements Grammar
{
    private const string HEX = '0123456789abcdefABCDEF';

    /** The bytes of a shell variable name. */
    private const string NAME = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_';

    /** What a shell variable name may begin with. */
    private const string NAME_START = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ_';

    /** The bytes of a dotenv key: a variable name, leniently also with dots and dashes. */
    private const string ENV_KEY = self::NAME . '.-';

    /** What ends a bare word in a TOML value. */
    private const string WORD_END = " \t\r\n,[]{}=#\"'";

    /** What ends one part of a bare TOML key: the same, and the dot between parts. */
    private const string KEY_END = self::WORD_END . '.';

    /** A value word longer than this is not looked at: no number or date is. */
    private const int MAX_LITERAL = 40;

    /** A TOML integer or float: prefixed, with underscores, with an exponent, or inf / nan. */
    private const string TOML_NUMBER = '/^[+-]?(?:0x[0-9A-Fa-f_]+|0o[0-7_]+|0b[01_]+|inf|nan|[0-9][0-9_]*(?:\.[0-9][0-9_]*)?(?:[eE][+-]?[0-9][0-9_]*)?)$/D';

    /** A TOML date, time or date-time, with an optional offset. */
    private const string TOML_DATE = '/^(?:[0-9]{4}-[0-9]{2}-[0-9]{2}(?:[Tt][0-9]{2}:[0-9]{2}(?::[0-9]{2}(?:\.[0-9]+)?)?)?|[0-9]{2}:[0-9]{2}(?::[0-9]{2}(?:\.[0-9]+)?)?)(?:[Zz]|[+-][0-9]{2}:[0-9]{2})?$/D';

    /** An INI value that is a number as a whole, with an optional size, time or percent unit (`128M`, `1.5GB`, `30s`, `5min`). */
    private const string INI_NUMBER = '/^[+-]?(?:0x[0-9A-Fa-f]+|[0-9]+(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+| ?(?:[KMGTkmgt]i?[Bb]?|[Bb]|ms|us|s|sec|min|h|d|w|%))?)$/D';

    /** An INI value that is an expression of constants: `E_ALL & ~E_DEPRECATED`, or one name with an underscore. */
    private const string INI_EXPRESSION = '/^[~!( ]*[A-Z][A-Z0-9]*_[A-Z0-9_]*[) ]*$|^[~!( ]*[A-Z][A-Z0-9_]*[) ]*(?:[&|^][~!( ]*[A-Z][A-Z0-9_]*[) ]*)+$/D';

    /** Splits value text at its references (`${NAME}`, `%(name)s`, `$NAME`) and, in double quotes, at `\"` and `\\`. */
    private const string INI_REFERENCE = '/(\$\{[^}\n]{0,200}\}|%\([A-Za-z0-9_.\-]{1,100}\)[sd]|\$[A-Z_][A-Z0-9_]+)/';

    private const string INI_QUOTED = '/(\$\{[^}\n]{0,200}\}|%\([A-Za-z0-9_.\-]{1,100}\)[sd]|\$[A-Z_][A-Z0-9_]+|\\\\["\\\\])/';

    /** A continuation line that reads as a key of its own: `name =`, `name: `. */
    private const string INI_KEY_LIKE = '/[A-Za-z0-9_.\-]+[ \t]*(?:=(?!=)|:[ \t])/A';

    /** The INI words for a boolean or nothing, matched in any casing. */
    private const array INI_CONSTANTS = [
        'true' => true,
        'false' => true,
        'on' => true,
        'off' => true,
        'yes' => true,
        'no' => true,
        'null' => true,
        'none' => true,
    ];

    public function __construct(
        private readonly KeyValueFlavor $flavor = KeyValueFlavor::Toml,
    ) {}

    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;

        while ($pos < $len) {
            // Blank lines and indentation; what follows is the first byte of a line's content.
            $ws = strspn($code, " \t\r\n", $pos);
            if ($ws !== 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $ws));
                $pos += $ws;
                continue;
            }

            $pos = match ($this->flavor) {
                KeyValueFlavor::Toml => $this->tomlLine($code, $pos, $len, $out),
                KeyValueFlavor::Ini => $this->iniLine($code, $pos, $out),
                KeyValueFlavor::Env => $this->envLine($code, $pos, $len, $out),
            };
        }
    }

    /** One TOML line from its first byte: a comment, a table header or a key with its value. */
    private function tomlLine(string $code, int $pos, int $len, Renderer $out): int
    {
        $char = $code[$pos];
        if ($char === '#') {
            return $this->restOfLine($code, $pos, $out, TokenKind::Comment);
        }
        if ($char === '[') {
            return $this->tomlHeader($code, $pos, $out);
        }

        $keyEnd = $this->keyEnd($code, $pos);
        $equals = $keyEnd < 0 ? -1 : $keyEnd + strspn($code, " \t", $keyEnd);
        if ($equals < 0 || ($code[$equals] ?? '') !== '=') {
            return $this->restOfLine($code, $pos, $out, TokenKind::Plain);
        }

        $this->emitKey($code, $pos, $equals, $out, TokenKind::Property);
        $out->write(TokenKind::Operator, '=');

        return $this->tomlValue($code, $equals + 1, $len, $out);
    }

    /**
     * A table header, `[a.b]`, or an array-of-tables header, `[[a.b]]`, with an optional
     * comment after it. A bracket that does not close on its line makes the line plain.
     */
    private function tomlHeader(string $code, int $pos, Renderer $out): int
    {
        $brackets = ($code[$pos + 1] ?? '') === '[' ? 2 : 1;
        $nameStart = $pos + $brackets + strspn($code, " \t", $pos + $brackets);
        $nameEnd = $this->keyEnd($code, $nameStart);
        $close = $nameEnd < 0 ? -1 : $nameEnd + strspn($code, " \t", $nameEnd);
        if ($close < 0 || substr_compare($code, ']]', $close, $brackets) !== 0) {
            return $this->restOfLine($code, $pos, $out, TokenKind::Plain);
        }

        $out->write(TokenKind::Punctuation, substr($code, $pos, $brackets));
        $this->emitKey($code, $pos + $brackets, $close, $out, TokenKind::Type);
        $out->write(TokenKind::Punctuation, substr($code, $close, $brackets));

        $after = $this->blank($code, $close + $brackets, $out);

        return $this->restOfLine($code, $after, $out, ($code[$after] ?? '') === '#' ? TokenKind::Comment : TokenKind::Plain);
    }

    /**
     * The offset just past the TOML key at $pos — bare or quoted parts joined by dots,
     * `a."b c".d` — or -1 if there is no key there. Never reads past the end of the line.
     */
    private function keyEnd(string $code, int $pos): int
    {
        $i = $pos;
        while (true) {
            $char = $code[$i] ?? '';
            if ($char === '"' || $char === "'") {
                $end = $this->quoteEnd($code, $i);
            } else {
                $bare = strcspn($code, self::KEY_END, $i);
                $end = $bare > 0 ? $i + $bare : -1;
            }
            if ($end < 0) {
                return -1;
            }

            $dot = $end + strspn($code, " \t", $end);
            if (($code[$dot] ?? '') !== '.') {
                return $end;
            }
            $i = $dot + 1 + strspn($code, " \t", $dot + 1);
        }
    }

    /** The offset just past the quote that closes the one at $pos, or -1 if the line ends first. */
    private function quoteEnd(string $code, int $pos): int
    {
        $quote = $code[$pos];
        $stops = $quote === '"' ? "\"\\\n" : "'\n";
        $i = $pos + 1;
        while (true) {
            $i += strcspn($code, $stops, $i);
            $char = $code[$i] ?? "\n";
            if ($char === $quote) {
                return $i + 1;
            }
            if ($char === "\n") {
                return -1;
            }

            // A backslash takes the next byte with it, but not the line break.
            $i += ($code[$i + 1] ?? "\n") === "\n" ? 1 : 2;
        }
    }

    /**
     * Writes the key $pos..$end that {@see keyEnd()} measured, and any blanks around it:
     * each part as $kind, each dot as punctuation.
     */
    private function emitKey(string $code, int $pos, int $end, Renderer $out, TokenKind $kind): void
    {
        while ($pos < $end) {
            $ws = strspn($code, " \t", $pos, $end - $pos);
            if ($ws !== 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $ws));
                $pos += $ws;
                continue;
            }

            $char = $code[$pos];
            if ($char === '.') {
                $out->write(TokenKind::Punctuation, '.');
                $pos++;
                continue;
            }
            if ($char === '"') {
                $pos = $this->basicString($code, $pos, $end, $out, $kind, multiline: false, variables: false);
                continue;
            }
            if ($char === "'") {
                $pos = $this->literalString($code, $pos, $end, $out, $kind, multiline: false);
                continue;
            }

            $bare = max(1, strcspn($code, self::KEY_END, $pos, $end - $pos));
            $out->write($kind, substr($code, $pos, $bare));
            $pos += $bare;
        }
    }

    /**
     * A TOML value from just past its `=`, up to the line break that ends it. An array
     * or inline table left open carries on over line breaks until it closes. An array
     * that never closes ends at the first line that cannot be one of its elements
     * ({@see endsArray()}); an inline table that never closes reads the rest of the input.
     */
    private function tomlValue(string $code, int $pos, int $len, Renderer $out): int
    {
        // Nesting, innermost last: true for an inline table, false for an array.
        $stack = [];
        // In an inline table, after "{" or ",": the next word is a key.
        $expectKey = false;

        while ($pos < $len) {
            $ws = strspn($code, $stack === [] ? " \t\r" : " \t\r\n", $pos);
            if ($ws !== 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $ws));
                $pos += $ws;
                // A new line directly inside an array: it may be where an unclosed array stops.
                if ($stack !== [] && ! array_last($stack) && strcspn($code, "\n", $pos - $ws, $ws) < $ws && $this->endsArray($code, $pos)) {
                    return $pos;
                }
                continue;
            }

            $char = $code[$pos];
            $inKey = $expectKey && $stack !== [] && array_last($stack);

            switch ($char) {
                case "\n":
                    return $pos;

                case '#':
                    $pos = $this->restOfLine($code, $pos, $out, TokenKind::Comment);
                    continue 2;

                case '"':
                    $multiline = substr_compare($code, '"""', $pos, 3) === 0;
                    $pos = $this->basicString($code, $pos, $len, $out, $inKey ? TokenKind::Property : TokenKind::String, $multiline, variables: false);
                    continue 2;

                case "'":
                    $multiline = substr_compare($code, "'''", $pos, 3) === 0;
                    $pos = $this->literalString($code, $pos, $len, $out, $inKey ? TokenKind::Property : TokenKind::String, $multiline);
                    continue 2;

                case '[':
                case '{':
                    $stack[] = $char === '{';
                    $expectKey = $char === '{';
                    break;

                case ']':
                case '}':
                    array_pop($stack);
                    $expectKey = false;
                    break;

                case ',':
                    $expectKey = $stack !== [] && array_last($stack);
                    break;

                case '=':
                    $out->write(TokenKind::Operator, '=');
                    $expectKey = false;
                    $pos++;
                    continue 2;

                default:
                    if ($inKey && $char === '.') {
                        break; // the dot of a dotted key
                    }

                    $run = 1 + strcspn($code, $inKey ? self::KEY_END : self::WORD_END, $pos + 1);
                    $word = substr($code, $pos, $run);
                    $out->write($inKey ? TokenKind::Property : $this->tomlWordKind($word), $word);
                    $pos += $run;
                    continue 2;
            }

            $out->write(TokenKind::Punctuation, $char);
            $pos++;
        }

        return $pos;
    }

    /**
     * Whether the line whose content starts at $pos cannot be the content of an array,
     * so that an array still open there was never closed: a key followed by `=`, or a
     * table header alone on its line. `[1]`, `[true]` and `["a"]` are arrays of one
     * element; a header is told apart by its name, which is no value. Reads one line.
     */
    private function endsArray(string $code, int $pos): bool
    {
        if (($code[$pos] ?? '') !== '[') {
            $keyEnd = $this->keyEnd($code, $pos);

            return $keyEnd >= 0 && ($code[$keyEnd + strspn($code, " \t", $keyEnd)] ?? '') === '=';
        }

        $brackets = ($code[$pos + 1] ?? '') === '[' ? 2 : 1;
        $nameStart = $pos + $brackets + strspn($code, " \t", $pos + $brackets);
        $nameEnd = $this->keyEnd($code, $nameStart);
        $close = $nameEnd < 0 ? -1 : $nameEnd + strspn($code, " \t", $nameEnd);
        if ($close < 0 || substr_compare($code, ']]', $close, $brackets) !== 0) {
            return false;
        }

        $after = $close + $brackets + strspn($code, " \t\r", $close + $brackets);
        if (! str_contains("\n#", $code[$after] ?? "\n")) {
            return false;
        }

        $quoted = $code[$nameStart] === '"' || $code[$nameStart] === "'";
        if ($quoted) {
            return $this->quoteEnd($code, $nameStart) !== $nameEnd; // one string, or a dotted name
        }

        return $this->tomlWordKind(substr($code, $nameStart, $nameEnd - $nameStart)) === TokenKind::Plain;
    }

    /** What a bare word in a TOML value is: a boolean, a number, a date or time — or nothing. */
    private function tomlWordKind(string $word): TokenKind
    {
        if ($word === 'true' || $word === 'false') {
            return TokenKind::Constant;
        }
        if (strlen($word) > self::MAX_LITERAL) {
            return TokenKind::Plain;
        }

        return preg_match(self::TOML_NUMBER, $word) === 1 || preg_match(self::TOML_DATE, $word) === 1 ? TokenKind::Number : TokenKind::Plain;
    }

    /** One INI line from its first byte: a comment, a section header, or a key with its value and the lines that continue it. */
    private function iniLine(string $code, int $pos, Renderer $out): int
    {
        $char = $code[$pos];
        if ($char === ';' || $char === '#') {
            return $this->restOfLine($code, $pos, $out, TokenKind::Comment);
        }
        if ($char === '!') {
            // my.cnf `!include path`; any other `!` line is a Java properties comment.
            $word = strcspn($code, " \t\r\n", $pos);
            if (! in_array(substr($code, $pos, $word), ['!include', '!includedir'], true)) {
                return $this->restOfLine($code, $pos, $out, TokenKind::Comment);
            }
            $out->write(TokenKind::Keyword, substr($code, $pos, $word));

            return $this->iniValue($code, $this->blank($code, $pos + $word, $out), false, $out);
        }
        if ($char === '[') {
            return $this->iniHeader($code, $pos, $out);
        }

        $separator = $this->iniSeparator($code, $pos);
        if ($separator === $pos) {
            return $this->restOfLine($code, $pos, $out, TokenKind::Plain);
        }
        if ($separator < 0) {
            // A key without a value (`skip-networking`): one word, alone or before a comment.
            $word = strcspn($code, " \t\r\n", $pos);
            $next = $code[$pos + $word + strspn($code, " \t\r", $pos + $word)] ?? "\n";
            if ($next !== "\n" && $next !== ';' && $next !== '#') {
                return $this->restOfLine($code, $pos, $out, TokenKind::Plain);
            }
            $out->write(TokenKind::Property, substr($code, $pos, $word));

            return $this->iniTail($code, $pos + $word, $out);
        }

        $key = rtrim(substr($code, $pos, $separator - $pos), " \t");
        $out->write(TokenKind::Property, $key);
        $this->blank($code, $pos + strlen($key), $out);
        $out->write(TokenKind::Operator, $code[$separator]);

        $start = $this->blank($code, $separator + 1, $out);
        $empty = str_contains("\r\n", $code[$start] ?? "\n");
        $end = $this->iniValue($code, $start, true, $out);

        // Lines indented deeper than the key continue its value (configparser). After a
        // value that is not empty, a line that reads as a key of its own does not.
        $indent = 0;
        while ($indent < $pos && ($code[$pos - $indent - 1] === ' ' || $code[$pos - $indent - 1] === "\t")) {
            $indent++;
        }
        while (($code[$end] ?? '') === "\n") {
            $depth = strspn($code, " \t", $end + 1);
            $at = $end + 1 + $depth;
            $first = $code[$at] ?? "\n";
            if ($depth <= $indent || $first === "\n" || $first === "\r" || $first === '[') {
                break;
            }
            $comment = $first === ';' || $first === '#';
            if (! $comment && ! $empty && preg_match(self::INI_KEY_LIKE, $code, $match, 0, $at) === 1) {
                break;
            }
            $out->write(TokenKind::Plain, substr($code, $end, $at - $end));
            $end = $comment ? $this->restOfLine($code, $at, $out, TokenKind::Comment) : $this->iniValue($code, $at, false, $out);
        }

        return $end;
    }

    /**
     * The offset of the separator of the key at $pos, or -1 when its line has none.
     * It is the first `=` or `:`, except that a colon inside a key (`core:name = x`)
     * gives way to the `=` after it.
     */
    private function iniSeparator(string $code, int $pos): int
    {
        $separator = $pos + strcspn($code, "=:\n", $pos);
        $char = $code[$separator] ?? "\n";
        if ($char === "\n") {
            return -1;
        }
        if ($char === ':' && ! str_contains(" \t\r\n", $code[$separator + 1] ?? "\n")) {
            $rest = strcspn($code, "=\n", $separator);
            if (($code[$separator + $rest] ?? "\n") === '=' && strpbrk(rtrim(substr($code, $separator, $rest), " \t"), " \t") === false) {
                return $separator + $rest;
            }
        }

        return $separator;
    }

    /** A section header: `[name]`, git's `[name "subsection"]`, EditorConfig's `[*.{js,ts}]`. */
    private function iniHeader(string $code, int $pos, Renderer $out): int
    {
        $line = substr($code, $pos, strcspn($code, "\n", $pos));
        // The last bracket closes it, so a glob may hold brackets of its own: `[*.[ch]]`.
        $close = strrpos($line, ']');
        if ($close === false) {
            return $this->restOfLine($code, $pos, $out, TokenKind::Plain);
        }

        $out->write(TokenKind::Punctuation, '[');
        $inner = substr($line, 1, $close - 1);
        $quote = strpos($inner, '"');
        if ($quote !== false && $quote > 0 && str_ends_with($inner, '"') && strlen($inner) > ($quote + 1)) {
            $name = rtrim(substr($inner, 0, $quote), " \t");
            if ($name !== '') {
                $out->write(TokenKind::Type, $name);
            }
            if (strlen($name) < $quote) {
                $out->write(TokenKind::Plain, substr($inner, strlen($name), $quote - strlen($name)));
            }
            $out->write(TokenKind::String, substr($inner, $quote));
        } elseif ($inner !== '') {
            $out->write(TokenKind::Type, $inner);
        }
        $out->write(TokenKind::Punctuation, ']');

        return $this->iniTail($code, $pos + $close + 1, $out);
    }

    /** What may follow a header or a key without a value: blanks, then a comment or plain text. */
    private function iniTail(string $code, int $pos, Renderer $out): int
    {
        $pos = $this->blank($code, $pos, $out);
        $char = $code[$pos] ?? "\n";

        return $this->restOfLine($code, $pos, $out, $char === ';' || $char === '#' ? TokenKind::Comment : TokenKind::Plain);
    }

    /**
     * A value from $pos to the end of its line: quoted strings, value text with its
     * references, and a comment where `;` or `# ` follows a blank. A backslash that
     * ends the line carries the value onto the next one when that line is indented.
     * A value that is one piece of text may be a number, a boolean word or an
     * expression of constants ($whole); a continuation line never is.
     */
    private function iniValue(string $code, int $pos, bool $whole, Renderer $out): int
    {
        /** @var list<array{TokenKind, string}> $runs */
        $runs = [];
        // Kind null marks value text that has not been classified yet.
        $pieces = [];
        $i = $pos;
        $from = $pos;
        $comment = false;
        // A quote that did not close on this line: no later one of its kind will either.
        $open = '';
        while (true) {
            $i += strcspn($code, "\"';#\n", $i);
            $char = $code[$i] ?? "\n";
            if ($char === "\n") {
                $tail = $i - ($i > $from && $code[$i - 1] === "\r" ? 1 : 0);
                $continues = $tail > $from && $code[$tail - 1] === '\\' && ($code[$tail - 2] ?? '') !== '\\' && str_contains(" \t", $code[$i + 1] ?? "\n");
                if (! $continues) {
                    break;
                }
                $pieces[] = [null, substr($code, $from, $tail - 1 - $from)];
                $pieces[] = [TokenKind::StringEscape, '\\'];
                $next = $i + 1 + strspn($code, " \t", $i + 1);
                $pieces[] = [TokenKind::Plain, substr($code, $tail, $next - $tail)];
                $i = $next;
                $from = $next;
                $whole = false;
                continue;
            }
            if ($char === '"' || $char === "'") {
                $end = str_contains($open, $char) ? -1 : $this->quoteEnd($code, $i);
                if ($end < 0) {
                    $open .= $char;
                    $i++;
                    continue;
                }
                $pieces[] = [null, substr($code, $from, $i - $from)];
                $pieces[] = [$char === '"' ? TokenKind::String : TokenKind::AttributeValue, substr($code, $i, $end - $i)];
                $i = $end;
                $from = $end;
                continue;
            }
            // `;` or `#` after a blank, or opening the value — but `#fff` is a value.
            $before = $i === $pos || $code[$i - 1] === ' ' || $code[$i - 1] === "\t";
            if ($before && ($char === ';' || str_contains(" \t\r\n", $code[$i + 1] ?? "\n"))) {
                $comment = true;
                break;
            }
            $i++;
        }

        $text = substr($code, $from, $i - $from);
        $trimmed = rtrim($text, " \t\r");
        $pieces[] = [null, $trimmed];
        $pieces = array_values(array_filter($pieces, static fn (array $piece): bool => $piece[1] !== ''));

        if ($whole && count($pieces) === 1 && $pieces[0][0] === null && strlen($trimmed) <= self::MAX_LITERAL) {
            $runs = $this->iniLiteral($trimmed);
        }
        if ($runs === []) {
            foreach ($pieces as [$kind, $piece]) {
                if ($kind === TokenKind::Plain || $kind === TokenKind::StringEscape) {
                    $runs[] = [$kind, $piece];
                    continue;
                }
                // AttributeValue stands in for a single-quoted string, which is raw.
                $parts = $kind === TokenKind::AttributeValue
                    ? [$piece]
                    : preg_split($kind === null ? self::INI_REFERENCE : self::INI_QUOTED, $piece, -1, PREG_SPLIT_DELIM_CAPTURE);
                foreach ($parts ?: [$piece] as $index => $part) {
                    if ($part === '') {
                        continue;
                    }
                    $partKind = match (true) {
                        ($index % 2) === 0 => TokenKind::String,
                        $part[0] === '\\' => TokenKind::StringEscape,
                        default => TokenKind::Variable,
                    };
                    $last = count($runs) - 1;
                    if ($last >= 0 && $runs[$last][0] === $partKind) {
                        $runs[$last][1] .= $part;
                        continue;
                    }
                    $runs[] = [$partKind, $part];
                }
            }
        }
        foreach ($runs as [$kind, $run]) {
            $out->write($kind, $run);
        }
        if (strlen($trimmed) < strlen($text)) {
            $out->write(TokenKind::Plain, substr($text, strlen($trimmed)));
        }

        return $comment ? $this->restOfLine($code, $i, $out, TokenKind::Comment) : $i;
    }

    /**
     * The runs of a value that is a literal as a whole: a boolean word, a number, or
     * an expression of constants. Empty when it is none of these.
     *
     * @return list<array{TokenKind, string}>
     */
    private function iniLiteral(string $value): array
    {
        if (array_key_exists(strtolower($value), self::INI_CONSTANTS)) {
            return [[TokenKind::Constant, $value]];
        }
        if (preg_match(self::INI_NUMBER, $value) === 1) {
            return [[TokenKind::Number, $value]];
        }
        if (preg_match(self::INI_EXPRESSION, $value) !== 1) {
            return [];
        }

        $runs = [];
        foreach (preg_split('/([A-Z][A-Z0-9_]*|[()]| +)/', $value, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $runs[] = [
                match (true) {
                    $part[0] === ' ' => TokenKind::Plain,
                    $part === '(', $part === ')' => TokenKind::Punctuation,
                    $part[0] >= 'A' && $part[0] <= 'Z' => TokenKind::Constant,
                    default => TokenKind::Operator,
                },
                $part,
            ];
        }

        return $runs;
    }

    /**
     * One dotenv line from its first byte: a comment, or `NAME=value` with an optional
     * `export` before it. `export NAME` without a value is a line too.
     */
    private function envLine(string $code, int $pos, int $len, Renderer $out): int
    {
        if ($code[$pos] === '#') {
            return $this->restOfLine($code, $pos, $out, TokenKind::Comment);
        }

        $export = substr_compare($code, 'export', $pos, 6) === 0 && str_contains(" \t", $code[$pos + 6] ?? "\n");
        $nameStart = $export ? $pos + 6 + strspn($code, " \t", $pos + 6) : $pos;
        $nameEnd = $nameStart + strspn($code, self::ENV_KEY, $nameStart);
        $equals = $nameEnd + strspn($code, " \t", $nameEnd);
        $after = $code[$equals] ?? "\n";

        $assigns = $after === '=';
        if ($nameEnd === $nameStart || ! $assigns && ! ($export && ($after === "\n" || $after === "\r"))) {
            return $this->restOfLine($code, $pos, $out, TokenKind::Plain);
        }

        if ($export) {
            $out->write(TokenKind::Keyword, 'export');
            $this->blank($code, $pos + 6, $out);
        }
        $out->write(TokenKind::Variable, substr($code, $nameStart, $nameEnd - $nameStart));
        $this->blank($code, $nameEnd, $out);
        if (! $assigns) {
            return $equals;
        }
        $out->write(TokenKind::Operator, '=');

        return $this->envValue($code, $equals + 1, $len, $out);
    }

    /**
     * A dotenv value from just past its `=` to the end of the line: an optional quoted
     * string, then unquoted text with its variables, then an optional comment. A `#`
     * starts a comment only after a blank, so `color=#fff` keeps its value.
     */
    private function envValue(string $code, int $pos, int $len, Renderer $out): int
    {
        $i = $this->blank($code, $pos, $out);

        $quote = $code[$i] ?? '';
        if ($quote === '"') {
            $i = $this->basicString($code, $i, $len, $out, TokenKind::String, multiline: false, variables: true);
        } elseif ($quote === "'") {
            $i = $this->literalString($code, $i, $len, $out, TokenKind::String, multiline: false);
        }

        $start = $i;
        $comment = false;
        while (true) {
            $i += strcspn($code, "\$#\n", $i);
            $char = $code[$i] ?? "\n";
            if ($char === "\n") {
                break;
            }

            if ($char === '#') {
                if ($code[$i - 1] === ' ' || $code[$i - 1] === "\t") {
                    $comment = true;
                    break;
                }
                $i++;
                continue;
            }

            $variable = $this->variableLength($code, $i);
            if ($variable === 0) {
                $i++; // a dollar sign that names nothing
                continue;
            }
            if ($i > $start) {
                $out->write(TokenKind::String, substr($code, $start, $i - $start));
            }
            $out->write(TokenKind::Variable, substr($code, $i, $variable));
            $i += $variable;
            $start = $i;
        }

        // Blanks at the end of the value belong to the line, not to the string.
        $text = rtrim(substr($code, $start, $i - $start), " \t\r");
        if ($text !== '') {
            $out->write(TokenKind::String, $text);
        }
        $start += strlen($text);
        if ($i > $start) {
            $out->write(TokenKind::Plain, substr($code, $start, $i - $start));
        }

        return $comment ? $this->restOfLine($code, $i, $out, TokenKind::Comment) : $i;
    }

    /**
     * A double-quoted string from its opening quote, with escapes split out as
     * StringEscape runs and, for dotenv, variables as Variable runs. On one line it
     * ends at its closing quote or at the line break; a `"""` string ends at the next
     * `"""` or, left open, at the end of the input.
     */
    private function basicString(string $code, int $pos, int $len, Renderer $out, TokenKind $kind, bool $multiline, bool $variables): int
    {
        $stops = ($multiline ? '"\\' : "\"\\\n") . ($variables ? '$' : '');
        $start = $pos;
        $i = $pos + ($multiline ? 3 : 1);
        while ($i < $len) {
            $i += strcspn($code, $stops, $i);
            if ($i >= $len) {
                break;
            }

            $char = $code[$i];
            if ($char === "\n") {
                break; // unterminated: stop at the line break so one quote cannot swallow the file.
            }
            if ($char === '"') {
                // Up to two quotes may sit right before the closing three: """a"""""
                $quotes = $multiline ? strspn($code, '"', $i, 5) : 1;
                $i += $quotes;
                if (! $multiline || $quotes >= 3) {
                    break;
                }
                continue;
            }

            $inner = $char === '$' ? $this->variableLength($code, $i) : $this->escapeLength($code, $i, $multiline);
            if ($inner === 0) {
                $i++; // a dollar sign or a backslash that is just text
                continue;
            }
            if ($i > $start) {
                $out->write($kind, substr($code, $start, $i - $start));
            }
            $out->write($char === '$' ? TokenKind::Variable : TokenKind::StringEscape, substr($code, $i, $inner));
            $i += $inner;
            $start = $i;
        }

        if ($i > $start) {
            $out->write($kind, substr($code, $start, $i - $start));
        }

        return $i;
    }

    /**
     * Length of the escape sequence at the backslash at $i, or 0 if it escapes nothing:
     * \xHH, \uXXXX, \UXXXXXXXX, or the backslash and one more byte. A backslash that
     * ends a line is an escape of its own in a multi-line string and text otherwise.
     */
    private function escapeLength(string $code, int $i, bool $multiline): int
    {
        $next = $code[$i + 1] ?? '';
        if ($next === '' || $next >= "\x80") {
            return 0; // taking one byte of a multi-byte character would split it
        }
        if ($next === "\n" || $next === "\r") {
            return $multiline ? 1 : 0;
        }

        $digits = match ($next) {
            'x' => 2,
            'u' => 4,
            'U' => 8,
            default => 0,
        };

        return $digits > 0 && strspn($code, self::HEX, $i + 2, $digits) === $digits ? 2 + $digits : 2;
    }

    /**
     * Length of the shell variable at the dollar sign at $i — `$NAME` or `${NAME}` —
     * or 0 if there is none. An unclosed `${` is not one, and looks no further than its name.
     */
    private function variableLength(string $code, int $i): int
    {
        $next = $code[$i + 1] ?? "\n";
        if ($next === '{') {
            $name = strspn($code, self::NAME, $i + 2);

            return $name > 0 && ($code[$i + 2 + $name] ?? '') === '}' ? $name + 3 : 0;
        }

        return str_contains(self::NAME_START, $next) ? 1 + strspn($code, self::NAME, $i + 1) : 0;
    }

    /**
     * A single-quoted string from its opening quote, as one run: nothing inside it is
     * special. On one line it ends at its closing quote or at the line break; a `'''`
     * string ends at the next `'''` or, left open, at the end of the input.
     */
    private function literalString(string $code, int $pos, int $len, Renderer $out, TokenKind $kind, bool $multiline): int
    {
        if ($multiline) {
            $close = strpos($code, "'''", $pos + 3);
            // Up to two quotes may sit right before the closing three; they end up after it here.
            $end = $close === false ? $len : $close + 3 + strspn($code, "'", $close + 3, 2);
        } else {
            $end = $pos + 1 + strcspn($code, "'\n", $pos + 1);
            if (($code[$end] ?? '') === "'") {
                $end++;
            }
        }

        $out->write($kind, substr($code, $pos, $end - $pos));

        return $end;
    }

    /** Writes the spaces and tabs at $pos as a plain run; returns the offset just past them. */
    private function blank(string $code, int $pos, Renderer $out): int
    {
        $ws = strspn($code, " \t", $pos);
        if ($ws !== 0) {
            $out->write(TokenKind::Plain, substr($code, $pos, $ws));
        }

        return $pos + $ws;
    }

    /** Writes the rest of the line from $pos as one run of $kind; returns the offset of its line break. */
    private function restOfLine(string $code, int $pos, Renderer $out, TokenKind $kind): int
    {
        $run = strcspn($code, "\n", $pos);
        if ($run !== 0) {
            if ($kind === TokenKind::Comment) {
                CommentScan::write($out, substr($code, $pos, $run));
            } else {
                $out->write($kind, substr($code, $pos, $run));
            }
        }

        return $pos + $run;
    }
}
