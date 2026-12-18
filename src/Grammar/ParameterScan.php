<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\TokenKind;

use function count_chars;
use function implode;
use function in_array;
use function min;
use function sort;
use function str_contains;
use function strcspn;
use function strlen;
use function strpos;
use function strspn;
use function strtolower;
use function substr;
use function substr_compare;

/**
 * Reads a parameter list ahead of the {@see KeywordGrammar} scan, once, and says
 * where its parameters start: the scan then needs one comparison per name.
 *
 * A list is the `(` after a definition's name, the `(` before an arrow function's
 * arrow, a lambda's parameters up to its colon, a block's `|…|`, or the head of a
 * closure's braces up to its `in` or `->`. Every bracket
 * in it opens a frame; each frame is split into slots by its commas, and a slot
 * reads as a pattern until a `:` starts its type or a `=` its default. A name is
 * a parameter only where every frame from the list up to the name is in its
 * pattern, and what follows the name makes it the slot's parameter, by the shape
 * of the list:
 *
 *  - `last`: the name that ends the slot's pattern: `a`, `a = 1`, `a: T`, `T a`;
 *  - `colon`: the name before the slot's colon (`x: i32`, `to point: Point`), and
 *    inside a nested pattern as `last` (`(a, b): (i32, i32)`);
 *  - `first`: the slot's first name, followed by its type or a comma (Go `a, b int`).
 *
 * Strings and comments are skipped with the grammar's own delimiters. A list is
 * read only so far ({@see MAX_LIST}), and the reads of one input before any offset
 * together read at most a few times as many bytes as lie before it
 * ({@see budgetAt()}), so hostile input stays linear. A list that opens while the
 * reads before it are over that budget is not read; the budget grows with the
 * offset, so a stretch of lists that were never closed delays the lists after it
 * by a few hundred bytes, never for the rest of the input.
 *
 * @internal
 */
final class ParameterScan
{
    private const int PATTERN = 0;

    private const int TYPE = 1;

    private const int DEFAULT = 2;

    /** A list longer than this is not one: the input was cut, or the bracket was something else. */
    public const int MAX_LIST = 2048;

    /** Brackets nested deeper than this are not a parameter list. */
    private const int MAX_DEPTH = 32;

    /** Where the list just read closed: its closing bracket, `|` or colon. */
    public int $closedAt = -1;

    /** The bytes read so far, against {@see budgetAt()}. */
    private int $spent = 0;

    /** The bytes the reader stops at: names, brackets, separators, quotes and comment openers. */
    private readonly string $stops;

    /** @var array<string, TokenKind> */
    private readonly array $lookup;

    private readonly bool $caseSensitive;

    private readonly bool $capitalizedTypes;

    /** @var list<string> */
    private readonly array $quotes;

    /** @var list<string> */
    private readonly array $lineComments;

    /** @var list<array{string, string}> */
    private readonly array $blockComments;

    public function __construct(
        GrammarConfig $config,
        private readonly string $identChars,
        private readonly string $identStart,
    ) {
        $this->lookup = $config->lookup;
        $this->caseSensitive = $config->caseSensitive;
        $this->capitalizedTypes = $config->capitalizedTypes;
        $quotes = $config->stringDelimiters;
        foreach ($config->multilineStrings as $delimiter) {
            if (strlen($delimiter) !== 1) {
                continue;
            }
            $quotes[] = $delimiter;
        }
        $this->quotes = $quotes;
        $this->lineComments = $config->lineComments;
        $blockComments = $config->blockComments;
        if ($config->docComment !== null) {
            $blockComments[] = $config->docComment;
        }
        $this->blockComments = $blockComments;

        $stops = $identStart . '()[]{},=:<>|?;' . implode('', $quotes);
        foreach ($this->lineComments as $opener) {
            $stops .= $opener[0];
        }
        foreach ($blockComments as [$opener]) {
            $stops .= $opener[0];
        }
        $this->stops = count_chars($stops, 3);
    }

