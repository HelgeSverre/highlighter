<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for Elixir.
 *
 * What a keyword table cannot say, and why this is a lexer:
 *
 *   - sigils: `~r/…/i`, `~s(…)`, `~w[…]a`, `~S"""…"""` are strings whose delimiter is
 *     chosen by the code, and a capital letter turns escapes and interpolation off;
 *     given the registry, the pattern of a `~r` or `~R` is read by the regex grammar,
 *     unless it interpolates (`~r/#{x}/`), which keeps it a string around code;
 *   - strings, charlists, quoted atoms and heredocs nest: `"a #{f("b #{c}")}"` puts code
 *     inside a string inside code, so the lexer keeps a stack of frames, each either
 *     code or the inside of one string;
 *   - `:name` is an atom but `a::b` is an operator, `key:` in a keyword list is a
 *     property but `Mod.fun` is a call, `@doc """…"""` is documentation.
 *
 * A name is a call when a parenthesis follows it, when it follows `Module.`, or when
 * `&name/1` captures it; the name `def`, `defp`, `defmacro` or `defguard` gives is a
 * definition. Names after another dot are properties unless called. Calls without
 * parentheses to local functions (`puts x`) are not recognized: they cannot be told
 * from a variable by looking at the line.
 *
 * The names a definition's parenthesised argument patterns bind are parameters, and
 * so are those of the first clause head of a `fn`. A default after `\\`, a type after
 * `::`, a pinned `^name` and a `when` guard bind nothing. A definition without
 * parentheses (`def add a, b do`) and the later clauses of a multi-clause `fn` are
 * not read: their heads cannot be told from the body without a parser.
 *
 * Single pass; the stack is capped, so nothing nests past a fixed depth, and every
 * byte is emitted once.
 */
final class ElixirLexer implements Grammar
{
    private const int MAX_DEPTH = 64;

    /** The next name is a function being declared. */
    private const int DECLARED = 1;

    /** The last token was a `.`. */
    private const int AFTER_DOT = 2;

    /** The `.` follows a module name, so the name after it is a function. */
    private const int DOT_ON_MODULE = 4;

    /** The last token was a module name. */
    private const int MODULE = 8;

    /** The last token was a lone `&`. */
    private const int CAPTURED = 16;

    /** The last token was `@doc`, `@moduledoc` or `@typedoc`. */
    private const int DOCUMENTED = 32;

    /** The last token was `@spec` or `@callback`, so the name that follows is the function being specified. */
    private const int SPECIFIED = 64;

    /** The last token was a `^`: the name it pins is matched against, not bound. */
    private const int PINNED = 128;

    /** The last token was a definition's name and a `(` follows it directly: its parameter list. */
    private const int DEFINED = 256;

    /** Where the parameter state is: in no head, in a `def name(…)` list, or in a `fn … ->` head. */
    private const int HEAD_NONE = 0;

    private const int HEAD_DEF = 1;

    private const int HEAD_FN = 2;

    private const string IDENT = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_@';

    private const string LETTERS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

    private const string UPPER = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    private const string UPPER_DIGITS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    private const string START = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ_';

    private const string HEX = '0123456789abcdefABCDEF';

    private const string DIGITS = '0123456789_';

    private const string BLANK = " \t\r\n\f\v";

    private const string OPERATORS = '+-*/<>=!&|^~\\?@';

    private const string PUNCTUATION = '()[],;%';

    private const array KEYWORDS = [
        'def' => true,
        'defp' => true,
        'defmodule' => true,
        'defmacro' => true,
        'defmacrop' => true,
        'defstruct' => true,
        'defprotocol' => true,
        'defimpl' => true,
        'defdelegate' => true,
        'defguard' => true,
        'defguardp' => true,
        'defexception' => true,
        'defoverridable' => true,
        'do' => true,
        'end' => true,
        'fn' => true,
        'if' => true,
        'else' => true,
        'unless' => true,
        'cond' => true,
        'case' => true,
        'when' => true,
        'with' => true,
        'for' => true,
        'try' => true,
        'catch' => true,
        'rescue' => true,
        'after' => true,
        'raise' => true,
        'reraise' => true,
        'throw' => true,
        'receive' => true,
        'import' => true,
        'require' => true,
        'alias' => true,
        'use' => true,
        'quote' => true,
        'unquote' => true,
        'unquote_splicing' => true,
        'super' => true,
        'in' => true,
        'and' => true,
        'or' => true,
        'not' => true,
    ];

