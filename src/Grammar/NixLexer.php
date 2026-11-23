<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for Nix.
 *
 * What a keyword table cannot say, and why this is a lexer:
 *
 *   - strings nest: `"a ${f "b ${c}"}"` puts code inside a string inside code, so the
 *     lexer keeps a stack of suspended states, each either code or the inside of a
 *     string. `''…''` strings have their own escapes (`''$`, `'''`, `''\n`) and `\`
 *     is an escape only in `"…"` strings;
 *   - paths are bare words: `./foo`, `/abs`, `~/x`, `a/b` and `<nixpkgs>` are strings,
 *     but `//` is the update operator and `/*` a comment;
 *   - a name is a property when `=` follows it (also dotted: `a.b.c = …`), a
 *     parameter when `:` follows it or when it stands in a `{ a, b ? 1, ... }:`
 *     pattern, a function when it is a builtin.
 *
 * A pattern is recognized by a bounded look at the text after `{`; a default value
 * with braces nested three deep, or with a string that spans lines, is not read as a
 * pattern (its names then stay plain). `a:b` without a space is a URI, as it is for Nix
 * itself.
 *
 * Single pass, and every byte is emitted once. A failed pattern look ends within the
 * next few braces; a failed URI, relative path or binding look is remembered, so the
 * names after it in the same run do not repeat it.
 */
final class NixLexer implements Grammar
{
    private const array KEYWORDS = [
        'let' => true,
        'in' => true,
        'with' => true,
        'rec' => true,
        'inherit' => true,
        'if' => true,
        'then' => true,
        'else' => true,
        'assert' => true,
        'import' => true,
    ];

    private const array CONSTANTS = [
        'true' => true,
        'false' => true,
        'null' => true,
    ];

    /** Functions that need no `builtins.` prefix. */
    private const array GLOBALS = [
        'map' => true,
        'toString' => true,
        'throw' => true,
        'abort' => true,
        'removeAttrs' => true,
        'baseNameOf' => true,
        'dirOf' => true,
        'derivation' => true,
        'isNull' => true,
        'fetchTarball' => true,
        'fetchGit' => true,
        'fetchurl' => true,
        'fetchMercurial' => true,
        'scopedImport' => true,
        'placeholder' => true,
    ];

    /** Library functions that `with lib;` makes callable without a prefix. */
    private const array LIB_NAMES = [
        'mkIf' => true,
        'mkOption' => true,
        'mkDefault' => true,
        'mkForce' => true,
        'mkMerge' => true,
        'mkEnableOption' => true,
        'optional' => true,
        'optionals' => true,
        'optionalString' => true,
        'optionalAttrs' => true,
        'concatStringsSep' => true,
        'mapAttrs' => true,
        'filterAttrs' => true,
    ];

    private const array LIB_NAMESPACES = [
        'strings' => true,
        'lists' => true,
        'attrsets' => true,
        'trivial' => true,
        'modules' => true,
        'options' => true,
        'generators' => true,
    ];

    /** Values, not functions, among the members of `builtins`. */
    private const array BUILTIN_VALUES = [
        'currentSystem' => true,
        'currentTime' => true,
        'nixVersion' => true,
        'langVersion' => true,
        'storeDir' => true,
        'nixPath' => true,
    ];

    /** A name, then any number of `.name` segments. */
    private const string CHAIN = "/\\G[A-Za-z_][A-Za-z0-9_'-]*+(?:\\.[A-Za-z_][A-Za-z0-9_'-]*+)*+/";

    /**
     * An attribute path that may have quoted and interpolated segments:
     * `environment.etc."a.conf".text`, `a.${name}.b`. An interpolated segment holds no
     * braces, quotes, `=` or `;`, so no name inside it can start a binding of its own.
     */
    private const string ATTR_PATH = "/\\G[A-Za-z_][A-Za-z0-9_'-]*+(?:\\.(?:[A-Za-z_][A-Za-z0-9_'-]*+|\"[^\"\\\\\$\n]*+\"|\\\$\\{[^{}\"'=;\n]*+\\}))*+/";

