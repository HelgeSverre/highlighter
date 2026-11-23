<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for nginx configuration.
 *
 * A file is a list of statements. A statement is words separated by whitespace and ends
 * with `;`, or with `{` when it opens a block. The first word of a statement is the
 * directive (or the block name) and is a keyword; what the later words mean depends on it:
 *
 *   - `location` takes the modifiers `=`, `~`, `~*` and `^~`, and `if` takes `=`, `!=`,
 *     `~`, `~*`, `!~`, `!~*` and the file tests `-f`, `-d`, `-e`, `-x`. Whatever follows
 *     a regex operator is a regex and is written as a string, and so is a word that
 *     itself starts with `~` (`server_name ~^www\d+\.`) and the pattern of `rewrite`
 *     and `fastcgi_split_path_info`;
 *   - nginx reads an `if` condition as ordinary words and then strips one `(` from the
 *     front of the first and one `)` from the end of the last, so only those two are
 *     punctuation: a regex such as `^(www\.)?(.+)$` keeps its own parentheses;
 *   - inside `map`, `geo`, `types` and `split_clients` the first word of a line is a key,
 *     not a directive, so only the few real directives of those blocks are keywords;
 *   - the `name=value` words of `listen`, `limit_req_zone`, `proxy_cache_path` and a few
 *     others split into a property, an `=` and a value.
 *
 * `#` starts a comment only where a word could start. Variables `$name` and `${name}`
 * are found in plain words and inside quoted strings, but not in a regex. A `*_by_lua_block`
 * body is Lua: it is left plain and skipped by counting braces, so the block still closes
 * where nginx closes it.
 *
 * Single pass; every byte is emitted once and nothing is rescanned.
 */
final class NginxLexer implements Grammar
{
    /** Blocks whose lines are `key value;` pairs instead of directives. */
    private const array TABLE_BLOCKS = ['map', 'geo', 'types', 'split_clients', 'charset_map'];

    /** The real directives that can still appear inside a table block. */
    private const array TABLE_DIRECTIVES = ['default', 'hostnames', 'include', 'volatile', 'ranges', 'proxy', 'delete'];

    /** Directives whose `name=value` arguments are options. */
    private const array OPTION_DIRECTIVES = [
        'listen',
        'server',
        'limit_req_zone',
        'limit_conn_zone',
        'limit_req',
        'proxy_cache_path',
        'fastcgi_cache_path',
        'uwsgi_cache_path',
        'scgi_cache_path',
        'access_log',
        'resolver',
    ];

    /** Directives whose argument at the given index is a regular expression. */
    private const array REGEX_ARGUMENTS = ['rewrite' => 0, 'fastcgi_split_path_info' => 0];

    private const string NUMBER = '/^[0-9]+(?:\.[0-9]+)?(?:ms|[smhdwMykKgG]|r\/[sm])?$/D';

    private const string OPTION = '/^([a-z_][a-z0-9_]*)=(.*)$/Ds';

    private const string NAME_BYTES = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_';

    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;

        $atStart = true; // the next word is the first of a statement
        $directive = '';
        $arg = 0; // arguments seen in this statement
        $regexNext = false; // the next word is a regex
        $opened = false; // the `(` of an `if` condition has been written
        /** @var list<bool> $tables whether each open block is a table block */
        $tables = [];
        $inTable = false;

