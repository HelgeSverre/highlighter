<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for YAML.
 *
 * YAML has no keywords: what a run of text means depends on what follows it and
 * on how the line is indented. So this scans a node at a time and looks one step
 * past each scalar:
 *
 *   - a scalar followed by ": " (or by ":" at the end of a line) is a mapping key;
 *     the colon in `http://x` and `12:30` separates nothing;
 *   - a plain scalar is a number or a constant only if the whole of it is one, so
 *     `1.2.3` and `true story` stay strings;
 *   - `|` and `>` open a block scalar whose body is every following line indented
 *     deeper than the key or dash it belongs to;
 *   - inside `[…]` and `{…}` the flow indicators end a scalar, and a colon right
 *     after a quoted key separates even without a space (`{"a":1}`).
 *
 * The continuation lines of a multi-line plain scalar are read as lines of their
 * own, which gives them the same string colour unless they look like something else.
 *
 * Single pass; runs stream straight to the renderer and every byte is emitted once.
 */
final class YamlLexer implements Grammar
{
    private const string DIGITS = '0123456789';

    private const string HEX = '0123456789abcdefABCDEF';

    /** What ends an anchor, alias or tag name: white space or a flow indicator. */
    private const string NAME_END = " \t\n,[]{}";

    /** The YAML 1.2 core schema's booleans and null, plus the YAML 1.1 words still in wide use. */
    private const array CONSTANTS = [
        'true' => true,
        'True' => true,
        'TRUE' => true,
        'false' => true,
        'False' => true,
        'FALSE' => true,
        'yes' => true,
        'Yes' => true,
        'YES' => true,
        'no' => true,
        'No' => true,
        'NO' => true,
        'on' => true,
        'On' => true,
        'ON' => true,
        'off' => true,
        'Off' => true,
        'OFF' => true,
        'null' => true,
        'Null' => true,
        'NULL' => true,
        '~' => true,
    ];

    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;

        $flow = 0; // how many [ and { are open
        $lineStart = 0; // offset of the first byte of the current line
        // Column of the structure the next node belongs to: the line's indentation, then
        // the last dash or key on the line. A block scalar's body is indented deeper.
        $indent = 0;
        $explicitKey = false; // a "? " came before: the next scalar is a key whatever follows it
        $adjacent = -1; // offset just past a quoted scalar in a flow collection: a ":" there separates