    /** The bytes a URI scheme and the head of a relative path are made of. */
    private const string SCHEME_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789+.-';

    private const string RELATIVE_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_+.-';

    private const string URI = "/\\G[A-Za-z][A-Za-z0-9+.-]*+:[A-Za-z0-9%\\/?:@&=+,_.!~*'-][A-Za-z0-9%\\/?:@&=+\$,_.!~*'-]*+/";

    private const string URI_TAIL = "/[A-Za-z0-9%\\/?:@&=+,_.!~*'-]/A";

    private const string PATH = '/\G(?:\.\.?|~)?\/[A-Za-z0-9_.+~-][A-Za-z0-9_.+~\/-]*+/';

    private const string RELATIVE_PATH = '/\G[A-Za-z_][A-Za-z0-9_.+-]*+\/[A-Za-z0-9_.+~-][A-Za-z0-9_.+~\/-]*+/';

    private const string SEARCH_PATH = '/\G<[A-Za-z0-9_.+-]++(?:\/[A-Za-z0-9_.+-]++)*+>/';

    private const string NUMBER = '/\G[0-9]++(?:\.[0-9]*+)?(?:[eE][+-]?[0-9]++)?/';

    private const string DOT_NUMBER = '/\G\.[0-9]++(?:[eE][+-]?[0-9]++)?/';

    /**
     * A parameter pattern: `{ a, b ? 1, ... }`, optionally followed by `@arg`, then the
     * colon. A default may hold one-line strings and braces nested two deep; that bound
     * keeps every failed look within the next few braces.
     */
    private const string PATTERN = "/\\G\\{(?:(?&w)(?:\\.\\.\\.|[A-Za-z_][A-Za-z0-9_'-]*+(?:(?&w)\\?(?:#[^\\n]*+|\\/\\*(?:[^*]|\\*(?!\\/))*+\\*\\/|\"(?:[^\"\\\\\\n]|\\\\.)*+\"|''(?:[^'\\n]|'(?!'))*+''|'(?!')|[^,{}\"#']|\\{(?:[^{}]|\\{[^{}]*+\\})*+\\})*+)?)(?&w),?)*+(?&w)\\}(?:(?&w)@(?&w)[A-Za-z_][A-Za-z0-9_'-]*+)?+(?&w):(?(DEFINE)(?<w>(?:\\s++|#[^\\n]*+|\\/\\*(?:[^*]|\\*(?!\\/))*+\\*\\/)*+))/";

    private ?Renderer $out = null;

    private ?TokenKind $pendingKind = null;

    private string $pending = '';

    /**
     * Where the last failed look for a URI, a relative path or a binding attribute path
     * ended. Every name that starts before such an end lies inside the same run, so the
     * same look from it fails at the same place and is skipped.
     */
    private int $uriFailEnd = 0;

    private int $relativeFailEnd = 0;

    private int $pathFailEnd = 0;