    /** Keywords after which the next name is the function being declared. */
    private const array DECLARATORS = [
        'def' => true,
        'defp' => true,
        'defmacro' => true,
        'defmacrop' => true,
        'defguard' => true,
        'defguardp' => true,
        'defdelegate' => true,
    ];

    private const array CONSTANTS = ['true' => true, 'false' => true, 'nil' => true];

    /** Kernel functions that are usually called without the module and often without parentheses. */
    private const array BUILTINS = [
        'inspect' => true,
        'send' => true,
        'spawn' => true,
        'spawn_link' => true,
        'self' => true,
        'elem' => true,
        'put_elem' => true,
        'length' => true,
        'hd' => true,
        'tl' => true,
        'map_size' => true,
        'tuple_size' => true,
        'byte_size' => true,
        'to_string' => true,
        'apply' => true,
        'exit' => true,
        'max' => true,
        'min' => true,
        'abs' => true,
        'round' => true,
        'trunc' => true,
        'div' => true,
        'rem' => true,
        'get_in' => true,
        'put_in' => true,
        'update_in' => true,
        'is_atom' => true,
        'is_binary' => true,
        'is_boolean' => true,
        'is_float' => true,
        'is_function' => true,
        'is_integer' => true,
        'is_list' => true,
        'is_map' => true,
        'is_nil' => true,
        'is_number' => true,
        'is_pid' => true,
        'is_tuple' => true,
        'is_struct' => true,
    ];

    /** Attributes whose line is a typespec. */
    private const array TYPESPECS = ['spec' => true, 'callback' => true, 'macrocallback' => true, 'type' => true, 'typep' => true, 'opaque' => true];

    /** Typespec attributes that name a function rather than a type. */
    private const array SPEC_FUNCTIONS = ['spec' => true, 'callback' => true, 'macrocallback' => true];

    /** Attributes whose string is documentation. */
    private const array DOC_ATTRIBUTES = ['doc' => true, 'moduledoc' => true, 'typedoc' => true];

    /** The closing byte of a sigil's opening delimiter. */
    private const array SIGIL_CLOSERS = ['/' => '/', '|' => '|', '"' => '"', "'" => "'", '(' => ')', '[' => ']', '{' => '}', '<' => '>'];

    /**
     * The stack of open constructs. A code frame has depth (the `{` opened inside it);
     * a string frame has the rest.
     *
     * @var list<array{code: bool, depth: int, kind: TokenKind, closer: string, mask: string, interp: bool, escapes: bool, heredoc: bool, modifiers: bool}>
     */
    private array $frames = [];

    private Renderer $out;

    private string $code = '';

    private int $len = 0;

    private int $pos = 0;

    /** What the previous token says about the next one: a combination of the CONTEXT_ bits. */
    private int $context = 0;

    /** The rest of the line is a typespec: names are types. */
    private bool $typespec = false;

    /** The head whose names are parameters: one of the HEAD_ constants. */
    private int $head = self::HEAD_NONE;

    /**
     * Where the head is read: the code frame it is in (names in a string or an
     * interpolation inside it are not its parameters), the brackets open inside it (the
     * `(` of a `def` list counts as the first), the depth a default or a type started at
     * (until a comma at that depth nothing is bound; 0 when there is none), whether a
     * `when` guard of a `fn` has started, and whether the `fn` head has a token yet, after
     * which a line break at its top level ends it.
     *
     * @var array{frame: int, depth: int, skip: int, guard: bool, seen: bool}
     */
    private array $headState = ['frame' => -1, 'depth' => 0, 'skip' => 0, 'guard' => false, 'seen' => false];

