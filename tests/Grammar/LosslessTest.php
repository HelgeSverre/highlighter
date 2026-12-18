<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\AnsiRenderer;
use HelgeSverre\Highlighter\Renderer\ColorDepth;
use HelgeSverre\Highlighter\Support\Source;
use HelgeSverre\Highlighter\Token;

/*
 * The invariant every grammar must hold for every input: each byte is emitted
 * exactly once, in order, with no warnings and in bounded time. These properties
 * caught lost characters, duplicated escapes and infinite loops that per-token
 * assertions passed straight over.
 */

/** Inputs chosen to sit on the edges of every lexer, fed to every language. */
function hostile_inputs(): array
{
    return [
        '',
        ' ',
        "\n\n",
        'x',
        "日本語 café \xFF\xFE",
        "a\fb\vc\x00d\xA0e",
        '\\',
        '"',
        "'",
        '`',
        '"abc\\',
        "'\\",
        '/',
        '//',
        '/*',
        '/**',
        '(*',
        '(*)',
        '<',
        '<a',
        '</',
        '<!',
        '<!--',
        '<?',
        '&',
        '&amp',
        '[',
        '[a](',
        '](',
        '```',
        "```x\n",
        '~~~',
        '#',
        '$"',
        '$"""',
        '@"',
        '[<',
        "'a",
        "'\\''",
        '{"a":"\\u00e9\\',
        "[1,\f2]",
        '0',
        'x = 0',
        '1e',
        '1.',
        '0x',
        '-',
        '.5',
        '-.',
        '8px',
        '#fff',
        'a_b_c *x* **y',
        '\\*a\\*',
        '<script>a<b',
        '<style>',
        "x = 'open\nnext",
        '`multi' . "\n" . 'line',
        '/re/g.test(x)',
        'a =>/* c',
        'url(img/*.png)',
        '<?php $a = "x {$b[0]} ${c}"; <<<EOT' . "\nx\nEOT;",
        '<?xml?>',
        '(define (f',
        "'(a `(b ,(c ,@(d",
        'f"${f"${x}"}" #\\',
        '#',
        '#"',
        '#\\',
        ':',
        '#u8(',
        '%&',
        // yaml
        "k: \"open \\",
        "'it''s\n''",
        'a: |',
        'a: >-  # c',
        "k: |\n\t\n  \n",
        "--- |\ntext\n...",
        "[{a: [\n---\n] } ,",
        '!<unclosed , x',
        "? \n: \n- \n-",
        "\"\\x4\" \"\\u12\" \"\\\xC3\xA9\" \"\\\n\"",
        "a:\t|\n\tx\n%\n:\n\xFF: \xFE#\x00",
        // blade
        '{{',
        '{{--',
        '{!! $a',
        '{{{ $a }}',
        '@',
        '@@',
        '@{{',
        '@if(',
        "@if('",
        '@if (("\\',
        '@php $a = "',
        '@verbatim {{ a }}',
        '<?= $a',
        "<a b=\"{{ \$x\x1A }}\x1A\">\x1A@csrf",
        '<script>@json($a',
        "{{ \xFF }}@\xFF(\xFF",
        '{{ ?> }}@if(<?php)',
        // twig
        '{%',
        '{#',
        '{%~ %',
        '{{ "#{"#{',
        '{{ { }}',
        '{{ a|',
        '{{ 1e+',
        '{% verbatim %}{% endverbatim',
        '{% raw %}{%- endraw',
        "{{ \xFF\\ }}",
        '{{ ' . str_repeat('"#{', 60),
        // rust, python, sql, sema additions
        "'a 'b' '\\",
        'r#"open"',
        'r###',
        "x!('",
        '"""doc',
        "'it\\'s -- /*",
        '#| a #| b |#',
        '(let-values (((a',
        '<T,',
        '<T extends',
        // shell
        "echo \"\$(ls \"\${x",
        "cat <<EOF\nbody \$x \\",
        "cat <<''\nx\n\ny",
        "cat <<-'E' <<\"A\" <<\\X\n\tE\nA",
        "x=\$((1+2)\n)) } ]] fi esac ;;& done",
        'case x in a) ;; (b',
        "\$'\\x4\\u00\\",
        "echo \\\xC3\xA9 \"\\\xE2\x82\" \${#",
        'a=(1 2 >&- 2>&1 <<<',
        "<<'\n<<\"\n<<\n\${a[\$((`",
        str_repeat('(', 300) . str_repeat('"', 301),
        str_repeat("```md\n", 200),
        str_repeat('&', 500),
        str_repeat('[', 500),
        str_repeat('<', 500),
        str_repeat('*_', 300),
    ];
}