    public function tokenize(string $code, Renderer $out): void
    {
        $this->out = $out;
        $this->pendingKind = null;
        $this->pending = '';
        $this->uriFailEnd = 0;
        $this->relativeFailEnd = 0;
        $this->pathFailEnd = 0;

        $len = strlen($code);
        $pos = 0;

        $mode = 'c'; // c: code, s: inside "…", i: inside ''…''
        $depth = 0; // open braces of the current code frame
        $stack = []; // suspended [mode, depth] pairs
        $patternEnd = -1; // the end of the `{ … }` parameter pattern being read
        $expectParam = false;

        while ($pos < $len) {
            $byte = $code[$pos];

            if ($mode === 's') {
                $run = strcspn($code, '"\\$', $pos);
                if ($run > 0) {
                    $this->emit(TokenKind::String, substr($code, $pos, $run));
                    $pos += $run;
                    continue;
                }

                if ($byte === '"') {
                    $this->emit(TokenKind::String, '"');
                    $pos++;
                    [$mode, $depth] = array_pop($stack);
                } elseif ($byte === '\\') {
                    $take = 2;
                    while (($pos + $take) < $len && (ord($code[$pos + $take]) & 0xC0) === 0x80 && ord($code[$pos + 1]) >= 0xC0) {
                        $take++;
                    }
                    $take = min($take, $len - $pos);
                    $this->emit(TokenKind::StringEscape, substr($code, $pos, $take));
                    $pos += $take;
                } elseif (($code[$pos + 1] ?? '') === '$') {
                    // `$$` is a literal pair, so the brace in `$${` opens nothing.
                    $this->emit(TokenKind::String, '$$');
                    $pos += 2;
                } elseif (($code[$pos + 1] ?? '') === '{') {
                    $this->emit(TokenKind::Punctuation, '${');
                    $pos += 2;
                    $stack[] = [$mode, $depth];
                    $mode = 'c';
                    $depth = 0;
                } else {
                    $this->emit(TokenKind::String, '$');
                    $pos++;
                }
                continue;
            }

            if ($mode === 'i') {
                $run = strcspn($code, "'$", $pos);
                if ($run > 0) {
                    $this->emit(TokenKind::String, substr($code, $pos, $run));
                    $pos += $run;
                    continue;
                }

                if ($byte === "'") {
                    if (($code[$pos + 1] ?? '') !== "'") {
                        $this->emit(TokenKind::String, "'");
                        $pos++;
                        continue;
                    }

                    $third = $code[$pos + 2] ?? '';
                    if ($third === '$' || $third === "'") {
                        $this->emit(TokenKind::StringEscape, substr($code, $pos, 3));
                        $pos += 3;
                    } elseif ($third === '\\') {
                        $take = min(4, $len - $pos);
                        while (($pos + $take) < $len && (ord($code[$pos + $take]) & 0xC0) === 0x80) {
                            $take++;
                        }
                        $this->emit(TokenKind::StringEscape, substr($code, $pos, $take));
                        $pos += $take;
                    } else {
                        $this->emit(TokenKind::String, "''");
                        $pos += 2;
                        [$mode, $depth] = array_pop($stack);
                    }
                } elseif (($code[$pos + 1] ?? '') === '$') {
                    // `$$` is a literal pair, so the brace in `$${` opens nothing.
                    $this->emit(TokenKind::String, '$$');
                    $pos += 2;
                } elseif (($code[$pos + 1] ?? '') === '{') {
                    $this->emit(TokenKind::Punctuation, '${');
                    $pos += 2;
                    $stack[] = [$mode, $depth];
                    $mode = 'c';
                    $depth = 0;
                } else {
                    $this->emit(TokenKind::String, '$');
                    $pos++;
                }
                continue;
            }

            // Code.
            if ($byte === ' ' || $byte === "\t" || $byte === "\n" || $byte === "\r") {
                $run = strspn($code, " \t\r\n", $pos);
                $this->emit(TokenKind::Plain, substr($code, $pos, $run));
                $pos += $run;
                continue;
            }

            if ($byte === '#') {
                $run = strcspn($code, "\n", $pos);
                $this->comment(substr($code, $pos, $run));
                $pos += $run;
                continue;
            }

            if ($byte === '"') {
                $this->emit(TokenKind::String, '"');
                $pos++;
                $stack[] = [$mode, $depth];
                $mode = 's';
                continue;
            }

            if ($byte === "'") {
                if (($code[$pos + 1] ?? '') === "'") {
                    $this->emit(TokenKind::String, "''");
                    $pos += 2;
                    $stack[] = [$mode, $depth];
                    $mode = 'i';
                } else {
                    $this->emit(TokenKind::Plain, "'");
                    $pos++;
                }
                continue;
            }

            if ($byte === '/') {
                $next = $code[$pos + 1] ?? '';
                if ($next === '*') {
                    $end = strpos($code, '*/', $pos + 2);
                    $stop = $end === false ? $len : $end + 2;
                    $this->comment(substr($code, $pos, $stop - $pos));
                    $pos = $stop;
                    continue;
                }

                if ($next === '/') {
                    $this->emit(TokenKind::Operator, '//');
                    $pos += 2;
                    continue;
                }
            }

            if (($byte === '/' || $byte === '.' || $byte === '~') && preg_match(self::PATH, $code, $m, 0, $pos) === 1) {
                $this->emit(TokenKind::String, $m[0]);
                $pos += strlen($m[0]);
                continue;
            }

            if ($byte === '<' && preg_match(self::SEARCH_PATH, $code, $m, 0, $pos) === 1) {
                $this->emit(TokenKind::String, $m[0]);
                $pos += strlen($m[0]);
                continue;
            }

            if ($byte >= '0' && $byte <= '9') {
                preg_match(self::NUMBER, $code, $m, 0, $pos);
                $this->emit(TokenKind::Number, $m[0]);
                $pos += strlen($m[0]);
                continue;
            }

            if ($byte >= 'a' && $byte <= 'z' || $byte >= 'A' && $byte <= 'Z' || $byte === '_') {
                $pos = $this->word($code, $pos, $len, $patternEnd, $expectParam);
                continue;
            }

            switch ($byte) {
                case '$':
                    if (($code[$pos + 1] ?? '') === '{') {
                        $this->emit(TokenKind::Punctuation, '${');
                        $pos += 2;
                        $stack[] = [$mode, $depth];
                        $depth = 0;
                    } else {
                        $this->emit(TokenKind::Plain, '$');
                        $pos++;
                    }
                    break;
                case '{':
                    if (preg_match(self::PATTERN, $code, $m, 0, $pos) === 1) {
                        $patternEnd = $pos + strlen($m[0]);
                        $expectParam = true;
                    }
                    $this->emit(TokenKind::Punctuation, '{');
                    $pos++;
                    $depth++;
                    break;
                case '}':
                    if ($depth > 0) {
                        $depth--;
                        $this->emit(TokenKind::Punctuation, '}');
                        $pos++;
                    } elseif ($stack !== []) {
                        $this->emit(TokenKind::Punctuation, '}');
                        $pos++;
                        [$mode, $depth] = array_pop($stack);
                    } else {
                        $this->emit(TokenKind::Punctuation, '}');
                        $pos++;
                    }
                    break;
                case ',':
                    $this->emit(TokenKind::Punctuation, ',');
                    $pos++;
                    $expectParam = $pos < $patternEnd;
                    break;
                case '.':
                    if ($this->startsDotNumber($code, $pos) && preg_match(self::DOT_NUMBER, $code, $m, 0, $pos) === 1) {
                        $this->emit(TokenKind::Number, $m[0]);
                        $pos += strlen($m[0]);
                    } elseif (str_starts_with(substr($code, $pos, 3), '...')) {
                        $this->emit(TokenKind::Punctuation, '...');
                        $pos += 3;
                    } else {
                        $this->emit(TokenKind::Punctuation, '.');
                        $pos++;
                    }
                    break;
                case '[':
                case ']':
                case '(':
                case ')':
                case ';':
                case ':':
                    $this->emit(TokenKind::Punctuation, $byte);
                    $pos++;
                    break;
                case '@':
                    $this->emit(TokenKind::Operator, '@');
                    $pos++;
                    if (preg_match("/\\G\\s*+([A-Za-z_][A-Za-z0-9_'-]*+)/", $code, $m, 0, $pos) === 1) {
                        $gap = strlen($m[0]) - strlen($m[1]);
                        if ($gap > 0) {
                            $this->emit(TokenKind::Plain, substr($m[0], 0, $gap));
                        }
                        $isArg = $this->followsPatternOrPrecedesIt($code, $pos + strlen($m[0]));
                        $this->emit($isArg ? TokenKind::Parameter : TokenKind::Plain, $m[1]);
                        $pos += strlen($m[0]);
                    }
                    break;
                default:
                    $pos = $this->operator($code, $pos, $len);
            }
        }

        $this->flushPending();
        $this->out = null;
    }