    public function __construct(
        private readonly ?LanguageRegistry $languages = null,
    ) {}

    public function tokenize(string $code, Renderer $out): void
    {
        $this->out = $out;
        $this->code = $code;
        $this->len = strlen($code);
        $this->pos = 0;
        $this->context = 0;
        $this->typespec = false;
        $this->head = self::HEAD_NONE;
        $this->frames = [$this->codeFrame()];

        while ($this->pos < $this->len) {
            $top = array_key_last($this->frames);
            if ($this->frames[$top]['code']) {
                $this->scanCode($top);
            } else {
                $this->scanString($top);
            }
        }

        $this->code = '';
    }

    /** @return array{code: bool, depth: int, kind: TokenKind, closer: string, mask: string, interp: bool, escapes: bool, heredoc: bool, modifiers: bool} */
    private function codeFrame(): array
    {
        return [
            'code' => true,
            'depth' => 0,
            'kind' => TokenKind::Plain,
            'closer' => '',
            'mask' => '',
            'interp' => false,
            'escapes' => false,
            'heredoc' => false,
            'modifiers' => false,
        ];
    }

    /** @return array{code: bool, depth: int, kind: TokenKind, closer: string, mask: string, interp: bool, escapes: bool, heredoc: bool, modifiers: bool} */
    private function stringFrame(TokenKind $kind, string $closer, bool $interpolates, bool $escapes, bool $modifiers): array
    {
        $heredoc = strlen($closer) === 3;
        $mask = ($heredoc ? "\n" : $closer[0] . '\\') . ($escapes && $heredoc ? '\\' : '') . ($interpolates ? '#' : '');

        return [
            'code' => false,
            'depth' => 0,
            'kind' => $kind,
            'closer' => $closer,
            'mask' => $mask,
            'interp' => $interpolates,
            'escapes' => $escapes,
            'heredoc' => $heredoc,
            'modifiers' => $modifiers,
        ];
    }