        while ($pos < $len) {
            $byte = $code[$pos];

            $space = strspn($code, " \t\r\n", $pos);
            if ($space > 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $space));
                $pos += $space;
                continue;
            }

            if ($byte === '#') {
                $end = $pos + strcspn($code, "\n", $pos);
                $out->write(TokenKind::Comment, substr($code, $pos, $end - $pos));
                $pos = $end;
                continue;
            }

            if ($byte === ';' || $byte === '}') {
                $out->write(TokenKind::Punctuation, $byte);
                if ($byte === '}') {
                    array_pop($tables);
                    $inTable = $tables !== [] && $tables[array_key_last($tables)];
                }
                $atStart = true;
                $directive = '';
                $arg = 0;
                $regexNext = false;
                $opened = false;
                $pos++;
                continue;
            }

            if ($byte === '{') {
                $out->write(TokenKind::Punctuation, '{');
                $pos++;
                if (str_ends_with($directive, '_block') && str_contains($directive, 'lua')) {
                    $pos = $this->skipLua($code, $pos, $out);
                } else {
                    $tables[] = ! $inTable && in_array($directive, self::TABLE_BLOCKS, true);
                    $inTable = $tables[array_key_last($tables)];
                }
                $atStart = true;
                $directive = '';
                $arg = 0;
                $regexNext = false;
                $opened = false;
                continue;
            }

            $inIf = $directive === 'if';
            if ($inIf && $byte === '(' && $arg === 0 && ! $opened) {
                $out->write(TokenKind::Punctuation, '(');
                $opened = true;
                $pos++;
                continue;
            }

            if ($byte === '"' || $byte === "'") {
                $pos = $this->string($code, $pos, $out);
                if ($atStart) {
                    $atStart = false;
                    $directive = $byte;
                } else {
                    $arg++;
                }
                $regexNext = false;
                continue;
            }

            $end = $this->wordEnd($code, $pos);
            $word = substr($code, $pos, $end - $pos);
            $pos = $end;

            $close = $inIf && str_ends_with($word, ')') && $this->endsStatement($code, $pos);
            if ($close) {
                $word = substr($word, 0, -1);
            }

            if ($word === '') {
                // The `)` stood alone.
            } elseif ($regexNext) {
                $regexNext = false;
                $out->write(TokenKind::String, $word);
                $arg++;
            } elseif ($atStart) {
                $atStart = false;
                $directive = $word;
                $arg = 0;
                if (! $inTable || in_array($word, self::TABLE_DIRECTIVES, true)) {
                    $out->write(TokenKind::Keyword, $word);
                } else {
                    $this->value($word, $out);
                }
            } else {
                $regexNext = $this->argument($word, $directive, $arg, $out);
                $arg++;
            }

            if ($close) {
                $out->write(TokenKind::Punctuation, ')');
            }
        }
    }

    /**
     * Whether nothing but blanks and comments stand between $pos and the `{`, `;` or `}`
     * that ends the statement. Stops at the first other byte, so every byte it passes is
     * one the main loop writes next.
     */
    private function endsStatement(string $code, int $pos): bool
    {
        $len = strlen($code);
        while (true) {
            $pos += strspn($code, " \t\r\n", $pos);
            if ($pos >= $len) {
                return true;
            }
            if ($code[$pos] !== '#') {
                return str_contains('{;}', $code[$pos]);
            }
            $pos += strcspn($code, "\n", $pos);
        }
    }

    /**
     * Writes a non-first word and says whether the next word is a regex.
     */
    private function argument(string $word, string $directive, int $arg, Renderer $out): bool
    {
        $inIf = $directive === 'if';

        if ($word === '~' || $word === '~*') {
            $out->write(TokenKind::Operator, $word);

            return true;
        }

        if ($inIf && ($word === '!~' || $word === '!~*')) {
            $out->write(TokenKind::Operator, $word);

            return true;
        }

        if ($inIf && ($word === '=' || $word === '!=' || preg_match('/^!?-[fdex]$/D', $word) === 1)) {
            $out->write(TokenKind::Operator, $word);

            return false;
        }

        if ($directive === 'location' && ($word === '=' || $word === '^~')) {
            $out->write(TokenKind::Operator, $word);

            return false;
        }

        $this->value($word, $out, $directive, $arg);

        return false;
    }

    /**
     * Writes a word that is not an operator: a regex, a constant, a number, an option or
     * plain text with variables.
     */
    private function value(string $word, Renderer $out, string $directive = '', int $arg = 1): void
    {
        if ($word[0] === '~') {
            $mark = ($word[1] ?? '') === '*' ? 2 : 1;
            $out->write(TokenKind::Operator, substr($word, 0, $mark));
            if (strlen($word) > $mark) {
                $out->write(TokenKind::String, substr($word, $mark));
            }

            return;
        }

        if ((self::REGEX_ARGUMENTS[$directive] ?? -1) === $arg) {
            $out->write(TokenKind::String, $word);

            return;
        }

        if ($word === 'on' || $word === 'off') {
            $out->write(TokenKind::Constant, $word);

            return;
        }

        if (preg_match(self::NUMBER, $word) === 1) {
            $out->write(TokenKind::Number, $word);

            return;
        }

        $option = [];
        if (in_array($directive, self::OPTION_DIRECTIVES, true) && preg_match(self::OPTION, $word, $option) === 1) {
            $out->write(TokenKind::Property, $option[1]);
            $out->write(TokenKind::Operator, '=');
            if ($option[2] === 'on' || $option[2] === 'off') {
                $out->write(TokenKind::Constant, $option[2]);
            } elseif (preg_match(self::NUMBER, $option[2]) === 1) {
                $out->write(TokenKind::Number, $option[2]);
            } elseif ($option[2] !== '') {
                $this->variables($option[2], TokenKind::Plain, $out);
            }

            return;
        }

        $this->variables($word, TokenKind::Plain, $out);
    }

    /** End of the word that starts at $pos; `${name}` stays inside it though `{` ends a word. */
    private function wordEnd(string $code, int $pos): int
    {
        $len = strlen($code);
        $mask = " \t\r\n;{}";
        $start = $pos;

        while ($pos < $len) {
            $pos += strcspn($code, $mask, $pos);
            if ($pos < $len && $code[$pos] === '{' && $pos > $start && $code[$pos - 1] === '$') {
                $name = strspn($code, self::NAME_BYTES, $pos + 1);
                if ($name > 0 && ($code[$pos + 1 + $name] ?? '') === '}') {
                    $pos += $name + 2;
                    continue;
                }
            }
            break;
        }

        // A byte nothing above could consume must still advance.
        return max($pos, $start + 1);
    }

    /** Writes $text as $base runs with `$name` and `${name}` as variables. */
    private function variables(string $text, TokenKind $base, Renderer $out): void
    {
        $len = strlen($text);
        $from = 0;
        $at = 0;

        while (($at = strpos($text, '$', $at)) !== false) {
            $end = $this->variableEnd($text, $at);
            if ($end === $at) {
                $at++;
                continue;
            }

            if ($at > $from) {
                $out->write($base, substr($text, $from, $at - $from));
            }
            $out->write(TokenKind::Variable, substr($text, $at, $end - $at));
            $from = $end;
            $at = $end;
        }

        if ($from < $len) {
            $out->write($base, substr($text, $from));
        }
    }

    /** End of the variable at $at, or $at if the `$` starts none. */
    private function variableEnd(string $text, int $at): int
    {
        if (($text[$at + 1] ?? '') === '{') {
            $name = strspn($text, self::NAME_BYTES, $at + 2);

            return $name > 0 && ($text[$at + 2 + $name] ?? '') === '}' ? $at + $name + 3 : $at;
        }

        $name = strspn($text, self::NAME_BYTES, $at + 1);

        return $name > 0 ? $at + 1 + $name : $at;
    }

    /** Writes the quoted string at $pos and returns the offset after it. */
    private function string(string $code, int $pos, Renderer $out): int
    {
        $len = strlen($code);
        $quote = $code[$pos];
        $mask = $quote . '\\$';
        $from = $pos;
        $at = $pos + 1;

        while ($at < $len) {
            $at += strcspn($code, $mask, $at);
            if ($at >= $len) {
                break;
            }

            $byte = $code[$at];
            if ($byte === $quote) {
                $out->write(TokenKind::String, substr($code, $from, $at + 1 - $from));

                return $at + 1;
            }

            if ($byte === '\\') {
                if (! str_contains('"\'\\trn', $code[$at + 1] ?? ' ')) {
                    $at++;
                    continue;
                }
                if ($at > $from) {
                    $out->write(TokenKind::String, substr($code, $from, $at - $from));
                }
                $out->write(TokenKind::StringEscape, substr($code, $at, 2));
                $at += 2;
                $from = $at;
                continue;
            }

            $end = $this->variableEnd($code, $at);
            if ($end === $at) {
                $at++;
                continue;
            }

            if ($at > $from) {
                $out->write(TokenKind::String, substr($code, $from, $at - $from));
            }
            $out->write(TokenKind::Variable, substr($code, $at, $end - $at));
            $from = $end;
            $at = $end;
        }

        if ($from < $len) {
            $out->write(TokenKind::String, substr($code, $from));
        }

        return $len;
    }

    /**
     * Skips the body of a Lua block whose `{` was just written: plain text up to the
     * matching `}`, which is written as punctuation. Braces in Lua strings and comments
     * do not count. An unbalanced body runs to the end of the input.
     */
    private function skipLua(string $code, int $pos, Renderer $out): int
    {
        $len = strlen($code);
        $depth = 1;
        $at = $pos;

        while ($at < $len) {
            $at += strcspn($code, "{}\"'-[", $at);
            if ($at >= $len) {
                break;
            }

            $byte = $code[$at];
            if ($byte === '{') {
                $depth++;
                $at++;
            } elseif ($byte === '}') {
                if (--$depth === 0) {
                    $this->plain($code, $pos, $at, $out);
                    $out->write(TokenKind::Punctuation, '}');

                    return $at + 1;
                }
                $at++;
            } elseif ($byte === '"' || $byte === "'") {
                $at = $this->luaQuoted($code, $at, $len);
            } elseif ($byte === '-') {
                if (($code[$at + 1] ?? '') !== '-') {
                    $at++;
                } elseif (substr($code, $at + 2, 2) === '[[') {
                    $close = strpos($code, ']]', $at + 4);
                    $at = $close === false ? $len : $close + 2;
                } else {
                    $at += strcspn($code, "\n", $at);
                }
            } elseif (($code[$at + 1] ?? '') === '[') {
                $close = strpos($code, ']]', $at + 2);
                $at = $close === false ? $len : $close + 2;
            } else {
                $at++;
            }
        }

        $this->plain($code, $pos, $len, $out);

        return $len;
    }

    /** Offset after the Lua string that opens at $at; it ends at the closing quote or the line end. */
    private function luaQuoted(string $code, int $at, int $len): int
    {
        $quote = $code[$at];
        $mask = $quote . "\\\n";
        $at++;

        while ($at < $len) {
            $at += strcspn($code, $mask, $at);
            if ($at >= $len) {
                return $len;
            }

            $byte = $code[$at];
            if ($byte === $quote) {
                return $at + 1;
            }
            if ($byte === "\n") {
                return $at;
            }
            $at += 2;
        }

        return $len;
    }

    private function plain(string $code, int $from, int $to, Renderer $out): void
    {
        if ($to > $from) {
            $out->write(TokenKind::Plain, substr($code, $from, $to - $from));
        }
    }
}