    /**
     * Whether the name after `@` is an argument binding: `{ … }@args:` ends in a colon,
     * `args@{ … }:` is read from the other side by {@see word()}.
     */
    private function followsPatternOrPrecedesIt(string $code, int $after): bool
    {
        return preg_match('/\G\s*+:/', $code, $m, 0, $after) === 1;
    }

    private function operator(string $code, int $pos, int $len): int
    {
        $two = substr($code, $pos, 2);
        $text = match (true) {
            in_array($two, ['++', '->', '==', '!=', '<=', '>=', '&&', '||'], true) => $two,
            str_contains('+-*/<>=!?&|', $code[$pos]) => $code[$pos],
            default => '',
        };

        if ($text === '') {
            // Bytes of a multibyte character stay together so a run never splits one.
            $run = 1;
            while (($pos + $run) < $len && (ord($code[$pos + $run]) & 0xC0) === 0x80 && ord($code[$pos]) >= 0xC0) {
                $run++;
            }
            $this->emit(TokenKind::Plain, substr($code, $pos, $run));

            return $pos + $run;
        }

        $this->emit(TokenKind::Operator, $text);

        return $pos + strlen($text);
    }

    private function word(string $code, int $pos, int $len, int $patternEnd, bool &$expectParam): int
    {
        if ($expectParam && $pos < $patternEnd) {
            preg_match(self::CHAIN, $code, $m, 0, $pos);
            $name = $m[0];
            $this->emit(TokenKind::Parameter, $name);
            $expectParam = false;

            return $pos + strlen($name);
        }

        if ($pos >= $this->uriFailEnd) {
            if (preg_match(self::URI, $code, $m, 0, $pos) === 1) {
                $this->emit(TokenKind::String, $m[0]);

                return $pos + strlen($m[0]);
            }
            $this->uriFailEnd = $pos + strspn($code, self::SCHEME_CHARS, $pos);
        }

        if ($pos >= $this->relativeFailEnd) {
            if (preg_match(self::RELATIVE_PATH, $code, $m, 0, $pos) === 1) {
                $this->emit(TokenKind::String, $m[0]);

                return $pos + strlen($m[0]);
            }
            $this->relativeFailEnd = $pos + strspn($code, self::RELATIVE_CHARS, $pos);
        }

        preg_match(self::CHAIN, $code, $m, 0, $pos);
        $chain = $m[0];
        $end = $pos + strlen($chain);
        $next = $code[$end] ?? '';
        $dotted = str_contains($chain, '.');

        if (! $dotted) {
            if (array_key_exists($chain, self::KEYWORDS) && ! $this->isBinding($code, $end)) {
                $this->emit(TokenKind::Keyword, $chain);

                return $end;
            }

            if (array_key_exists($chain, self::CONSTANTS) && ! $this->isBinding($code, $end)) {
                $this->emit(TokenKind::Constant, $chain);

                return $end;
            }

            if ($chain === 'or' && ! $this->isBinding($code, $end)) {
                $this->emit(TokenKind::Operator, $chain);

                return $end;
            }

            $after = $code[$end + strspn($code, " \t\r\n", $end)] ?? '';
            if ($after === '@' || $after === ':' && ($next !== ':' || ! $this->uriFollows($code, $end + 1))) {
                $this->emit(TokenKind::Parameter, $chain);

                return $end;
            }
        }

        if ($pos >= $this->pathFailEnd) {
            preg_match(self::ATTR_PATH, $code, $m, 0, $pos);
            $path = $m[0];
            if ($this->isBinding($code, $pos + strlen($path))) {
                return $this->binding($path, $pos);
            }
            $this->pathFailEnd = $pos + strlen($path);
        }

        if (! $dotted) {
            $this->emit(array_key_exists($chain, self::GLOBALS) || array_key_exists($chain, self::LIB_NAMES) ? TokenKind::Function : TokenKind::Plain, $chain);

            return $end;
        }

        $this->emit($this->chainKind($chain), $chain);

        return $end;
    }