    private function scanCode(int $top): void
    {
        $code = $this->code;
        $pos = $this->pos;
        $byte = $code[$pos];

        $blank = strspn($code, self::BLANK, $pos);
        if ($blank > 0) {
            $fnHeadOpen = $this->head === self::HEAD_FN && $this->headState['seen'] && $this->headState['depth'] === 0;
            if (($this->typespec || $fnHeadOpen) && str_contains(substr($code, $pos, $blank), "\n")) {
                $this->typespec = false;
                if ($fnHeadOpen) {
                    $this->head = self::HEAD_NONE;
                }
            }
            $this->out->write(TokenKind::Plain, substr($code, $pos, $blank));
            $this->pos += $blank;

            return;
        }

        if ($byte === '#') {
            $end = $pos + strcspn($code, "\n", $pos);
            CommentScan::write($this->out, substr($code, $pos, $end - $pos));
            $this->pos = $end;

            return;
        }

        $context = $this->context;
        $this->context = 0;
        $pending = ($context & self::DEFINED) !== 0;
        $documented = ($context & self::DOCUMENTED) !== 0;

        if ($byte === '"' || $byte === "'") {
            $this->openString($byte, $documented ? TokenKind::DocComment : TokenKind::String);

            return;
        }

        if ($byte === '~' && $this->openSigil($documented ? TokenKind::DocComment : TokenKind::String)) {
            return;
        }

        if ($byte === ':') {
            $this->atom($top);

            return;
        }

        if ($byte === '?' && $this->charLiteral()) {
            return;
        }

        if ($byte === '@') {
            $name = strspn($code, self::IDENT, $pos + 1);
            if ($name > 0 && strpbrk($code[$pos + 1], self::START) !== false) {
                $attribute = substr($code, $pos + 1, $name);
                $this->out->write(TokenKind::Annotation, '@' . $attribute);
                $this->pos += 1 + $name;
                $this->context = array_key_exists($attribute, self::DOC_ATTRIBUTES) ? self::DOCUMENTED : 0;
                $this->typespec = array_key_exists($attribute, self::TYPESPECS);
                $this->context |= array_key_exists($attribute, self::SPEC_FUNCTIONS) ? self::SPECIFIED : 0;

                return;
            }
        }

        if ($byte === '&') {
            $digits = strspn($code, '0123456789', $pos + 1);
            if ($digits > 0) {
                $this->out->write(TokenKind::Variable, substr($code, $pos, 1 + $digits));
                $this->pos += 1 + $digits;

                return;
            }
        }

        if ($byte >= '0' && $byte <= '9') {
            $this->number();

            return;
        }

        if (strpbrk($byte, self::START) !== false) {
            $this->name($context, $top);

            return;
        }

        if ($byte === '{') {
            $this->frames[$top]['depth']++;
            $this->out->write(TokenKind::Punctuation, '{');
            $this->pos++;
            $this->headOpen($top);

            return;
        }

        if ($byte === '}') {
            $this->out->write(TokenKind::Punctuation, '}');
            $this->pos++;
            if ($this->frames[$top]['depth'] > 0) {
                $this->frames[$top]['depth']--;
                $this->headClose($top);
            } elseif ($top > 0) {
                array_pop($this->frames);
                if ($top === $this->headState['frame']) {
                    $this->head = self::HEAD_NONE;
                }
            }

            return;
        }

        if ($byte === '.') {
            if (($code[$pos + 1] ?? '') === '.') {
                $dots = strspn($code, '.', $pos);
                $this->out->write(TokenKind::Operator, substr($code, $pos, $dots));
                $this->pos += $dots;

                return;
            }

            $this->out->write(TokenKind::Punctuation, '.');
            $this->pos++;
            $this->context = self::AFTER_DOT | (($context & self::MODULE) !== 0 ? self::DOT_ON_MODULE : 0);

            return;
        }

        if ($byte === '<' || $byte === '>') {
            if (($code[$pos + 1] ?? '') === $byte && ($code[$pos + 2] ?? '') !== $byte) {
                $this->out->write(TokenKind::Punctuation, $byte . $byte);
                $this->pos += 2;
                if ($byte === '<') {
                    $this->headOpen($top);
                } else {
                    $this->headClose($top);
                }

                return;
            }
        }

        if (strpbrk($byte, self::PUNCTUATION) !== false) {
            $this->out->write(TokenKind::Punctuation, $byte);
            $this->pos++;
            if ($byte === '(' && $pending) {
                $this->head = self::HEAD_DEF;
                $this->headState = ['frame' => $top, 'depth' => 1, 'skip' => 0, 'guard' => false, 'seen' => true];
            } elseif ($byte === '(' || $byte === '[') {
                $this->headOpen($top);
            } elseif ($byte === ')' || $byte === ']') {
                $this->headClose($top);
            } elseif ($byte === ',' && $this->headState['skip'] >= $this->headState['depth'] && $top === $this->headState['frame']) {
                $this->headState['skip'] = 0;
            }

            return;
        }

        if (strpbrk($byte, self::OPERATORS) !== false) {
            $run = strspn($code, self::OPERATORS, $pos);
            $operator = substr($code, $pos, $run);
            $this->out->write(TokenKind::Operator, $operator);
            $this->pos += $run;
            $this->context = match (true) {
                $operator === '&' => self::CAPTURED,
                $operator[$run - 1] === '^' => self::PINNED,
                default => 0,
            };
            if ($this->head !== self::HEAD_NONE && $top === $this->headState['frame']) {
                if ($operator === '->' && $this->head === self::HEAD_FN && $this->headState['depth'] === 0) {
                    $this->head = self::HEAD_NONE;
                } elseif ($operator === '\\\\' && $this->headState['skip'] === 0) {
                    $this->headState['skip'] = $this->headState['depth'];
                }
            }

            return;
        }

        $end = $pos + 1;
        while ($end < $this->len && ord($code[$end]) >= 128) {
            $end++;
        }
        $this->out->write(TokenKind::Plain, substr($code, $pos, $end - $pos));
        $this->pos = $end;
    }

