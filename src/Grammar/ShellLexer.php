<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for shell scripts: POSIX sh, bash and zsh.
 *
 * Shell has no reserved words at the token level — `done` is a keyword where a
 * command may start and an ordinary argument after `echo` — and its quoting nests
 * without limit (`"$(cmd "${x:-`y`}")"`). So this tracks two things:
 *
 *   - what the next word is: a command, an argument, a loop variable, a `case`
 *     pattern, a function name. The first word of a command is a Function, keywords
 *     are recognized only there, and `NAME=value` in front of it is an assignment.
 *     The name in `name() {` and `function name {` is a definition;
 *   - a stack of open constructs (`$(…)`, `$((…))`, `"…"`, `${…}`, backticks,
 *     heredoc bodies), each with its own word state.
 *
 * Nothing ever searches ahead for a closer that might be missing: an opener pushes
 * a construct and the closer pops it when it is met, so nested and unterminated
 * input is read once, in linear time. Every run is cut from the current position,
 * so every byte is emitted exactly once.
 *
 * Given the registry, a heredoc whose delimiter names a language (`<<SQL`,
 * `<<'PY'`) is read as that language, its expansions as shell: its body is the one
 * stretch that is looked ahead through, once, for its terminator line.
 */
final class ShellLexer implements Grammar
{
    private const string LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    private const string DIGITS = '0123456789';

    /** What a variable name is made of. */
    private const string NAME = self::LETTERS . self::DIGITS . '_';

    private const string HEX = '0123456789abcdefABCDEF';

    /** The second and later bytes of a multi-byte UTF-8 character. */
    private const string CONTINUATION = "\x80\x81\x82\x83\x84\x85\x86\x87\x88\x89\x8a\x8b\x8c\x8d\x8e\x8f\x90\x91\x92\x93\x94\x95\x96\x97\x98\x99\x9a\x9b\x9c\x9d\x9e\x9f\xa0\xa1\xa2\xa3\xa4\xa5\xa6\xa7\xa8\xa9\xaa\xab\xac\xad\xae\xaf\xb0\xb1\xb2\xb3\xb4\xb5\xb6\xb7\xb8\xb9\xba\xbb\xbc\xbd\xbe\xbf";

    /** Bytes that end a run of literal word characters. */
    private const string META = " \t\n|&;()<>\"'`\$\\";

    /** Bytes that end a whole word (the rest of META continues the word with a quote or an expansion). */
    private const string WORD_END = " \t\n|&;()<>";

    /** The one-character parameters: `$1`, `$@`, `$?`, … */
    private const string SPECIAL = '@*?#$!-0123456789';

    /** What makes the dollar before it an expansion; before anything else a dollar stands for itself. */
    private const string EXPANDABLE = '{(_' . self::SPECIAL . self::LETTERS;

    private const string ARITHMETIC_OPERATORS = '+-*/%<>=!&|^~?:,;';

    /** Every byte the arithmetic scanner handles itself; a run of anything else is plain. */
    private const string ARITHMETIC_START = " \t\n\$\"'`()" . self::NAME . self::ARITHMETIC_OPERATORS;

    // What the innermost open construct is.
    private const int TOP = 0;
    private const int GROUP = 1; // code closed by ")": $( … ), ( … ), <( … ), name=( … )
    private const int BACKTICK = 2;
    private const int ARITHMETIC = 3; // $(( … )) and (( … ))
    private const int QUOTED = 4; // " … "
    private const int HEREDOC = 5;
    private const int PARAMETER = 6; // ${name… }, after the name

    // What the next word is.
    private const int COMMAND = 0;
    private const int ARGUMENT = 1;
    private const int LOOP_NAME = 2; // after for/select
    private const int LOOP_IN = 3; // after the loop variable: `in` or `do`
    private const int CASE_SUBJECT = 4; // after case, until `in`
    private const int PATTERN = 5; // a case pattern, until its ")"
    private const int FUNCTION_NAME = 6; // after function

    // Flags of the current construct.
    private const int WORD_START = 1; // the next byte starts a new word: `#` is a comment, a keyword can match
    private const int REDIRECT = 2; // the next word is the target of a redirection: a file name, whatever the position
    private const int VALUE = 4; // directly after the `=` of an assignment
    private const int DECLARING = 8; // after export/local/declare: arguments name variables
    private const int TEST = 16; // between [[ and ]]: no word is a command
    private const int LIST = 32; // name=(a b c) and other word lists: no word is a command
    private const int IN_STRING = 64; // PARAMETER: inside a string, where a single quote is literal
    private const int LINE_START = 128; // HEREDOC: at the start of a body line, where the terminator may stand
    private const int OPENING = 256; // QUOTED: the opening quote has not been emitted yet
    private const int ENDLESS = 512; // HEREDOC: the body of an embedded heredoc, read without its terminator line

    private const int PATTERN_PAREN = 1024; // PATTERN: an optional leading "(" opened this case pattern