test('every language is lossless on every sample and hostile input', function () {
    set_error_handler(static fn (int $no, string $message, string $file, int $line) => throw new ErrorException($message, 0, $no, $file, $line));

    try {
        $highlighter = new Highlighter();
        $inputs = [...array_values(samples()), ...hostile_inputs()];
        // Every prefix of a mixed document: each construct cut off at every byte.
        $mixed = "<?php /** d */ \$a = \"x \$b\"; // c\n<p class='a' b=c>&amp; 1 < 2</p><script>`t`</script>\n# H\n```json\n{\"k\": [1.5e3, \"\\u00e9\\n\"]}\n```\n(* n (* m *) *) 'a' \$\"\"\"s\"\"\" @\"v\" [<A>] *e* [l](u)";
        for ($length = 1; $length <= strlen($mixed); $length++) {
            $inputs[] = substr($mixed, 0, $length);
        }

        $checked = 0;
        foreach ($highlighter->languages()->ids() as $language) {
            foreach ($inputs as $input) {
                // Straight from the grammar: nothing may be filtered between it and this check.
                $normalized = Source::normalize($input);
                $text = '';
                foreach (runs($language, $normalized) as $run) {
                    $run = substr($run, strpos($run, ':') + 1);
                    if ($run === '') {
                        $this->fail("{$language} emitted an empty run on: " . json_encode($input, JSON_INVALID_UTF8_SUBSTITUTE));
                    }
                    $text .= $run;
                }
                if ($text !== $normalized) {
                    $this->fail("{$language} is lossy on: " . json_encode($input, JSON_INVALID_UTF8_SUBSTITUTE));
                }
                $checked++;
            }
        }

        expect($checked)->toBeGreaterThan(2500);
    } finally {
        restore_error_handler();
    }
});

test('every built-in language has a sample that produces highlighted tokens', function (string $language, string $sample) {
    $kinds = array_unique(array_map(static fn (Token $run) => $run->kind->value, new Highlighter()->tokens($sample, $language)));

    // Plain text is the one language with nothing to highlight.
    expect(count($kinds))->toBeGreaterThanOrEqual($language === 'text' ? 1 : 5);
})->with(static fn () => array_map(static fn (string $id, string $sample) => [$id, $sample], array_keys(samples()), samples()));

test('the built-in languages are exactly the documented set', function () {
    expect(new Highlighter()->languages()->ids())->toBe(array_keys(samples()));
});

test('rendering is lossless too: uncolored ANSI output equals the input', function (string $language, string $sample) {
    $theme = new Highlighter()->theme();

    expect(new Highlighter()->highlight($sample, $language, new AnsiRenderer($theme, ColorDepth::NoColor)))->toBe(Source::normalize($sample));
})->with(static fn () => array_map(static fn (string $id, string $sample) => [$id, $sample], array_keys(samples()), samples()));

test('normalization keeps leading whitespace and inner blank lines, and trims only the end', function () {
    expect(Source::normalize("  \n\tx \r\n\r\n y\r \n\t "))->toBe("  \n\tx \n\n y");
});

