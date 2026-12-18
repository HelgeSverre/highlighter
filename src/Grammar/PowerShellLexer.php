<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for PowerShell.
 *
 * PowerShell is case-insensitive and has two parsing modes (expressions and command
 * arguments) that cannot be told apart without a parser, so this lexer colours what is
 * recognisable by itself and leaves barewords (paths, arguments) plain:
 *
 *   - double-quoted strings and here-strings (`@"` … `"@`) are split into text,
 *     backtick escapes, `$variables`, `${braced}` names and `$( … )` sub-expressions,
 *     whose content is lexed as code again;
 *   - `-eq`, `-and`, `-Path` and the like are operators and parameters; `Verb-Noun`
 *     names are functions, but only with an approved verb, so `some-file` is not;
 *   - `[type]` is a type and `[Name(` opens an attribute — except directly after a
 *     value, where `[` indexes;
 *   - a word after `.` or `::` is a member, but only after something that can have
 *     members, so the dots in `script.ps1` stay plain;
 *   - the name after `function`, `filter` or `workflow` is a definition, and the
 *     variables a `param( … )` block or the function's own `( … )` list declares are
 *     parameters: those directly inside the list, before any `=` default. A class
 *     method's parameters are not read, since its name looks like any other word.
 *
 * Plain bytes are never written one by one: the bytes between two tokens are written
 * as one plain run when the next token (or the end of the input) is reached. Strings,
 * comments and here-strings that are not closed run to the end of the input, so each is
 * scanned once; `$(` nesting inside strings is capped.
 */
final class PowerShellLexer implements Grammar
{
    /** How deep `"$( "$( … )" )"` is followed; deeper is plain string text. */
    private const int MAX_DEPTH = 16;

    /** A name may have at most this many bytes between `${` and `}`. */
    private const int MAX_BRACED = 256;

    /** ASCII letters: `ctype_alpha()` follows the locale, which may call a byte of a UTF-8 character one. */
    private const string LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    private const string ALNUM = self::LETTERS . '0123456789';

    private const string VARIABLE = '/\G\$(?:[A-Za-z_][\w\x80-\xff]*+:(?=[\w\x80-\xff]))?(?:[\w\x80-\xff]++|[?^$])/A';

    private const string NUMBER = '/\G(?:0[xX][0-9a-fA-F]++|(?:\d++(?:\.\d++)?+|\.\d++)(?:[eE][+-]?\d++)?+)(?:[kKmMgGtTpP][bB])?+(?:[uU][yYsSlL]?+|[lLdDyYsSnN])?+(?![\w\x80-\xff])/A';

    private const string TYPE = '/\G\[([A-Za-z_][\w.]*+(?:\[(?:[\w., ]|\[[\w., ]*+\])*+\])*+)\]/A';

    private const string ATTRIBUTE = '/\G\[([A-Za-z_][\w.]*+)\(/A';

    private const string WORD = '/\G[A-Za-z_\x80-\xff][\w\x80-\xff]*+(?:-[\w\x80-\xff]++)*+/A';

    private const string PARAMETER = '/\G-[A-Za-z][\w\x80-\xff]*+/A';

    private const string BASE_TYPES = '/\G([ \t]*+)(:)([ \t]*+)([A-Za-z_][\w.]*+)/A';

    private const string USING = '/\G([ \t]++)(namespace|module|assembly|type)(?![\w])([ \t]++)([^\s;]++)/Ai';

    /** Words that start a statement or modify a declaration. */
    private const array KEYWORDS = [
        'begin' => true,
        'break' => true,
        'catch' => true,
        'class' => true,
        'clean' => true,
        'continue' => true,
        'data' => true,
        'default' => true,
        'do' => true,
        'dynamicparam' => true,
        'else' => true,
        'elseif' => true,
        'end' => true,
        'enum' => true,
        'exit' => true,
        'filter' => true,
        'finally' => true,
        'for' => true,
        'foreach' => true,
        'from' => true,
        'function' => true,
        'hidden' => true,
        'if' => true,
        'in' => true,
        'inlinescript' => true,
        'parallel' => true,
        'param' => true,
        'process' => true,
        'return' => true,
        'sequence' => true,
        'static' => true,
        'switch' => true,
        'throw' => true,
        'trap' => true,
        'try' => true,
        'until' => true,
        'using' => true,
        'var' => true,
        'while' => true,
        'workflow' => true,
    ];