    private function openString(string $quote, TokenKind $kind): void
    {
        $code = $this->code;
        $pos = $this->pos;
        $heredoc = ($code[$pos + 1] ?? '') === $quote && ($code[$pos + 2] ?? '') === $quote;
        $opener = $heredoc ? $quote . $quote . $quote : $quote;

        $this->out->write($kind, $opener);
        $this->pos += strlen($opener);
        if (count($this->frames) < self::MAX_DEPTH) {
            $this->frames[] = $this->stringFrame($kind, $opener, true, true, false);
        }
    }

    /** `~r/…/i`, `~s(…)`, `~S"""…"""`: whether $this->pos starts one, and if so, opens it. */
    private function openSigil(TokenKind $kind): bool
    {
        $code = $this->code;
        $pos = $this->pos;
        $letter = $code[$pos + 1] ?? '';
        if ($letter === '' || strpbrk($letter, self::LETTERS) === false) {
            return false;
        }

        $raw = strpbrk($letter, self::UPPER) !== false;
        $after = $pos + 2 + ($raw ? strspn($code, self::UPPER_DIGITS, $pos + 2) : 0);
        $delimiter = $code[$after] ?? '';

        if (($delimiter === '"' || $delimiter === "'") && ($code[$after + 1] ?? '') === $delimiter && ($code[$after + 2] ?? '') === $delimiter) {
            $closer = $delimiter . $delimiter . $delimiter;
        } elseif ($delimiter !== '' && array_key_exists($delimiter, self::SIGIL_CLOSERS)) {
            $closer = self::SIGIL_CLOSERS[$delimiter];
        } else {
            return false;
        }

        $opener = substr($code, $pos, $after - $pos + (strlen($closer) === 3 ? 3 : 1));
        $this->out->write($kind, $opener);
        $this->pos += strlen($opener);
        // Past the depth cap the body reads as code, so no pattern is looked for ahead either.
        if (count($this->frames) >= self::MAX_DEPTH) {
            return true;
        }
        $frame = $this->stringFrame($kind, $closer, ! $raw, ! $raw, true);
        if (($letter === 'r' || $letter === 'R') && $kind === TokenKind::String && $this->regexSigil($frame)) {
            return true;
        }
        $this->frames[] = $frame;

        return true;
    }

    /**
     * At the pattern of a `~r` or `~R` whose $frame is not open yet: write the pattern
     * with the regex grammar and the closer and modifiers as $frame's kind. False, with
     * nothing written, without the grammar, when the sigil never closes, or when an
     * interpolation comes first, so the frame reads it as a string around code.
     *
     * @param array{code: bool, depth: int, kind: TokenKind, closer: string, mask: string, interp: bool, escapes: bool, heredoc: bool, modifiers: bool} $frame
     */
    private function regexSigil(array $frame): bool
    {
        $grammar = EmbeddedCode::grammar($this->languages, 'regex');
        if ($grammar === null) {
            return false;
        }

        // The same walk as scanString(), stopping at the closer instead of writing.
        $code = $this->code;
        $closer = $frame['closer'];
        $from = $this->pos;
        $pos = $from;
        while (true) {
            $pos += strcspn($code, $frame['mask'], $pos);
            if ($pos >= $this->len) {
                return false;
            }
            $byte = $code[$pos];
            if ($frame['heredoc'] ? $byte === "\n" : $byte === $closer) {
                if (! $frame['heredoc']) {
                    break;
                }
                $pos++;
                $line = $pos + strspn($code, " \t", $pos);
                if (substr_compare($code, $closer, $line, 3) === 0) {
                    $pos = $line;

                    break;
                }
            } elseif ($byte === '\\' && $frame['escapes']) {
                $pos += $this->escapeLength($pos);
            } elseif ($byte === '\\') {
                $pos += ($code[$pos + 1] ?? '') === $closer[0] && ! $frame['heredoc'] ? 2 : 1;
            } elseif (($code[$pos + 1] ?? '') === '{') {
                return false;
            } else {
                $pos++;
            }
        }

        EmbeddedCode::write($grammar, $code, $from, $pos, $this->out);
        $end = $pos + strlen($closer);
        $end += strspn($code, self::LETTERS, $end);
        $this->out->write($frame['kind'], substr($code, $pos, $end - $pos));
        $this->pos = $end;

        return true;
    }