    /**
     * The segments of an attribute path that an `=` follows, up to the first interpolated
     * one: that is code, so the main loop reads it, and the names after it come back here.
     */
    private function binding(string $path, int $pos): int
    {
        preg_match_all('/[A-Za-z_][A-Za-z0-9_\'-]*+|"[^"]*+"|\.|\$/', $path, $parts, PREG_OFFSET_CAPTURE);
        foreach ($parts[0] as [$part, $offset]) {
            if ($part === '$') {
                return $pos + $offset;
            }

            $kind = match ($part[0]) {
                '.' => TokenKind::Punctuation,
                '"' => TokenKind::String,
                default => TokenKind::Property,
            };
            $this->emit($kind, $part);
        }

        return $pos + strlen($path);
    }

    /** `.5` is a number where no value precedes it to select from. */
    private function startsDotNumber(string $code, int $pos): bool
    {
        $next = $code[$pos + 1] ?? '';
        if ($next < '0' || $next > '9') {
            return false;
        }

        return $pos === 0 || ! str_contains("abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_'\")]}", $code[$pos - 1]);
    }

    private function chainKind(string $chain): TokenKind
    {
        $parts = explode('.', $chain);
        $head = $parts[0];

        if ($head === 'builtins') {
            return array_key_exists($parts[1], self::BUILTIN_VALUES) ? TokenKind::Constant : TokenKind::Function;
        }

        if ($head === 'pkgs' && ($parts[1] ?? '') === 'lib') {
            array_shift($parts);
            $head = 'lib';
        }

        if ($head === 'lib' && count($parts) > 1) {
            return match (true) {
                $parts[1] === 'types' => TokenKind::Type,
                count($parts) === 2 && ! str_starts_with($parts[1], 'fake') || array_key_exists($parts[1], self::LIB_NAMESPACES) => TokenKind::Function,
                default => TokenKind::Plain,
            };
        }

        return TokenKind::Plain;
    }