    /** Reserved words, recognized where a command may start => what the word after them is. */
    private const array KEYWORDS = [
        'if' => self::COMMAND,
        'then' => self::COMMAND,
        'elif' => self::COMMAND,
        'else' => self::COMMAND,
        'fi' => self::ARGUMENT,
        'for' => self::LOOP_NAME,
        'select' => self::LOOP_NAME,
        'while' => self::COMMAND,
        'until' => self::COMMAND,
        'do' => self::COMMAND,
        'done' => self::ARGUMENT,
        'case' => self::CASE_SUBJECT,
        'esac' => self::ARGUMENT,
        'function' => self::FUNCTION_NAME,
        'time' => self::COMMAND,
        '{' => self::COMMAND,
        '}' => self::ARGUMENT,
        '!' => self::COMMAND,
        '[[' => self::ARGUMENT,
    ];

    /** Builtins whose arguments are variable names. */
    private const array DECLARATIONS = ['export' => true, 'local' => true, 'declare' => true, 'typeset' => true, 'readonly' => true];

    /** Words that compare inside `[ … ]` and `[[ … ]]`. */
    private const array COMPARISONS = ['=' => true, '==' => true, '!=' => true, '=~' => true];

    /** What may follow the name in `${name…}`, longest first. */
    private const array PARAMETER_OPERATORS = [':-', ':=', ':+', ':?', '##', '%%', '//', '/#', '/%', '^^', ',,', '-', '=', '+', '?', '#', '%', '/', '^', ',', ':', '@'];

    /**
     * How deep constructs may nest. Past it an opener is emitted without opening
     * anything, which bounds memory on input like `$(` repeated a million times.
     */
    private const int MAX_DEPTH = 64;

    private string $code = '';

    private int $pos = 0;

    private ?Renderer $out = null;

    /** @var list<array{int, int, int, int}> enclosing constructs, innermost last: [mode, expect, depth, flags] */
    private array $stack = [];

    /** @var list<array{string, bool, bool}> every heredoc announced so far: [delimiter, strip tabs, raw] */
    private array $heredocs = [];

    /** The next heredoc whose body has not started; bodies start at the next newline of command text. */
    private int $heredocAt = 0;

    // The current construct. push() saves these four and pop() restores them.
    private int $mode = self::TOP;

    private int $expect = self::COMMAND;

    /** Open `case … in` blocks in command text, open parentheses in arithmetic, the index of a heredoc. */
    private int $depth = 0;

    private int $flags = self::WORD_START;

    public function __construct(
        private readonly ?LanguageRegistry $languages = null,
    ) {}

    public function tokenize(string $code, Renderer $out): void
    {
        // Shell that comes back to this instance from inside its own input (a heredoc of
        // a language that holds shell) is read by a copy, with state of its own.
        if ($this->out !== null) {
            $copy = clone $this;
            $copy->out = null;
            $copy->tokenize($code, $out);

            return;
        }
        $this->code = $code;
        $this->pos = 0;
        $this->out = $out;
        $this->stack = [];
        $this->heredocs = [];
        $this->heredocAt = 0;
        $this->mode = self::TOP;
        $this->expect = self::COMMAND;
        $this->depth = 0;
        $this->flags = self::WORD_START;

        // Every step consumes at least one byte or closes a construct.
        $len = strlen($code);
        while ($this->pos < $len) {
            match ($this->mode) {
                self::QUOTED => $this->quoted(),
                self::HEREDOC => $this->heredoc(),
                self::PARAMETER => $this->parameter(),
                self::ARITHMETIC => $this->arithmetic(),
                default => $this->command(),
            };
        }

        $this->code = '';
        $this->out = null;
        $this->stack = [];
        $this->heredocs = [];
    }

    /** Emit the bytes from the current position up to $end as $kind, and move there. */
    private function emit(TokenKind $kind, int $end): void
    {
        $end = min($end, strlen($this->code));
        if ($end <= $this->pos) {
            return;
        }

        $this->out?->write($kind, substr($this->code, $this->pos, $end - $this->pos));
        $this->pos = $end;
    }

    private function comment(int $end): void
    {
        $end = min($end, strlen($this->code));
        if ($end <= $this->pos) {
            return;
        }

        if ($this->out !== null) {
            CommentScan::write($this->out, substr($this->code, $this->pos, $end - $this->pos));
        }
        $this->pos = $end;
    }

    /** Open a construct. False when the nesting limit is reached: the caller carries on in the current one. */
    private function push(int $mode): bool
    {
        if (count($this->stack) >= self::MAX_DEPTH) {
            return false;
        }

        $this->stack[] = [$this->mode, $this->expect, $this->depth, $this->flags];
        $this->mode = $mode;
        $this->expect = self::COMMAND;
        $this->depth = 0;
        $this->flags = self::WORD_START;

        return true;
    }

    private function pop(): void
    {
        $frame = array_pop($this->stack);
        if ($frame !== null) {
            [$this->mode, $this->expect, $this->depth, $this->flags] = $frame;
        }
    }