    /** The approved verbs, plus the aliases of the core cmdlets that are not on the list. */
    private const array VERBS = [
        'add' => true,
        'approve' => true,
        'assert' => true,
        'backup' => true,
        'block' => true,
        'build' => true,
        'checkpoint' => true,
        'clear' => true,
        'close' => true,
        'compare' => true,
        'complete' => true,
        'compress' => true,
        'confirm' => true,
        'connect' => true,
        'convert' => true,
        'convertfrom' => true,
        'convertto' => true,
        'copy' => true,
        'debug' => true,
        'deny' => true,
        'deploy' => true,
        'disable' => true,
        'disconnect' => true,
        'dismount' => true,
        'edit' => true,
        'enable' => true,
        'enter' => true,
        'exit' => true,
        'expand' => true,
        'export' => true,
        'find' => true,
        'foreach' => true,
        'format' => true,
        'get' => true,
        'grant' => true,
        'group' => true,
        'hide' => true,
        'import' => true,
        'initialize' => true,
        'install' => true,
        'invoke' => true,
        'join' => true,
        'limit' => true,
        'lock' => true,
        'measure' => true,
        'merge' => true,
        'mount' => true,
        'move' => true,
        'new' => true,
        'open' => true,
        'optimize' => true,
        'out' => true,
        'ping' => true,
        'pop' => true,
        'protect' => true,
        'publish' => true,
        'push' => true,
        'read' => true,
        'receive' => true,
        'redo' => true,
        'register' => true,
        'remove' => true,
        'rename' => true,
        'repair' => true,
        'request' => true,
        'reset' => true,
        'resize' => true,
        'resolve' => true,
        'restart' => true,
        'restore' => true,
        'resume' => true,
        'revoke' => true,
        'save' => true,
        'search' => true,
        'select' => true,
        'send' => true,
        'set' => true,
        'show' => true,
        'skip' => true,
        'sort' => true,
        'split' => true,
        'start' => true,
        'step' => true,
        'stop' => true,
        'submit' => true,
        'suspend' => true,
        'switch' => true,
        'sync' => true,
        'tee' => true,
        'test' => true,
        'trace' => true,
        'unblock' => true,
        'undo' => true,
        'uninstall' => true,
        'unlock' => true,
        'unprotect' => true,
        'unpublish' => true,
        'unregister' => true,
        'update' => true,
        'use' => true,
        'wait' => true,
        'watch' => true,
        'where' => true,
        'write' => true,
    ];

    private Renderer $out;

    private string $code = '';

    private int $len = 0;

    /** Start of the bytes not written yet; everything before it has been. */
    private int $from = 0;

    /** Position of the first `}` at or after the last place one was looked for; false if none. */
    private int|false $brace = -1;

    public function tokenize(string $code, Renderer $out): void
    {
        $this->out = $out;
        $this->code = $code;
        $this->len = strlen($code);
        $this->from = 0;
        $this->brace = -1;

        $this->lex(0, 0, false);
        $this->flushPlain($this->len);
    }