        while ($pos < $len) {
            $ws = strspn($code, " \t\n", $pos);
            if ($ws !== 0) {
                $text = substr($code, $pos, $ws);
                $newline = strrpos($text, "\n");
                if ($newline !== false) {
                    $lineStart = $pos + $newline + 1;
                    $indent = strspn($text, ' ', $newline + 1);
                    $explicitKey = false;
                } elseif ($pos === $lineStart) {
                    $indent = strspn($text, ' ');
                }
                $out->write(TokenKind::Plain, $text);
                $pos += $ws;
                continue;
            }

            $char = $code[$pos];
            $next = $code[$pos + 1] ?? "\n"; // the end of input acts like the end of a line

            // "---" and "..." in the first column. A document marker also ends whatever
            // flow collection was left open, so one stray "[" cannot derail a whole stream.
            if (
                $pos === $lineStart
                && ($char === '-' || $char === '.')
                && substr_compare($code, $char . $char . $char, $pos, 3) === 0
                && str_contains(" \t\n", $code[$pos + 3] ?? "\n")
            ) {
                $out->write(TokenKind::Keyword, $char . $char . $char);
                $pos += 3;
                $flow = 0;
                $indent = -1; // "--- |" may have its body in the first column
                continue;
            }

            switch ($char) {
                case '#':
                    // A comment only at the start of a line or after white space: "a#b" is a scalar.
                    if ($pos === 0 || str_contains(" \t\n", $code[$pos - 1])) {
                        $run = strcspn($code, "\n", $pos);
                        $out->write(TokenKind::Comment, substr($code, $pos, $run));
                        $pos += $run;
                        continue 2;
                    }
                    break;

                case '%':
                    if ($pos === $lineStart && $flow === 0) {
                        $run = strcspn($code, "\n", $pos);
                        $out->write(TokenKind::Annotation, substr($code, $pos, $run));
                        $pos += $run;
                        continue 2;
                    }
                    break;

                case '"':
                case "'":
                    $lastNewline = -1;
                    $closed = false;
                    $end = $char === '"'
                        ? $this->scanDouble($code, $pos, $len, $closed, $lastNewline)
                        : $this->scanSingle($code, $pos, $len, $closed, $lastNewline);

                    $isKey = $explicitKey;
                    if ($closed && ! $isKey) {
                        $isKey = $flow > 0 && ($code[$end] ?? '') === ':' || $this->separates($code, $end + strspn($code, " \t", $end), $flow);
                    }
                    if ($isKey && $flow === 0) {
                        $indent = $pos - $lineStart;
                    }

                    $kind = $isKey ? TokenKind::Property : TokenKind::String;
                    if ($char === '"') {
                        $this->emitDouble($code, $pos, $end, $out, $kind);
                    } else {
                        $this->emitSingle($code, $pos, $end, $out, $kind);
                    }

                    if ($lastNewline >= 0) {
                        $lineStart = $lastNewline + 1;
                    }
                    $adjacent = $flow > 0 && $closed ? $end : -1;
                    $explicitKey = false;
                    $pos = $end;
                    continue 2;

                case '&':
                case '*':
                    $name = strcspn($code, self::NAME_END, $pos + 1);
                    if ($name > 0) {
                        $out->write(TokenKind::Variable, substr($code, $pos, 1 + $name));
                        $pos += 1 + $name;
                        continue 2;
                    }
                    break;

                case '!':
                    if ($next === '<') {
                        // A verbatim tag, !<tag:yaml.org,2002:str>. Unclosed, it ends at white
                        // space and is still consumed whole, so the search is never repeated.
                        $run = strcspn($code, "> \t\n", $pos);
                        if (($code[$pos + $run] ?? '') === '>') {
                            $run++;
                        }
                    } else {
                        $run = 1 + strcspn($code, self::NAME_END, $pos + 1);
                    }
                    $out->write(TokenKind::Type, substr($code, $pos, $run));
                    $pos += $run;
                    continue 2;

                case '|':
                case '>':
                    if ($flow !== 0) {
                        break;
                    }

                    // The header: indicators, then nothing but a comment up to the end of the line.
                    $i = $pos + 1 + strspn($code, '+-' . self::DIGITS, $pos + 1);
                    $j = $i + strspn($code, " \t", $i);
                    $after = $code[$j] ?? "\n";
                    if (! ($after === "\n" || $after === '#' && $j > $i)) {
                        break;
                    }

                    $out->write(TokenKind::Operator, substr($code, $pos, $i - $pos));
                    if ($j > $i) {
                        $out->write(TokenKind::Plain, substr($code, $i, $j - $i));
                    }
                    if ($after === '#') {
                        $run = strcspn($code, "\n", $j);
                        $out->write(TokenKind::Comment, substr($code, $j, $run));
                        $j += $run;
                    }
                    $pos = $this->consumeBlockBody($code, $j, $len, $indent, $out);
                    $explicitKey = false;
                    continue 2;

                case '-':
                    if ($flow === 0 && str_contains(" \t\n", $next)) {
                        $out->write(TokenKind::Punctuation, '-');
                        $indent = $pos - $lineStart;
                        $explicitKey = false; // "? - a": the key is a sequence, not the scalar in it
                        $pos++;
                        continue 2;
                    }
                    break;

                case '?':
                    if (str_contains(" \t\n", $next)) {
                        $out->write(TokenKind::Punctuation, '?');
                        if ($flow === 0) {
                            $indent = $pos - $lineStart;
                        }
                        $explicitKey = true;
                        $pos++;
                        continue 2;
                    }
                    break;

                case ':':
                    if ($pos === $adjacent || $this->separates($code, $pos, $flow)) {
                        $out->write(TokenKind::Punctuation, ':');
                        $pos++;
                        continue 2;
                    }
                    break;

                case '[':
                case '{':
                    $flow++;
                    $out->write(TokenKind::Punctuation, $char);
                    $pos++;
                    continue 2;

                case ']':
                case '}':
                    if ($flow > 0) {
                        $flow--;
                    }
                    $out->write(TokenKind::Punctuation, $char);
                    $pos++;
                    continue 2;

                case ',':
                    $out->write(TokenKind::Punctuation, ',');
                    $pos++;
                    continue 2;
            }

            // A plain scalar, up to the end of the line, a " #" comment, a separating
            // colon or — in a flow collection — a flow indicator. Every byte is looked
            // at once: a stop that turns out not to end the scalar is stepped over.
            $stops = $flow > 0 ? ":#\n,[]{}" : ":#\n";
            $isKey = false;
            $i = $pos + 1;
            while (true) {
                $i += strcspn($code, $stops, $i);
                if ($i >= $len) {
                    break;
                }

                $stop = $code[$i];
                if ($stop === ':') {
                    if ($this->separates($code, $i, $flow)) {
                        $isKey = true;
                        break;
                    }
                } elseif ($stop === '#') {
                    if ($code[$i - 1] === ' ' || $code[$i - 1] === "\t") {
                        break;
                    }
                } else {
                    break;
                }
                $i++;
            }

            // Trailing white space belongs to whatever comes next, not to the scalar.
            $text = rtrim(substr($code, $pos, $i - $pos), " \t");

            if ($isKey || $explicitKey) {
                if ($flow === 0) {
                    $indent = $pos - $lineStart;
                }
                // "<<" as a key is the merge key.
                $kind = $text === '<<' ? TokenKind::Operator : TokenKind::Property;
            } elseif (array_key_exists($text, self::CONSTANTS)) {
                $kind = TokenKind::Constant;
            } elseif ($this->isNumber($text)) {
                $kind = TokenKind::Number;
            } else {
                $kind = TokenKind::String;
            }

            $out->write($kind, $text);
            $explicitKey = false;
            $pos += strlen($text);
        }
    }

    /**
     * Is the byte at $i a colon that separates a key from its value? It is when white
     * space or the end of the line follows; in a flow collection also before an indicator.
     */
    private function separates(string $code, int $i, int $flow): bool
    {
        if (($code[$i] ?? '') !== ':') {
            return false;
        }

        $next = $code[$i + 1] ?? "\n";

        return str_contains(" \t\n", $next) || $flow > 0 && str_contains(',[]{}', $next);
    }

    /**
     * The end of the double-quoted scalar at $pos. Unterminated, it runs to the end of
     * the input, as it does for a YAML parser — which also keeps the search from repeating.
     */
    private function scanDouble(string $code, int $pos, int $len, bool &$closed, int &$lastNewline): int
    {
        $i = $pos + 1;
        while ($i < $len) {
            $i += strcspn($code, "\"\\\n", $i);
            if ($i >= $len) {
                break;
            }

            $char = $code[$i];
            if ($char === '"') {
                $closed = true;

                return $i + 1;
            }
            if ($char === "\n") {
                $lastNewline = $i;
                $i++;
                continue;
            }

            // A backslash takes the next byte with it, except a line break: that one is counted first.
            $i += ($code[$i + 1] ?? '') === "\n" ? 1 : 2;
        }

        return $len;
    }

    /** The end of the single-quoted scalar at $pos; '' inside it is an escaped quote. */
    private function scanSingle(string $code, int $pos, int $len, bool &$closed, int &$lastNewline): int
    {
        $i = $pos + 1;
        while ($i < $len) {
            $i += strcspn($code, "'\n", $i);
            if ($i >= $len) {
                break;
            }

            if ($code[$i] === "\n") {
                $lastNewline = $i;
                $i++;
                continue;
            }
            if (($code[$i + 1] ?? '') !== "'") {
                $closed = true;

                return $i + 1;
            }
            $i += 2;
        }

        return $len;
    }

    /** Writes the double-quoted scalar $pos..$end, with its escapes split out as StringEscape runs. */
    private function emitDouble(string $code, int $pos, int $end, Renderer $out, TokenKind $kind): void
    {
        $start = $pos;
        $i = $pos + 1;
        while ($i < $end) {
            $i += strcspn($code, '\\', $i, $end - $i);
            if (($i + 1) >= $end) {
                break; // no backslash left, or one with nothing after it
            }

            $next = $code[$i + 1];
            if ($next >= "\x80") {
                $i++; // not an escape, and taking one byte of a character would split it
                continue;
            }

            $digits = match ($next) {
                'x' => 2,
                'u' => 4,
                'U' => 8,
                default => 0,
            };
            $escape = match (true) {
                $next === "\n" => 1, // a backslash at the end of a line joins it to the next
                $digits > 0 && strspn($code, self::HEX, $i + 2, $digits) === $digits => 2 + $digits,
                default => 2,
            };

            if ($i > $start) {
                $out->write($kind, substr($code, $start, $i - $start));
            }
            $out->write(TokenKind::StringEscape, substr($code, $i, $escape));
            $i += $escape;
            $start = $i;
        }

        if ($end > $start) {
            $out->write($kind, substr($code, $start, $end - $start));
        }
    }

    /** Writes the single-quoted scalar $pos..$end, with each '' split out as a StringEscape run. */
    private function emitSingle(string $code, int $pos, int $end, Renderer $out, TokenKind $kind): void
    {
        $start = $pos;
        $i = $pos + 1;
        while ($i < $end) {
            $i += strcspn($code, "'", $i, $end - $i);
            if (($i + 1) >= $end || $code[$i + 1] !== "'") {
                break; // the closing quote, or the end of an unterminated scalar
            }

            if ($i > $start) {
                $out->write($kind, substr($code, $start, $i - $start));
            }
            $out->write(TokenKind::StringEscape, "''");
            $i += 2;
            $start = $i;
        }

        if ($end > $start) {
            $out->write($kind, substr($code, $start, $end - $start));
        }
    }

    /**
     * The body of a block scalar whose header ends at $pos (a line break, or the end of
     * the input): every following line that is blank or indented deeper than $indent.
     * The body is one String run from its first line to its last line with text; the
     * blank lines around it are left plain. Returns the offset to continue from.
     */
    private function consumeBlockBody(string $code, int $pos, int $len, int $indent, Renderer $out): int
    {
        $first = -1;
        $end = $pos;
        $i = $pos + 1;
        while ($i < $len) {
            $spaces = strspn($code, ' ', $i);
            $content = $i + $spaces + strspn($code, " \t", $i + $spaces);
            if ($content >= $len) {
                break;
            }
            if ($code[$content] === "\n") {
                $i = $content + 1;
                continue;
            }

            if ($spaces <= $indent) {
                break;
            }
            // A body in the first column ("--- |") still ends at the next document marker.
            if ($spaces === 0 && (substr_compare($code, '---', $i, 3) === 0 || substr_compare($code, '...', $i, 3) === 0)) {
                break;
            }

            if ($first < 0) {
                $first = $i;
            }
            $end = $content + strcspn($code, "\n", $content);
            $i = $end + 1;
        }

        if ($first < 0) {
            return $pos;
        }

        $out->write(TokenKind::Plain, substr($code, $pos, $first - $pos));
        $out->write(TokenKind::String, substr($code, $first, $end - $first));

        return $end;
    }

    /**
     * Is the whole scalar a number? Integers, floats with a fraction or an exponent,
     * 0x hex, 0o octal, and the special floats .inf and .nan.
     */
    private function isNumber(string $text): bool
    {
        $len = strlen($text);
        $first = $text[0];
        if (! ($first >= '0' && $first <= '9' || $first === '-' || $first === '+' || $first === '.')) {
            return false;
        }

        if ($first === '0' && $len > 2 && ($text[1] === 'x' || $text[1] === 'o')) {
            return strspn($text, $text[1] === 'x' ? self::HEX : '01234567', 2) === ($len - 2);
        }

        $i = $first === '-' || $first === '+' ? 1 : 0;
        if (($text[$i] ?? '') === '.' && ($len - $i) === 4) {
            $word = substr($text, $i + 1);
            if ($word === 'inf' || $word === 'Inf' || $word === 'INF') {
                return true;
            }
            if ($i === 0 && ($word === 'nan' || $word === 'NaN' || $word === 'NAN')) {
                return true;
            }
        }

        $integer = strspn($text, self::DIGITS, $i);
        $i += $integer;

        $fraction = 0;
        if (($text[$i] ?? '') === '.') {
            $fraction = strspn($text, self::DIGITS, $i + 1);
            $i += 1 + $fraction;
        }
        if ($integer === 0 && $fraction === 0) {
            return false;
        }

        if ($i < $len && ($text[$i] === 'e' || $text[$i] === 'E')) {
            $i++;
            if ($i < $len && ($text[$i] === '+' || $text[$i] === '-')) {
                $i++;
            }
            $exponent = strspn($text, self::DIGITS, $i);
            if ($exponent === 0) {
                return false;
            }
            $i += $exponent;
        }

        return $i === $len;
    }
}