    /**
     * The offsets where the list opening at $open starts its parameters, in order,
     * or null when it does not close within reach, is not a list (a `;` outside braces and brackets), or,
     * with $arrow, is not followed by that arrow. $root is the list's bracket: `(`,
     * `|`, `L` for a lambda's list, which starts after its keyword at $open and
     * ends at a colon, or `C` for a closure's, which starts after $open and ends
     * on the same line at $arrow, the closure's `in` or `->`. {@see $closedAt} is
     * set to where the list closed.
     *
     * @return list<int>|null
     */
    public function read(string $code, int $open, string $root, string $shape, string $arrow = ''): ?array
    {
        if ($this->spent > self::budgetAt($open)) {
            return null;
        }
        $len = strlen($code);
        $limit = min($len, $open + self::MAX_LIST);
        $closure = $root === 'C';
        if ($closure) {
            $limit = $open + 1 + strcspn($code, "\n", $open + 1, $limit - $open - 1);
        }
        $stops = $this->stops;
        $identChars = $this->identChars;
        $lookup = $this->lookup;
        $chars = [$root];
        $regions = [self::PATTERN];
        // The deepest frame at or below each frame whose slot is past its pattern, or -1.
        $broken = [-1];
        $named = [false];
        $top = 0;
        $starts = [];
        // With `first`: which frames are lists (the list itself, a function type's `func(…)`), and,
        // for each, whether a slot names its type and the names that stand before a comma.
        $lists = [true];
        $typed = [false];
        $untyped = [[]];
        $merged = false;
        $i = $root === 'L' ? $open : $open + 1;
        while ($i < $limit) {
            $i += strcspn($code, $stops, $i, $limit - $i);
            if ($i >= $limit) {
                break;
            }
            $byte = $code[$i];

            // A name: only one in a pattern can be a parameter, and only where what follows makes it the slot's.
            if (str_contains($this->identStart, $byte)) {
                $start = $i;
                $i += strspn($code, $identChars, $i);
                // Swift's `in` ends the closure's list.
                if ($closure && $top === 0 && ($i - $start) === 2 && $arrow === 'in' && substr_compare($code, 'in', $start, 2) === 0) {
                    return $this->closeAt($start, $open, $starts);
                }
                if ($broken[$top] >= 0) {
                    continue;
                }
                // A lone `_` binds nothing: `|_| 0`, `(_, x)`, Go's `_ int`.
                $blank = ($i - $start) === 1 && $byte === '_';
                $next = $i + strspn($code, " \t", $i);
                $after = $code[$next] ?? '';
                if ($shape === 'first') {
                    // Go has no patterns: a slot is its name and type, and nothing nested names a
                    // parameter but a function type's own list (`f func(a, b int) bool`).
                    if ($named[$top] || ! $lists[$top]) {
                        continue;
                    }
                    $listed = $lookup[substr($code, $start, $i - $start)] ?? null;
                    if ($listed === TokenKind::Keyword) {
                        continue;
                    }
                    $named[$top] = true;
                    // `a, b int`: a name before a comma is a parameter only if another slot names its type;
                    // in `func(Reader, int)` every slot is a type.
                    if ($after === ',') {
                        if (! $blank) {
                            $untyped[$top][] = $start;
                        }
                        continue;
                    }
                    if (! ($next > $i && $after !== '' && str_contains($this->identStart . '*[.<', $after))) {
                        continue;
                    }
                    $typed[$top] = true;
                    if ($blank) {
                        continue;
                    }
                } else {
                    if ($blank) {
                        continue;
                    }
                    $following = $code[$next + 1] ?? '';
                    if ($top === 0 && $shape === 'colon') {
                        $is = $after === ':' && $following !== ':' || $after === '?' && $following === ':';
                    } else {
                        $char = $chars[$top];
                        $is = match ($after) {
                            ',' => $char !== '<',
                            ')' => $char === '(',
                            ']' => $char === '[',
                            '}' => $char === '{',
                            '|' => $char === '|' && $following !== '|',
                            '=' => $following !== '=' && $following !== '>' && $char !== '<',
                            ':' => ($char === '(' || $char === '|' || $char === 'L' || $char === 'C') && $following !== ':',
                            '?' => $char === '(' && ($following === ':' || $following === ',' || $following === ')' || $following === '='),
                            default => $char === 'C' && $this->endsClosure($code, $next, $arrow),
                        };
                    }
                    if (! $is) {
                        continue;
                    }
                    $word = substr($code, $start, $i - $start);
                    $listed = $lookup[$this->caseSensitive ? $word : strtolower($word)] ?? null;
                    // A capitalized name in a list read this way is a type: `(A, B) => C`.
                    if ($shape === 'last' && $this->capitalizedTypes && $word[0] >= 'A' && $word[0] <= 'Z') {
                        continue;
                    }
                }
                // A keyword, type or constant is no parameter, nor a member (`this.x`).
                if ($listed !== null && $listed !== TokenKind::Function || $start > 0 && $code[$start - 1] === '.' && ($code[$start - 2] ?? '') !== '.') {
                    continue;
                }
                $starts[] = $start;
                continue;
            }

            switch ($byte) {
                case '(':
                case '[':
                case '{':
                    if (($top + 1) >= self::MAX_DEPTH) {
                        return $this->giveUp($i - $open);
                    }
                    $top++;
                    $chars[$top] = $byte;
                    $regions[$top] = self::PATTERN;
                    $broken[$top] = $broken[$top - 1];
                    $named[$top] = false;
                    $lists[$top] = $shape === 'first' && $byte === '(' && $this->followsFunc($code, $i);
                    $typed[$top] = false;
                    $untyped[$top] = [];
                    break;
                case ')':
                case ']':
                case '}':
                    $want = match ($byte) {
                        ')' => '(',
                        ']' => '[',
                        default => '{',
                    };
                    // A `<` that compared, or a bracket left open, closes with the one around it.
                    while ($top > 0 && $chars[$top] !== $want) {
                        $top--;
                    }
                    if ($chars[$top] !== $want) {
                        return $this->giveUp($i - $open);
                    }
                    if ($lists[$top] && $typed[$top] && $untyped[$top] !== []) {
                        $starts = [...$starts, ...$untyped[$top]];
                        $merged = true;
                    }
                    if ($top === 0) {
                        $this->closedAt = $i;
                        $this->spent += $i - $open;
                        if ($merged) {
                            sort($starts);
                        }

                        return $arrow === '' || $this->arrowFollows($code, $i, $arrow) ? $starts : null;
                    }
                    $top--;
                    break;
                case '|':
                    if ($top === 0 && $root === '|') {
                        $this->closedAt = $i;
                        $this->spent += $i - $open;

                        return $starts;
                    }
                    break;
                case ',':
                    if ($chars[$top] !== '<') {
                        $regions[$top] = self::PATTERN;
                        $broken[$top] = $top > 0 ? $broken[$top - 1] : -1;
                        $named[$top] = false;
                    }
                    break;
                case '=':
                    $next = $code[$i + 1] ?? '';
                    if ($next === '=' || $next === '>') {
                        // `==`, `=>`: an operator, not a default.
                        $i++;
                    } elseif ($chars[$top] !== '<' && ! str_contains('=!<>+-*/%&|^:', $code[$i - 1])) {
                        $regions[$top] = self::DEFAULT;
                        $broken[$top] = $top;
                    }
                    break;
                case ':':
                    if (($code[$i + 1] ?? '') === ':') {
                        $i++; // a path, `a::b`
                    } elseif ($top === 0 && $root === 'L') {
                        $this->closedAt = $i;
                        $this->spent += $i - $open;

                        return $starts;
                    } elseif ($chars[$top] === '(' || $chars[$top] === '|' || $chars[$top] === 'L' || $chars[$top] === 'C') {
                        // In braces a colon follows a key; in a list it starts the type.
                        $regions[$top] = self::TYPE;
                        $broken[$top] = $top;
                    }
                    break;
                case '<':
                    // Generics, in a type: `Map<K, V>`. Not `<=` or Go's `<-chan`.
                    if ($regions[$top] === self::TYPE && ! str_contains('=-', $code[$i + 1] ?? '=')) {
                        if (($top + 1) >= self::MAX_DEPTH) {
                            return $this->giveUp($i - $open);
                        }
                        $top++;
                        $chars[$top] = '<';
                        $regions[$top] = self::TYPE;
                        $broken[$top] = $top;
                        $named[$top] = false;
                        $lists[$top] = false;
                        $typed[$top] = false;
                        $untyped[$top] = [];
                    }
                    break;
                case '>':
                    if ($chars[$top] === '<' && ! str_contains('-=', $code[$i - 1])) {
                        $top--;
                    } elseif ($closure && $top === 0 && $code[$i - 1] === '-') {
                        // Kotlin's `->` ends the closure's list; in Swift a return type follows it.
                        if ($arrow === '->') {
                            return $this->closeAt($i - 1, $open, $starts);
                        }
                        $regions[0] = self::TYPE;
                        $broken[0] = 0;
                    }
                    break;
                case ';':
                    // Only a type in braces or brackets holds one (`{ x: number; }`, `[u8; 32]`); in
                    // the list itself or in parentheses it ends a statement: `for (a; b; c)`, or a list cut off.
                    if ($root !== '|' && ($top === 0 || $chars[$top] === '(')) {
                        return $this->giveUp($i - $open);
                    }
                    break;
                case '?':
                    break;
                default:
                    $i = $this->skip($code, $i, $limit);
                    continue 2;
            }
            $i++;
        }

        return $this->giveUp($limit - $open);
    }