    /**
     * Lexes code from $pos; in a `$( … )` it stops after the closing parenthesis.
     * Returns the position it stopped at.
     */
    private function lex(int $pos, int $depth, bool $nested): int
    {
        $code = $this->code;
        $len = $this->len;
        $parens = 0;
        $val = false; // the previous token was a value that ends right at $pos
        $member = false; // the previous token was a `.` or `::` that expects a member name
        $expect = null; // 'function', 'type' or 'params': what the next word is named, or that `(` opens a parameter list
        $params = -1; // the parenthesis depth inside the parameter list being read, or -1
        $default = false; // inside that list, after an `=` and before the next comma

        while ($pos < $len) {
            $c = $code[$pos];

            if ($c === ' ' || $c === "\t" || $c === "\n" || $c === "\r") {
                $pos += strspn($code, " \t\r\n", $pos);
                $val = false;
                $member = false;
                continue;
            }

            $wasVal = $val;
            $wasMember = $member;
            $want = $expect;
            $val = false;
            $member = false;
            $expect = null;

            if ($c === '#') {
                if ($pos === 0 || str_contains(" \t\r\n;(){}|,=", $code[$pos - 1])) {
                    $end = $pos + strcspn($code, "\n", $pos);
                    $this->comment($pos, $end);
                    $pos = $end;
                    continue;
                }
                $pos++;
                continue;
            }

            if ($c === '<' && ($code[$pos + 1] ?? '') === '#') {
                $close = strpos($code, '#>', $pos + 2);
                $end = $close === false ? $len : $close + 2;
                $this->comment($pos, $end);
                $pos = $end;
                continue;
            }

            if ($c === '"' || $c === "'") {
                $pos = $c === '"' ? $this->interpolated($pos, $pos + 1, $len, true, $depth) : $this->rawString($pos);
                $val = true;
                continue;
            }

            if ($c === '@') {
                $next = $code[$pos + 1] ?? '';
                if (($next === '"' || $next === "'") && ($end = $this->hereString($pos, $depth)) > $pos) {
                    $pos = $end;
                    $val = true;
                    continue;
                }
                if ($next === '(' || $next === '{') {
                    $this->emit(TokenKind::Punctuation, $pos, $pos + 2);
                    $parens += $next === '(' ? 1 : 0;
                    $pos += 2;
                    continue;
                }
                if (preg_match('/\G@[A-Za-z_][\w\x80-\xff]*+/A', $code, $m, 0, $pos) === 1) {
                    $this->emit(TokenKind::Variable, $pos, $pos + strlen($m[0]));
                    $pos += strlen($m[0]);
                    $val = true;
                    continue;
                }
                $pos++;
                continue;
            }

            if ($c === '$') {
                $next = $code[$pos + 1] ?? '';
                if ($next === '(') {
                    $this->emit(TokenKind::Punctuation, $pos, $pos + 2);
                    $parens++;
                    $pos += 2;
                    continue;
                }
                if ($next === '{') {
                    $end = $this->bracedEnd($pos);
                    if ($end > 0) {
                        $this->emit($parens === $params && ! $default ? TokenKind::Parameter : TokenKind::Variable, $pos, $end);
                        $pos = $end;
                        $val = true;
                        continue;
                    }
                }
                if (preg_match(self::VARIABLE, $code, $m, 0, $pos) === 1) {
                    $end = $pos + strlen($m[0]);
                    $kind = $this->variableKind($m[0]);
                    $this->emit($kind === TokenKind::Variable && $parens === $params && ! $default ? TokenKind::Parameter : $kind, $pos, $end);
                    $pos = $end;
                    $val = true;
                    continue;
                }
                $pos++;
                continue;
            }

            if ($c === '[') {
                if (! $wasVal || ($code[$pos - 1] ?? '') === ']') {
                    if (preg_match(self::ATTRIBUTE, $code, $m, 0, $pos) === 1) {
                        $this->emit(TokenKind::Punctuation, $pos, $pos + 1);
                        $this->emit(TokenKind::Annotation, $pos + 1, $pos + 1 + strlen($m[1]));
                        $pos += 1 + strlen($m[1]);
                        continue;
                    }
                    if (preg_match(self::TYPE, $code, $m, 0, $pos) === 1) {
                        $end = $pos + strlen($m[0]);
                        $this->emit(TokenKind::Punctuation, $pos, $pos + 1);
                        $this->emit(TokenKind::Type, $pos + 1, $end - 1);
                        $this->emit(TokenKind::Punctuation, $end - 1, $end);
                        $pos = $end;
                        continue;
                    }
                }
                $this->emit(TokenKind::Punctuation, $pos, $pos + 1);
                $pos++;
                continue;
            }

            if ($c === ']') {
                $this->emit(TokenKind::Punctuation, $pos, $pos + 1);
                $pos++;
                $val = true;
                continue;
            }

            if ($c === '(') {
                $this->emit(TokenKind::Punctuation, $pos, $pos + 1);
                $parens++;
                $pos++;
                if ($want === 'params') {
                    $params = $parens;
                    $default = false;
                }
                continue;
            }

            if ($c === ')') {
                $this->emit(TokenKind::Punctuation, $pos, $pos + 1);
                $pos++;
                if ($nested && $parens === 0) {
                    return $pos;
                }
                $parens = max(0, $parens - 1);
                if ($parens < $params) {
                    $params = -1;
                }
                $val = true;
                continue;
            }

            if ($c === '{' || $c === '}' || $c === ';' || $c === ',') {
                $this->emit(TokenKind::Punctuation, $pos, $pos + 1);
                $pos++;
                if ($c === ',' && $parens === $params) {
                    $default = false;
                }
                continue;
            }

            if ($c === ':' && ($code[$pos + 1] ?? '') === ':') {
                $this->emit(TokenKind::Punctuation, $pos, $pos + 2);
                $pos += 2;
                $member = true;
                continue;
            }

            if ($c === '.') {
                $next = $code[$pos + 1] ?? '';
                if ($next === '.') {
                    $this->emit(TokenKind::Operator, $pos, $pos + 2);
                    $pos += 2;
                    continue;
                }
                if ($wasVal && ($next === '_' || strspn($next, self::LETTERS) === 1)) {
                    $this->emit(TokenKind::Punctuation, $pos, $pos + 1);
                    $pos++;
                    $member = true;
                    continue;
                }
                if (! ctype_digit($next)) {
                    $pos++;
                    continue;
                }
            }

            if ($c === '`') {
                $pos += ord($code[$pos + 1] ?? 'a') < 0x80 ? 2 : 1;
                continue;
            }

            if (ctype_digit($c) || $c === '.') {
                $prev = $pos > 0 ? $code[$pos - 1] : ' ';
                if (! str_contains('\\/:~', $prev) && preg_match(self::NUMBER, $code, $m, 0, $pos) === 1) {
                    $this->emit(TokenKind::Number, $pos, $pos + strlen($m[0]));
                    $pos += strlen($m[0]);
                    continue;
                }
                $pos += max(1, strspn($code, '0123456789_abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ', $pos));
                continue;
            }

            if ($c === '-') {
                $next = $code[$pos + 1] ?? '';
                $prev = $pos > 0 ? $code[$pos - 1] : ' ';
                // The pattern decides what a letter is: ctype_alpha() follows the locale, which may call a byte of a UTF-8 character one.
                if (str_contains(" \t\r\n(,;{|=!&", $prev) && preg_match(self::PARAMETER, $code, $m, 0, $pos) === 1) {
                    $this->emit(TokenKind::Operator, $pos, $pos + strlen($m[0]));
                    $pos += strlen($m[0]);
                    continue;
                }
            }

            if (str_contains('+-*/%=!<>|&?', $c)) {
                if ($c === '=' && $parens === $params) {
                    $default = true;
                }
                $pos = $this->operator($pos, $wasVal);
                continue;
            }

            if (strspn($c, self::LETTERS) === 1 || $c === '_' || ord($c) >= 0x80) {
                preg_match(self::WORD, $code, $m, 0, $pos);
                $word = $m[0];
                $end = $pos + strlen($word);
                $lower = strtolower($word);
                $kind = null;

                if ($wasMember) {
                    $kind = ($code[$end] ?? '') === '(' ? TokenKind::Function : TokenKind::Property;
                    $val = true;
                } elseif ($want === 'function') {
                    $kind = TokenKind::FunctionDefinition;
                } elseif ($want === 'type') {
                    $kind = TokenKind::Type;
                } elseif (self::KEYWORDS[$lower] ?? false) {
                    $kind = TokenKind::Keyword;
                } elseif ($this->isCmdlet($lower)) {
                    $kind = TokenKind::Function;
                } elseif (($code[$end] ?? '') === '(') {
                    $kind = TokenKind::Function;
                } elseif (! str_contains($word, '-') && $this->assignedNext($end)) {
                    $kind = TokenKind::Property;
                }

                if ($kind !== null) {
                    $this->emit($kind, $pos, $end);
                }
                $pos = $end;

                if ($want === 'type') {
                    $pos = $this->baseTypes($pos);
                } elseif ($want === 'function') {
                    $expect = 'params';
                } elseif ($kind === TokenKind::Keyword) {
                    if ($lower === 'function' || $lower === 'filter' || $lower === 'workflow') {
                        $expect = 'function';
                    } elseif ($lower === 'param') {
                        $expect = 'params';
                    } elseif ($lower === 'class' || $lower === 'enum') {
                        $expect = 'type';
                    } elseif ($lower === 'using') {
                        $pos = $this->usingTarget($pos);
                    }
                }
                continue;
            }

            $pos++;
        }

        return $len;
    }