    /** Whether an `=` (not `==`) follows, after blanks. */
    private function isBinding(string $code, int $from): bool
    {
        $len = strlen($code);
        $at = $from + strspn($code, " \t\r\n", $from);

        return $at < $len && $code[$at] === '=' && ($code[$at + 1] ?? '') !== '=';
    }

    private function uriFollows(string $code, int $from): bool
    {
        return preg_match(self::URI_TAIL, $code, $m, 0, $from) === 1;
    }

    /** Adjacent plain, string and comment pieces are merged into one run; every other token stands alone. */
    private function emit(TokenKind $kind, string $text): void
    {
        if ($text === '') {
            return;
        }

        if ($kind === $this->pendingKind && ($kind === TokenKind::Plain || $kind === TokenKind::String)) {
            $this->pending .= $text;

            return;
        }

        $this->flushPending();
        $this->pendingKind = $kind;
        $this->pending = $text;
    }

    private function comment(string $text): void
    {
        $this->flushPending();
        if ($this->out !== null && $text !== '') {
            CommentScan::write($this->out, $text);
        }
    }

    private function flushPending(): void
    {
        if ($this->pendingKind !== null && $this->pending !== '') {
            $this->out?->write($this->pendingKind, $this->pending);
        }

        $this->pendingKind = null;
        $this->pending = '';
    }
}