    /** `:name`, `:"quoted"`, `::`; a lone colon is punctuation. */
    private function atom(int $top): void
    {
        $code = $this->code;
        $pos = $this->pos;
        $next = $code[$pos + 1] ?? '';

        if ($next === ':') {
            $this->out->write(TokenKind::Operator, '::');
            $this->pos += 2;
            if ($this->head !== self::HEAD_NONE && $top === $this->headState['frame'] && $this->headState['skip'] === 0) {
                $this->headState['skip'] = max(1, $this->headState['depth']);
            }

            return;
        }

        if ($next === '"') {
            $this->out->write(TokenKind::Constant, ':"');
            $this->pos += 2;
            if (count($this->frames) < self::MAX_DEPTH) {
                $this->frames[] = $this->stringFrame(TokenKind::Constant, '"', true, true, false);
            }

            return;
        }

        if ($next !== '' && strpbrk($next, self::START) !== false) {
            $end = $pos + 1 + strspn($code, self::IDENT, $pos + 1);
            $end += $this->suffix($end);
            $this->out->write(TokenKind::Constant, substr($code, $pos, $end - $pos));
            $this->pos = $end;

            return;
        }

        $this->out->write(TokenKind::Punctuation, ':');
        $this->pos++;
    }

    /** How many bytes of a `?` or `!` ending a name sit at $at: one, unless it starts `!=` or `?=`... */
    private function suffix(int $at): int
    {
        $byte = $this->code[$at] ?? '';
        if (($byte === '?' || $byte === '!') && ($this->code[$at + 1] ?? '') !== '=') {
            return 1;
        }

        return 0;
    }

    /** `?a`, `?\n`: a character literal. */
    private function charLiteral(): bool
    {
        $code = $this->code;
        $pos = $this->pos;
        $next = $code[$pos + 1] ?? '';
        if ($next === '' || strspn($next, self::BLANK) > 0) {
            return false;
        }

        $end = $pos + 2;
        if ($next === '\\' && $end < $this->len) {
            $end++;
        }
        while ($end < $this->len && (ord($code[$end]) & 0xC0) === 0x80) {
            $end++;
        }

        $this->out->write(TokenKind::String, substr($code, $pos, $end - $pos));
        $this->pos = $end;

        return true;
    }

    private function number(): void
    {
        $code = $this->code;
        $pos = $this->pos;
        $end = $pos;

        $radix = strtolower($code[$pos + 1] ?? '');
        $set = match ($radix) {
            'x' => self::HEX . '_',
            'b' => '01_',
            'o' => '01234567_',
            default => '',
        };
        $digits = $code[$pos] === '0' && $set !== '' ? strspn($code, $set, $pos + 2) : 0;

        if ($digits > 0) {
            $end = $pos + 2 + $digits;
        } else {
            $end = $pos + strspn($code, self::DIGITS, $pos);
            if (($code[$end] ?? '') === '.' && strspn($code, '0123456789', $end + 1, 1) === 1) {
                $end += 1 + strspn($code, self::DIGITS, $end + 1);
                $sign = in_array($code[$end + 1] ?? '', ['+', '-'], true) ? 1 : 0;
                if (in_array($code[$end] ?? '', ['e', 'E'], true) && strspn($code, '0123456789', $end + 1 + $sign, 1) === 1) {
                    $end += 1 + $sign + strspn($code, '0123456789', $end + 1 + $sign);
                }
            }
        }

        $this->out->write(TokenKind::Number, substr($code, $pos, $end - $pos));
        $this->pos = $end;
    }