    /** One token of command text: at the top level, in `$( … )`, `( … )` or backticks. */
    private function command(): void
    {
        $code = $this->code;
        $pos = $this->pos;
        $char = $code[$pos];
        $next = $code[$pos + 1] ?? '';
        $wordStart = ($this->flags & self::WORD_START) !== 0;
        $value = ($this->flags & self::VALUE) !== 0;
        $this->flags &= ~self::VALUE;

        switch ($char) {
            case ' ':
            case "\t":
                $this->emit(TokenKind::Plain, $pos + strspn($code, " \t", $pos));
                $this->flags |= self::WORD_START;

                return;

            case "\n":
                $this->flags = ($this->flags | self::WORD_START) & ~self::REDIRECT;
                if ($this->expect !== self::PATTERN) {
                    $this->startCommand();
                }
                if ($this->heredocAt < count($this->heredocs)) {
                    // The body of a heredoc announced on this line starts here.
                    $this->emit(TokenKind::Plain, $pos + 1);
                    $grammar = EmbeddedCode::grammar($this->languages, $this->heredocs[$this->heredocAt][0]);
                    if ($grammar !== null) {
                        $this->embedHeredoc($grammar, ...$this->heredocs[$this->heredocAt]);
                        $this->heredocAt++;

                        return;
                    }
                    if ($this->push(self::HEREDOC)) {
                        $this->depth = $this->heredocAt;
                        $this->flags = self::LINE_START;
                    }
                    $this->heredocAt++;

                    return;
                }
                $this->emit(TokenKind::Plain, $pos + strspn($code, "\n \t", $pos));

                return;

            case '#':
                if (! $wordStart) {
                    break; // `a#b`, `x=#`: an ordinary character inside a word
                }
                // Inside backticks the closing backtick ends the comment too.
                $this->comment($pos + strcspn($code, $this->mode === self::BACKTICK ? "\n`" : "\n", $pos));

                return;

            case "'":
                $this->wordPart();
                $this->singleQuoted();

                return;

            case '"':
                $this->wordPart();
                $this->openQuoted();

                return;

            case '$':
                $this->wordPart();
                $this->expansion(TokenKind::Plain, false);

                return;

            case '`':
                if ($this->mode === self::BACKTICK) {
                    $this->pop();
                    $this->flags &= ~self::WORD_START;
                    $this->emit(TokenKind::Punctuation, $pos + 1);

                    return;
                }
                $this->wordPart();
                $this->emit(TokenKind::Punctuation, $pos + 1);
                $this->push(self::BACKTICK);

                return;

            case '\\':
                if ($next === "\n") {
                    $this->emit(TokenKind::StringEscape, $pos + 2); // line continuation: not part of a word

                    return;
                }
                $this->wordPart();
                $this->escape(TokenKind::Plain);

                return;

            case ';':
                $length = match (true) {
                    $next === ';' && ($code[$pos + 2] ?? '') === '&' => 3, // ;;&
                    $next === ';', $next === '&' => 2, // ;; and ;&
                    default => 1,
                };
                $this->emit(TokenKind::Operator, $pos + $length);
                $this->startCommand();
                if ($length > 1 && $this->depth > 0) {
                    $this->expect = self::PATTERN; // the end of a case branch: the next pattern follows
                }
                $this->flags = ($this->flags | self::WORD_START) & ~self::REDIRECT;

                return;

            case '|':
                $this->emit(TokenKind::Operator, $pos + ($next === '|' || $next === '&' ? 2 : 1));
                if ($this->expect !== self::PATTERN) {
                    $this->startCommand();
                }
                $this->flags = ($this->flags | self::WORD_START) & ~self::REDIRECT;

                return;

            case '&':
                if ($next === '>') {
                    $this->emit(TokenKind::Operator, $pos + (($code[$pos + 2] ?? '') === '>' ? 3 : 2)); // &> and &>>
                    $this->flags |= self::WORD_START | self::REDIRECT;

                    return;
                }
                $this->emit(TokenKind::Operator, $pos + ($next === '&' ? 2 : 1));
                $this->startCommand();
                $this->flags = ($this->flags | self::WORD_START) & ~self::REDIRECT;

                return;

            case '<':
            case '>':
                $this->redirection(0);

                return;

            case '(':
                $this->open($value);

                return;

            case ')':
                if ($this->expect === self::PATTERN) {
                    $paired = ($this->flags & self::PATTERN_PAREN) !== 0;
                    $this->flags &= ~self::PATTERN_PAREN;
                    $this->emit($paired ? TokenKind::Punctuation : TokenKind::Operator, $pos + 1);
                    $this->startCommand(); // the end of a case pattern: a command follows
                    $this->flags |= self::WORD_START;

                    return;
                }
                $this->emit(TokenKind::Punctuation, $pos + 1);
                if ($this->mode === self::GROUP) {
                    $this->pop();
                }
                $this->flags &= ~self::WORD_START;

                return;
        }

        if ($wordStart && $char >= '0' && $char <= '9') {
            // `2>file`, `2>&1`: a file descriptor belongs to the redirection.
            $digits = strspn($code, self::DIGITS, $pos);
            $after = $code[$pos + $digits] ?? '';
            if ($after === '<' || $after === '>') {
                $this->redirection($digits);

                return;
            }
        }

        $this->word($value);
    }

