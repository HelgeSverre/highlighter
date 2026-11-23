<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for Dockerfiles.
 *
 * A Dockerfile is a list of instructions, one per line, and what the rest of the
 * line means depends on the instruction: `FROM` takes an image and a stage name,
 * `ENV` takes `NAME=value` pairs, `RUN` takes a shell command. So the lexer reads
 * the keyword, finds where the instruction ends (a trailing backslash continues
 * it on the next line, and a heredoc adds its body), and scans that stretch with
 * the rules of the instruction.
 *
 * Shell commands are handed to the `bash` grammar of the registry, one instruction
 * at a time; without a registry they are plain text.
 */
final class DockerfileLexer implements Grammar
{
    private const string LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    private const string DIGITS = '0123456789';

    /** What a variable name is made of. */
    private const string NAME = self::LETTERS . self::DIGITS . '_';

    /** Blanks inside a line. */
    private const string BLANK = " \t\r";

    private const string WHITESPACE = " \t\r\n";

    /** Bytes that end a run of literal text inside a word. */
    private const string WORD_STOP = self::WHITESPACE . "\"'\$\\";

    private const array INSTRUCTIONS = [
        'FROM' => true,
        'RUN' => true,
        'CMD' => true,
        'LABEL' => true,
        'EXPOSE' => true,
        'ENV' => true,
        'ADD' => true,
        'COPY' => true,
        'ENTRYPOINT' => true,
        'VOLUME' => true,
        'USER' => true,
        'WORKDIR' => true,
        'ARG' => true,
        'ONBUILD' => true,
        'STOPSIGNAL' => true,
        'HEALTHCHECK' => true,
        'SHELL' => true,
        'MAINTAINER' => true,
    ];

    /** Instructions whose body is a shell command unless it is written as a JSON array. */
    private const array COMMANDS = ['RUN' => true, 'CMD' => true, 'ENTRYPOINT' => true];

    /** Instructions that take a list of words, or the same list as a JSON array. */
    private const array LISTS = ['SHELL' => true, 'VOLUME' => true, 'COPY' => true, 'ADD' => true];

    /** Instructions that may be followed by heredoc bodies (ONBUILD because it can wrap the others). */
    private const array HEREDOCS = ['RUN' => true, 'COPY' => true, 'ADD' => true, 'ONBUILD' => true];

    /** @var array<string, array{int, int}> byte => [searched from, found at]: where the byte next occurs */
    private array $next = [];

    public function __construct(
        private readonly ?LanguageRegistry $languages = null,
    ) {}

    public function tokenize(string $code, Renderer $out): void
    {
        $this->next = [];
        $len = strlen($code);
        $pos = 0;

        while ($pos < $len) {
            $blank = strspn($code, self::WHITESPACE, $pos);
            if ($blank !== 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $blank));
                $pos += $blank;
                continue;
            }

            if ($code[$pos] === '#') {
                // A comment or a parser directive (`# syntax=…`): the whole line.
                $run = strcspn($code, "\n", $pos);
                CommentScan::write($out, substr($code, $pos, $run));
                $pos += $run;
                continue;
            }