    /**
     * Whether the closure list's $terminator starts at $at: the arrow `->`, or the
     * word `in`.
     */
    public function endsClosure(string $code, int $at, string $terminator): bool
    {
        if ($terminator === 'in') {
            return substr_compare($code, 'in', $at, 2) === 0 && ! str_contains($this->identChars, $code[$at + 2] ?? ' ');
        }

        return $terminator !== '' && substr_compare($code, $terminator, $at, strlen($terminator)) === 0;
    }

    /**
     * A closure's list that ended at $at: where it closed is set, what it cost
     * counted, and its parameters returned.
     *
     * @param list<int> $starts
     * @return list<int>
     */
    private function closeAt(int $at, int $open, array $starts): array
    {
        $this->closedAt = $at;
        $this->spent += $at - $open;

        return $starts;
    }

    /** Whether the arrow follows the list's closer at $at, directly or after a return type on the same line (`): T =>`). */
    private function arrowFollows(string $code, int $at, string $arrow): bool
    {
        $next = $at + 1 + strspn($code, " \t", $at + 1);
        if (substr_compare($code, $arrow, $next, 2) === 0) {
            return true;
        }
        if (($code[$next] ?? '') !== ':' || ($code[$next + 1] ?? '') === ':') {
            return false;
        }
        $window = substr($code, $next, 200);

        return str_contains(substr($window, 0, strcspn($window, ";\n")), $arrow);
    }