    /** A run of literal word characters. What it is depends on where the word stands. */
    private function word(bool $value): void
    {
        $code = $this->code;
        $pos = $this->pos;
        $length = strcspn($code, self::META, $pos);
        $end = $pos + $length;
        $whole = $end === strlen($code) || str_contains(self::WORD_END, $code[$end]);

        if (($this->flags & self::WORD_START) === 0) {
            // The rest of a word. Directly after `=` a bare number is still a number.
            $this->emit($value && $whole && strspn($code, self::DIGITS, $pos, $length) === $length ? TokenKind::Number : TokenKind::Plain, $end);

            return;
        }

        $this->flags &= ~self::WORD_START;
        if (($this->flags & self::REDIRECT) !== 0) {
            $this->flags &= ~self::REDIRECT;
            $this->emit(TokenKind::Plain, $end);

            return;
        }

        $word = substr($code, $pos, $length);
        $char = $code[$pos];
        $name = $char >= '0' && $char <= '9' ? 0 : strspn($code, self::NAME, $pos);

        switch ($this->expect) {
            case self::COMMAND:
                if ($name > 0 && $this->assignment($word, $name, true)) {
                    return; // still a command position: `LANG=C sort`
                }
                $after = $whole ? self::KEYWORDS[$word] ?? null : null;
                if ($after !== null) {
                    $this->emit(TokenKind::Keyword, $end);
                    $this->expect = $after;
                    if ($word === '[[' && ($this->flags & self::LIST) === 0) {
                        $this->flags |= self::TEST;
                    } elseif ($word === 'esac' && $this->depth > 0) {
                        $this->depth--;
                    }

                    return;
                }
                // `name() {` defines a function, so its body starts a command.
                $defines = $whole && $this->definitionParensAt($end) > 0;
                $this->emit($defines ? TokenKind::FunctionDefinition : TokenKind::Function, $end);
                if ($defines) {
                    $this->definitionParens();
                }
                $this->expect = $defines ? self::COMMAND : self::ARGUMENT;
                if (self::DECLARATIONS[$word] ?? false) {
                    $this->flags |= self::DECLARING;
                }

                return;

            case self::LOOP_NAME:
                $this->emit(TokenKind::Variable, $end);
                $this->expect = self::LOOP_IN;

                return;

            case self::LOOP_IN:
                $keyword = $whole && ($word === 'in' || $word === 'do');
                $this->emit($keyword ? TokenKind::Keyword : TokenKind::Plain, $end);
                $this->expect = $keyword && $word === 'do' ? self::COMMAND : self::ARGUMENT;

                return;

            case self::CASE_SUBJECT:
                if ($whole && $word === 'in') {
                    $this->emit(TokenKind::Keyword, $end);
                    $this->depth++;
                    $this->expect = self::PATTERN;

                    return;
                }
                $this->emit(TokenKind::Plain, $end);

                return;

            case self::PATTERN:
                if ($whole && $word === 'esac') {
                    $this->emit(TokenKind::Keyword, $end);
                    $this->depth = max(0, $this->depth - 1);
                    $this->expect = self::ARGUMENT;

                    return;
                }
                // `-h|--help)` matches options, `start|stop)` matches text.
                $this->emit($word[0] === '-' ? TokenKind::Property : TokenKind::String, $end);

                return;

            case self::FUNCTION_NAME:
                $this->emit(TokenKind::FunctionDefinition, $end);
                if ($whole) {
                    $this->definitionParens();
                }
                $this->expect = self::COMMAND;

                return;
        }

        // An argument.
        $test = ($this->flags & self::TEST) !== 0;
        if ($whole && $word === ']]' && $test) {
            $this->emit(TokenKind::Keyword, $end);
            $this->flags &= ~self::TEST;

            return;
        }
        if (($this->flags & self::DECLARING) !== 0 && $name > 0) {
            if ($this->assignment($word, $name, false)) {
                return;
            }
            if ($whole && $name === $length) {
                $this->emit(TokenKind::Variable, $end); // `local x y`

                return;
            }
        }
        if ($char === '-' && $length > 1) {
            // An option. In `--color=auto` the value is not part of its name.
            $equals = strpos($word, '=');
            $this->emit(TokenKind::Property, $equals === false ? $end : $pos + $equals);

            return;
        }

        $this->emit(match (true) {
            ! $whole => TokenKind::Plain,
            strspn($word, self::DIGITS) === $length => TokenKind::Number,
            self::COMPARISONS[$word] ?? false, $word === '!' && $test => TokenKind::Operator,
            default => TokenKind::Plain,
        }, $end);
    }

    /**
     * `NAME=`, `NAME+=` and — where a command may start — `NAME[index]=` at the
     * start of $word: emits the name and the operator, leaving the value to follow.
     * The operator may be the last thing in the word: `x="…"`, `x=$(…)`.
     */
    private function assignment(string $word, int $name, bool $indexed): bool
    {
        $pos = $this->pos;
        $after = $name;
        if ($indexed && ($word[$after] ?? '') === '[') {
            $close = strpos($word, ']', $after);
            if ($close !== false) {
                $after = $close + 1;
            }
        }

        $operator = match (true) {
            ($word[$after] ?? '') === '=' => 1,
            ($word[$after] ?? '') === '+' && ($word[$after + 1] ?? '') === '=' => 2,
            default => 0,
        };
        if ($operator === 0) {
            return false;
        }

        $this->emit(TokenKind::Variable, $pos + $name);
        $this->emit(TokenKind::Plain, $pos + $after);
        $this->emit(TokenKind::Operator, $pos + $after + $operator);
        $this->flags |= self::VALUE;

        return true;
    }

    /** The `()` of a function definition after its name, if it is there. */
    private function definitionParens(): void
    {
        $close = $this->definitionParensAt($this->pos);
        if ($close === 0) {
            return;
        }

        $code = $this->code;
        $open = $this->pos + strspn($code, " \t", $this->pos);

        $this->emit(TokenKind::Plain, $open);
        $this->emit(TokenKind::Punctuation, $open + 1);
        $this->emit(TokenKind::Plain, $close);
        $this->emit(TokenKind::Punctuation, $close + 1);
    }

