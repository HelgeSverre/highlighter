<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\LatexLexer;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run the LaTeX lexer writes for $code, plain ones included, as [kind, text].
 *
 * @return list<array{TokenKind, string}>
 */
function latex_runs(string $code): array
{
    $collector = new class implements Renderer {
        /** @var list<array{TokenKind, string}> */
        public array $runs = [];

        public function open(): void {}

        public function write(TokenKind $kind, string $text): void
        {
            $this->runs[] = [$kind, $text];
        }

        public function flush(): string
        {
            return '';
        }
    };
    new LatexLexer()->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ". */
function latex_tokens(string $code): string
{
    $out = [];
    foreach (latex_runs($code) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

test('latex tokenizes', function (string $code, string $expected) {
    expect(latex_tokens($code))->toBe($expected);
})->with([
    'an href url is literal, a percent in it is no comment' => [
        '\\href{https://x.org/a%20b}{link}',
        'keyword:\href | punctuation:{ | string:https://x.org/a%20b | punctuation:} | punctuation:{ | punctuation:}',
    ],
    'a url keeps its tilde and hash' => [
        '\\url{https://example.com/~user#top}',
        'keyword:\url | punctuation:{ | string:https://example.com/~user#top | punctuation:}',
    ],
    'a path with a percent' => [
        '\\path{a%b}',
        'keyword:\path | punctuation:{ | string:a%b | punctuation:}',
    ],
    'an unclosed url argument falls back to normal lexing' => [
        "\\url{a%b\nc}",
        'keyword:\url | punctuation:{ | comment:%b | punctuation:}',
    ],
    'commands are keywords, starred ones keep the star' => [
        '\section*{Intro} \textbf{x}',
        'keyword:\section* | punctuation:{ | punctuation:} | keyword:\textbf | punctuation:{ | punctuation:}',
    ],
    'a command name stops at a digit or punctuation' => [
        '\foo1 \bar.',
        'keyword:\foo | keyword:\bar',
    ],
    'control symbols are escapes' => [
        '\\\\ \% \{ \} \$ \& \_ \# \, \  \é',
        'string-escape:\\\\ | string-escape:\% | string-escape:\{ | string-escape:\} | string-escape:\$ | string-escape:\& | string-escape:\_ | string-escape:\# | string-escape:\, | string-escape:\  | string-escape:\é',
    ],
    'a lone backslash at a line end or the end of input is plain' => [
        "a \\\nb \\",
        '',
    ],
    'a comment runs to the end of the line and an escaped percent does not start one' => [
        "100\\% sure % why\nnext",
        'string-escape:\% | comment:% why',
    ],
    'begin and end mark the environment name as a type' => [
        '\begin{itemize*} \item x \end{itemize*}',
        'keyword:\begin | punctuation:{ | type:itemize* | punctuation:} | keyword:\item | keyword:\end | punctuation:{ | type:itemize* | punctuation:}',
    ],
    'begin without a well formed name is just a keyword' => [
        '\begin \begin{} \begin{a b} \end{x',
        'keyword:\begin | keyword:\begin | punctuation:{ | punctuation:} | keyword:\begin | punctuation:{ | punctuation:} | keyword:\end | punctuation:{',
    ],
    'braces, brackets, ampersands and tildes' => [
        'a & b~c [d] {e}',
        'operator:& | operator:~ | punctuation:[ | punctuation:] | punctuation:{ | punctuation:}',
    ],
    'macro parameters are variables, a lone hash is not' => [
        '#1 ##2 #x # #',
        'variable:#1 | variable:##2',
    ],
    'inline math marks its content and leaves text outside alone' => [
        'in $x_1 + 2.5\alpha$ out',
        'punctuation:$ | string:x | operator:_ | number:1 | string:+ | number:2.5 | keyword:\alpha | punctuation:$',
    ],
    'display math with double dollars' => [
        '$$a^2$$ text',
        'punctuation:$$ | string:a | operator:^ | number:2 | punctuation:$$',
    ],
    'a lone dollar inside double-dollar math does not close it' => [
        '$$a $ b$$ c',
        'punctuation:$$ | string:a | punctuation:$ | string:b | punctuation:$$',
    ],
    'parenthesis and bracket math' => [
        '\(a\) \[b\]',
        'punctuation:\( | string:a | punctuation:\) | punctuation:\[ | string:b | punctuation:\]',
    ],
    'closing parenthesis and bracket outside their math are escapes' => [
        '\) \] \[a\)',
        'string-escape:\) | string-escape:\] | punctuation:\[ | string:a | string-escape:\)',
    ],
    'an escaped dollar does not open math' => [
        'costs \$5 and \$6',
        'string-escape:\$ | string-escape:\$',
    ],
    'math environments mark their body, other environments do not' => [
        '\begin{equation*}a=1\end{equation*} b=2',
        'keyword:\begin | punctuation:{ | type:equation* | punctuation:} | string:a= | number:1 | keyword:\end | punctuation:{ | type:equation* | punctuation:}',
    ],
    'a nested environment inside math keeps the math mode' => [
        '\begin{align}\begin{cases}x\end{cases} y\end{align} z',
        'keyword:\begin | punctuation:{ | type:align | punctuation:} | keyword:\begin | punctuation:{ | type:cases | punctuation:} | string:x | keyword:\end | punctuation:{ | type:cases | punctuation:} | string:y | keyword:\end | punctuation:{ | type:align | punctuation:}',
    ],
    'text in math drops back to text' => [
        '$x \text{if } y$',
        'punctuation:$ | string:x | keyword:\text | punctuation:{ | punctuation:} | string:y | punctuation:$',
    ],
    'braces inside a text argument in math are balanced' => [
        '$\text{a {b} c} d$',
        'punctuation:$ | keyword:\text | punctuation:{ | punctuation:{ | punctuation:} | punctuation:} | string:d | punctuation:$',
    ],
    'text commands outside math are ordinary commands' => [
        '\text{if $a$}',
        'keyword:\text | punctuation:{ | punctuation:$ | string:a | punctuation:$ | punctuation:}',
    ],
    'math inside a text argument in math is math again' => [
        '$\text{if $x > 0$} y$ z',
        'punctuation:$ | keyword:\text | punctuation:{ | punctuation:$ | string:x | string:> | number:0 | punctuation:$ | punctuation:} | string:y | punctuation:$',
    ],
    'a blank line ends an unclosed text argument and the math around it' => [
        "\$\\text{a\$ then \$x\$\n\nb \$y\$ \\(z\\) \\[w\\]",
        'punctuation:$ | keyword:\text | punctuation:{ | punctuation:$ | string:then | punctuation:$ | punctuation:$ | punctuation:$ | string:y | punctuation:$ | punctuation:\( | string:z | punctuation:\) | punctuation:\[ | string:w | punctuation:\]',
    ],
    'the end of a math environment closes an unclosed text argument in it' => [
        '\begin{equation}\text{a\end{equation} $x$',
        'keyword:\begin | punctuation:{ | type:equation | punctuation:} | keyword:\text | punctuation:{ | keyword:\end | punctuation:{ | type:equation | punctuation:} | punctuation:$ | string:x | punctuation:$',
    ],
    'a closing parenthesis closes an unclosed text argument in its math' => [
        '\(\text{a\) b $c$',
        'punctuation:\( | keyword:\text | punctuation:{ | punctuation:\) | punctuation:$ | string:c | punctuation:$',
    ],
    'a closing bracket closes an unclosed text argument in its math' => [
        '\[\text{a\] b $c$',
        'punctuation:\[ | keyword:\text | punctuation:{ | punctuation:\] | punctuation:$ | string:c | punctuation:$',
    ],
    'a blank line in a text argument in a math environment returns to the environment' => [
        "\\begin{align}\\text{a\n\nb} c\\end{align} \$d\$",
        'keyword:\begin | punctuation:{ | type:align | punctuation:} | keyword:\text | punctuation:{ | string:b | punctuation:} | string:c | keyword:\end | punctuation:{ | type:align | punctuation:} | punctuation:$ | string:d | punctuation:$',
    ],
    'double dollars in a text argument are two single dollars' => [
        '\[\text{a $$ b} c\]',
        'punctuation:\[ | keyword:\text | punctuation:{ | punctuation:$ | punctuation:$ | punctuation:} | string:c | punctuation:\]',
    ],
    'a blank line ends unclosed inline math' => [
        "\$a\n\nplain text",
        'punctuation:$ | string:a',
    ],
    'a single line break does not end math' => [
        "\$a\nb\$",
        'punctuation:$ | string:a | string:b | punctuation:$',
    ],
    'a blank line does not end a math environment' => [
        "\\begin{equation}a\n\nb\\end{equation}",
        'keyword:\begin | punctuation:{ | type:equation | punctuation:} | string:a | string:b | keyword:\end | punctuation:{ | type:equation | punctuation:}',
    ],
    'a comment inside math is a comment' => [
        '$a % c' . "\n" . 'b$',
        'punctuation:$ | string:a | comment:% c | string:b | punctuation:$',
    ],
    'verbatim bodies are raw strings and the end line is ordinary' => [
        '\begin{verbatim}\x $ % {' . "\n" . '\end{verbatim} \y',
        'keyword:\begin | punctuation:{ | type:verbatim | punctuation:} | string:\x $ % {' . "\n" . ' | keyword:\end | punctuation:{ | type:verbatim | punctuation:} | keyword:\y',
    ],
    'lstlisting options stay out of the raw string' => [
        '\begin{lstlisting}[language=C]int x;\end{lstlisting}',
        'keyword:\begin | punctuation:{ | type:lstlisting | punctuation:} | punctuation:[ | punctuation:] | string:int x; | keyword:\end | punctuation:{ | type:lstlisting | punctuation:}',
    ],
    'minted takes a language in braces' => [
        '\begin{minted}{php}echo 1;\end{minted}',
        'keyword:\begin | punctuation:{ | type:minted | punctuation:} | punctuation:{ | punctuation:} | string:echo 1; | keyword:\end | punctuation:{ | type:minted | punctuation:}',
    ],
    'an unterminated verbatim runs to the end of the input' => [
        '\begin{verbatim}a $ b',
        'keyword:\begin | punctuation:{ | type:verbatim | punctuation:} | string:a $ b',
    ],
    'a verbatim end of another name does not close it' => [
        '\begin{verbatim}a\end{verbatim*}b\end{verbatim}',
        'keyword:\begin | punctuation:{ | type:verbatim | punctuation:} | string:a\end{verbatim*}b | keyword:\end | punctuation:{ | type:verbatim | punctuation:}',
    ],
    'a comment environment body is a comment' => [
        '\begin{comment}note \foo\end{comment}',
        'keyword:\begin | punctuation:{ | type:comment | punctuation:} | comment:note \foo | keyword:\end | punctuation:{ | type:comment | punctuation:}',
    ],
    'verbatim inside math is not raw' => [
        '$\begin{verbatim}x$',
        'punctuation:$ | keyword:\begin | punctuation:{ | type:verbatim | punctuation:} | string:x | punctuation:$',
    ],
    'verb takes any delimiter' => [
        '\verb|a b| \verb*+c+ \verb!%!',
        'keyword:\verb | string:|a b| | keyword:\verb* | string:+c+ | keyword:\verb | string:!%!',
    ],
    'verb without a closing delimiter on its line is just a keyword' => [
        "\\verb|abc\nd| \\verb \\verbx",
        'keyword:\verb | keyword:\verb | keyword:\verbx',
    ],
    'lstinline works like verb' => [
        '\lstinline|x = 1|',
        'keyword:\lstinline | string:|x = 1|',
    ],
    'reference keys are constants' => [
        '\label{eq:a} \ref{fig:b} \eqref{eq:a}',
        'keyword:\label | punctuation:{ | constant:eq:a | punctuation:} | keyword:\ref | punctuation:{ | constant:fig:b | punctuation:} | keyword:\eqref | punctuation:{ | constant:eq:a | punctuation:}',
    ],
    'citations split keys at commas and take a note' => [
        '\cite[p.~3]{a1, b2 ,c3}',
        'keyword:\cite | punctuation:[ | punctuation:] | punctuation:{ | constant:a1 | punctuation:, | constant:b2 | punctuation:, | constant:c3 | punctuation:}',
    ],
    'a reference with no closed braces leaves its argument alone' => [
        '\ref{a \ref{b} \label',
        'keyword:\ref | punctuation:{ | keyword:\ref | punctuation:{ | constant:b | punctuation:} | keyword:\label',
    ],
    'a text command is not a reference' => [
        '\textbf{ref}',
        'keyword:\textbf | punctuation:{ | punctuation:}',
    ],
    'macro definitions' => [
        '\newcommand{\f}[1]{#1}',
        'keyword:\newcommand | punctuation:{ | keyword:\f | punctuation:} | punctuation:[ | punctuation:] | punctuation:{ | variable:#1 | punctuation:}',
    ],
    'non-ASCII text passes through' => [
        'æøå \alpha 日本',
        'keyword:\alpha',
    ],
]);

test('a listing in a known language is read by that language\'s grammar', function (string $code, string $expected) {
    expect(tokens('latex', $code))->toBe($expected);
})->with([
    'a minted body' => [
        "\\begin{minted}{python}\ndef f(x): return 1\n\\end{minted}",
        'keyword:\begin | punctuation:{ | type:minted | punctuation:} | punctuation:{ | punctuation:} | keyword:def | function-definition:f | punctuation:( | parameter:x | punctuation:) | operator:: | keyword:return | number:1 | keyword:\end | punctuation:{ | type:minted | punctuation:}',
    ],
    'a minted body after options' => [
        '\begin{minted}[linenos]{php}echo 1;\end{minted}',
        'keyword:\begin | punctuation:{ | type:minted | punctuation:} | punctuation:[ | punctuation:] | punctuation:{ | punctuation:} | keyword:echo | number:1 | punctuation:; | keyword:\end | punctuation:{ | type:minted | punctuation:}',
    ],
    'a minted body in an unknown language stays raw' => [
        '\begin{minted}{nolang}x = 1\end{minted}',
        'keyword:\begin | punctuation:{ | type:minted | punctuation:} | punctuation:{ | punctuation:} | string:x = 1 | keyword:\end | punctuation:{ | type:minted | punctuation:}',
    ],
    'an lstlisting with a language option, braced or among others' => [
        '\begin{lstlisting}[language=Python, caption=x]import os\end{lstlisting} \begin{lstlisting}[caption=y,language={C}]int x;\end{lstlisting}',
        'keyword:\begin | punctuation:{ | type:lstlisting | punctuation:} | punctuation:[ | punctuation:] | keyword:import | keyword:\end | punctuation:{ | type:lstlisting | punctuation:} | keyword:\begin | punctuation:{ | type:lstlisting | punctuation:} | punctuation:[ | punctuation:] | type:int | punctuation:; | keyword:\end | punctuation:{ | type:lstlisting | punctuation:}',
    ],
    'an lstlisting without a language stays raw' => [
        '\begin{lstlisting}[caption=x]x = 1\end{lstlisting}',
        'keyword:\begin | punctuation:{ | type:lstlisting | punctuation:} | punctuation:[ | punctuation:] | string:x = 1 | keyword:\end | punctuation:{ | type:lstlisting | punctuation:}',
    ],
    'mintinline in braces or between delimiters' => [
        '\mintinline{python}{print("x")} \mintinline[x]{js}|a + 1|',
        'keyword:\mintinline | punctuation:{ | punctuation:} | punctuation:{ | function:print | punctuation:( | string:"x" | punctuation:) | punctuation:} | keyword:\mintinline | punctuation:[ | punctuation:] | punctuation:{ | punctuation:} | punctuation:| | operator:+ | number:1 | punctuation:|',
    ],
    'mintinline in an unknown language is a raw string' => [
        '\mintinline{nolang}{a % b}',
        'keyword:\mintinline | punctuation:{ | punctuation:} | punctuation:{ | string:a % b | punctuation:}',
    ],
    'mintinline with braces in its code, or unclosed on its line, is left to the text' => [
        "\\mintinline{py}{a{b}} \\mintinline{py}|a\n|",
        'keyword:\mintinline | punctuation:{ | punctuation:} | punctuation:{ | punctuation:{ | punctuation:} | punctuation:} | keyword:\mintinline | punctuation:{ | punctuation:}',
    ],
]);

test('listings keep every byte with the registry', function () {
    foreach ([
        '\begin{minted}{python}',
        '\begin{minted}{python}"',
        '\begin{minted}{python}x\end{minted}',
        '\begin{lstlisting}[language=C]/*',
        '\mintinline{py}{',
        '\mintinline{py}|',
        '\mintinline{py}{"}',
        '\mintinline{py}{{}',
        "\\begin{minted}{latex}\\begin{minted}{python}\xff",
    ] as $unit) {
        foreach ([$unit, $unit . "\n", str_repeat($unit, 20), str_repeat($unit . ' x ', 20)] as $input) {
            $runs = runs('latex', $input);

            expect(implode('', array_map(static fn (string $run): string => substr($run, strpos($run, ':') + 1), $runs)))->toBe($input);
            expect(array_filter($runs, static fn (string $run): bool => str_ends_with($run, ':')))->toBe([]);
        }
    }
});

test('every byte is emitted exactly once and no run is empty', function () {
    $sample = (string) file_get_contents(__DIR__ . '/../../../examples/sample.tex');
    $openers = [
        '\\',
        '\\\\',
        '%',
        '$',
        '$$',
        '\\(',
        '\\[',
        '\\)',
        '\\]',
        '{',
        '}',
        '[',
        ']',
        '&',
        '~',
        '#',
        '#1',
        '\\begin{verbatim}',
        '\\begin{equation}',
        '\\begin{lstlisting}[',
        '\\begin{minted}{',
        '\\end{',
        '\\verb|',
        '\\verb',
        '\\label{',
        '\\cite[',
        '\\text{',
        '^',
        '_',
        "\n",
        "\n\n",
        "\r\n",
        '1.',
        '.5',
    ];
    $inputs = [
        '',
        "\n",
        "\xff\xfe",
        "\x00",
        '日本語',
        "\\\xc3\xa9",
        "\\\xc3",
        "\\\xc3\xa9\xa9\xa9",
        '\\begin{verbatim}' . "\xff",
        '$' . "\xff\xfe" . '$',
        $sample,
        substr($sample, 0, 777),
        substr($sample, 311),
    ];
    foreach ($openers as $opener) {
        $inputs[] = $opener;
        $inputs[] = $opener . "\n";
        $inputs[] = str_repeat($opener, 50);
        $inputs[] = str_repeat($opener . ' x ', 50);
    }

    foreach ($inputs as $input) {
        $runs = latex_runs($input);

        expect(implode('', array_column($runs, 1)))->toBe($input);
        expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
    }
});

test('the sample is highlighted without leaving math open', function () {
    $sample = (string) file_get_contents(__DIR__ . '/../../../examples/sample.tex');
    $kinds = array_unique(array_map(static fn (array $run): string => $run[0]->value, latex_runs($sample)));
    sort($kinds);

    expect($kinds)->toBe(['comment', 'constant', 'keyword', 'number', 'operator', 'plain', 'punctuation', 'string', 'string-escape', 'type', 'variable']);
    expect(latex_tokens($sample))->not->toContain('string:\\section');
    expect(latex_tokens($sample))
        ->toContain('keyword:\\url | punctuation:{ | string:https://example.org/~lab/runs%202024.csv | punctuation:}')
        ->toContain('keyword:\\href | punctuation:{ | string:https://en.wikipedia.org/wiki/Damping#Damped_sine_wave | punctuation:}')
        ->toContain('keyword:\\text | punctuation:{ | punctuation:$ | string:t | keyword:\\geq | number:0 | punctuation:$ | punctuation:}');
});

test('adversarial input scales linearly', function (string $unit) {
    $lexer = new LatexLexer(new LanguageRegistry());
    $discard = new class implements Renderer {
        public function open(): void {}

        public function write(TokenKind $kind, string $text): void {}

        public function flush(): string
        {
            return '';
        }
    };

    // Best of three, so a busy machine does not turn into a false alarm.
    $time = static function (string $input) use ($lexer, $discard): float {
        $best = INF;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $start = hrtime(true);
            $lexer->tokenize($input, $discard);
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    };

    // 4x the input: linear work takes ~4x the time, quadratic ~16x.
    $small = $time(str_repeat($unit, (int) (8_192 / strlen($unit))));
    $large = $time(str_repeat($unit, (int) (32_768 / strlen($unit))));

    expect($large)->toBeLessThan(max(1.0, $small * 10), "{$small} ms at 8 KB, {$large} ms at 32 KB");
})->with([
    'backslashes' => ['\\'],
    'verb openers on one line' => ['\\verb|'],
    'verb openers with different delimiters' => ['\\verb|a\\verb!b\\verb+c\\verb?d'],
    'begin openers' => ['\\begin{'],
    'verbatim openers, closed' => ['\\begin{verbatim}\\end{verbatim}'],
    'verbatim openers, unclosed' => ['\\begin{verbatim}'],
    'lstlisting openers with an option bracket' => ['\\begin{lstlisting}[a'],
    'minted openers with a brace' => ['\\begin{minted}{a'],
    'minted bodies in a known language, closed' => ['\\begin{minted}{python}x = "\\end{minted}'],
    'minted bodies in a known language, unclosed' => ['\\begin{minted}{python}'],
    'lstlisting bodies with a language' => ['\\begin{lstlisting}[language=C]/*\\end{lstlisting}'],
    'mintinline openers with a brace' => ['\\mintinline{py}{'],
    'mintinline openers with a delimiter' => ['\\mintinline{py}|'],
    'mintinline code with a brace in it' => ['\\mintinline{py}{{}'],
    'comment environments' => ['\\begin{comment}'],
    'url openers' => ['\\url{a'],
    'href openers' => ['\\href{a'],
    'label openers' => ['\\label{a'],
    'cite openers with a bracket' => ['\\cite[a'],
    'dollars' => ['$'],
    'double dollars' => ['$$'],
    'bracket math openers' => ['\\['],
    'parenthesis math openers' => ['\\('],
    'math environment openers' => ['\\begin{equation}'],
    'text openers in math' => ['$\\text{'],
    'math inside text inside math' => ['$\\text{$'],
    'text arguments left open in a math environment' => ['\\begin{equation}\\text{\\end{equation}'],
    'text arguments left open in parenthesis math' => ['\\(\\text{\\)'],
    'text arguments ended by blank lines' => ["\$\\text{\n\n"],
    'percent signs' => ['%'],
    'braces' => ['{'],
    'hashes' => ['#'],
    'digits in math' => ['$1.'],
]);