    /** Whether the `(` at $at directly follows the keyword `func`: the list of a Go function type or literal. */
    private function followsFunc(string $code, int $at): bool
    {
        $end = $at;
        while ($end > 0 && ($code[$end - 1] === ' ' || $code[$end - 1] === "\t")) {
            $end--;
        }

        return $end >= 4 && substr_compare($code, 'func', $end - 4, 4) === 0 && ($end === 4 || ! str_contains($this->identChars, $code[$end - 5]));
    }

    /** How many bytes the reads of lists that open before $offset may read together. */
    private static function budgetAt(int $offset): int
    {
        return (4 * $offset) + 65_536;
    }

    /** A list that was not one: what it cost is counted, and nothing is found. */
    private function giveUp(int $bytes): null
    {
        $this->spent += $bytes;

        return null;
    }

    /** Past the string or comment starting at $i, or past the byte when none starts there. */
    private function skip(string $code, int $i, int $limit): int
    {
        foreach ($this->lineComments as $opener) {
            if (substr_compare($code, $opener, $i, strlen($opener)) === 0) {
                return $i + strcspn($code, "\n", $i, $limit - $i);
            }
        }
        foreach ($this->blockComments as [$opener, $closer]) {
            if (substr_compare($code, $opener, $i, strlen($opener)) !== 0) {
                continue;
            }
            // Searched for within the list's reach only, so an unclosed comment costs no more than the list.
            $end = strpos(substr($code, $i + strlen($opener), $limit - $i), $closer);

            return $end === false ? $limit : $i + strlen($opener) + $end + strlen($closer);
        }
        $quote = $code[$i];
        if (! in_array($quote, $this->quotes, true)) {
            return $i + 1;
        }
        // To the closing quote, past escapes; a quote other than a backtick stops at the line's end.
        $stops = $quote . '\\' . ($quote === '`' ? '' : "\n");
        $j = $i + 1;
        while ($j < $limit) {
            $j += strcspn($code, $stops, $j, $limit - $j);
            $byte = $code[$j] ?? '';
            if ($byte === '\\') {
                $j += 2;
                continue;
            }

            return $byte === $quote ? $j + 1 : $j;
        }

        return $limit;
    }
}