    /** Where the `)` of the `( )` that a function name ending at $at may be followed by is, or 0. */
    private function definitionParensAt(int $at): int
    {
        $code = $this->code;
        $open = $at + strspn($code, " \t", $at);
        if (($code[$open] ?? '') !== '(') {
            return 0;
        }
        $close = $open + 1 + strspn($code, " \t", $open + 1);

        return ($code[$close] ?? '') === ')' ? $close : 0;
    }

    /** A quote, an expansion or an escape begins or continues a word: it takes the word's place. */
    private function wordPart(): void
    {
        if (($this->flags & self::WORD_START) === 0) {
            return;
        }

        $this->flags &= ~self::WORD_START;
        if (($this->flags & self::REDIRECT) !== 0) {
            $this->flags &= ~self::REDIRECT;

            return;
        }

        $this->expect = match ($this->expect) {
            self::COMMAND, self::LOOP_IN => self::ARGUMENT,
            self::LOOP_NAME => self::LOOP_IN,
            self::FUNCTION_NAME => self::COMMAND,
            default => $this->expect,
        };
    }

    /** After `;`, `|`, `&&`, a newline, …: the next word is a command, unless no word here is. */
    private function startCommand(): void
    {
        $this->expect = ($this->flags & (self::TEST | self::LIST)) !== 0 ? self::ARGUMENT : self::COMMAND;
        $this->flags &= ~self::DECLARING;
    }

    /** "(" in command text: `((` arithmetic, a subshell, an array literal or a pattern group. */
    private function open(bool $value): void
    {
        $pos = $this->pos;
        if ($this->expect === self::PATTERN) {
            $this->flags |= self::PATTERN_PAREN;
            $this->emit(TokenKind::Punctuation, $pos + 1); // the optional "(" before a case pattern

            return;
        }

        $starts = ($this->flags & (self::WORD_START | self::REDIRECT)) === self::WORD_START;
        $this->flags &= ~self::WORD_START;

        if ($starts && ($this->code[$pos + 1] ?? '') === '(' && ($this->expect === self::COMMAND || $this->expect === self::LOOP_NAME)) {
            // `(( i++ ))` is a command; after `for (( … ))` comes `do` or `{`.
            $this->expect = $this->expect === self::COMMAND ? self::ARGUMENT : self::COMMAND;
            $this->emit(TokenKind::Punctuation, $pos + 2);
            $this->push(self::ARITHMETIC);

            return;
        }

        $subshell = $starts && ! $value && $this->expect === self::COMMAND;
        if ($subshell) {
            $this->expect = self::ARGUMENT;
        }
        $this->emit(TokenKind::Punctuation, $pos + 1);
        if ($this->push(self::GROUP) && ! $subshell) {
            // name=(a b c), [[ ( a || b ) ]], glob groups: words, not commands.
            $this->flags |= self::LIST;
            $this->expect = self::ARGUMENT;
        }
    }

    /** A redirection operator at `<` or `>`, with $fd digits of file descriptor in front of it. */
    private function redirection(int $fd): void
    {
        $code = $this->code;
        $at = $this->pos + $fd;
        $char = $code[$at];
        $next = $code[$at + 1] ?? '';

        if ($next === '(' && $fd === 0) {
            // Process substitution: <(cmd) and >(cmd).
            $this->wordPart();
            $this->emit(TokenKind::Punctuation, $at + 2);
            $this->push(self::GROUP);

            return;
        }

        $this->flags |= self::WORD_START;
        if ($char === '<' && $next === '<') {
            $third = $code[$at + 2] ?? '';
            if ($third === '<') {
                $this->emit(TokenKind::Operator, $at + 3); // here-string
                $this->flags |= self::REDIRECT;

                return;
            }
            $this->emit(TokenKind::Operator, $at + ($third === '-' ? 3 : 2));
            $this->heredocDelimiter($third === '-');

            return;
        }

        $end = $at + 1;
        $target = 0;
        if ($next === '&') {
            // >&2, 2>&1, <&-: the target descriptor is part of the operator.
            $end++;
            $target = strspn($code, self::DIGITS, $end) ?: (int) (($code[$end] ?? '') === '-');
            $end += $target;
        } elseif ($char === '>' && ($next === '>' || $next === '|') || $char === '<' && $next === '>') {
            $end++;
        }

        $this->emit(TokenKind::Operator, $end);
        if ($target === 0) {
            $this->flags |= self::REDIRECT;
        }
    }

    /**
     * The delimiter word after `<<`: bare, quoted or backslashed. The body starts
     * at the next newline of command text, so the heredoc is only queued here.
     */
    private function heredocDelimiter(bool $strip): void
    {
        $code = $this->code;
        $start = $this->pos + strspn($code, " \t", $this->pos);
        $char = $code[$start] ?? '';

        if ($char === "'" || $char === '"') {
            // Looks no further than this line, and can fail only once per line and kind of quote.
            $length = strcspn($code, $char . "\n", $start + 1);
            $end = $start + 2 + $length;
            if (($code[$end - 1] ?? '') !== $char) {
                return;
            }
            $delimiter = substr($code, $start + 1, $length);
            $raw = true;
        } else {
            $raw = $char === '\\';
            $from = $raw ? $start + 1 : $start;
            $length = strcspn($code, self::META, $from);
            if ($length === 0) {
                return;
            }
            $delimiter = substr($code, $from, $length);
            $end = $from + $length;
        }

        $this->emit(TokenKind::Plain, $start);
        $this->emit(TokenKind::String, $end);
        $this->heredocs[] = [$delimiter, $strip, $raw];
        $this->flags &= ~self::WORD_START;
    }