    /**
     * Lexes the text of a double-quoted string or here-string from $pos, where $from is
     * where the string token began, up to the closing quote (when $quoted) or to $end.
     * Returns the position after the closing quote.
     */
    private function interpolated(int $from, int $pos, int $end, bool $quoted, int $depth): int
    {
        $code = $this->code;
        $stop = $quoted ? "\"`\$" : "`\$";
        $run = $from;

        while (true) {
            $pos += strcspn($code, $stop, $pos, $end - $pos);
            if ($pos >= $end) {
                $this->emit(TokenKind::String, $run, $end);

                return $end;
            }

            $c = $code[$pos];
            if ($c === '"') {
                if (($code[$pos + 1] ?? '') === '"' && ($pos + 1) < $end) {
                    $this->emit(TokenKind::String, $run, $pos);
                    $this->emit(TokenKind::StringEscape, $pos, $pos + 2);
                    $pos += 2;
                    $run = $pos;
                    continue;
                }
                $this->emit(TokenKind::String, $run, $pos + 1);

                return $pos + 1;
            }

            if ($c === '`') {
                if (($pos + 1) < $end && ord($code[$pos + 1]) < 0x80) {
                    $this->emit(TokenKind::String, $run, $pos);
                    $this->emit(TokenKind::StringEscape, $pos, $pos + 2);
                    $pos += 2;
                    $run = $pos;
                    continue;
                }
                $pos++;
                continue;
            }

            $next = $code[$pos + 1] ?? '';
            if ($next === '(' && $depth < self::MAX_DEPTH && ($pos + 1) < $end) {
                $this->emit(TokenKind::String, $run, $pos);
                $this->emit(TokenKind::Punctuation, $pos, $pos + 2);
                $pos = $this->lex($pos + 2, $depth + 1, true);
                $run = $pos;
                if ($pos >= $end) {
                    return $pos;
                }
                continue;
            }

            if ($next === '{') {
                $close = $this->bracedEnd($pos);
                if ($close > 0 && $close <= $end) {
                    $this->emit(TokenKind::String, $run, $pos);
                    $this->emit(TokenKind::Variable, $pos, $close);
                    $pos = $close;
                    $run = $pos;
                    continue;
                }
            }

            if (preg_match(self::VARIABLE, $code, $m, 0, $pos) === 1 && ($pos + strlen($m[0])) <= $end) {
                $this->emit(TokenKind::String, $run, $pos);
                $this->emit($this->variableKind($m[0]), $pos, $pos + strlen($m[0]));
                $pos += strlen($m[0]);
                $run = $pos;
                continue;
            }

            $pos++;
        }
    }

