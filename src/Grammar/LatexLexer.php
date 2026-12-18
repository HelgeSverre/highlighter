<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for LaTeX (and plain TeX) source.
 *
 * Text mode and math mode are told apart, because the same bytes mean different things:
 *
 *   - `\name` is a keyword, `\\`, `\%`, `\{` and the other control symbols are escapes,
 *     `%` starts a comment, `{ } [ ]` are punctuation, `&` and `~` are operators,
 *     `#1` and `##` are macro parameters;
 *   - `\begin{env}` and `\end{env}` mark the environment name as a type;
 *   - `verbatim`, `lstlisting`, `minted` and `Verbatim` bodies, and `\verb|…|`, are raw
 *     strings; a `comment` environment body is a comment; given the registry, a `minted`
 *     body, a `\mintinline` and an `lstlisting` with a `language=` option are read by the
 *     grammar of the language they name, when it is a known one;
 *   - `\label`, `\ref`, `\cite` and their relatives colour the keys in their braces as
 *     constants;
 *   - `$…$`, `$$…$$`, `\(…\)`, `\[…\]` and the math environments (`equation`, `align`, …)
 *     are math: the delimiters are punctuation, digits are numbers, `^` and `_` are
 *     operators and the rest is string-coloured. `\text{…}` and friends drop back to text,
 *     and a `$` inside that text opens math again.
 *
 * Modes nest (math, a text argument inside it, math inside that), so the lexer keeps a
 * stack of the modes it left. A closing delimiter or `\end{…}` closes its own math and
 * every text argument and math opened inside it. TeX ends inline math and a `\text`
 * argument at a blank line, so this does too, which keeps a stray dollar or an unclosed
 * brace from colouring the rest of the file.
 *
 * Single pass. Every lookahead is bounded (to a line, to a few dozen bytes, or memoized),
 * and every byte is emitted once.
 */
final class LatexLexer implements Grammar
{
    private const string TEXT_STOP = '\\%{}[]&~#$';

    private const string MATH_STOP = "\\%{}[]&~#\$^_ \t\r\n0123456789";

    private const string LETTERS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ@';

    private const string ENV_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789*@-_:';

    /** How far an optional argument or a reference key may reach before it is given up on. */
    private const int ARG_LIMIT = 120;

    /** Environments whose body is math. */
    private const array MATH_ENVS = [
        'math' => true,
        'displaymath' => true,
        'equation' => true,
        'equation*' => true,
        'align' => true,
        'align*' => true,
        'alignat' => true,
        'alignat*' => true,
        'flalign' => true,
        'flalign*' => true,
        'gather' => true,
        'gather*' => true,
        'multline' => true,
        'multline*' => true,
        'eqnarray' => true,
        'eqnarray*' => true,
    ];

    /** Environments whose body is taken literally. */
    private const array RAW_ENVS = [
        'verbatim' => true,
        'verbatim*' => true,
        'Verbatim' => true,
        'Verbatim*' => true,
        'lstlisting' => true,
        'minted' => true,
        'comment' => true,
    ];

    /** Raw environments that take options before the body. */
    private const array RAW_WITH_ARGS = [
        'Verbatim' => true,
        'Verbatim*' => true,
        'lstlisting' => true,
        'minted' => true,
    ];

    /** Commands whose braces hold keys, not text. */
    private const array REFERENCES = [
        'label' => true,
        'ref' => true,
        'eqref' => true,
        'pageref' => true,
        'autoref' => true,
        'cref' => true,
        'Cref' => true,
        'vref' => true,
        'nameref' => true,
        'subref' => true,
        'cite' => true,
        'citep' => true,
        'citet' => true,
        'citeauthor' => true,
        'citeyear' => true,
        'nocite' => true,
        'parencite' => true,
        'textcite' => true,
        'footcite' => true,
    ];

    /** Commands whose first braced argument is read verbatim, so `%`, `~` and `#` in it are literal. */
    private const array VERBATIM_ARGUMENT = [
        'url' => true,
        'href' => true,
        'path' => true,
    ];

    /** Commands that switch their braced argument back to text inside math. */
    private const array TEXT_IN_MATH = [
        'text' => true,
        'textrm' => true,
        'textit' => true,
        'textbf' => true,
        'textnormal' => true,
        'mbox' => true,
        'intertext' => true,
        'shortintertext' => true,
    ];