    /**
     * A piece of a heredoc body: text up to the next expansion, or up to and
     * including the terminator line. Without one the body runs to the end of the input.
     */
    private function heredoc(): void
    {
        [$delimiter, $strip, $raw] = $this->heredocs[$this->depth];
        $code = $this->code;
        $len = strlen($code);
        $size = strlen($delimiter);
        $pos = $this->pos;
        $end = $pos;
        $lineStart = ($this->flags & self::LINE_START) !== 0;
        $this->flags &= self::ENDLESS;
        $endless = $this->flags !== 0;

        while (true) {
            if ($lineStart && ! $endless) {
                $at = $strip ? $end + strspn($code, "\t", $end) : $end;
                $stop = $at + $size;
                // Only a line as long as the delimiter is compared, so the check costs no more than the line.
                if (($stop === $len || ($code[$stop] ?? '') === "\n") && ($size === 0 || substr_compare($code, $delimiter, $at, $size) === 0)) {
                    $this->pop();
                    $this->emit(TokenKind::String, $stop);

                    return;
                }
            }

            $end += strcspn($code, $raw ? "\n" : "\n\$`\\", $end);
            $char = $code[$end] ?? '';
            // A dollar or a backslash that means nothing here is text. Only \$ \` and \\ are escapes.
            $text = $char === "\n" || $char === '$' && ! $this->expands($end) || $char === '\\' && ! str_contains('$`\\', $code[$end + 1] ?? '$');
            if (! $text) {
                break;
            }
            $end++;
            $lineStart = $char === "\n";
        }

        if ($end > $pos) {
            $this->emit(TokenKind::String, $end);

            return;
        }

        switch ($code[$pos]) {
            case '$':
                $this->expansion(TokenKind::String, true);
                break;

            case '`':
                $this->emit(TokenKind::Punctuation, $pos + 1);
                $this->push(self::BACKTICK);
                break;

            case '\\':
                $this->emit(TokenKind::StringEscape, $pos + 2);
                break;

            default:
                $this->emit(TokenKind::String, $pos + 1); // unreachable: the loop above stops only at the three above
        }
    }

    /**
     * A heredoc body that starts here, with a delimiter that names a language: up to
     * its terminator line as code in $grammar, then that line as a string. Unless the
     * delimiter is quoted, its expansions are holes of shell in that code.
     */
    private function embedHeredoc(Grammar $grammar, string $delimiter, bool $strip, bool $raw): void
    {
        $code = $this->code;
        $len = strlen($code);
        $size = strlen($delimiter);
        $start = $this->pos;
        $line = $start;
        $terminator = $len;
        $stop = $len;
        while ($line < $len) {
            $at = $strip ? $line + strspn($code, "\t", $line) : $line;
            if ((($at + $size) === $len || ($code[$at + $size] ?? '') === "\n") && substr_compare($code, $delimiter, $at, $size) === 0) {
                $terminator = $line;
                $stop = $at + $size;
                break;
            }
            $line += strcspn($code, "\n", $line) + 1;
        }

        $content = substr($code, $start, $terminator - $start);
        $holes = [];
        if (! $raw && $content !== '') {
            [$recorder, $spans] = self::bodyRuns($content);
            $holes = $recorder->holes(0, $spans);
        }
        if ($this->out !== null) {
            EmbeddedCode::write($grammar, $content, 0, strlen($content), $this->out, $holes);
        }
        $this->pos = $terminator;
        $this->emit(TokenKind::String, $stop);
    }

    /**
     * The runs of a heredoc body read as a body, and the [start, end] of each stretch
     * of them that is not text: the expansions and command substitutions.
     *
     * @return array{RunRecorder, list<array{int, int}>}
     */
    private static function bodyRuns(string $body): array
    {
        $recorder = new RunRecorder();
        $lexer = new self();
        $lexer->code = $body;
        $lexer->out = $recorder;
        $lexer->mode = self::HEREDOC;
        $lexer->heredocs = [['', false, false]];
        $lexer->flags = self::ENDLESS;

        $spans = [];
        $hole = -1; // where the stretch of code being read began
        $len = strlen($body);
        while ($lexer->pos < $len) {
            $start = $lexer->pos;
            $runs = count($recorder->runs);
            $text = $lexer->mode === self::HEREDOC && $lexer->stack === [];
            match ($lexer->mode) {
                self::QUOTED => $lexer->quoted(),
                self::HEREDOC => $lexer->heredoc(),
                self::PARAMETER => $lexer->parameter(),
                self::ARITHMETIC => $lexer->arithmetic(),
                default => $lexer->command(),
            };
            // Text is what the body itself writes as text; anything that opened a construct is code.
            $text = $text && $lexer->mode === self::HEREDOC && $lexer->stack === [];
            for ($i = $runs; $text && $i < count($recorder->runs); $i++) {
                $kind = $recorder->runs[$i][0];
                $text = $kind === TokenKind::String || $kind === TokenKind::StringEscape;
            }
            if (! $text && $hole < 0) {
                $hole = $start;
            } elseif ($text && $hole >= 0) {
                $spans[] = [$hole, $start];
                $hole = -1;
            }
        }
        if ($hole >= 0) {
            $spans[] = [$hole, $len];
        }

        return [$recorder, $spans];
    }