    /** A single-quoted string from the quote at $pos; `''` is a quote inside it. Returns its end. */
    private function rawString(int $pos): int
    {
        $code = $this->code;
        $run = $pos;
        $p = $pos + 1;

        while (true) {
            $close = strpos($code, "'", $p);
            if ($close === false) {
                $this->emit(TokenKind::String, $run, $this->len);

                return $this->len;
            }
            if (($code[$close + 1] ?? '') === "'") {
                $this->emit(TokenKind::String, $run, $close);
                $this->emit(TokenKind::StringEscape, $close, $close + 2);
                $p = $close + 2;
                $run = $p;
                continue;
            }
            $this->emit(TokenKind::String, $run, $close + 1);

            return $close + 1;
        }
    }

    /**
     * A here-string whose `@"` or `@'` is at $pos. It needs the line break right after
     * the opener and ends at a line that starts with the closing quote and `@`.
     * Returns its end, or $pos if this is not one.
     */
    private function hereString(int $pos, int $depth): int
    {
        $code = $this->code;
        $quote = $code[$pos + 1];
        $line = $pos + 2 + strspn($code, " \t\r", $pos + 2);
        if (($code[$line] ?? '') !== "\n") {
            return $pos;
        }

        $close = strpos($code, "\n" . $quote . '@', $line);
        $end = $close === false ? $this->len : $close + 3;

        if ($quote === "'") {
            $this->emit(TokenKind::String, $pos, $end);

            return $end;
        }

        $bodyEnd = $close === false ? $this->len : $close + 1;
        $reached = $this->interpolated($pos, $line + 1, $bodyEnd, false, $depth);
        $end = max($end, $reached);
        $this->emit(TokenKind::String, max($bodyEnd, $reached), $end);

        return $end;
    }

    /** The end of the `${…}` at $pos, or 0 if it has no closing brace within reach. */
    private function bracedEnd(int $pos): int
    {
        if ($this->brace === false) {
            return 0;
        }
        if ($this->brace < $pos) {
            $this->brace = strpos($this->code, '}', $pos);
            if ($this->brace === false) {
                return 0;
            }
        }

        return ($this->brace - $pos) <= self::MAX_BRACED ? $this->brace + 1 : 0;
    }