    /** A bracket opens inside the head being read. */
    private function headOpen(int $top): void
    {
        if ($this->head !== self::HEAD_NONE && $top === $this->headState['frame']) {
            $this->headState['depth']++;
            $this->headState['seen'] = true;
        }
    }

    /** A bracket closes inside the head being read; the `)` of a `def` list ends it. */
    private function headClose(int $top): void
    {
        if ($this->head === self::HEAD_NONE || $top !== $this->headState['frame']) {
            return;
        }

        $this->headState['depth']--;
        if ($this->headState['skip'] > $this->headState['depth']) {
            $this->headState['skip'] = 0;
        }
        if ($this->headState['depth'] < ($this->head === self::HEAD_DEF ? 1 : 0)) {
            $this->head = self::HEAD_NONE;
        }
    }

    private function name(int $context, int $top): void
    {
        $code = $this->code;
        $pos = $this->pos;
        $end = $pos + strspn($code, self::IDENT, $pos);
        $end += $this->suffix($end);
        $name = substr($code, $pos, $end - $pos);
        $first = $name[0];
        $afterDot = ($context & self::AFTER_DOT) !== 0;
        $this->pos = $end;

        if ($first >= 'A' && $first <= 'Z') {
            $this->context = self::MODULE;
            $this->out->write(TokenKind::Type, $name);

            return;
        }

        if (str_starts_with($name, '__') && ctype_upper($name[2] ?? '')) {
            $this->context = self::MODULE;
            $this->out->write(TokenKind::Constant, $name);

            return;
        }

        $next = $code[$end] ?? '';
        if ($next === ':' && ($code[$end + 1] ?? '') !== ':' && ! $afterDot) {
            $this->out->write(TokenKind::Property, $name);
            $this->out->write(TokenKind::Punctuation, ':');
            $this->pos++;

            return;
        }

        $kind = $this->classify($name, $next, $context);
        $this->context = match (true) {
            $kind === TokenKind::Keyword && array_key_exists($name, self::DECLARATORS) => self::DECLARED,
            $kind === TokenKind::FunctionDefinition && $next === '(' => self::DEFINED,
            default => 0,
        };

        if ($this->head !== self::HEAD_NONE && $top === $this->headState['frame']) {
            $this->headState['seen'] = true;
            $bindable = $kind === TokenKind::Plain || $kind === TokenKind::Function && $next !== '(' && array_key_exists($name, self::BUILTINS);
            if ($bindable && $this->headState['skip'] === 0 && ! $this->headState['guard'] && ($context & self::PINNED) === 0) {
                $kind = TokenKind::Parameter;
            } elseif ($kind === TokenKind::Keyword && $this->head === self::HEAD_FN) {
                if ($name === 'when') {
                    $this->headState['guard'] = true;
                } elseif ($name === 'end' || $name === 'do') {
                    $this->head = self::HEAD_NONE;
                }
            }
        } elseif ($kind === TokenKind::Keyword && $name === 'fn' && ! $this->typespec) {
            $this->head = self::HEAD_FN;
            $this->headState = ['frame' => $top, 'depth' => 0, 'skip' => 0, 'guard' => false, 'seen' => false];
        }

        $this->out->write($kind, $name);
    }

