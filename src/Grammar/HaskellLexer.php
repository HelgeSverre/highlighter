<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for Haskell.
 *
 * What a declarative config cannot do, and this lexer does:
 *
 *   - `{- … -}` comments nest, `{-# … #-}` is a pragma, `{-|` and `-- |` are Haddock;
 *   - `--` starts a comment only when the whole run of symbol characters is dashes,
 *     so `-->` and `|--` are operators;
 *   - a quote is a character literal only when a character (or escape) and a closing
 *     quote follow; primes inside names (`foldl'`) belong to the name;
 *   - `name :: Type` makes the name a function definition, but only outside brackets;
 *     inside braces it is a record field, inside parentheses a plain annotation;
 *   - a line that starts with a name and reaches a lone `=` (or a guard `|`) through
 *     nothing but patterns is an equation: the name is a definition and the names in
 *     its argument patterns are parameters, as are those between a lambda's `\` and
 *     its arrow. A binding without arguments is a definition only at the left margin,
 *     where it is a top-level value; inside `let` and `where` it is a local variable;
 *   - `qualified`, `as` and `hiding` are keywords only inside an import declaration;
 *   - qualifiers (`Data.Map.`) and constructors are types.
 *
 * Single pass. Every lookahead is bounded by the token it belongs to, or memoized.
 */
final class HaskellLexer implements Grammar
{
    private const array KEYWORDS = [
        'module' => true,
        'where' => true,
        'import' => true,
        'data' => true,
        'newtype' => true,
        'type' => true,
        'class' => true,
        'instance' => true,
        'deriving' => true,
        'let' => true,
        'in' => true,
        'case' => true,
        'of' => true,
        'if' => true,
        'then' => true,
        'else' => true,
        'do' => true,
        'infix' => true,
        'infixl' => true,
        'infixr' => true,
        'default' => true,
        'foreign' => true,
    ];

    /** Words that are keywords only on an import line. */
    private const array IMPORT_WORDS = ['qualified' => true, 'as' => true, 'hiding' => true];

    private const string SYMBOLS = '!#$%&*+./<=>?@\\^|-:~';

    private const string ESCAPE_NAME = '/\G(?:NUL|SOH|STX|ETX|EOT|ENQ|ACK|BEL|BS|HT|LF|VT|FF|CR|SO|SI|DLE|DC1|DC2|DC3|DC4|NAK|SYN|ETB|CAN|EM|SUB|ESC|FS|GS|RS|US|SP|DEL)/';

    private const string NUMBER = '/\G(?:0[xX][0-9a-fA-F_]+|0[oO][0-7_]+|0[bB][01_]+|[0-9][0-9_]*(?:\.[0-9][0-9_]*)?(?:[eE][+-]?[0-9][0-9_]*)?)/';

    /** `a, b ::` at the start of a line, after the first name. */
    private const string SIGNATURE_LIST = '/\G[ \t]*(?:,[ \t]*(?:[a-z_][A-Za-z0-9_\']*|\([!#$%&*+.\/<=>?@\\\\^|~:-]+\))[ \t]*)+::(?![!#$%&*+.\/<=>?@\\\\^|~:-])/';

    /** `(<+>) ::` */
    private const string SIGNATURE_OPERATOR = '/\G\(([!#$%&*+.\/<=>?@\\\\^|~:-]+)\)[ \t]*::(?![!#$%&*+.\/<=>?@\\\\^|~:-])/';

    /** How far past a name after `let` or `where` the look for its `=` goes. */
    private const int MAX_BINDING = 256;

    /** Every printable ASCII byte starts some token; the rest is plain. */
    private const string PRINTABLE = '!"#$%&\'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~';

    /** Bytes a name is made of: ASCII letters, digits, underscore, prime, and every non-ASCII byte. */
    private readonly string $ident;

    public function __construct()
    {
        $this->ident = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_'" . implode('', array_map(chr(...), range(128, 255)));
    }

    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;