    /** '' for text, else '$', '$$', '\(', '\[' or the name of a math environment. */
    private string $mode = '';

    /** Brace depth of the `\text{…}` argument being read in text mode, 0 outside one. */
    private int $text = 0;

    /** @var list<array{string, int}> the modes left for a nested one, innermost last */
    private array $frames = [];

    /** @var array<string, int> how many frames on the stack hold each math mode */
    private array $suspended = [];

    public function __construct(
        private readonly ?LanguageRegistry $languages = null,
    ) {}

    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;

        $this->mode = '';
        $this->text = 0;
        $this->frames = [];
        $this->suspended = [];
        $noClose = []; // delimiter byte => end of the line known to hold no further one

        while ($pos < $len) {
            $math = $this->mode !== '';
            // In a text argument a line break may start the blank line that ends it.
            $stop = match (true) {
                $math => self::MATH_STOP,
                $this->text > 0 => self::TEXT_STOP . "\n",
                default => self::TEXT_STOP,
            };
            $run = strcspn($code, $stop, $pos);
            if ($run > 0) {
                $out->write($math ? TokenKind::String : TokenKind::Plain, substr($code, $pos, $run));
                $pos += $run;
                continue;
            }

            $c = $code[$pos];

            if ($math) {
                if ($c >= '0' && $c <= '9') {
                    $run = strspn($code, '0123456789', $pos);
                    $dot = $pos + $run;
                    if (($code[$dot] ?? '') === '.' && ctype_digit($code[$dot + 1] ?? '')) {
                        $run += 1 + strspn($code, '0123456789', $dot + 1);
                    }
                    $out->write(TokenKind::Number, substr($code, $pos, $run));
                    $pos += $run;
                    continue;
                }

                if ($c === ' ' || $c === "\t" || $c === "\r" || $c === "\n") {
                    $pos = $this->space($code, $pos, $out);
                    continue;
                }

                if ($c === '^' || $c === '_') {
                    $out->write(TokenKind::Operator, $c);
                    $pos++;
                    continue;
                }
            }

            if ($c === "\n") {
                $pos = $this->space($code, $pos, $out);
                continue;
            }

            switch ($c) {
                case '%':
                    $run = strcspn($code, "\r\n", $pos);
                    CommentScan::write($out, substr($code, $pos, $run));
                    $pos += $run;
                    break;
                case '{':
                    $out->write(TokenKind::Punctuation, '{');
                    if ($this->text > 0) {
                        $this->text++;
                    }
                    $pos++;
                    break;
                case '}':
                    $out->write(TokenKind::Punctuation, '}');
                    if ($this->text > 0 && --$this->text === 0) {
                        $this->leave();
                    }
                    $pos++;
                    break;
                case '[':
                case ']':
                    $out->write(TokenKind::Punctuation, $c);
                    $pos++;
                    break;
                case '&':
                case '~':
                    $out->write(TokenKind::Operator, $c);
                    $pos++;
                    break;
                case '#':
                    $run = 1;
                    if (($code[$pos + 1] ?? '') === '#') {
                        $run = ctype_digit($code[$pos + 2] ?? '') ? 3 : 2;
                    } elseif (ctype_digit($code[$pos + 1] ?? '')) {
                        $run = 2;
                    }
                    $out->write($run > 1 ? TokenKind::Variable : TokenKind::Plain, substr($code, $pos, $run));
                    $pos += $run;
                    break;
                case '$':
                    $pos = $this->dollar($code, $pos, $out);
                    break;
                default:
                    $pos = $this->command($code, $pos, $out, $noClose);
            }
        }
    }

    /** Suspends the current mode for a nested one: math, or with $text 1 a text argument. */
    private function enter(string $mode, int $text = 0): void
    {
        $this->frames[] = [$this->mode, $this->text];
        $this->suspended[$this->mode] = ($this->suspended[$this->mode] ?? 0) + 1;
        $this->mode = $mode;
        $this->text = $text;
    }

    /** Returns to the mode the current one was entered from. */
    private function leave(): void
    {
        $frame = array_pop($this->frames);
        if ($frame === null) {
            $this->mode = '';
            $this->text = 0;

            return;
        }

        [$this->mode, $this->text] = $frame;
        $this->suspended[$this->mode]--;
    }

    /** Closes math mode $mode, with everything opened inside it, if it is open at all. */
    private function close(string $mode): bool
    {
        if ($this->mode !== $mode && ($this->suspended[$mode] ?? 0) === 0) {
            return false;
        }

        while ($this->mode !== $mode) {
            $this->leave();
        }
        $this->leave();

        return true;
    }

    /** Blanks; a blank line among them ends inline math and text arguments, as in TeX. */
    private function space(string $code, int $pos, Renderer $out): int
    {
        $run = strspn($code, " \t\r\n", $pos);
        $space = substr($code, $pos, $run);
        $out->write(TokenKind::Plain, $space);

        if (substr_count($space, "\n") > 1) {
            while ($this->text > 0 || $this->mode === '$' || $this->mode === '$$' || $this->mode === '\\(' || $this->mode === '\\[') {
                $this->leave();
            }
        }

        return $pos + $run;
    }

    private function dollar(string $code, int $pos, Renderer $out): int
    {
        // Inside a text argument `$$` is an empty formula, not display math.
        $double = ($code[$pos + 1] ?? '') === '$' && $this->text === 0;

        if ($this->mode === '') {
            $this->enter($double ? '$$' : '$');
            $out->write(TokenKind::Punctuation, $double ? '$$' : '$');

            return $pos + ($double ? 2 : 1);
        }

        if ($this->mode === '$' || $this->mode === '$$' && $double) {
            $out->write(TokenKind::Punctuation, $this->mode);
            $pos += strlen($this->mode);
            $this->leave();

            return $pos;
        }

        $out->write(TokenKind::Punctuation, '$');

        return $pos + 1;
    }

    /**
     * @param array<string, int> $noClose
     */
    private function command(
        string $code,
        int $pos,
        Renderer $out,
        array &$noClose,
    ): int {
        $next = $code[$pos + 1] ?? '';

        if ($next === '' || $next === "\n" || $next === "\r") {
            $out->write(TokenKind::Plain, '\\');

            return $pos + 1;
        }

        if (! str_contains(self::LETTERS, $next)) {
            return $this->controlSymbol($code, $pos, $out);
        }

        $nameLen = strspn($code, self::LETTERS, $pos + 1);
        $name = substr($code, $pos + 1, $nameLen);
        $end = $pos + 1 + $nameLen;
        if (($code[$end] ?? '') === '*') {
            $end++;
        }
        $out->write(TokenKind::Keyword, substr($code, $pos, $end - $pos));

        if ($name === 'begin' || $name === 'end') {
            return $this->environment($code, $end, $out, $name === 'begin');
        }

        if ($name === 'verb' || $name === 'lstinline') {
            return $this->verb($code, $end, $out, $noClose);
        }

        if ($name === 'mintinline') {
            return $this->mintinline($code, $end, $out, $noClose);
        }

        if (self::VERBATIM_ARGUMENT[$name] ?? false) {
            return $this->verbatimArgument($code, $end, $out);
        }

        if (self::REFERENCES[$name] ?? false) {
            return $this->reference($code, $end, $out);
        }
        if ($this->mode !== '' && (self::TEXT_IN_MATH[$name] ?? false) && ($code[$end] ?? '') === '{') {
            $out->write(TokenKind::Punctuation, '{');
            $this->enter('', 1);

            return $end + 1;
        }

        return $end;
    }

    private function controlSymbol(string $code, int $pos, Renderer $out): int
    {
        $symbol = $code[$pos + 1];

        if ($this->mode === '' && ($symbol === '(' || $symbol === '[')) {
            $this->enter('\\' . $symbol);
            $out->write(TokenKind::Punctuation, '\\' . $symbol);

            return $pos + 2;
        }

        if (($symbol === ')' || $symbol === ']') && $this->close($symbol === ')' ? '\\(' : '\\[')) {
            $out->write(TokenKind::Punctuation, '\\' . $symbol);

            return $pos + 2;
        }

        $width = 2;
        if (ord($symbol) >= 0xC0) {
            while ((ord($code[$pos + $width] ?? 'a') & 0xC0) === 0x80) {
                $width++;
            }
        }
        $out->write(TokenKind::StringEscape, substr($code, $pos, $width));

        return $pos + $width;
    }

    /** Called with $pos just after `\begin` or `\end`. */
    private function environment(string $code, int $pos, Renderer $out, bool $begin): int
    {
        if (($code[$pos] ?? '') !== '{') {
            return $pos;
        }

        $nameLen = strspn($code, self::ENV_CHARS, $pos + 1);
        if ($nameLen === 0 || ($code[$pos + 1 + $nameLen] ?? '') !== '}') {
            return $pos;
        }

        $name = substr($code, $pos + 1, $nameLen);
        $out->write(TokenKind::Punctuation, '{');
        $out->write(TokenKind::Type, $name);
        $out->write(TokenKind::Punctuation, '}');
        $pos += $nameLen + 2;

        if (! $begin) {
            if (self::MATH_ENVS[$name] ?? false) {
                $this->close($name);
            }

            return $pos;
        }

        if ($this->mode !== '') {
            return $pos;
        }

        if (self::MATH_ENVS[$name] ?? false) {
            $this->enter($name);

            return $pos;
        }

        if (! (self::RAW_ENVS[$name] ?? false)) {
            return $pos;
        }

        $language = null;
        if (self::RAW_WITH_ARGS[$name] ?? false) {
            $pos = $this->rawArguments($code, $pos, $out, $name === 'minted', $language);
        }

        $stop = strpos($code, '\\end{' . $name . '}', $pos);
        $stop = $stop === false ? strlen($code) : $stop;
        $grammar = $language === null ? null : EmbeddedCode::grammar($this->languages, $language);
        if ($grammar !== null) {
            EmbeddedCode::write($grammar, $code, $pos, $stop, $out);
        } elseif ($stop > $pos) {
            if ($name === 'comment') {
                CommentScan::write($out, substr($code, $pos, $stop - $pos));
            } else {
                $out->write(TokenKind::String, substr($code, $pos, $stop - $pos));
            }
        }

        return $stop;
    }

    /**
     * The `[options]` and, for minted, the `{language}` between `\begin{…}` and the body.
     * $language is set to the language the arguments name: minted's braces, or the
     * `language=` option of an lstlisting.
     */
    private function rawArguments(string $code, int $pos, Renderer $out, bool $braces, ?string &$language): int
    {
        for ($i = 0; $i < 2; $i++) {
            $open = $code[$pos] ?? '';
            if ($open !== '[' && ! ($braces && $open === '{')) {
                break;
            }

            $close = $open === '[' ? ']' : '}';
            $inner = strcspn($code, $close . "\n", $pos + 1, self::ARG_LIMIT);
            if (($code[$pos + 1 + $inner] ?? '') !== $close) {
                break;
            }

            $argument = substr($code, $pos + 1, $inner);
            if ($open === '{') {
                $language = trim($argument);
            } elseif (! $braces && preg_match('/(?:^|,)\s*language\s*=\s*\{?\s*([^,{}\s]+)/', $argument, $match) === 1) {
                $language = $match[1];
            }
            $out->write(TokenKind::Punctuation, $open);
            if ($inner > 0) {
                $out->write(TokenKind::Plain, $argument);
            }
            $out->write(TokenKind::Punctuation, $close);
            $pos += $inner + 2;
            // The language is the last argument: a brace after it is the code of a `\mintinline`.
            if ($open === '{') {
                break;
            }
        }

        return $pos;
    }

    /**
     * `\mintinline[options]{language}{code}`, or with the code between two of another
     * byte as in `\verb`: the code on one line, read by the language's grammar when it is
     * a known one and as a raw string otherwise. A closing byte missing from the rest of
     * the line is remembered as in verb().
     *
     * @param array<string, int> $noClose
     */
    private function mintinline(string $code, int $pos, Renderer $out, array &$noClose): int
    {
        $language = null;
        $pos = $this->rawArguments($code, $pos, $out, true, $language);
        $open = $code[$pos] ?? '';
        if ($language === null || $open === '' || $open === ' ' || $open === "\t" || $open === "\r" || $open === "\n" || str_contains(self::LETTERS, $open)) {
            return $pos;
        }

        $close = $open === '{' ? '}' : $open;
        if (($noClose[$close] ?? -1) > $pos) {
            return $pos;
        }
        $inner = strcspn($code, $close . "\n", $pos + 1);
        if (($code[$pos + 1 + $inner] ?? '') !== $close) {
            $noClose[$close] = $pos + 1 + $inner;

            return $pos;
        }
        // Braces in braced code would need counting; leave such code to the text scan.
        if ($open === '{' && strcspn($code, '{', $pos + 1, $inner) < $inner) {
            return $pos;
        }

        $from = $pos + 1;
        $to = $from + $inner;
        $grammar = EmbeddedCode::grammar($this->languages, $language);
        $out->write(TokenKind::Punctuation, $open);
        if ($grammar !== null) {
            EmbeddedCode::write($grammar, $code, $from, $to, $out);
        } elseif ($inner > 0) {
            $out->write(TokenKind::String, substr($code, $from, $inner));
        }
        $out->write(TokenKind::Punctuation, $close);

        return $to + 1;
    }

    /**
     * `\verb|text|`: the delimiter is the first byte after the command and the text may
     * not span lines. A delimiter that is missing from the rest of the line is remembered,
     * so a line full of unclosed `\verb`s is not rescanned for each of them.
     *
     * @param array<string, int> $noClose
     */
    private function verb(string $code, int $pos, Renderer $out, array &$noClose): int
    {
        $delimiter = $code[$pos] ?? '';
        if ($delimiter === '' || $delimiter === ' ' || $delimiter === "\t" || $delimiter === "\r" || $delimiter === "\n" || str_contains(self::LETTERS, $delimiter)) {
            return $pos;
        }

        if (($noClose[$delimiter] ?? -1) > $pos) {
            return $pos;
        }

        $inner = strcspn($code, $delimiter . "\n", $pos + 1);
        if (($code[$pos + 1 + $inner] ?? '') !== $delimiter) {
            $noClose[$delimiter] = $pos + 1 + $inner;

            return $pos;
        }

        $out->write(TokenKind::String, substr($code, $pos, $inner + 2));

        return $pos + $inner + 2;
    }

    /** `{https://…}` after \url, \href and \path, bounded to the line like reference(). */
    private function verbatimArgument(string $code, int $pos, Renderer $out): int
    {
        if (($code[$pos] ?? '') !== '{') {
            return $pos;
        }

        $inner = strcspn($code, "{}\n\r", $pos + 1, self::ARG_LIMIT);
        if (($code[$pos + 1 + $inner] ?? '') !== '}') {
            return $pos;
        }

        $out->write(TokenKind::Punctuation, '{');
        if ($inner > 0) {
            $out->write(TokenKind::String, substr($code, $pos + 1, $inner));
        }
        $out->write(TokenKind::Punctuation, '}');

        return $pos + $inner + 2;
    }

    /** `[note]{key, key}` after \cite, \ref, \label and the like. */
    private function reference(string $code, int $pos, Renderer $out): int
    {
        for ($i = 0; $i < 2 && ($code[$pos] ?? '') === '['; $i++) {
            $inner = strcspn($code, "]{}\n\\%", $pos + 1, self::ARG_LIMIT);
            if (($code[$pos + 1 + $inner] ?? '') !== ']') {
                return $pos;
            }

            $out->write(TokenKind::Punctuation, '[');
            if ($inner > 0) {
                $out->write(TokenKind::Plain, substr($code, $pos + 1, $inner));
            }
            $out->write(TokenKind::Punctuation, ']');
            $pos += $inner + 2;
        }

        if (($code[$pos] ?? '') !== '{') {
            return $pos;
        }

        $inner = strcspn($code, "{}\n\\%", $pos + 1, self::ARG_LIMIT);
        if (($code[$pos + 1 + $inner] ?? '') !== '}') {
            return $pos;
        }

        $out->write(TokenKind::Punctuation, '{');
        $keys = substr($code, $pos + 1, $inner);
        $at = 0;
        while ($at < $inner) {
            $piece = strcspn($keys, ',', $at);
            $this->key(substr($keys, $at, $piece), $out);
            $at += $piece;
            if ($at < $inner) {
                $out->write(TokenKind::Punctuation, ',');
                $at++;
            }
        }
        $out->write(TokenKind::Punctuation, '}');

        return $pos + $inner + 2;
    }

    /** A key without the blanks around it, which stay plain. */
    private function key(string $piece, Renderer $out): void
    {
        $key = trim($piece, " \t\r");
        if ($key === '') {
            if ($piece !== '') {
                $out->write(TokenKind::Plain, $piece);
            }

            return;
        }

        $lead = strlen($piece) - strlen(ltrim($piece, " \t\r"));
        $trail = strlen($piece) - $lead - strlen($key);
        if ($lead > 0) {
            $out->write(TokenKind::Plain, substr($piece, 0, $lead));
        }
        $out->write(TokenKind::Constant, $key);
        if ($trail > 0) {
            $out->write(TokenKind::Plain, substr($piece, -$trail));
        }
    }
}