    /** `"`: the quote itself leaves with the first piece of the string. */
    private function openQuoted(): void
    {
        if ($this->push(self::QUOTED)) {
            $this->flags = self::OPENING;

            return;
        }

        $this->emit(TokenKind::String, $this->pos + 1);
    }

    /** A piece of a double-quoted string. */
    private function quoted(): void
    {
        $code = $this->code;
        $pos = $this->pos;
        $from = ($this->flags & self::OPENING) !== 0 ? $pos + 1 : $pos;
        $this->flags = 0;

        $end = $from;
        while (true) {
            $end += strcspn($code, "\"\\\$`", $end);
            $char = $code[$end] ?? '';
            if ($char !== '$' || $this->expands($end)) {
                break;
            }
            $end++; // "costs 5$": a dollar that stands for itself is text
        }
        if ($char === '"') {
            $this->emit(TokenKind::String, $end + 1);
            $this->pop();

            return;
        }
        if ($end > $pos) {
            $this->emit(TokenKind::String, $end);

            return;
        }

        switch ($char) {
            case '$':
                $this->expansion(TokenKind::String, true);
                break;

            case '`':
                $this->emit(TokenKind::Punctuation, $pos + 1);
                $this->push(self::BACKTICK);
                break;

            default:
                $this->escape(TokenKind::String);
        }
    }

    /** A piece of `${name…}` after the name and its operator: a word, up to the closing brace. */
    private function parameter(): void
    {
        $code = $this->code;
        $pos = $this->pos;
        $text = strcspn($code, "}\$\"'\\`", $pos);
        if ($text > 0) {
            // `${name:-default}`, `${path##*/}`: the word is text; `${list:1:2}` holds offsets.
            $this->emit(match (true) {
                strspn($code, " \t\n", $pos, $text) === $text => TokenKind::Plain,
                strspn($code, self::DIGITS . ':', $pos, $text) === $text => TokenKind::Number,
                default => TokenKind::String,
            }, $pos + $text);

            return;
        }

        $inString = ($this->flags & self::IN_STRING) !== 0;
        switch ($code[$pos]) {
            case '}':
                $this->emit(TokenKind::Variable, $pos + 1);
                $this->pop();
                break;

            case '$':
                $this->expansion(TokenKind::Plain, $inString);
                break;

            case '"':
                $this->openQuoted();
                break;

            case "'":
                if ($inString) {
                    $this->emit(TokenKind::Plain, $pos + 1); // "${x:-it's}": no quoting inside a string
                } else {
                    $this->singleQuoted();
                }
                break;

            case '`':
                $this->emit(TokenKind::Punctuation, $pos + 1);
                $this->push(self::BACKTICK);
                break;

            default:
                $this->escape(TokenKind::Plain);
        }
    }

    /** One token of an arithmetic expression, where bare names are variables. */
    private function arithmetic(): void
    {
        $code = $this->code;
        $pos = $this->pos;
        $char = $code[$pos];

        switch ($char) {
            case ' ':
            case "\t":
            case "\n":
                $this->emit(TokenKind::Plain, $pos + strspn($code, " \t\n", $pos));

                return;

            case '$':
                $this->expansion(TokenKind::Plain, false);

                return;

            case '"':
                $this->openQuoted();

                return;

            case "'":
                $this->singleQuoted();

                return;

            case '`':
                $this->emit(TokenKind::Punctuation, $pos + 1);
                $this->push(self::BACKTICK);

                return;

            case '(':
                $this->depth++;
                $this->emit(TokenKind::Punctuation, $pos + 1);

                return;

            case ')':
                if ($this->depth > 0) {
                    $this->depth--;
                    $this->emit(TokenKind::Punctuation, $pos + 1);

                    return;
                }
                // "))" closes; a lone ")" is taken as the closer too, so a typo cannot swallow the file.
                $this->emit(TokenKind::Punctuation, $pos + (($code[$pos + 1] ?? '') === ')' ? 2 : 1));
                $this->pop();

                return;
        }

        if ($char >= '0' && $char <= '9') {
            $this->emit(TokenKind::Number, $pos + strspn($code, self::NAME . '#.@', $pos)); // 42, 0x1F, 16#ff

            return;
        }

        $name = strspn($code, self::NAME, $pos);
        if ($name > 0) {
            $this->emit(TokenKind::Variable, $pos + $name);

            return;
        }

        $operator = strspn($code, self::ARITHMETIC_OPERATORS, $pos);
        if ($operator > 0) {
            $this->emit(TokenKind::Operator, $pos + $operator);

            return;
        }

        $this->emit(TokenKind::Plain, $pos + max(1, strcspn($code, self::ARITHMETIC_START, $pos)));
    }

    /** Does the dollar at $at start an expansion, rather than stand for itself? */
    private function expands(int $at): bool
    {
        $next = $this->code[$at + 1] ?? '';

        return $next !== '' && str_contains(self::EXPANDABLE, $next);
    }