        $lineStart = true; // only blanks since the last line break
        $inImport = false;
        $stack = []; // open brackets, innermost last
        $listEnd = 0; // end of the `a, b ::` list being written
        $noPragmaEnd = false; // no `#-}` anywhere after some point, so none after a later one either
        $parametersEnd = 0; // end of the left-hand side of the equation being written
        $bindingNext = false; // the last token was `let` or `where`, so a binding may start here
        $lambda = -1; // the bracket depth of the lambda head being written, or -1

        while ($pos < $len) {
            $b = $code[$pos];

            if ($pos === 0 || $code[$pos - 1] === "\n") {
                $inImport = $inImport && ($b === ' ' || $b === "\t" || $b === "\n" || $b === "\r");
            }

            if (! str_contains(self::PRINTABLE, $b)) {
                $run = strcspn($code, self::PRINTABLE, $pos);
                $text = substr($code, $pos, $run);
                $out->write(TokenKind::Plain, $text);
                $nl = strrpos($text, "\n");
                $tail = $nl === false ? $text : substr($text, $nl + 1);
                $blank = strspn($tail, " \t\r\f\v") === strlen($tail);
                $lineStart = $nl === false ? $lineStart && $blank : $blank;
                $pos += $run;

                continue;
            }

            $wasLineStart = $lineStart;
            $lineStart = false;
            $binding = $bindingNext;
            $bindingNext = false;
            $next = $code[$pos + 1] ?? '';

            if ($b === '{' && $next === '-') {
                if (($code[$pos + 2] ?? '') === '#' && ! $noPragmaEnd) {
                    $end = strpos($code, '#-}', $pos + 3);
                    if ($end === false) {
                        $noPragmaEnd = true;
                    } else {
                        $out->write(TokenKind::Annotation, substr($code, $pos, $end + 3 - $pos));
                        $pos = $end + 3;

                        continue;
                    }
                }

                $end = $this->blockCommentEnd($code, $pos, $len);
                $doc = ($code[$pos + 2] ?? '') === '|' || ($code[$pos + 2] ?? '') === ' ' && in_array($code[$pos + 3] ?? '', ['|', '^'], true);
                CommentScan::write($out, substr($code, $pos, $end - $pos), $doc ? TokenKind::DocComment : TokenKind::Comment);
                $pos = $end;

                continue;
            }

            if ($b === '"') {
                $pos = $this->string($code, $pos, $out);

                continue;
            }

            if ($b === "'") {
                $end = $this->character($code, $pos, $out);
                if ($end === 0) {
                    $out->write(TokenKind::Plain, "'");
                    $end = $pos + 1;
                }

                $pos = $end;

                continue;
            }

            if ($b === '`') {
                $name = strspn($code, $this->ident . '.', $pos + 1);
                $run = $name > 0 && ($code[$pos + 1 + $name] ?? '') === '`' ? $name + 2 : 1;
                $out->write(TokenKind::Operator, substr($code, $pos, $run));
                $pos += $run;

                continue;
            }

            if (str_contains('()[]{},;', $b)) {
                if ($b === '(' && $wasLineStart && $stack === []) {
                    $end = $this->operatorSignature($code, $pos, $out);
                    if ($end > 0) {
                        $pos = $end;

                        continue;
                    }
                }

                if ($b === '(' || $b === '[' || $b === '{') {
                    $stack[] = $b;
                } elseif ($b === ')' || $b === ']' || $b === '}') {
                    array_pop($stack);
                    if (count($stack) < $lambda) {
                        $lambda = -1;
                    }
                } elseif (count($stack) === $lambda) {
                    $lambda = -1;
                }

                $out->write(TokenKind::Punctuation, $b);
                $pos++;

                continue;
            }

            if ($b >= '0' && $b <= '9') {
                preg_match(self::NUMBER, $code, $m, 0, $pos);
                $out->write(TokenKind::Number, $m[0]);
                $pos += strlen($m[0]);

                continue;
            }

            if (str_contains(self::SYMBOLS, $b)) {
                $run = strspn($code, self::SYMBOLS, $pos);
                if ($run >= 2 && strspn($code, '-', $pos) === $run) {
                    $after = $pos + $run;
                    $mark = $after + strspn($code, " \t", $after);
                    $doc = $mark > $after && ($code[$mark] ?? '') !== '' && ($code[$mark] === '|' || $code[$mark] === '^');
                    $end = $after + strcspn($code, "\r\n", $after);
                    CommentScan::write($out, substr($code, $pos, $end - $pos), $doc ? TokenKind::DocComment : TokenKind::Comment);
                    $pos = $end;

                    continue;
                }

                $operator = substr($code, $pos, $run);
                if ($operator === '\\') {
                    $lambda = count($stack);
                } elseif (count($stack) === $lambda && $operator !== '@' && $operator !== '~' && $operator !== '!') {
                    $lambda = -1;
                }

                $out->write(TokenKind::Operator, $operator);
                $pos += $run;

                continue;
            }

            // Letters and the underscore.
            if ($b >= 'A' && $b <= 'Z') {
                $pos = $this->qualified($code, $pos, $out);

                continue;
            }

            $run = strspn($code, $this->ident, $pos);
            $word = substr($code, $pos, $run);
            $after = $pos + $run;

            if (self::KEYWORDS[$word] ?? false) {
                if ($word === 'import') {
                    $inImport = true;
                }

                $bindingNext = $word === 'let' || $word === 'where';
                $lambda = -1;
                $out->write(TokenKind::Keyword, $word);
            } elseif ($inImport && (self::IMPORT_WORDS[$word] ?? false)) {
                $out->write(TokenKind::Keyword, $word);
            } elseif ($pos < $parametersEnd || $lambda >= 0) {
                // In a record pattern `P{field = x}` the field is matched and only `x` is bound.
                $equals = $after + strspn($code, " \t", $after);
                $field = end($stack) === '{' && ($code[$equals] ?? '') === '=' && ! str_contains(self::SYMBOLS, $code[$equals + 1] ?? ' ');
                // A lone `_` matches and binds nothing.
                $kind = match (true) {
                    $field => TokenKind::Property,
                    $word === '_' => TokenKind::Plain,
                    default => TokenKind::Parameter,
                };
                $out->write($kind, $word);
            } else {
                $kind = TokenKind::Plain;
                $top = $stack === [] ? '' : $stack[array_key_last($stack)];
                if ($top === '' || $top === '{') {
                    $colons = $after + strspn($code, " \t", $after);
                    if (($code[$colons] ?? '') === ':' && ($code[$colons + 1] ?? '') === ':' && ! str_contains(self::SYMBOLS, $code[$colons + 2] ?? ' ')) {
                        $kind = $top === '{' ? TokenKind::Property : TokenKind::FunctionDefinition;
                    } elseif ($top === '' && ($code[$colons] ?? '') === ',') {
                        if ($pos < $listEnd) {
                            $kind = TokenKind::FunctionDefinition;
                        } elseif ($wasLineStart && preg_match(self::SIGNATURE_LIST, $code, $m, 0, $after) === 1) {
                            $kind = TokenKind::FunctionDefinition;
                            $listEnd = $after + strlen($m[0]);
                        }
                    }
                }

                if ($kind === TokenKind::Plain && ($wasLineStart || $binding) && $top === '') {
                    // After `let` and `where` the look may start many times on one line, so it is cut short there.
                    [$end, $arguments] = $this->equation($code, $after, $wasLineStart ? $len : min($len, $after + self::MAX_BINDING));
                    if ($end > 0) {
                        $parametersEnd = $end;
                        if ($arguments || $pos === 0 || $code[$pos - 1] === "\n") {
                            $kind = TokenKind::FunctionDefinition;
                        }
                    }
                }

                $out->write($kind, $word);
            }

            $pos = $after;
        }
    }

    /** Writes `(<+>) ::` at the start of a line and returns where the name ends, or 0 when it is not one. */
    private function operatorSignature(string $code, int $pos, Renderer $out): int
    {
        if (preg_match(self::SIGNATURE_OPERATOR, $code, $m, 0, $pos) !== 1) {
            return 0;
        }

        $out->write(TokenKind::Punctuation, '(');
        $out->write(TokenKind::FunctionDefinition, $m[1]);
        $out->write(TokenKind::Punctuation, ')');

        return $pos + strlen($m[1]) + 2;
    }

    /**
     * Where the left-hand side of the equation whose name ends at $at ends: at its lone `=`
     * or guard `|`, or at the line break before an indented line that starts with one. 0
     * when the rest of the line (up to $len) is not made of argument patterns. Also whether
     * there are any. The look never leaves the line, and runs only for a name that starts
     * one or follows `let` or `where`.
     *
     * @return array{int, bool}
     */
    private function equation(string $code, int $at, int $len): array
    {
        $depth = 0;
        $arguments = false;
        $i = $at;

        while ($i < $len) {
            $i += strspn($code, " \t", $i);
            if ($i >= $len) {
                return [0, false];
            }

            $c = $code[$i];

            if ($c === "\n" || $c === "\r") {
                $next = $i + ($c === "\r" && ($code[$i + 1] ?? '') === "\n" ? 2 : 1);
                $indent = strspn($code, " \t", $next);
                $mark = $next + $indent;
                $continued = $indent > 0 && $depth === 0 && in_array($code[$mark] ?? '', ['=', '|'], true) && ! str_contains(self::SYMBOLS, $code[$mark + 1] ?? ' ');

                return $continued ? [$i, $arguments] : [0, false];
            }

            if (str_contains($this->ident, $c)) {
                $i += strspn($code, $this->ident, $i);
                $arguments = true;

                continue;
            }

            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
                $arguments = true;
                $i++;

                continue;
            }

            if ($c === ')' || $c === ']' || $c === '}') {
                if (--$depth < 0) {
                    return [0, false];
                }
                $i++;

                continue;
            }

            if ($c === '"') {
                $j = $i + 1;
                while (true) {
                    $j += strcspn($code, "\"\\\n", $j);
                    $q = $code[$j] ?? "\n";
                    if ($q === "\n") {
                        return [0, false];
                    }
                    $j += $q === '\\' ? 2 : 1;
                    if ($q === '"') {
                        break;
                    }
                }
                $i = $j;
                $arguments = true;

                continue;
            }

            if ($c === "'") {
                $close = $i + 2 + strcspn($code, "'\n", $i + 2, 8);
                if (($code[$close] ?? '') !== "'") {
                    return [0, false];
                }
                $i = $close + 1;
                $arguments = true;

                continue;
            }

            if (($c === ',' || $c === ';') && $depth > 0) {
                $i++;

                continue;
            }

            if (! str_contains(self::SYMBOLS, $c)) {
                return [0, false];
            }

            $run = strspn($code, self::SYMBOLS, $i);
            $symbol = substr($code, $i, $run);
            if (strspn($symbol, '-') === $run && $run >= 2) {
                return [0, false];
            }
            if ($depth === 0) {
                if ($symbol === '=' || $symbol === '|') {
                    return [$i, $arguments];
                }
                if ($symbol !== '@' && $symbol !== '~' && $symbol !== '!') {
                    return [0, false];
                }
            }
            $i += $run;
        }

        return [0, false];
    }

    /**
     * A constructor or module name, with any qualifier in front of it. A qualifier in front of
     * a lowercase name is written as a type and the name is left to the main loop.
     *
     * @return int where the lexer continues
     */
    private function qualified(string $code, int $pos, Renderer $out): int
    {
        $end = $pos + strspn($code, $this->ident, $pos);
        while (($code[$end] ?? '') === '.') {
            $first = $code[$end + 1] ?? '';
            if ($first >= 'A' && $first <= 'Z') {
                $end += 1 + strspn($code, $this->ident, $end + 1);

                continue;
            }

            if ($first >= 'a' && $first <= 'z' || $first === '_') {
                $out->write(TokenKind::Type, substr($code, $pos, $end + 1 - $pos));

                return $end + 1;
            }

            break;
        }

        $out->write(TokenKind::Type, substr($code, $pos, $end - $pos));

        return $end;
    }

    /** The offset after the (nested) comment opened at $pos; the end of input when it never closes. */
    private function blockCommentEnd(string $code, int $pos, int $len): int
    {
        $i = $pos + 2;
        $depth = 1;
        $open = strpos($code, '{-', $i);
        $close = strpos($code, '-}', $i);

        while ($close !== false) {
            if ($open !== false && $open < $close) {
                $depth++;
                $i = $open + 2;
                $open = strpos($code, '{-', $i);
                if ($close < $i) {
                    $close = strpos($code, '-}', $i);
                }

                continue;
            }

            $depth--;
            $i = $close + 2;
            if ($depth === 0) {
                return $i;
            }

            $close = strpos($code, '-}', $i);
        }

        return $len;
    }

    /** Writes the string literal at $pos, escapes apart, and returns where it ends. A string stops at a line break. */
    private function string(string $code, int $pos, Renderer $out): int
    {
        $i = $pos + 1;
        $start = $pos;

        while (true) {
            $i += strcspn($code, "\"\\\n", $i);
            $c = $code[$i] ?? '';

            if ($c === '\\') {
                if ($i > $start) {
                    $out->write(TokenKind::String, substr($code, $start, $i - $start));
                }

                $esc = $this->escapeLength($code, $i, true);
                $out->write(TokenKind::StringEscape, substr($code, $i, $esc));
                $i += $esc;
                $start = $i;

                continue;
            }

            if ($c === '"') {
                $i++;
            }

            if ($i > $start) {
                $out->write(TokenKind::String, substr($code, $start, $i - $start));
            }

            return $i;
        }
    }

    /**
     * Writes the character literal at $pos and returns where it ends, or 0 when the quote is
     * not one (a promoted constructor, a Template Haskell name quote).
     */
    private function character(string $code, int $pos, Renderer $out): int
    {
        $i = $pos + 1;
        $c = $code[$i] ?? '';

        if ($c === '\\') {
            $esc = $this->escapeLength($code, $i, false);
            if ($esc === 0 || ($code[$i + $esc] ?? '') !== "'") {
                return 0;
            }

            $out->write(TokenKind::String, "'");
            $out->write(TokenKind::StringEscape, substr($code, $i, $esc));
            $out->write(TokenKind::String, "'");

            return $i + $esc + 1;
        }

        if ($c === '' || $c === "'" || $c === "\n" || $c === "\r") {
            return 0;
        }

        $j = $i + 1;
        if ($c >= "\xc0") {
            for ($n = 0; $n < 3 && (ord($code[$j] ?? 'a') & 0xC0) === 0x80; $n++) {
                $j++;
            }
        }

        if (($code[$j] ?? '') !== "'") {
            return 0;
        }

        $out->write(TokenKind::String, substr($code, $pos, $j + 1 - $pos));

        return $j + 1;
    }

    /**
     * The length of the escape whose backslash is at $i. A backslash followed by white space
     * and another backslash is a string gap, which only a string has.
     */
    private function escapeLength(string $code, int $i, bool $gaps): int
    {
        $c = $code[$i + 1] ?? '';

        if ($c === '') {
            return $gaps ? 1 : 0;
        }

        if ($c === ' ' || $c === "\t" || $c === "\n" || $c === "\r") {
            if (! $gaps) {
                return 0;
            }

            $j = $i + 1 + strspn($code, " \t\r\n", $i + 1);

            return ($code[$j] ?? '') === '\\' ? $j + 1 - $i : 1;
        }

        if ($c >= '0' && $c <= '9') {
            return 1 + strspn($code, '0123456789', $i + 1);
        }

        if ($c === 'x' || $c === 'X') {
            $n = strspn($code, '0123456789abcdefABCDEF', $i + 2);

            return $n > 0 ? 2 + $n : 2;
        }

        if ($c === 'o' || $c === 'O') {
            $n = strspn($code, '01234567', $i + 2);

            return $n > 0 ? 2 + $n : 2;
        }

        if ($c === '^') {
            return ($code[$i + 2] ?? '') !== '' ? 3 : 2;
        }

        if ($c >= 'A' && $c <= 'Z' && preg_match(self::ESCAPE_NAME, $code, $m, 0, $i + 1) === 1) {
            return 1 + strlen($m[0]);
        }

        return 2;
    }
}
