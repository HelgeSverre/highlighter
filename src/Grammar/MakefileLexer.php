<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for Makefiles (GNU make).
 *
 * A Makefile is read one logical line at a time (a trailing backslash joins the
 * next line), and the kind of line decides everything: a line that starts with a
 * tab is a recipe, a line that starts with a directive is that directive, and any
 * other line is an assignment or a rule depending on whether an assignment
 * operator or a colon comes first. A rule whose colon is followed by an
 * assignment, `prog: CFLAGS += -g`, sets a variable for its targets.
 *
 * A `#` starts a comment, except after a backslash and inside a reference.
 *
 * Recipes are shell commands and are handed to the `bash` grammar of the registry,
 * one recipe line at a time. Make expands `$(VAR)`, `$@` and `$$` before the shell
 * ever sees them, so the shell grammar is given the recipe with every reference
 * blanked out, and the references are written into its output at the offsets they
 * came from. Without a registry the shell text is plain.
 */
final class MakefileLexer implements Grammar
{
    private const string UPPER = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    /** What the name in `$(NAME)` is made of, the automatic variables `$(@D)` and `$(<F)` included. */
    private const string NAME = self::UPPER . 'abcdefghijklmnopqrstuvwxyz0123456789_-.@<^*?+%|';

    /** What a shell variable name may start with. */
    private const string NAME_START = self::UPPER . 'abcdefghijklmnopqrstuvwxyz_';

    private const string BLANK = " \t";

    /** The bytes an assignment operator is made of: `=`, `:=`, `::=`, `?=`, `+=`, `!=`. */
    private const string ASSIGNMENT = ':+?!=';

    /** Words that are a directive at the start of a line. */
    private const array DIRECTIVES = [
        'include' => true,
        '-include' => true,
        'sinclude' => true,
        'ifeq' => true,
        'ifneq' => true,
        'ifdef' => true,
        'ifndef' => true,
        'else' => true,
        'endif' => true,
        'define' => true,
        'endef' => true,
        'export' => true,
        'unexport' => true,
        'override' => true,
        'private' => true,
        'vpath' => true,
        'undefine' => true,
    ];

    /** Directives that another directive, an assignment or a rule may follow on the same line. */
    private const array PREFIXES = ['export' => true, 'override' => true, 'private' => true, 'else' => true];

    /** Words that may stand before the name in a target-specific assignment. */
    private const array MODIFIERS = ['export' => true, 'override' => true, 'private' => true];

    /** What the shell expands after a `$`: a name, `{`, `(` or a special parameter. */
    private const string SHELL_EXPANDABLE = '{(@*?#!-0123456789' . self::NAME_START;

    private const int ASSIGN = 1;
    private const int RULE = 2;

    public function __construct(
        private readonly ?LanguageRegistry $languages = null,
    ) {}

    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;
        // How many `define` blocks are open; their bodies are text, not lines of make.
        $defining = 0;