            $pos = $this->instruction($code, $pos, $len, $out);
        }
    }

    /** One instruction from its keyword to the end of its last line; a line without a keyword is plain. */
    private function instruction(string $code, int $pos, int $len, Renderer $out): int
    {
        $word = $this->keywordLength($code, $pos, $len);
        if ($word === 0) {
            $run = strcspn($code, "\n", $pos);
            $out->write(TokenKind::Plain, substr($code, $pos, $run));

            return $pos + $run;
        }

        $keyword = strtoupper(substr($code, $pos, $word));
        [$lineEnd, $end, $comments, $terminator, $tags] = $this->extent($code, $pos, $len, array_key_exists($keyword, self::HEREDOCS));

        // ONBUILD wraps another instruction, which follows on the same line.
        do {
            $out->write(TokenKind::Keyword, substr($code, $pos, $word));
            $pos = $this->flags($code, $pos + $word, $lineEnd, $out);
            $word = $keyword === 'ONBUILD' ? $this->keywordLength($code, $pos, $lineEnd) : 0;
            if ($word !== 0) {
                $keyword = strtoupper(substr($code, $pos, $word));
            }
        } while ($word !== 0);

        if ($keyword === 'HEALTHCHECK') {
            $length = strcspn($code, self::WHITESPACE, $pos, $lineEnd - $pos);
            $option = strtoupper(substr($code, $pos, $length));
            if ($option === 'CMD' || $option === 'NONE') {
                $out->write(TokenKind::Keyword, substr($code, $pos, $length));
                $pos = $this->gap($code, $pos + $length, $lineEnd, $out);
            }
            if ($option === 'CMD') {
                $keyword = 'CMD';
            }
        }

        if ($this->isArray($code, $pos, $lineEnd) && (array_key_exists($keyword, self::COMMANDS) || array_key_exists($keyword, self::LISTS))) {
            $this->jsonArray($code, $pos, $lineEnd, $out);
            $pos = $lineEnd;
        } elseif (array_key_exists($keyword, self::COMMANDS)) {
            // `RUN <<EOF`: the heredoc is the command, so its body is a script and only
            // the terminator line is left over. A heredoc that feeds a command is that
            // command's input, which the shell grammar reads as part of the command.
            $script = $end > $lineEnd && ($pos + 1) < $lineEnd && $code[$pos] === '<' && $code[$pos + 1] === '<';
            $this->shell($code, $pos, $script ? $lineEnd : $end, $comments, $out);
            if (! $script) {
                return $end;
            }
            $this->delegate(substr($code, $lineEnd, $terminator - $lineEnd), [], $out);
            $pos = $terminator;
        } else {
            $this->arguments($code, $pos, $lineEnd, $out, $keyword);
            $pos = $lineEnd;
        }

        // What is left is heredoc text: file contents, or the terminator of a script.
        if ($pos < $end && $code[$pos] === "\n") {
            $out->write(TokenKind::Plain, "\n");
            $pos++;
        }
        // `COPY <<PY /app/main.py`: one file whose tag names its language.
        $grammar = count($tags) === 1 && $pos < $terminator ? EmbeddedCode::grammar($this->languages, $tags[0][1]) : null;
        if ($grammar !== null) {
            EmbeddedCode::write($grammar, $code, $pos, $terminator, $out);
            $pos = $terminator;
        }
        if ($pos < $end) {
            $out->write(TokenKind::String, substr($code, $pos, $end - $pos));
        }

        return $end;
    }

    /** Length of the instruction keyword at $pos, or 0 when the word there is not one. */
    private function keywordLength(string $code, int $pos, int $end): int
    {
        $word = strspn($code, self::LETTERS, $pos, $end - $pos);
        if (! array_key_exists(strtoupper(substr($code, $pos, $word)), self::INSTRUCTIONS)) {
            return 0;
        }

        $after = ($pos + $word) < $end ? $code[$pos + $word] : "\n";

        return str_contains(self::WHITESPACE . '\\', $after) ? $word : 0;
    }

    /**
     * Where the instruction starting at $pos ends. A trailing backslash continues it
     * on the next line, and comment lines in between belong to it. Heredoc openers
     * add the lines up to each terminator.
     *
     * @return array{int, int, list<array{int, int}>, int, list<array{bool, string}>} end of the instruction's own lines,
     *                                                     end including heredoc bodies, the [start, end] of each comment line,
     *                                                     where the last heredoc's terminator line starts, and the openers
     */
    private function extent(string $code, int $pos, int $len, bool $heredocs): array
    {
        $comments = [];
        $tags = [];
        // The quote left open by the lines so far: an opener inside it is text.
        $quote = '';
        $start = $pos;
        while (true) {
            $eol = $start + strcspn($code, "\n", $start);
            $indent = strspn($code, self::BLANK, $start, $eol - $start);
            if ($start !== $pos && ($start + $indent) < $eol && $code[$start + $indent] === '#') {
                $comments[] = [$start, $eol];
                $continued = true;
            } else {
                $line = rtrim(substr($code, $start, $eol - $start), self::BLANK);
                $continued = str_ends_with($line, '\\');
                if ($heredocs) {
                    [$quote, $found] = $this->openers($line, $quote);
                    foreach ($found as $tag) {
                        $tags[] = $tag;
                    }
                }
            }

            if (! $continued || $eol >= $len) {
                break;
            }
            $start = $eol + 1;
        }

        $lineEnd = $eol;
        $terminator = $eol;
        foreach ($tags as [$stripTabs, $tag]) {
            // Each body runs to a line that is exactly its tag, or to the end of the input.
            $terminator = $len;
            while ($eol < $len) {
                $start = $eol + 1;
                $eol = $start + strcspn($code, "\n", $start);
                $line = rtrim(substr($code, $start, $eol - $start), "\r");
                if (($stripTabs ? ltrim($line, "\t") : $line) === $tag) {
                    $terminator = $start;
                    break;
                }
            }
        }

        return [$lineEnd, $eol, $comments, $terminator, $tags];
    }

    /**
     * The heredoc openers on one line of an instruction: `<<EOF`, `<<-EOF`, `<<"EOF"`,
     * but not the here-string `<<<`. An opener inside single or double quotes, or with
     * a backslash before it, is text; $quote is the quote already open where the line
     * starts, or '' for none.
     *
     * @return array{string, list<array{bool, string}>} the quote open where the line ends, and
     *                                                  [whether tabs are stripped, the tag] of each opener
     */
    private function openers(string $line, string $quote): array
    {
        $tags = [];
        $length = strlen($line);
        $i = 0;
        while ($i < $length) {
            // Single quotes are raw; in double quotes a backslash still escapes.
            $i += strcspn(
                $line,
                match ($quote) {
                    "'" => "'",
                    '"' => '"\\',
                    default => "<\"'\\",
                },
                $i,
            );
            if ($i >= $length) {
                break;
            }

            $char = $line[$i];
            if ($char === '\\') {
                $i += 2;
                continue;
            }
            if ($char !== '<') {
                $quote = $quote === '' ? $char : '';
                $i++;
                continue;
            }

            $run = strspn($line, '<', $i);
            if ($run !== 2) {
                $i += $run;
                continue;
            }

            $at = $i + 2;
            $stripTabs = ($line[$at] ?? '') === '-';
            $at += $stripTabs ? 1 : 0;
            $at += strspn($line, " \t", $at);
            $quoted = ($line[$at] ?? '') === '"' || ($line[$at] ?? '') === "'" ? $line[$at] : '';
            $at += strlen($quoted);
            $name = strspn($line, self::NAME . '.-', $at);
            $i += 2;
            if ($name === 0 || str_contains(self::DIGITS . '.-', $line[$at])) {
                continue; // not a tag; whatever stands there is read on its own.
            }
            if ($quoted !== '' && ($line[$at + $name] ?? '') !== $quoted) {
                continue;
            }

            $tags[] = [$stripTabs, substr($line, $at, $name)];
            $i = $at + $name + strlen($quoted);
        }

        return [$quote, $tags];
    }

    /**
     * Whitespace between words, line continuations, and the comment lines that may
     * sit between the lines of a continued instruction. Returns where the next word starts.
     */
    private function gap(string $code, int $pos, int $end, Renderer $out): int
    {
        while ($pos < $end) {
            $blank = strspn($code, self::WHITESPACE, $pos, $end - $pos);
            if ($blank !== 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $blank));
                $pos += $blank;
                if ($pos < $end && $code[$pos] === '#' && strcspn($code, "\n", $pos - $blank, $blank) < $blank) {
                    $run = strcspn($code, "\n", $pos, $end - $pos);
                    CommentScan::write($out, substr($code, $pos, $run));
                    $pos += $run;
                }
                continue;
            }

            if (! $this->continues($code, $pos, $end)) {
                break;
            }
            $out->write(TokenKind::Plain, '\\');
            $pos++;
        }

        return $pos;
    }

    /** Whether the byte at $pos is the backslash that continues the instruction on the next line. */
    private function continues(string $code, int $pos, int $end): bool
    {
        if ($code[$pos] !== '\\') {
            return false;
        }

        $at = $pos + 1 + strspn($code, self::BLANK, $pos + 1, $end - $pos - 1);

        return $at >= $end || $code[$at] === "\n";
    }

    /** The `--name=value` options between the keyword and its arguments. Returns where the arguments start. */
    private function flags(string $code, int $pos, int $end, Renderer $out): int
    {
        $pos = $this->gap($code, $pos, $end, $out);
        while (($pos + 1) < $end && $code[$pos] === '-' && $code[$pos + 1] === '-') {
            $name = strcspn($code, '=' . self::WHITESPACE, $pos, $end - $pos);
            $out->write(TokenKind::Property, substr($code, $pos, $name));
            $pos += $name;
            if ($pos < $end && $code[$pos] === '=') {
                $out->write(TokenKind::Operator, '=');
                $pos = $this->word($code, $pos + 1, $end, $out, TokenKind::String);
            }
            $pos = $this->gap($code, $pos, $end, $out);
        }

        return $pos;
    }

    /** Whether the arguments at $pos are in exec form: a JSON array, `["a", "b"]`. */
    private function isArray(string $code, int $pos, int $end): bool
    {
        if ($pos >= $end || $code[$pos] !== '[') {
            return false;
        }

        $at = $pos + 1 + strspn($code, self::BLANK, $pos + 1, $end - $pos - 1);

        return $at < $end && ($code[$at] === '"' || $code[$at] === ']');
    }

    /** The exec form: brackets and commas are punctuation, the elements are strings. */
    private function jsonArray(string $code, int $pos, int $end, Renderer $out): void
    {
        while (true) {
            $pos = $this->gap($code, $pos, $end, $out);
            if ($pos >= $end) {
                return;
            }

            $char = $code[$pos];
            if ($char === '"') {
                $pos = $this->quoted($code, $pos, $end, $out, TokenKind::String);
                continue;
            }
            if ($char === '[' || $char === ']' || $char === ',') {
                $out->write(TokenKind::Punctuation, $char);
                $pos++;
                continue;
            }

            $run = max(1, strcspn($code, self::WHITESPACE . '[],"\\', $pos, $end - $pos));
            $out->write(TokenKind::Plain, substr($code, $pos, $run));
            $pos += $run;
        }
    }

    /**
     * A shell command, handed to the shell grammar whole. Comment lines between its
     * continued lines are not part of the command: each one, with its line break, is
     * a region the shell grammar does not see, so the command goes on across it.
     *
     * @param list<array{int, int}> $comments
     */
    private function shell(string $code, int $pos, int $end, array $comments, Renderer $out): void
    {
        $regions = [];
        foreach ($comments as [$start, $stop]) {
            if ($start < $pos) {
                continue; // already written, between the keyword and the command.
            }
            $regions[] = [$start - $pos, ($stop < $end ? $stop + 1 : $stop) - $pos];
        }

        $this->delegate(substr($code, $pos, $end - $pos), $regions, $out);
    }

    /**
     * Tokenizes $command as shell, or writes it as plain text when there is no shell grammar.
     *
     * @param list<array{int, int}> $regions the [start, end] of each comment line in $command
     */
    private function delegate(string $command, array $regions, Renderer $out): void
    {
        if ($command === '') {
            return;
        }

        $comment = static function (array $region, Renderer $out) use ($command): void {
            [$start, $stop] = $region;
            $indent = strspn($command, self::BLANK, $start, $stop - $start);
            if ($indent !== 0) {
                $out->write(TokenKind::Plain, substr($command, $start, $indent));
            }
            $text = strcspn($command, "\n", $start + $indent, $stop - $start - $indent);
            CommentScan::write($out, substr($command, $start + $indent, $text));
            if (($start + $indent + $text) < $stop) {
                $out->write(TokenKind::Plain, "\n");
            }
        };

        $shell = $this->languages?->tryGet('bash');
        if ($shell !== null) {
            RegionSplicer::tokenize($shell, $command, $regions, $comment, $out);

            return;
        }

        $at = 0;
        foreach ($regions as $region) {
            if ($region[0] > $at) {
                $out->write(TokenKind::Plain, substr($command, $at, $region[0] - $at));
            }
            $comment($region, $out);
            $at = $region[1];
        }
        if ($at < strlen($command)) {
            $out->write(TokenKind::Plain, substr($command, $at));
        }
    }

    /** The words of an instruction that is not a command, each read by the rules of its instruction. */
    private function arguments(string $code, int $pos, int $end, Renderer $out, string $keyword): void
    {
        $first = true;
        // Set once the remaining words are all of one kind: a stage name, a legacy ENV value.
        $rest = null;

        while (true) {
            $pos = $this->gap($code, $pos, $end, $out);
            if ($pos >= $end) {
                return;
            }

            if ($rest !== null) {
                $pos = $this->word($code, $pos, $end, $out, $rest);
                continue;
            }

            // `COPY <<JSON /a.json`: the opener reads as it does in a `RUN` command, an operator and its tag.
            if (($keyword === 'COPY' || $keyword === 'ADD') && $code[$pos] === '<') {
                $opener = $this->heredocOpener($code, $pos, $end, $out);
                if ($opener !== $pos) {
                    $pos = $opener;
                    $first = false;
                    continue;
                }
            }

            switch ($keyword) {
                case 'FROM':
                    // FROM image[:tag] [AS stage]
                    $length = strcspn($code, self::WHITESPACE, $pos, $end - $pos);
                    if (! $first && strtoupper(substr($code, $pos, $length)) === 'AS') {
                        $out->write(TokenKind::Keyword, substr($code, $pos, $length));
                        $pos += $length;
                        $rest = TokenKind::Type;
                        break;
                    }
                    $pos = $this->word($code, $pos, $end, $out, $first ? TokenKind::String : TokenKind::Plain);
                    break;

                case 'ENV':
                case 'ARG':
                    // NAME=value pairs, a bare ARG NAME, or the legacy `ENV NAME value…`.
                    $name = strspn($code, self::NAME, $pos, $end - $pos);
                    $assigned = $name !== 0 && ($pos + $name) < $end && $code[$pos + $name] === '=';
                    if (! $assigned && ! ($first && $name !== 0)) {
                        $pos = $this->word($code, $pos, $end, $out, TokenKind::Plain);
                        break;
                    }
                    $out->write(TokenKind::Variable, substr($code, $pos, $name));
                    $pos += $name;
                    if ($assigned) {
                        $out->write(TokenKind::Operator, '=');
                        $pos = $this->word($code, $pos + 1, $end, $out, TokenKind::String);
                        break;
                    }
                    $pos = $this->word($code, $pos, $end, $out, TokenKind::Plain);
                    $rest = $keyword === 'ENV' ? TokenKind::String : null;
                    break;

                case 'LABEL':
                    // key=value pairs; the key may be quoted.
                    if ($code[$pos] === '"') {
                        $pos = $this->quoted($code, $pos, $end, $out, TokenKind::Property);
                    } else {
                        $key = strcspn($code, '=' . self::WHITESPACE, $pos, $end - $pos);
                        if ($key !== 0) {
                            $out->write(TokenKind::Property, substr($code, $pos, $key));
                            $pos += $key;
                        }
                    }
                    if ($pos < $end && $code[$pos] === '=') {
                        $out->write(TokenKind::Operator, '=');
                        $pos++;
                    }
                    $pos = $this->word($code, $pos, $end, $out, TokenKind::String);
                    break;

                case 'EXPOSE':
                    // A port, with an optional `/tcp` or `/udp` that stays plain.
                    $digits = strspn($code, self::DIGITS, $pos, $end - $pos);
                    if ($digits !== 0) {
                        $out->write(TokenKind::Number, substr($code, $pos, $digits));
                        $pos += $digits;
                    }
                    $pos = $this->word($code, $pos, $end, $out, TokenKind::Plain);
                    break;

                default:
                    $pos = $this->word($code, $pos, $end, $out, TokenKind::Plain);
            }

            $first = false;
        }
    }

    /**
     * A heredoc opener at $pos, as {@see openers()} reads one: `<<` or `<<-` as an
     * operator, then its tag, quotes included, as a string. Returns where it ends, or
     * $pos when none stands there.
     */
    private function heredocOpener(string $code, int $pos, int $end, Renderer $out): int
    {
        if (strspn($code, '<', $pos, $end - $pos) !== 2) {
            return $pos;
        }
        $operator = ($pos + 2) < $end && $code[$pos + 2] === '-' ? 3 : 2;
        $at = $pos + $operator;
        $space = strspn($code, " \t", $at, $end - $at);
        $tag = $at + $space;
        $quote = $tag < $end && ($code[$tag] === '"' || $code[$tag] === "'") ? $code[$tag] : '';
        $nameAt = $tag + strlen($quote);
        $name = $nameAt < $end ? strspn($code, self::NAME . '.-', $nameAt, $end - $nameAt) : 0;
        if ($name === 0 || str_contains(self::DIGITS . '.-', $code[$nameAt])) {
            return $pos;
        }
        $after = $nameAt + $name;
        if ($quote !== '') {
            if ($after >= $end || $code[$after] !== $quote) {
                return $pos;
            }
            $after++;
        }
        $out->write(TokenKind::Operator, substr($code, $pos, $operator));
        if ($space > 0) {
            $out->write(TokenKind::Plain, substr($code, $at, $space));
        }
        $out->write(TokenKind::String, substr($code, $tag, $after - $tag));

        return $after;
    }

    /**
     * One word, or what is left of it, up to whitespace. Quoted parts are strings and
     * variable references are variables; the unquoted text in between is of $bare kind.
     */
    private function word(string $code, int $pos, int $end, Renderer $out, TokenKind $bare): int
    {
        while ($pos < $end) {
            $char = $code[$pos];
            if ($char === '"') {
                $pos = $this->quoted($code, $pos, $end, $out, TokenKind::String);
                continue;
            }

            if ($char === "'") {
                // Single quotes are raw: no variables inside.
                $close = $pos + 1 + strcspn($code, "'", $pos + 1, $end - $pos - 1);
                $run = min($end, $close + 1) - $pos;
                $out->write(TokenKind::String, substr($code, $pos, $run));
                $pos += $run;
                continue;
            }

            if ($char === '$') {
                $run = $this->variableLength($code, $pos, $end);
                $out->write($run !== 0 ? TokenKind::Variable : $bare, substr($code, $pos, max(1, $run)));
                $pos += max(1, $run);
                continue;
            }

            if ($char === '\\') {
                if ($this->continues($code, $pos, $end)) {
                    break;
                }
                // An escaped character, whatever it is, is part of the word.
                $run = min(2, $end - $pos);
                $out->write($bare, substr($code, $pos, $run));
                $pos += $run;
                continue;
            }

            $run = strcspn($code, self::WORD_STOP, $pos, $end - $pos);
            if ($run === 0) {
                break; // whitespace: the word is over.
            }
            $out->write($bare, substr($code, $pos, $run));
            $pos += $run;
        }

        return $pos;
    }

    /** A double-quoted string from its opening quote, with variable references split out. */
    private function quoted(string $code, int $pos, int $end, Renderer $out, TokenKind $kind): int
    {
        $start = $pos;
        $i = $pos + 1;
        while ($i < $end) {
            $i += strcspn($code, "\"\\\$", $i, $end - $i);
            if ($i >= $end) {
                break;
            }

            $char = $code[$i];
            if ($char === '"') {
                $i++;
                break;
            }
            if ($char === '\\') {
                $i = min($end, $i + 2);
                continue;
            }

            $run = $this->variableLength($code, $i, $end);
            if ($run === 0) {
                $i++;
                continue;
            }
            if ($i > $start) {
                $out->write($kind, substr($code, $start, $i - $start));
            }
            $out->write(TokenKind::Variable, substr($code, $i, $run));
            $i += $run;
            $start = $i;
        }

        if ($i > $start) {
            $out->write($kind, substr($code, $start, $i - $start));
        }

        return $i;
    }

    /**
     * Length of the variable reference at the `$` at $pos, or 0 when the dollar stands
     * for itself: `$NAME`, `${NAME}`, `${NAME:-default}`. A brace that is not closed on
     * its line leaves `${NAME` as the reference.
     */
    private function variableLength(string $code, int $pos, int $end): int
    {
        if (($pos + 1) < $end && $code[$pos + 1] === '{') {
            $close = $this->next($code, '}', $pos);
            if ($close < $end && $close < $this->next($code, "\n", $pos)) {
                return $close + 1 - $pos;
            }

            return 2 + strspn($code, self::NAME, $pos + 2, $end - $pos - 2);
        }

        $name = strspn($code, self::NAME, $pos + 1, $end - $pos - 1);

        return $name !== 0 ? 1 + $name : 0;
    }

    /**
     * Where $byte next occurs at or after $from, or the length of the input when it
     * does not. The answer is kept, so a run of openers searches each stretch once.
     */
    private function next(string $code, string $byte, int $from): int
    {
        [$since, $at] = $this->next[$byte] ?? [1, 0];
        if ($from < $since || $from > $at) {
            $found = strpos($code, $byte, $from);
            $at = $found === false ? strlen($code) : $found;
            $this->next[$byte] = [$from, $at];
        }

        return $at;
    }
}