    /**
     * An expansion at `$`: a variable, `${…}`, `$(…)`, `$((…))` or `$'…'`.
     * A dollar that starts none of these is emitted as $lone.
     */
    private function expansion(TokenKind $lone, bool $inString): void
    {
        $code = $this->code;
        $pos = $this->pos;
        $next = $code[$pos + 1] ?? '';

        if ($next === '{') {
            $this->parameterExpansion($inString);

            return;
        }

        if ($next === '(') {
            if (($code[$pos + 2] ?? '') === '(') {
                $this->emit(TokenKind::Punctuation, $pos + 3);
                $this->push(self::ARITHMETIC);

                return;
            }
            $this->emit(TokenKind::Punctuation, $pos + 2);
            $this->push(self::GROUP);

            return;
        }

        if ($next === "'" && ! $inString) {
            $this->ansiString();

            return;
        }

        if ($next !== '' && str_contains(self::SPECIAL, $next)) {
            $this->emit(TokenKind::Variable, $pos + 2);

            return;
        }

        $name = strspn($code, self::NAME, $pos + 1);
        $this->emit($name > 0 ? TokenKind::Variable : $lone, $pos + 1 + $name);
    }

    /**
     * `${…}`. The common shapes — `${name}`, `${#name}`, `${!name}`, `${name[@]}` —
     * are one Variable token. Anything longer emits `${name` and the operator, and
     * opens a construct for the word that follows.
     */
    private function parameterExpansion(bool $inString): void
    {
        $code = $this->code;
        $at = $this->pos + 2;

        $prefix = $code[$at] ?? '';
        if (($prefix === '#' || $prefix === '!') && ($code[$at + 1] ?? '}') !== '}') {
            $at++; // ${#name} length, ${!name} indirection
        }

        $special = $code[$at] ?? '';
        $name = strspn($code, self::NAME, $at) ?: (int) ($special !== '' && str_contains(self::SPECIAL, $special));
        $nameEnd = $at + $name;

        $end = $nameEnd;
        if (($code[$end] ?? '') === '[') {
            // A simple subscript. The look-ahead is bounded, so a missing "]" costs a constant.
            $subscript = strcspn($code, "]}\n\$\"'`\\", $end + 1, 64);
            if (($code[$end + 1 + $subscript] ?? '') === ']') {
                $end += $subscript + 2;
            }
        }
        if (($code[$end] ?? '') === '}') {
            $this->emit(TokenKind::Variable, $end + 1);

            return;
        }

        $this->emit(TokenKind::Variable, $nameEnd);
        $first = $code[$nameEnd] ?? '';
        foreach (self::PARAMETER_OPERATORS as $operator) {
            if ($first !== $operator[0] || substr_compare($code, $operator, $nameEnd, strlen($operator)) !== 0) {
                continue;
            }

            $this->emit(TokenKind::Operator, $nameEnd + strlen($operator));
            break;
        }

        if ($this->push(self::PARAMETER) && $inString) {
            $this->flags = self::IN_STRING;
        }
    }

    /** `'…'`: raw, may span lines. Unterminated, it runs to the end of the input — once. */
    private function singleQuoted(): void
    {
        $close = strpos($this->code, "'", $this->pos + 1);
        $this->emit(TokenKind::String, $close === false ? strlen($this->code) : $close + 1);
    }

    /** `$'…'`: a string with C escapes. */
    private function ansiString(): void
    {
        $code = $this->code;
        $len = strlen($code);
        $from = $this->pos + 2;

        while ($from < $len) {
            $end = $from + strcspn($code, "'\\", $from);
            if (($code[$end] ?? '') === "'" || ($end + 1) >= $len) {
                $this->emit(TokenKind::String, $end + 1);

                return;
            }

            $this->emit(TokenKind::String, $end);
            $next = $code[$end + 1];
            $this->emit(
                TokenKind::StringEscape,
                $end
                + match (true) {
                    $next === 'x' => 2 + strspn($code, self::HEX, $end + 2, 2),
                    $next === 'u' => 2 + strspn($code, self::HEX, $end + 2, 4),
                    $next === 'U' => 2 + strspn($code, self::HEX, $end + 2, 8),
                    $next >= '0' && $next <= '7' => 1 + strspn($code, '01234567', $end + 1, 3),
                    default => 1 + $this->charLength($end + 1),
                },
            );
            $from = $this->pos;
        }

        $this->emit(TokenKind::String, $len);
    }

    /** A backslash and the character it escapes; at the very end of the input the backslash is $lone. */
    private function escape(TokenKind $lone): void
    {
        $pos = $this->pos;
        if (($pos + 1) === strlen($this->code)) {
            $this->emit($lone, $pos + 1);

            return;
        }

        $this->emit(TokenKind::StringEscape, $pos + 1 + $this->charLength($pos + 1));
    }

    /** Bytes in the character at $at, so an escape never splits a UTF-8 sequence. */
    private function charLength(int $at): int
    {
        $byte = $this->code[$at];

        return 1 + strspn($this->code, self::CONTINUATION, $at + 1, match (true) {
            $byte >= "\xF0" => 3,
            $byte >= "\xE0" => 2,
            $byte >= "\xC0" => 1,
            default => 0,
        });
    }
}