    private function classify(string $name, string $next, int $context): TokenKind
    {
        $afterDot = ($context & self::AFTER_DOT) !== 0;
        $keyword = array_key_exists($name, self::KEYWORDS);
        $constant = array_key_exists($name, self::CONSTANTS);

        if ($this->typespec) {
            if (($context & self::SPECIFIED) !== 0) {
                return TokenKind::Function;
            }

            if ($afterDot || ! $keyword && ! $constant) {
                return TokenKind::Type;
            }
        }

        if ($afterDot) {
            return $next === '(' || ($context & self::DOT_ON_MODULE) !== 0 ? TokenKind::Function : TokenKind::Property;
        }

        if ($keyword) {
            return TokenKind::Keyword;
        }

        if ($constant) {
            return TokenKind::Constant;
        }

        if (($context & self::DECLARED) !== 0) {
            return TokenKind::FunctionDefinition;
        }

        $called = $next === '(' || $next === '/' && ($context & self::CAPTURED) !== 0;

        return $called || array_key_exists($name, self::BUILTINS) ? TokenKind::Function : TokenKind::Plain;
    }

    private function scanString(int $top): void
    {
        $frame = $this->frames[$top];
        $code = $this->code;
        $kind = $frame['kind'];
        $closer = $frame['closer'];
        $mask = $frame['mask'];
        $closerLength = strlen($closer);
        $start = $this->pos;
        $pos = $this->pos;

        while (true) {
            $pos += strcspn($code, $mask, $pos);
            if ($pos >= $this->len) {
                break;
            }

            $byte = $code[$pos];
            if ($frame['heredoc'] ? $byte === "\n" : $byte === $closer) {
                if ($frame['heredoc']) {
                    $pos++;
                    $line = $pos + strspn($code, " \t", $pos);
                    if (substr_compare($code, $closer, $line, 3) !== 0) {
                        continue;
                    }
                    $pos = $line;
                }

                $this->flushText($kind, $start, $pos);
                $end = $pos + $closerLength;
                $end += $frame['modifiers'] ? strspn($code, self::LETTERS, $end) : 0;
                $this->out->write($kind, substr($code, $pos, $end - $pos));
                $this->pos = $end;
                array_pop($this->frames);

                return;
            }

            if ($byte === '\\') {
                if (! $frame['escapes']) {
                    $pos += ($code[$pos + 1] ?? '') === $closer[0] && ! $frame['heredoc'] ? 2 : 1;

                    continue;
                }

                $this->flushText($kind, $start, $pos);
                $end = $pos + $this->escapeLength($pos);
                $this->out->write(TokenKind::StringEscape, substr($code, $pos, $end - $pos));
                $pos = $end;
                $start = $end;

                continue;
            }

            if (($code[$pos + 1] ?? '') !== '{' || count($this->frames) >= self::MAX_DEPTH) {
                $pos++;

                continue;
            }

            $this->flushText($kind, $start, $pos);
            $this->out->write(TokenKind::Punctuation, '#{');
            $this->pos = $pos + 2;
            $this->frames[] = $this->codeFrame();

            return;
        }

        $this->flushText($kind, $start, $this->len);
        $this->pos = $this->len;
    }

    private function flushText(TokenKind $kind, int $from, int $to): void
    {
        if ($to > $from) {
            $this->out->write($kind, substr($this->code, $from, $to - $from));
        }
    }

    /** The length of the escape at $at, which starts with the backslash. */
    private function escapeLength(int $at): int
    {
        $code = $this->code;
        $next = $code[$at + 1] ?? '';
        if ($next === '' || $next === "\n") {
            return 1;
        }

        $length = 2;
        if ($next === 'x') {
            $length += strspn($code, self::HEX, $at + 2, 2);
        } elseif ($next === 'u') {
            if (($code[$at + 2] ?? '') === '{') {
                $hex = strspn($code, self::HEX, $at + 3, 6);
                $length += 1 + $hex + (($code[$at + 3 + $hex] ?? '') === '}' ? 1 : 0);
            } else {
                $length += strspn($code, self::HEX, $at + 2, 4);
            }
        }

        while (($at + $length) < $this->len && (ord($code[$at + $length]) & 0xC0) === 0x80) {
            $length++;
        }

        return $length;
    }
}