    /**
     * An operator run at $pos, or a plain byte for `*`, `/` and `%` where they are most
     * likely part of a path, a glob or an argument. Returns the position after it.
     */
    private function operator(int $pos, bool $afterValue): int
    {
        $code = $this->code;
        $c = $code[$pos];
        $next = $code[$pos + 1] ?? '';

        if ($c === '*' || $c === '/' || $c === '%') {
            $prev = $pos > 0 ? $code[$pos - 1] : ' ';
            $spaced = $next === '' || str_contains(" \t\r\n=\$(0123456789", $next);
            $inWord = ! $afterValue && (strspn($prev, self::ALNUM) === 1 || str_contains('.\\/~:_', $prev));
            if (! $spaced && ! $afterValue || $inWord) {
                return $pos + 1;
            }
            $length = $next === '=' ? 2 : 1;
            $this->emit(TokenKind::Operator, $pos, $pos + $length);

            return $pos + $length;
        }

        $end = $pos + 1;
        while ($end < ($pos + 3) && $end < $this->len && str_contains('=+-<>|&?', $code[$end])) {
            if ($code[$end] === '-' && strspn($code, self::LETTERS, $end + 1, 1) === 1) {
                break;
            }
            $end++;
        }
        $this->emit(TokenKind::Operator, $pos, $end);

        return $end;
    }

    /** `: Base, Other` after a class or enum name. Returns the position after it. */
    private function baseTypes(int $pos): int
    {
        if (preg_match(self::BASE_TYPES, $this->code, $m, PREG_OFFSET_CAPTURE, $pos) !== 1) {
            return $pos;
        }

        $this->emit(TokenKind::Punctuation, $m[2][1], $m[2][1] + 1);
        $this->emit(TokenKind::Type, $m[4][1], $m[4][1] + strlen($m[4][0]));

        return $m[4][1] + strlen($m[4][0]);
    }

    /** `namespace System.IO` after `using`. Returns the position after it. */
    private function usingTarget(int $pos): int
    {
        if (preg_match(self::USING, $this->code, $m, PREG_OFFSET_CAPTURE, $pos) !== 1) {
            return $pos;
        }

        $this->emit(TokenKind::Keyword, $m[2][1], $m[2][1] + strlen($m[2][0]));
        $target = $m[4];
        if (strtolower($m[2][0]) === 'namespace') {
            $this->emit(TokenKind::Type, $target[1], $target[1] + strlen($target[0]));
        }

        return $target[1] + strlen($target[0]);
    }

    private function isCmdlet(string $lower): bool
    {
        $dash = strpos($lower, '-');
        if ($dash === false || ! (self::VERBS[substr($lower, 0, $dash)] ?? false)) {
            return false;
        }

        return strspn($lower, self::LETTERS, $dash + 1, 1) === 1 && strpos($lower, '-', $dash + 1) === false && strspn($lower, self::LETTERS, 0, 1) === 1;
    }

    /** `name =` (but not `==`): a hashtable key or a named attribute argument. */
    private function assignedNext(int $end): bool
    {
        $p = $end + strspn($this->code, " \t", $end);

        return ($this->code[$p] ?? '') === '=' && ! in_array($this->code[$p + 1] ?? '', ['=', '~'], true);
    }

    private function variableKind(string $text): TokenKind
    {
        return match (strtolower($text)) {
            '$true', '$false', '$null' => TokenKind::Constant,
            default => TokenKind::Variable,
        };
    }

    private function flushPlain(int $upTo): void
    {
        if ($upTo > $this->from) {
            $this->out->write(TokenKind::Plain, substr($this->code, $this->from, $upTo - $this->from));
            $this->from = $upTo;
        }
    }

    private function comment(int $start, int $end): void
    {
        if ($end <= $start) {
            return;
        }

        $this->flushPlain($start);
        CommentScan::write($this->out, substr($this->code, $start, $end - $start), TokenKind::Comment, DocDialect::PowerShell);
        $this->from = $end;
    }

    private function emit(TokenKind $kind, int $start, int $end): void
    {
        if ($end <= $start) {
            return;
        }

        $this->flushPlain($start);
        $this->out->write($kind, substr($this->code, $start, $end - $start));
        $this->from = $end;
    }
}