        while ($pos < $len) {
            $blank = strspn($code, "\n", $pos);
            if ($blank !== 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $blank));
                $pos += $blank;
                continue;
            }

            $end = $this->lineEnd($code, $pos, $len);
            if ($defining > 0) {
                $defining += $this->definitionBody($code, $pos, $end, $out);
            } elseif ($code[$pos] === "\t") {
                $this->command($code, $pos, $end, $out);
            } else {
                $defining = $this->line($code, $pos, $end, $out) ? 1 : 0;
            }
            $pos = $end;
        }
    }

    /** Where the logical line starting at $pos ends: at the first newline that no backslash precedes. */
    private function lineEnd(string $code, int $pos, int $len): int
    {
        $end = $pos;
        do {
            $end += strcspn($code, "\n", $end);
            $continued = $end < $len && $end > $pos && $code[$end - 1] === '\\';
            if ($continued) {
                $end++;
            }
        } while ($continued);

        return $end;
    }

    /**
     * A line that is not a recipe: directives first, then an assignment, a rule, or
     * plain text. Returns whether the line opened a `define` block.
     */
    private function line(string $code, int $pos, int $end, Renderer $out): bool
    {
        while (true) {
            $pos = $this->blank($code, $pos, $end, $out);
            $length = strcspn($code, " \t\n#", $pos, $end - $pos);
            $word = substr($code, $pos, $length);
            if (! array_key_exists($word, self::DIRECTIVES) || $this->operatorFollows($code, $pos + $length, $end)) {
                break; // `include = x` and `export: all` use the word as a name.
            }

            $out->write(TokenKind::Keyword, $word);
            $pos += $length;
            if (array_key_exists($word, self::PREFIXES)) {
                continue;
            }

            if ($word === 'define') {
                $this->definitionHead($code, $pos, $end, $out);

                return true;
            }
            $this->text($code, $pos, $end, $out, '#');

            return false;
        }

        [$kind, $at, $length] = $this->classify($code, $pos, $end);
        if ($kind === self::ASSIGN) {
            $name = strlen(rtrim(substr($code, $pos, $at - $pos), self::BLANK));
            if ($name !== 0) {
                $out->write(TokenKind::Variable, substr($code, $pos, $name));
            }
            $this->blank($code, $pos + $name, $at, $out);
            $out->write(TokenKind::Operator, substr($code, $at, $length));
            $this->text($code, $at + $length, $end, $out, '#');

            return false;
        }

        if ($kind === self::RULE) {
            $this->targets($code, $pos, $at, $out);
            $out->write(TokenKind::Operator, substr($code, $at, $length));
            if ($this->assigns($code, $at + $length, $end)) {
                // `target: NAME = value` — the rest is an assignment line of its own.
                return $this->line($code, $at + $length, $end, $out);
            }
            $pos = $this->text($code, $at + $length, $end, $out, '#:|;');
            if ($pos < $end) {
                // `target: deps ; command` — the rest of the line is the first recipe line.
                $out->write(TokenKind::Operator, ';');
                $this->command($code, $pos + 1, $end, $out);
            }

            return false;
        }

        $this->text($code, $pos, $end, $out, '#');

        return false;
    }

    /** Writes the blanks at $pos and returns where they end. */
    private function blank(string $code, int $pos, int $end, Renderer $out): int
    {
        $blank = strspn($code, self::BLANK, $pos, $end - $pos);
        if ($blank !== 0) {
            $out->write(TokenKind::Plain, substr($code, $pos, $blank));
        }

        return $pos + $blank;
    }

    /** Whether an assignment operator or a rule's colon comes next, after blanks. */
    private function operatorFollows(string $code, int $pos, int $end): bool
    {
        $pos += strspn($code, self::BLANK, $pos, $end - $pos);
        $char = $pos < $end ? $code[$pos] : '';
        if ($char === '=' || $char === ':') {
            return true;
        }

        return ($char === '+' || $char === '?' || $char === '!') && ($pos + 1) < $end && $code[$pos + 1] === '=';
    }

    /**
     * Whether what follows the colon of a rule is a target-specific assignment and
     * not a list of prerequisites: after any of `override`, `export` and `private`,
     * a single name and an assignment operator.
     */
    private function assigns(string $code, int $pos, int $end): bool
    {
        while (true) {
            $pos += strspn($code, self::BLANK, $pos, $end - $pos);
            $length = strcspn($code, " \t\n#", $pos, $end - $pos);
            if (! array_key_exists(substr($code, $pos, $length), self::MODIFIERS) || $this->operatorFollows($code, $pos + $length, $end)) {
                break; // `a: export = 1` assigns to a variable named export.
            }
            $pos += $length;
        }

        [$kind, $at] = $this->classify($code, $pos, $end);
        $name = strcspn($code, " \t\n;", $pos, $at - $pos);

        return $kind === self::ASSIGN && $name !== 0 && ($pos + $name + strspn($code, self::BLANK, $pos + $name, $at - $pos - $name)) === $at;
    }

    /** Whether the `#` at $pos is escaped: an odd number of backslashes, counted back to $from, stands before it. */
    private function escaped(string $code, int $pos, int $from): bool
    {
        $i = $pos;
        while ($i > $from && $code[$i - 1] === '\\') {
            $i--;
        }

        return (($pos - $i) % 2) === 1;
    }

    /**
     * Whether the line is an assignment or a rule: whichever of an assignment
     * operator and a colon comes first outside `$(…)` and before a comment.
     *
     * @return array{int, int, int} the kind (0 for neither), and the offset and length of the operator
     */
    private function classify(string $code, int $pos, int $end): array
    {
        $depth = 0;
        $i = $pos;
        while ($i < $end) {
            $i += strcspn($code, "=:#\$(){}", $i, $end - $i);
            if ($i >= $end) {
                break;
            }

            $char = $code[$i];
            if ($char === '$') {
                // `$(` and `${` open a reference; any other `$x` is skipped whole.
                $next = ($i + 1) < $end ? $code[$i + 1] : '';
                $depth += $next === '(' || $next === '{' ? 1 : 0;
                $i += 2;
                continue;
            }
            if ($char === '(' || $char === '{') {
                $depth += $depth > 0 ? 1 : 0;
            } elseif ($char === ')' || $char === '}') {
                $depth -= $depth > 0 ? 1 : 0;
            } elseif ($depth === 0 && ! ($char === '#' && $this->escaped($code, $i, $pos))) {
                if ($char === '#') {
                    break;
                }
                if ($char === '=') {
                    $start = $i > $pos && str_contains('+?!', $code[$i - 1]) ? $i - 1 : $i;

                    return [self::ASSIGN, $start, $i + 1 - $start];
                }

                $colons = strspn($code, ':', $i, $end - $i);
                if (($i + $colons) < $end && $code[$i + $colons] === '=') {
                    return [self::ASSIGN, $i, $colons + 1];
                }

                return [self::RULE, $i, min(2, $colons)];
            }
            $i++;
        }

        return [0, $end, 0];
    }

    /** The targets of a rule: names are functions, `.PHONY` and its kin are keywords. */
    private function targets(string $code, int $pos, int $end, Renderer $out): void
    {
        while ($pos < $end) {
            $blank = strspn($code, " \t\n", $pos, $end - $pos);
            if ($blank !== 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $blank));
                $pos += $blank;
                continue;
            }

            if ($code[$pos] === '$') {
                $pos = $this->expansion($code, $pos, $end, $out);
                continue;
            }

            $length = strcspn($code, " \t\n\$", $pos, $end - $pos);
            $name = substr($code, $pos, $length);
            // A special target is a dot followed by capitals: .PHONY, .DEFAULT_GOAL, .SUFFIXES.
            $special = $length > 1 && $name[0] === '.' && strspn($name, self::UPPER . '_', 1) === ($length - 1);
            $out->write(match (true) {
                $special => TokenKind::Keyword,
                $name === '\\' => TokenKind::Plain,
                default => TokenKind::Function,
            }, $name);
            $pos += $length;
        }
    }

    /**
     * Text with variable references in it: a value, a prerequisite list, the
     * arguments of a directive. $special lists the bytes that mean something here
     * besides `$`: `#` starts a comment unless a backslash escapes it, `:` and `|`
     * are operators, `;` ends the text. A `#` inside a reference is not seen here:
     * the reference is read whole. Returns where it stopped: at $end, or at the `;`.
     */
    private function text(string $code, int $pos, int $end, Renderer $out, string $special): int
    {
        $start = $pos;
        while ($pos < $end) {
            $run = strcspn($code, '$' . $special, $pos, $end - $pos);
            if ($run !== 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $run));
                $pos += $run;
                continue;
            }

            $char = $code[$pos];
            if ($char === '$') {
                $pos = $this->expansion($code, $pos, $end, $out);
                continue;
            }
            if ($char === ';') {
                break;
            }
            if ($char === '#' && $this->escaped($code, $pos, $start)) {
                $out->write(TokenKind::Plain, '#');
                $pos++;
                continue;
            }
            if ($char === '#') {
                $out->write(TokenKind::Comment, substr($code, $pos, $end - $pos));

                return $end;
            }

            $run = strspn($code, $char, $pos, $end - $pos);
            $out->write(TokenKind::Operator, substr($code, $pos, $run));
            $pos += $run;
        }

        return $pos;
    }

    /** The rest of a `define` line: the name being defined and an optional operator. */
    private function definitionHead(string $code, int $pos, int $end, Renderer $out): void
    {
        $pos = $this->blank($code, $pos, $end, $out);
        // The name ends at a blank, an operator or a comment; a reference in it is skipped whole.
        $at = $pos;
        while ($at < $end) {
            $at += strcspn($code, " \t\n#\$" . self::ASSIGNMENT, $at, $end - $at);
            if ($at < $end && $code[$at] === '$') {
                $at = $this->expansion($code, $at, $end, null);
            } elseif ($at < $end && $code[$at] === '#' && $this->escaped($code, $at, $pos)) {
                $at++;
            } else {
                break;
            }
        }
        if ($at > $pos) {
            $out->write(TokenKind::Variable, substr($code, $pos, $at - $pos));
        }
        $pos = $this->blank($code, $at, $end, $out);
        $operator = strspn($code, self::ASSIGNMENT, $pos, $end - $pos);
        if ($operator !== 0) {
            $out->write(TokenKind::Operator, substr($code, $pos, $operator));
        }
        $this->text($code, $pos + $operator, $end, $out, '#');
    }

    /**
     * One line inside `define … endef`: plain text with variable references, until
     * the `endef` that closes the block. Returns the change in open blocks.
     */
    private function definitionBody(string $code, int $pos, int $end, Renderer $out): int
    {
        $indent = strspn($code, self::BLANK, $pos, $end - $pos);
        $length = strcspn($code, " \t\n#", $pos + $indent, $end - $pos - $indent);
        $word = substr($code, $pos + $indent, $length);
        if ($word !== 'endef') {
            $this->text($code, $pos, $end, $out, '');

            return $word === 'define' ? 1 : 0;
        }

        $pos = $this->blank($code, $pos, $end, $out);
        $out->write(TokenKind::Keyword, $word);
        $this->text($code, $pos + $length, $end, $out, '#');

        return -1;
    }

    /**
     * One variable reference or function call, from its `$`, with everything nested
     * in it:
     *
     *   - `$@`, `$<`, `$$`, `$x`: two bytes, a variable;
     *   - `$(NAME)`, `${NAME}`, `$(NAME:.c=.o)`: a variable;
     *   - `$(name arguments)`: a function call. `$(` and `)` are punctuation, the name
     *     is a function, and the arguments are text with references of their own;
     *   - a reference whose name is itself computed, `$($(A)_$(B))`: the outer `$(`
     *     and `)` are variables around the inner references.
     *
     * Open constructs are kept on a stack and closed when their closer is met, so
     * the scan never looks ahead further than the next `$` or bracket. Whatever is
     * still open at $end is left open. With no renderer, nothing is written: the
     * caller only wants to know where the reference ends.
     */
    private function expansion(string $code, int $pos, int $end, ?Renderer $out): int
    {
        // Innermost last: [closer, opener, kind of the closer].
        $stack = [];

        do {
            $char = $code[$pos];
            $top = array_last($stack);
            $next = ($pos + 1) < $end ? $code[$pos + 1] : '';

            if ($char === '$' && ($next === '(' || $next === '{')) {
                $closer = $next === '(' ? ')' : '}';
                $name = strspn($code, self::NAME, $pos + 2, $end - $pos - 2);
                $at = $pos + 2 + $name;
                $after = $at < $end ? $code[$at] : '';
                if ($name !== 0 && ($after === ' ' || $after === "\t")) {
                    $out?->write(TokenKind::Punctuation, substr($code, $pos, 2));
                    $out?->write(TokenKind::Function, substr($code, $pos + 2, $name));
                    $stack[] = [$closer, $next, TokenKind::Punctuation];
                    $pos = $at;
                } else {
                    if ($after === ':') {
                        // A substitution reference: text up to the closer, unless something nests.
                        $at += strcspn($code, "\$(){}\n", $at, $end - $at);
                    }
                    if ($at < $end && $code[$at] === $closer) {
                        $out?->write(TokenKind::Variable, substr($code, $pos, $at + 1 - $pos));
                        $pos = $at + 1;
                    } else {
                        $out?->write(TokenKind::Variable, substr($code, $pos, 2 + $name));
                        $stack[] = [$closer, $next, TokenKind::Variable];
                        $pos += 2 + $name;
                    }
                }
            } elseif ($char === '$' && $this->isReference($next)) {
                $out?->write(TokenKind::Variable, substr($code, $pos, 2));
                $pos += 2;
            } elseif ($top !== null && $char === $top[0]) {
                $out?->write($top[2], $char);
                array_pop($stack);
                $pos++;
            } else {
                // A bracket of the open kind nests, so that its closer is not taken for ours.
                if ($top !== null && $char === $top[1]) {
                    $stack[] = [$top[0], $top[1], TokenKind::Plain];
                }
                $out?->write(TokenKind::Plain, $char);
                $pos++;
            }

            if ($stack !== [] && $pos < $end) {
                $run = strcspn($code, "\$(){}", $pos, $end - $pos);
                if ($run !== 0) {
                    $out?->write(TokenKind::Plain, substr($code, $pos, $run));
                    $pos += $run;
                }
            }
        } while ($stack !== [] && $pos < $end);

        return $pos;
    }

    /** Whether `$` followed by this byte is a one-character variable: `$@`, `$<`, `$$`, `$x`. */
    private function isReference(string $next): bool
    {
        return $next > ' ' && $next < "\x7f" && $next !== '\\';
    }

    /**
     * A recipe line, or the command after the `;` of a rule: leading blanks, the
     * prefixes `@` (silent), `-` (ignore errors) and `+` (always run), then shell.
     *
     * Every make reference in the command is a region the shell grammar does not see;
     * {@see RegionSplicer} writes the references where they stand.
     */
    private function command(string $code, int $pos, int $end, Renderer $out): void
    {
        $pos = $this->blank($code, $pos, $end, $out);
        $prefix = strspn($code, '@-+', $pos, $end - $pos);
        if ($prefix !== 0) {
            $out->write(TokenKind::Operator, substr($code, $pos, $prefix));
            $pos += $prefix;
        }
        if ($pos >= $end) {
            return;
        }

        $recipe = substr($code, $pos, $end - $pos);
        $length = strlen($recipe);
        $regions = [];
        $i = 0;
        while (true) {
            $i += strcspn($recipe, '$', $i);
            if (($i + 1) >= $length) {
                break;
            }

            $next = $recipe[$i + 1];
            if (! $this->isReference($next)) {
                $i++;
                continue;
            }

            if ($next === '$') {
                // `$$` is how a recipe writes the shell's own `$`. Where the shell would
                // expand what follows (`$$HOME`, `$$(pwd)`), the second dollar is left
                // to the shell grammar, so that it reads the expansion.
                $after = ($i + 2) < $length ? $recipe[$i + 2] : ' ';
                $regions[] = [$i, str_contains(self::SHELL_EXPANDABLE, $after) ? $i + 1 : $i + 2];
                $i += 2;
                continue;
            }

            $stop = $this->expansion($recipe, $i, $length, null);
            $regions[] = [$i, $stop];
            $i = $stop;
        }

        $reference = function (array $region, Renderer $out) use ($recipe, $length): void {
            if (($region[1] - $region[0]) === 1) {
                $out->write(TokenKind::Variable, '$');

                return;
            }
            $this->expansion($recipe, $region[0], $length, $out);
        };

        $shell = $this->languages?->tryGet('bash');
        if ($shell !== null) {
            RegionSplicer::tokenize($shell, $recipe, $regions, $reference, $out);

            return;
        }

        $at = 0;
        foreach ($regions as $region) {
            if ($region[0] > $at) {
                $out->write(TokenKind::Plain, substr($recipe, $at, $region[0] - $at));
            }
            $reference($region, $out);
            $at = $region[1];
        }
        if ($at < $length) {
            $out->write(TokenKind::Plain, substr($recipe, $at));
        }
    }
}
