<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for Sema (https://sema-lang.com), a Lisp with LLM primitives.
 *
 * A Lisp has almost no keywords at the token level — what a symbol means depends on
 * where it stands — so this follows the reader's own rules and adds position:
 *
 *   - the symbol at the head of a list is a special form (`define`, `match`, `defagent`),
 *     an operator (`+`, `<=`) or a call; anywhere else it is plain data;
 *   - a quoted list (`'(a b c)`) is data, so its head is not a call;
 *   - the name after a function definition form (`defn`, `(define (name …) …)`) is a
 *     definition and a variable definition's a variable; the names in the parameter
 *     list of a definition, `lambda` or `fn` are parameters, and `let` bindings and
 *     `define-values` names are variables;
 *   - the clauses of `match`, `cond` and `case` start with a pattern, not a call;
 *   - `:keyword`, `#t`/`#f`/`nil`, `#\a` characters, `#"regex"` literals, `#x1F`
 *     numbers and the short-lambda arguments `%`, `%1`, `%&` are recognized as such;
 *     given the registry, a regex literal's pattern is read by the regex grammar;
 *   - `f"…${expr}…"` strings hand each interpolation back to this lexer.
 *
 * Single pass; runs stream straight to the renderer and every byte is emitted once.
 */
final class SemaLexer implements Grammar
{
    private const string LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    private const string DIGITS = '0123456789';

    /** Bytes of a multi-byte UTF-8 character: letters in any script are symbol characters. */
    private const string NON_ASCII = "\x80\x81\x82\x83\x84\x85\x86\x87\x88\x89\x8a\x8b\x8c\x8d\x8e\x8f\x90\x91\x92\x93\x94\x95\x96\x97\x98\x99\x9a\x9b\x9c\x9d\x9e\x9f\xa0\xa1\xa2\xa3\xa4\xa5\xa6\xa7\xa8\xa9\xaa\xab\xac\xad\xae\xaf\xb0\xb1\xb2\xb3\xb4\xb5\xb6\xb7\xb8\xb9\xba\xbb\xbc\xbd\xbe\xbf\xc0\xc1\xc2\xc3\xc4\xc5\xc6\xc7\xc8\xc9\xca\xcb\xcc\xcd\xce\xcf\xd0\xd1\xd2\xd3\xd4\xd5\xd6\xd7\xd8\xd9\xda\xdb\xdc\xdd\xde\xdf\xe0\xe1\xe2\xe3\xe4\xe5\xe6\xe7\xe8\xe9\xea\xeb\xec\xed\xee\xef\xf0\xf1\xf2\xf3\xf4\xf5\xf6\xf7\xf8\xf9\xfa\xfb\xfc\xfd\xfe\xff";

    /** What the reader accepts inside a symbol. */
    private const string SYMBOL = self::LETTERS . self::DIGITS . '+-*/!?<>=_&%^~.#' . self::NON_ASCII;

    /** Forms that define a named function, macro, tool, agent, …: the next symbol is that name. */
    private const array FUNCTION_DEFINITIONS = [
        'defn',
        'defun',
        'defmacro',
        'define-syntax',
        'define-record-type',
        'defagent',
        'deftool',
        'defworkflow',
        'defpolicy',
        'defmulti',
        'defmethod',
    ];

    /** Forms that bind a variable — or, written `(define (name args) …)`, a function. */
    private const array VARIABLE_DEFINITIONS = ['define', 'def', 'set!'];

    private const string SPECIAL_FORMS =
        'define def define-values defn defun defmacro define-syntax define-record-type defagent deftool defworkflow '
            . 'defpolicy defmulti defmethod lambda fn let let* letrec let-values let*-values if if-let when when-let '
            . 'unless cond case match match* else begin do progn and or set! quote quasiquote unquote unquote-splicing '
            . 'try catch throw raise import export module load eval macroexpand while dotimes for-range guard '
            . 'parameterize delay force async await prompt message with-retry with-session with-span with-stream '
            . 'with-open policy/without io/with-raw-mode term/with-alt-screen term/with-mouse term/with-bracketed-paste '
            . 'term/with-focus-events term/with-kitty-keys -> ->> as-> some-> '
            // prelude macros
            . 'approval async/map async/pool-map async/spawn-all checkpoint parallel parallel-settled phase pipeline '
            . 'pipeline-settled settled-partition settled/err? settled/ok? step workflow/run-form ws/listen';

    /** Forms followed by a list that introduces names, and how that list is shaped. */
    private const array BINDING_FORMS = [
        'lambda' => 'params', // (lambda (a b) …)
        'fn' => 'params',
        'let' => 'let', // (let ((a 1) (b 2)) …)
        'let*' => 'let',
        'letrec' => 'let',
        'do' => 'let', // (do ((i 0 (+ i 1))) ((= i 5)) …)
        'let-values' => 'values', // (let-values (((a b) expr)) …)
        'let*-values' => 'values',
        'define-values' => 'names', // (define-values (a b) expr)
        'parameterize' => 'let',
        'if-let' => 'pair', // (if-let (a expr) …)
        'when-let' => 'pair',
        'dotimes' => 'pair',
        'for-range' => 'pair',
    ];

    /** Forms whose child lists are clauses: a clause's first element is a pattern or a test, not a call. */
    private const array CLAUSE_FORMS = ['match' => true, 'match*' => true, 'case' => true, 'cond' => false]; // true: a subject comes first

    /** Definition forms whose name is followed by a parameter list. */
    private const array PARAMETERIZED = ['defn', 'defun', 'defmacro', 'defmethod', 'define', 'def'];

    private const array OPERATORS = ['+', '-', '*', '/', '%', '=', '>', '<', '>=', '<=', 'eq?', 'equal?', 'eqv?'];

    /** How deep `f"${ f"${ … }" }"` may nest before an interpolation is left as string text. */
    private const int MAX_DEPTH = 20;

    /** @var array<string, true> */
    private readonly array $specialForms;

    private int $depth = 0;

    public function __construct(
        private readonly ?LanguageRegistry $languages = null,
    ) {
        $this->specialForms = array_fill_keys(explode(' ', self::SPECIAL_FORMS), true);
    }

    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;

        // Position is what gives a symbol its meaning, so the scanner tracks a little
        // structure: nesting depth, and which open lists are data, bindings or clauses.
        $depth = 0;
        $head = false; // the next symbol is the first element of a list: a form or a call
        $binds = false; // the next symbol is the name a let-style binding introduces
        $quoted = false; // the previous token was a quote, so the list it opens is data
        $dataAt = null; // depth of the outermost quoted list or typed array we are inside
        $regions = []; // open binding lists, innermost last: [depth, 'params' | 'let' | 'pair']
        $clauses = []; // depth of each open match/cond/case => false until its subject has been read
        $unquoted = false; // the previous token was an unquote, so the list it opens is code again
        $resume = []; // depth of each unquoted list => the data depth to restore when it closes
        $naming = null; // 'function' | 'variable' after a definition form, until the name is seen
        $pending = null; // binding style of the next list, after lambda/let/defn name/…
        $definer = ''; // the definition form whose name is being read
        $formals = false; // the next list is the name list of a let-values binding

        while ($pos < $len) {
            $ws = strspn($code, " \t\r\n", $pos);
            if ($ws !== 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $ws));
                $pos += $ws;
                continue;
            }

            $char = $code[$pos];
            $next = $code[$pos + 1] ?? '';

            // Comments: `;` to the end of the line, and a shebang on the first line.
            if ($char === ';' || $pos === 0 && $char === '#' && $next === '!') {
                $end = $pos + strcspn($code, "\n", $pos);
                CommentScan::write($out, substr($code, $pos, $end - $pos));
                $pos = $end;
                continue;
            }

            // Block comment `#| … |#`, which nests.
            if ($char === '#' && $next === '|') {
                $end = self::blockCommentEnd($code, $pos, $len);
                CommentScan::write($out, substr($code, $pos, $end - $pos));
                $pos = $end;
                continue;
            }

            // Openers: ( [ { and the reader's #( short lambda, #u8( #f64( #i64( arrays.
            $opener = match (true) {
                $char === '(' || $char === '[' || $char === '{' => $char,
                $char === '#' => $this->hashOpener($code, $pos),
                default => null,
            };
            if ($opener !== null) {
                $out->write(TokenKind::Punctuation, $opener);
                $pos += strlen($opener);
                // In (match subject clause…) the first item is the subject, an ordinary expression.
                $isSubject = ($clauses[$depth] ?? true) === false;
                if ($isSubject) {
                    $clauses[$depth] = true;
                }
                $depth++;
                $callable = $opener === '(' || $opener === '#(';

                if ($unquoted && $dataAt !== null) {
                    $resume[$depth] = $dataAt; // `(a ,(f x)): code inside data
                    $dataAt = null;
                } elseif ($quoted || strlen($opener) > 2) {
                    $dataAt ??= $depth;
                }
                $unquoted = false;
                if ($pending !== null) {
                    $regions[] = [$depth, $pending];
                    $pending = null;
                } elseif ($formals) {
                    $regions[] = [$depth, 'names'];
                } elseif ($naming === 'variable' && $opener === '(') {
                    // (define (name args) …): the head is the function's name, the rest its parameters.
                    $naming = 'function';
                    $regions[] = [$depth, 'params'];
                } elseif ($naming !== null && $opener !== '(') {
                    $naming = null;
                }

                [$regionDepth, $style] = array_last($regions) ?? [PHP_INT_MAX, ''];
                $head = false;
                $binds = false;
                $formals = $dataAt === null && $style === 'values' && $depth === ($regionDepth + 1);
                if ($dataAt !== null || $style === 'params' || $style === 'names') {
                    // data, or a list of names: nothing in it is a call
                } elseif ($style === 'pair' && $depth === $regionDepth || $style === 'let' && $depth === ($regionDepth + 1)) {
                    $binds = true;
                } elseif (($style === 'let' || $style === 'values') && $depth === $regionDepth || $formals) {
                    // the list of bindings itself
                } elseif ($isSubject || ! array_key_exists($depth - 1, $clauses)) {
                    $head = $callable; // a clause's own head is a pattern or a test, not a call
                }
                $quoted = false;
                continue;
            }

            if ($char === ')' || $char === ']' || $char === '}') {
                $out->write(TokenKind::Punctuation, $char);
                $pos++;
                if ((array_last($regions)[0] ?? null) === $depth) {
                    array_pop($regions);
                }
                if ($dataAt === $depth) {
                    $dataAt = null;
                }
                if (array_key_exists($depth, $resume)) {
                    $dataAt = $resume[$depth];
                    unset($resume[$depth]);
                }
                unset($clauses[$depth]);
                $depth = max(0, $depth - 1);
                $head = false;
                $binds = false;
                $quoted = false;
                $formals = false;
                $naming = null;
                $pending = null;
                continue;
            }

            // Reader macros: quote, quasiquote, unquote, unquote-splicing, deref.
            if ($char === "'" || $char === '`' || $char === ',' || $char === '@') {
                $length = $char === ',' && $next === '@' ? 2 : 1;
                $out->write(TokenKind::Operator, substr($code, $pos, $length));
                $pos += $length;
                $quoted = $char === "'" || $char === '`';
                $unquoted = $char === ',';
                continue;
            }

            // Any other token is an atom. As the first item of a match/case it is the subject.
            if (($clauses[$depth] ?? true) === false) {
                $clauses[$depth] = true;
            }
            $unquoted = false;
            $formals = false;

            $wasHead = $head;
            $wasBinds = $binds;
            $head = false;
            $binds = false;
            $quoted = false;

            if ($char === '"') {
                $pos = $this->consumeString($code, $pos + 1, $pos, $len, false, $out);
                continue;
            }

            if ($char === 'f' && $next === '"') {
                $pos = $this->consumeString($code, $pos + 2, $pos, $len, true, $out);
                continue;
            }

            if ($char === '#') {
                $pos = $this->consumeHash($code, $pos, $len, $out);
                continue;
            }

            if ($char === ':') {
                $name = strspn($code, self::SYMBOL, $pos + 1);
                $out->write($name > 0 ? TokenKind::Property : TokenKind::Plain, substr($code, $pos, $name + 1));
                $pos += $name + 1;
                continue;
            }

            $length = strspn($code, self::SYMBOL, $pos);
            if ($length === 0) {
                $out->write(TokenKind::Plain, $char); // a byte the reader would reject; always advance
                $pos++;
                continue;
            }

            $word = substr($code, $pos, $length);
            $pos += $length;

            if ($naming !== null && ! self::isNumber($word)) {
                // The name a definition form introduces; a function's parameter list follows it.
                $out->write($naming === 'function' ? TokenKind::FunctionDefinition : TokenKind::Variable, $word);
                $pending = $naming === 'function' && in_array($definer, self::PARAMETERIZED, true) && (array_last($regions)[0] ?? null) !== $depth ? 'params' : null;
                $naming = null;
                continue;
            }

            $names = $dataAt === null ? array_last($regions)[1] ?? '' : '';
            $kind = $this->classify($word, $wasHead, $wasBinds || $names === 'params' || $names === 'names');
            if ($kind === TokenKind::Variable && $names === 'params' && ! $wasBinds) {
                $kind = TokenKind::Parameter;
            }
            $out->write($kind, $word);

            if ($kind === TokenKind::Keyword && $wasHead) {
                $naming = match (true) {
                    in_array($word, self::FUNCTION_DEFINITIONS, true) => 'function',
                    in_array($word, self::VARIABLE_DEFINITIONS, true) => 'variable',
                    default => null,
                };
                $pending = self::BINDING_FORMS[$word] ?? null;
                $definer = $word;
                if (array_key_exists($word, self::CLAUSE_FORMS)) {
                    $clauses[$depth] = ! self::CLAUSE_FORMS[$word];
                }
            }
        }
    }

    /** The reader's list-opening `#` forms at $pos, or null: `#(`, `#u8(`, `#f64(`, `#i64(`. */
    private function hashOpener(string $code, int $pos): ?string
    {
        foreach (['#(', '#u8(', '#f64(', '#i64('] as $opener) {
            if (substr_compare($code, $opener, $pos, strlen($opener)) === 0) {
                return $opener;
            }
        }

        return null;
    }

    /** A digit, or a sign or dot directly followed by one: `42`, `-1`, `.5`, `1/3`, `2.5e3`, and the imaginary units `+i`, `-i`. */
    private static function isNumber(string $word): bool
    {
        $first = $word[0];
        $second = $word[1] ?? '';

        return $first >= '0' && $first <= '9' || ($first === '-' || $first === '+' || $first === '.') && $second >= '0' && $second <= '9' || $word === '+i' || $word === '-i';
    }

    /** The offset just past the `|#` that closes the block comment opened at $pos (they nest), or $len. */
    private static function blockCommentEnd(string $code, int $pos, int $len): int
    {
        $level = 0;
        $i = $pos;
        while ($i < $len) {
            $i += strcspn($code, '#|', $i);
            $pair = substr($code, $i, 2);
            if ($pair === '#|') {
                $level++;
                $i += 2;
            } elseif ($pair === '|#') {
                $i += 2;
                if (--$level === 0) {
                    return $i;
                }
            } else {
                $i++;
            }
        }

        return $len;
    }

    /**
     * @param bool $head  the word is the first element of a list that is evaluated
     * @param bool $bound the word is a parameter or a binding name
     */
    private function classify(string $word, bool $head, bool $bound): TokenKind
    {
        if (self::isNumber($word)) {
            return TokenKind::Number;
        }

        if ($word === 'true' || $word === 'false' || $word === 'nil') {
            return TokenKind::Constant;
        }

        // Short-lambda arguments: %, %1, %2, %&. (At the head of a list, `%` is the modulo operator.)
        if ($word[0] === '%' && ! ($head && $word === '%')) {
            $rest = substr($word, 1);
            if ($rest === '' || $rest === '&' || strspn($rest, self::DIGITS) === strlen($rest)) {
                return TokenKind::Variable;
            }
        }

        if ($bound) {
            // `&` and `.` mark the rest parameter; `_` is a placeholder.
            return $word === '&' || $word === '.' ? TokenKind::Operator : TokenKind::Variable;
        }

        if (! $head) {
            return TokenKind::Plain;
        }

        return match (true) {
            array_key_exists($word, $this->specialForms) => TokenKind::Keyword,
            in_array($word, self::OPERATORS, true) => TokenKind::Operator,
            default => TokenKind::Function,
        };
    }

    /**
     * A string from just after its opening quote. Escapes are split out as
     * StringEscape runs; in an f-string each `${…}` is tokenized as code. A string
     * may span lines, and one left open runs to the end of input.
     *
     * @param int $start where the literal began (its `"` or `f"`), for the first run
     */
    private function consumeString(string $code, int $pos, int $start, int $len, bool $interpolated, Renderer $out): int
    {
        $mask = $interpolated ? "\"\\$" : "\"\\";
        $i = $pos;
        while ($i < $len) {
            $i += strcspn($code, $mask, $i);
            if ($i >= $len) {
                break;
            }
            $char = $code[$i];
            if ($char === '"') {
                $i++;
                break;
            }
            if ($char === '$' && ($code[$i + 1] ?? '') !== '{') {
                $i++;
                continue;
            }
            if ($char === '\\' && ($i + 1) >= $len) {
                $i++;
                break;
            }

            if ($i > $start) {
                $out->write(TokenKind::String, substr($code, $start, $i - $start));
            }
            if ($char === '\\') {
                $out->write(TokenKind::StringEscape, substr($code, $i, 2));
                $i += 2;
            } else {
                $i = $this->consumeInterpolation($code, $i, $len, $out);
            }
            $start = $i;
        }

        $end = min($i, $len);
        if ($end > $start) {
            $out->write(TokenKind::String, substr($code, $start, $end - $start));
        }

        return $end;
    }

    /** `${expr}` inside an f-string: the delimiters as punctuation, the expression as code. */
    private function consumeInterpolation(string $code, int $pos, int $len, Renderer $out): int
    {
        // Find the closing brace, skipping nested braces and strings.
        $depth = 1;
        $i = $pos + 2;
        while ($i < $len && $depth > 0) {
            $i += strcspn($code, '{}"', $i);
            if ($i >= $len) {
                break;
            }
            $char = $code[$i];
            if ($char === '"') {
                $i++;
                while ($i < $len && $code[$i] !== '"') {
                    $i += $code[$i] === '\\' ? 2 : 1 + strcspn($code, "\"\\", $i + 1);
                }
            } elseif ($char === '{') {
                $depth++;
            } else {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            }
            $i++;
        }
        $end = min($i, $len);

        if ($end >= $len || $this->depth >= self::MAX_DEPTH) {
            // Unterminated, or nested absurdly deep: leave it as string text.
            $out->write(TokenKind::String, substr($code, $pos, $end - $pos));

            return $end;
        }

        $out->write(TokenKind::Punctuation, '${');
        $inner = substr($code, $pos + 2, $end - $pos - 2);
        if ($inner !== '') {
            $this->depth++;
            try {
                $this->tokenize($inner, $out);
            } finally {
                $this->depth--;
            }
        }
        $out->write(TokenKind::Punctuation, '}');

        return $end + 1;
    }

    /**
     * The reader's non-list `#` forms: booleans, characters, regex literals and
     * radix/exactness-prefixed numbers.
     */
    private function consumeHash(string $code, int $pos, int $len, Renderer $out): int
    {
        $next = $code[$pos + 1] ?? '';

        // Regex literal `#"…"`: raw, except that a backslash always takes the next character.
        if ($next === '"') {
            $i = $pos + 2;
            while ($i < $len && $code[$i] !== '"') {
                $i += $code[$i] === '\\' ? 2 : 1 + strcspn($code, "\"\\", $i + 1);
            }
            $end = min($i + 1, $len);
            $grammar = $i < $len ? EmbeddedCode::grammar($this->languages, 'regex') : null;
            if ($grammar === null) {
                $out->write(TokenKind::String, substr($code, $pos, $end - $pos));

                return $end;
            }
            $out->write(TokenKind::String, '#"');
            EmbeddedCode::write($grammar, $code, $pos + 2, $i, $out);
            $out->write(TokenKind::String, '"');

            return $end;
        }

        // Character `#\a`, `#\space`, `#\(`: a named or single character.
        if ($next === '\\') {
            $after = $pos + 2;
            $length = strspn($code, self::LETTERS, $after, 1) === 1
                ? strspn($code, self::SYMBOL, $after)
                : max(1, strspn($code, self::NON_ASCII, $after, 4));
            $end = min($after + $length, $len);
            $out->write(TokenKind::String, substr($code, $pos, $end - $pos));

            return $end;
        }

        $word = substr($code, $pos, 1 + strspn($code, self::SYMBOL, $pos + 1));
        $kind = match (true) {
            in_array($word, ['#t', '#f', '#true', '#false'], true) => TokenKind::Constant,
            // #x1F, #b1010, #o17, #d10, #e1.5, #i1/3 — also combined, as in #e#xFF.
            strlen($word) > 2 && str_contains('xXoObBdDeEiI', $next) => TokenKind::Number,
            default => TokenKind::Plain,
        };
        $out->write($kind, $word);

        return $pos + strlen($word);
    }
}