test('adversarial input scales linearly', function (string $language, string $unit) {
    $highlighter = new Highlighter();
    // Best of three, so a busy machine does not turn into a false alarm.
    $time = static function (string $input) use ($highlighter, $language): float {
        $best = INF;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $start = hrtime(true);
            (void) $highlighter->tokens($input, $language);
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    };

    // 4x the input: linear work takes ~4x the time, quadratic ~16x. The sizes are
    // small enough that even a quadratic regression fails in seconds instead of hanging.
    $small = $time(str_repeat($unit, (int) (8_192 / strlen($unit))));
    $large = $time(str_repeat($unit, (int) (32_768 / strlen($unit))));

    expect($large)->toBeLessThan(max(1.0, $small * 10), "{$language}: {$small} ms at 8 KB, {$large} ms at 32 KB");
})->with([
    'html: bare ampersands' => ['html', '&'],
    'html: bare less-thans' => ['html', '< '],
    'html: unterminated processing instructions' => ['html', '<?x>'],
    'markdown: nested fences' => ['markdown', "```md\n"],
    'markdown: emphasis openers without a closer' => ['markdown', '*a '],
    'markdown: underscore openers' => ['markdown', '_private '],
    'markdown: a line of asterisks' => ['markdown', '***'],
    'markdown: unclosed links' => ['markdown', '[ '],
    'markdown: unclosed link targets' => ['markdown', '[a]('],
    'markdown: angle brackets' => ['markdown', '<a '],
    'markdown: unclosed code spans' => ['markdown', '` ``'],
    'js: operator runs in a file without comments' => ['js', "a == b && c !== d\n"],
    'jsx: elements nested in expressions' => ['jsx', '<a>{'],
    'jsx: unclosed elements' => ['jsx', '<a b={c} '],
    'jsx: expression braces' => ['jsx', '<a>{{'],
    'jsx: dense slashes' => ['jsx', "<li><a href={u}>{t}</a></li>\n"],
    'js: one long operator run' => ['js', '/*/'],
    'ruby: heredoc openers without a terminator' => ['ruby', "<<~A\n"],
    'ruby: heredocs that close at once' => ['ruby', "<<~A\nA\n"],
    'ruby: heredoc openers on one line' => ['ruby', '<<~A <<~B '],
    'ruby: shifts that look like heredocs' => ['ruby', 'x <<A '],
    'ruby: unclosed percent literals' => ['ruby', '%w['],
    'ruby: unclosed bare percent literals' => ['ruby', '%('],
    'c: typedefs without a semicolon' => ['c', 'typedef '],
    'c: typedefs with an open body' => ['c', 'typedef struct { '],
    'c: unclosed function pointer typedefs' => ['c', 'typedef int (*'],
    'cpp: using aliases' => ['cpp', 'using a = '],
    'csharp: unclosed interpolations' => ['csharp', '$"{'],
    'csharp: unclosed verbatim strings' => ['csharp', '$@"{{'],
    'swift: unclosed interpolations' => ['swift', '"\\('],
    'kotlin: names in unclosed strings' => ['kotlin', '"$a'],
    'kotlin: nested comment openers' => ['kotlin', '/*/*'],
    'rust: nested comment openers' => ['rust', '/*'],
    'rust: doc comments holding block comments' => ['rust', '/*/**/'],
    'js: unclosed regex attempts on one line' => ['js', 'x = /a['],
    'js: unclosed template strings' => ['js', '`${'],
    'css: one long operator run' => ['css', '/*/'],
    'fsharp: unclosed comments' => ['fsharp', '(* '],
    'fsharp: quote forms' => ['fsharp', "'\\"],
    'json: unclosed strings' => ['json', "\"a\n"],
    'sema: nested f-string interpolations' => ['sema', 'f"${'],
    'sema: unclosed lists' => ['sema', '(let ((a '],
    'sema: quotes and unquotes' => ['sema', '`(,@('],
    'sema: regex literals' => ['sema', '#"\\'],
    'php: heredoc openers' => ['php', "<<<A\n"],
    'php: templates of markup and echo tags' => ['php', '<a href="<?= $u ?>"><?php if ($x): ?>'],
    'php: unclosed attribute groups' => ['php', '<?php #[A, B('],
    'php: unclosed hook parameter lists' => ['php', '<?php { set(a, '],
    'php: named pattern arguments' => ['php', "<?php preg_match(x: 1, pattern: '/a/', "],
    'sema: block comment openers' => ['sema', '#| '],
    'sema: multiple-value bindings' => ['sema', '(let-values ((('],
    'jsx: generic parameter lists' => ['jsx', '<T extends '],
    'rust: lifetimes' => ['rust', "'a "],
    'rust: open character escapes' => ['rust', "'\\"],
    'rust: raw string prefixes without a quote' => ['rust', 'r## '],
    'python: triple quotes' => ['python', '"""" '],
    'sql: open strings' => ['sql', "'a\n"],
    'go: raw strings' => ['go', '`a\\` '],
    'css: selector lists without a rule' => ['css', 'a:b .c '],
    'css: nested rule openers' => ['css', '.a:b{'],
    'python: soft keyword statements' => ['python', "match x:\n"],
    'python: argument names after long gaps' => ['python', "(a=\n \n"],
    'python: dotted decorators' => ['python', '@a.b.'],
    'go: type declarations' => ['go', 'type a '],
    'go: type groups that never close' => ['go', "type (\n\ta {\n"],
    'ts: names before colons after long gaps' => ['ts', "a:\n \n"],
    'rust: declared functions' => ['rust', 'fn a<'],
    'go: block comments before type declarations' => ['go', "/* a\ntype b c\n"],
    'go: closed block comments before type declarations' => ['go', "/**/\ntype b c\n"],
    'sql: declarators inside calls' => ['sql', '(a from b '],
    'sql: qualified names' => ['sql', 'a.b.'],
    'ts: labels' => ['ts', "a:\nfor "],
    'rust: attributes that never close' => ['rust', '#['],
    'rust: nested attribute openers' => ['rust', '#[a[ '],
    'python: f-strings that never close' => ['python', "f'{"],
    'python: f-string lines' => ['python', "f'{a\n"],
    'python: triple-quoted f-strings' => ['python', 'f"""{'],
    'js: escapes' => ['js', "'\\u{'"],
    'go: raw strings before type declarations' => ['go', "`\ntype a b\n"],
    'go: case lists' => ['go', 'case a, b: '],
    'sql: tables and aliases' => ['sql', 'from a as b '],
    'bash: case patterns' => ['bash', "case x in -a|b) ;;\n"],
    'bash: expansion words' => ['bash', '${a:-b '],
    'yaml: unclosed verbatim tags' => ['yaml', '!< '],
    'yaml: block headers followed by blank lines' => ['yaml', "key: |\n\n"],
    'yaml: a quote, a backslash, a line break' => ['yaml', "\"\\\n"],
    'yaml: strings pairing up across lines' => ['yaml', "'\n"],
    'yaml: ever-deeper flow mappings' => ['yaml', '{"a":'],
    'blade: unclosed directive arguments' => ['blade', '@if('],
    'blade: directive arguments with an open string' => ['blade', "@if('"],
    'blade: unclosed comments' => ['blade', '{{-- '],
    'blade: expressions in an open attribute value' => ['blade', '<a b="{{ '],
    'blade: verbatim without its end' => ['blade', '@verbatim @endverbati'],
    'blade: php blocks without their end' => ['blade', '@php '],
    'blade: unbalanced parentheses in expressions' => ['blade', '{{ ( }}'],
    'twig: nested interpolations' => ['twig', '{{ "#{'],
    'twig: verbatim openers' => ['twig', '{% verbatim %}'],
    'twig: verbatim with a near-miss closer' => ['twig', '{% verbatim %} endverbatim '],
    'twig: unbalanced hashes' => ['twig', '{{ { }}'],
    'twig: escaped quotes' => ['twig', "{{ '\\'"],
    'twig: unclosed comments' => ['twig', '{# '],
    'bash: substitutions in open strings' => ['bash', '"$('],
    'bash: heredoc openers' => ['bash', "<<A\n"],
    'bash: many heredocs pending on one line' => ['bash', '<<A '],
    'bash: open subscripts' => ['bash', '${x['],
    'bash: open defaults' => ['bash', '${x:-"'],
    'bash: heredocs inside substitutions' => ['bash', "\$(cat <<E\n"],
    'bash: unclosed delimiter quotes' => ['bash', "<<'x <<\"y\n"],
]);
