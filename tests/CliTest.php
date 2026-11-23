<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Theme\Themes;

test('cli: highlights a file, detecting the language; no color when piped', function () {
    [$code, $out, $err] = cli(['examples/sample.json'], env: ['TERM' => 'xterm-256color']);

    expect($code)
        ->toBe(0)
        ->and($err)
        ->toBe('')
        ->and($out)
        ->toBe(rtrim((string) file_get_contents(dirname(__DIR__) . '/examples/sample.json')) . "\n");
});

test('cli: --color=always colors piped output, NO_COLOR and --color=never do not', function () {
    expect(cli(['-', '--lang=json', '--color=always'], '[1]', ['TERM' => 'xterm-256color'])[1])
        ->toBe("[\e[38;5;111m1\e[0m]\n")
        ->and(cli(['-', '--lang=json', '--color=always'], '[1]', ['NO_COLOR' => '1'])[1])
        ->toBe("[\e[38;2;121;192;255m1\e[0m]\n")
        ->and(cli(['-', '--lang=json'], '[1]', ['FORCE_COLOR' => '1', 'TERM' => 'xterm'])[1])
        ->toBe("[\e[96m1\e[0m]\n")
        ->and(cli(['-', '--lang=json'], '[1]', ['FORCE_COLOR' => '1', 'NO_COLOR' => '1', 'TERM' => 'xterm'])[1])
        ->toBe("[1]\n")
        ->and(cli(['-', '--lang=json', '--color=never'], '[1]', ['FORCE_COLOR' => '1', 'TERM' => 'xterm'])[1])
        ->toBe("[1]\n");
});

test('cli: each renderer', function (string $renderer, string $expected) {
    expect(cli(['-', '--lang=json', "--renderer={$renderer}", '--theme=classic'], '[true]'))->toBe([0, $expected, '']);
})->with([
    'span is a self-contained fragment' => [
        'span',
        Themes::classic()->styleTag() . "\n" . '<pre class="hl-block hl-scroll" data-lang="json"><code class="hl-code">[<span class="hl-constant">true</span>]</code></pre>' . "\n",
    ],
    'font' => ['font', '<pre><font color="#000000">[</font><font color="#6f008a">true</font><font color="#000000">]</font></pre>' . "\n"],
    'json' => [
        'json',
        "[\n    {\n        \"kind\": \"punctuation\",\n        \"text\": \"[\"\n    },\n    {\n        \"kind\": \"constant\",\n        \"text\": \"true\"\n    },\n    {\n        \"kind\": \"punctuation\",\n        \"text\": \"]\"\n    }\n]\n",
    ],
]);

test('cli: --list and --help name every language, renderer and theme', function () {
    [$code, $list] = cli(['--list']);
    [$helpCode, $help] = cli(['-h']);

    expect([$code, $helpCode])
        ->toBe([0, 0])
        ->and($list)
        ->toBe(
            "Languages:\n  php, blade, twig, html, xml, css, scss, js, ts, jsx, json, yaml, toml, ini, env, markdown, python, ruby, go, rust, java, kotlin, swift, c, cpp, csharp, lua, sql, graphql, bash, dockerfile, makefile, hcl, diff, dart, fsharp, sema, vue, svelte, astro, mdx, json5, csv, tsv, elixir, zig, haskell, r, powershell, protobuf, regex, nginx, apache, http, scala, nix, latex, text\nRenderers:\n  ansi, span, font, json, svg, png\nThemes:\n  github-dark, github-light, classic, auto\n",
        )
        ->and($help)
        ->toContain('github-dark, github-light, classic, auto', 'ansi, span, font, json, svg, png', '--color=<when>')
        ->and(cli(['--help'])[1])
        ->toBe($help);
});

test('cli: a wrong command line exits 2 with one line on stderr and nothing on stdout', function (array $args, string $message) {
    expect(cli($args, '[1]'))->toBe([2, '', "highlight: {$message}\n"]);
})->with([
    'unknown option' => [['--bogus', 'x.php'], "unknown option '--bogus' (see --help)"],
    'unknown short option' => [['-l', 'php'], "unknown option '-l' (see --help)"],
    'option without a value' => [['--lang', 'js'], 'option --lang needs a value: --lang=<value>'],
    'option with an empty value' => [['--lang=', 'x.php'], 'option --lang needs a value: --lang=<value>'],
    'flag with a value' => [['--list=x'], 'option --list takes no value'],
    'a directory without --recursive' => [['src', '--lang=php'], "'src' is a directory; pass --recursive to highlight the files in it"],
    'a directory with --lang' => [['src', '-r', '--lang=php'], "--lang cannot be combined with a directory: each file's language is detected from its name"],
    'stdin twice' => [['-', '/dev/stdin', '--lang=json'], 'standard input can be read only once'],
    'a file after files whose language is unknown' => [['examples/sample.json', 'justfile'], "cannot detect the language of 'justfile'; pass --lang=<id>"],
    '--html-page with another renderer' => [['-', '--lang=json', '--html-page', '--renderer=json'], '--html-page renders HTML spans; it cannot be combined with --renderer=json'],
    '--title with the ansi renderer' => [['-', '--lang=json', '--title=x'], '--title works with the span, svg and png renderers and --html-page, not --renderer=ansi'],
    'line options with the json renderer' => [
        ['-', '--lang=json', '--renderer=json', '--highlight-lines=1'],
        '--highlight-lines works with the ansi, span, svg and png renderers, not --renderer=json',
    ],
    'line options with the font renderer' => [
        ['-', '--lang=json', '--renderer=font', '--line-numbers'],
        '--line-numbers works with the ansi, span, svg and png renderers, not --renderer=font',
    ],
    'an HTML block option with the ansi renderer' => [['-', '--lang=json', '--wrap'], '--wrap works with the span renderer and --html-page, not --renderer=ansi'],
    'an HTML block option with an image' => [
        ['-', '--lang=json', '--renderer=svg', '--bracket-pairs'],
        '--bracket-pairs works with the span renderer and --html-page, not --renderer=svg',
    ],
    '--tab-size with the json renderer' => [
        ['-', '--lang=json', '--renderer=json', '--tab-size=2'],
        '--tab-size works with the span, svg and png renderers and --html-page, not --renderer=json',
    ],
    'a tab size of zero' => [['-', '--lang=json', '--tab-size=0'], "invalid --tab-size '0': expected a whole number from 1 to 16"],
    'a tab size too wide' => [['-', '--lang=json', '--tab-size=17'], "invalid --tab-size '17': expected a whole number from 1 to 16"],
    'a flag value on --wrap' => [['-', '--lang=json', '--wrap=yes'], 'option --wrap takes no value'],
    'png without a font' => [['-', '--lang=json', '--renderer=png', '--output=x.png'], '--renderer=png needs a TrueType or OpenType font: --font=<file.ttf>'],
    'png with a font that is not there' => [
        ['-', '--lang=json', '--renderer=png', '--font=/nonexistent/font.ttf', '--output=x.png'],
        "--font: Cannot use font '/nonexistent/font.ttf': no readable file at that path",
    ],
    '--font without png' => [['-', '--lang=json', '--renderer=svg', '--font=x.ttf'], '--font is the font file of --renderer=png, not --renderer=svg'],
    'an image of several files without --out-dir' => [
        ['examples/sample.json', 'examples/sample.ini', '--renderer=svg'],
        '--renderer=svg draws one image per input; pass --out-dir=<dir> for several inputs',
    ],
    'a reversed range' => [['-', '--lang=json', '--highlight-lines=5-3'], "invalid --highlight-lines '5-3': expected line numbers and ranges such as 3-5,9"],
    'a line zero' => [['-', '--lang=json', '--focus-lines=0'], "invalid --focus-lines '0': expected line numbers and ranges such as 3-5,9"],
    'a list with junk' => [['-', '--lang=json', '--add-lines=1,x'], "invalid --add-lines '1,x': expected line numbers and ranges such as 3-5,9"],
    'a first line of zero' => [['-', '--lang=json', '--first-line=0'], "invalid --first-line '0': expected a whole number from 1"],
    'a first line that is not a number' => [['-', '--lang=json', '--first-line=-3'], "invalid --first-line '-3': expected a whole number from 1"],
    '--output with --out-dir' => [['-', '--lang=json', '--output=a', '--out-dir=b'], '--output writes one file and --out-dir one file per input; pass only one of them'],
    '--out-dir with stdin' => [['-', '--lang=json', '--out-dir=b'], '--out-dir names its files after the inputs; standard input has no name, so use --output'],
    'a value on a new flag' => [['-', '--lang=json', '--pager=less'], 'option --pager takes no value'],
    'unknown theme' => [['-', '--lang=json', '--theme=nope'], "unknown theme 'nope' (one of: github-dark, github-light, classic, auto)"],
    'unknown renderer' => [['-', '--lang=json', '--renderer=pdf'], "unknown renderer 'pdf' (one of: ansi, span, font, json, svg, png)"],
    'unknown color mode' => [['-', '--lang=json', '--color=maybe'], "unknown --color 'maybe' (one of: auto, always, never)"],
    'stdin without a language' => [['-'], 'reading from stdin needs --lang=<id>'],
    'undetectable extension' => [['justfile'], "cannot detect the language of 'justfile'; pass --lang=<id>"],
]);

test('cli: input that cannot be highlighted exits 1', function (array $args, string $message) {
    expect(cli($args, '[1]'))->toBe([1, '', "highlight: {$message}\n"]);
})->with([
    'missing file' => [['nope.php'], "cannot read 'nope.php'"],
    'unknown language' => [['-', '--lang=cobol'], "No grammar registered for language 'cobol'. (see --list)"],
]);

test('cli: highlights this repository\'s own README, fences in unknown languages included', function () {
    [$code, $out, $err] = cli(['README.md']);

    expect([$code, $err])
        ->toBe([0, ''])
        ->and($out)
        ->toBe(rtrim((string) file_get_contents(dirname(__DIR__) . '/README.md')) . "\n");
});

test('cli: /dev/stdin reads standard input', function () {
    expect(cli(['/dev/stdin', '--lang=json'], '[1]'))->toBe([0, "[1]\n", '']);
});

test('cli: reads a named pipe, and reports a file it cannot open without a PHP warning', function () {
    $fifo = sys_get_temp_dir() . '/hl-fifo-' . getmypid();
    $locked = (string) tempnam(sys_get_temp_dir(), 'hl');
    posix_mkfifo($fifo, 0o600);
    chmod($locked, 0);

    try {
        $writer = proc_open(['sh', '-c', 'printf "[2]" > "$0"', $fifo], [], $pipes);
        expect(cli([$fifo, '--lang=json']))->toBe([0, "[2]\n", '']);
        proc_close($writer);

        expect(cli([$locked, '--lang=json']))->toBe([1, '', "highlight: cannot read '{$locked}'\n"]);
    } finally {
        unlink($fifo);
        unlink($locked);
    }
})->skip(! function_exists('posix_mkfifo') || function_exists('posix_geteuid') && posix_geteuid() === 0, 'needs POSIX FIFOs and a non-root user');

test('cli: colors its output when standard output is a terminal', function () {
    // `script` runs the command on a pseudo-terminal; its flags differ per platform.
    $php = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/highlight') . ' examples/sample.json';
    $command = PHP_OS_FAMILY === 'Darwin' ? "script -q /dev/null {$php}" : 'script -qec ' . escapeshellarg($php) . ' /dev/null';

    $run = static function (array $env) use ($command): string {
        $process = proc_open($command . ' < /dev/null', [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), ['PATH' => (string) getenv('PATH'), ...$env]);
        $out = (string) stream_get_contents($pipes[1]);
        proc_close($process);

        return $out;
    };

    expect($run(['TERM' => 'xterm-256color']))
        ->toContain("\e[38;5;111m\"name\"\e[0m")
        ->and($run(['TERM' => 'xterm-256color', 'NO_COLOR' => '1']))
        ->toContain('"name"')
        ->not->toContain("\e[38;");
})->skip(! in_array(PHP_OS_FAMILY, ['Darwin', 'Linux'], true) || trim((string) shell_exec('command -v script')) === '', 'needs the script(1) utility');

/** A fresh directory under the system temp dir, holding $files (relative path => contents). */
function cli_tree(array $files = []): string
{
    $root = sys_get_temp_dir() . '/hl-cli-' . getmypid() . '-' . bin2hex(random_bytes(4));
    mkdir($root);
    foreach ($files as $name => $contents) {
        if (! is_dir(dirname("{$root}/{$name}"))) {
            mkdir(dirname("{$root}/{$name}"), 0o777, true);
        }
        file_put_contents("{$root}/{$name}", $contents);
    }

    return $root;
}

function cli_remove_tree(string $root): void
{
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
}

/** @return list<string> every file under $root, relative and sorted */
function cli_list_tree(string $root): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $path => $entry) {
        $files[] = substr((string) $path, strlen($root) + 1);
    }
    sort($files);

    return $files;
}

test('cli: --output writes the document to a file and nothing to stdout', function () {
    $root = cli_tree();

    try {
        expect(cli(['-', '--lang=json', "--output={$root}/out.txt", '--color=always'], '[1]', ['TERM' => 'xterm-256color']))
            ->toBe([0, '', ''])
            ->and(file_get_contents("{$root}/out.txt"))
            ->toBe("[\e[38;5;111m1\e[0m]\n")
            ->and(cli(['-', '--lang=json', "--output={$root}/plain.txt"], '[1]', ['TERM' => 'xterm-256color']))
            ->toBe([0, '', ''])
            ->and(file_get_contents("{$root}/plain.txt"))
            ->toBe("[1]\n")
            ->and(cli(['-', '--lang=json', '--output=-'], '[1]'))
            ->toBe([0, "[1]\n", '']);
    } finally {
        cli_remove_tree($root);
    }
});

test('cli: --output that cannot be written exits 1', function () {
    expect(cli(['-', '--lang=json', '--output=/nonexistent-dir/x.txt'], '[1]'))->toBe([1, '', "highlight: cannot write '/nonexistent-dir/x.txt'\n"]);
});

test('cli: --html-page prints a standalone document with the stylesheet inlined and a title', function () {
    [$code, $out, $err] = cli(['-', '--lang=json', '--html-page', '--theme=classic', '--title=<Report> & "notes"'], '[true]');

    expect([$code, $err])
        ->toBe([0, ''])
        ->and($out)
        ->toBe(implode("\n", [
            '<!doctype html>',
            '<html lang="en">',
            '<head>',
            '<meta charset="utf-8">',
            '<meta name="viewport" content="width=device-width, initial-scale=1">',
            '<title>&lt;Report&gt; &amp; &quot;notes&quot;</title>',
            '<style>',
            ':root{color-scheme:light}',
            'body{margin:0;background:#fffdf7;color:#000000}',
            '.hl-block{--hl-block-margin:0;--hl-scroll-tab-size:4;font:13px/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace}',
            Themes::classic()->css,
            '</style>',
            '</head>',
            '<body>',
            '<pre class="hl-block hl-scroll" data-lang="json"><code class="hl-code">[<span class="hl-constant">true</span>]</code></pre>',
            '</body>',
            '</html>',
        ])
            . "\n");
});

test('cli: --html-page titles the page after the file, and follows the system theme for a dual theme', function () {
    $out = cli(['examples/sample.json', '--html-page', '--theme=auto'])[1];
    $dark = cli(['examples/sample.json', '--html-page', '--renderer=span'])[1];

    expect($out)
        ->toContain('<title>examples/sample.json</title>', ':root{color-scheme:light dark}', '@media (prefers-color-scheme:dark){body{background:#0d1117;color:#f0f6fc}}')
        ->and($dark)
        ->toContain(':root{color-scheme:dark}', 'body{margin:0;background:#0d1117;color:#f0f6fc}', Themes::githubDark()->css)
        ->not->toContain('@media (prefers-color-scheme:dark){body');
});

test('cli: --line-numbers, --first-line and the marker lists draw a gutter in ANSI output', function () {
    $code = "[1,\n2,\n3,\n4]";

    expect(cli(['-', '--lang=json', '--line-numbers'], $code)[1])
        ->toBe("1 │ [1,\n2 │ 2,\n3 │ 3,\n4 │ 4]\n")
        ->and(cli(['-', '--lang=json', '--line-numbers', '--first-line=98'], $code)[1])
        ->toBe(" 98 │ [1,\n 99 │ 2,\n100 │ 3,\n101 │ 4]\n")
        ->and(cli(['-', '--lang=json', '--line-numbers', '--highlight-lines=1-2', '--add-lines=3', '--remove-lines=4,40'], $code)[1])
        ->toBe("> 1 │ [1,\n> 2 │ 2,\n+ 3 │ 3,\n- 4 │ 4]\n")
        ->and(cli(['-', '--lang=json', '--highlight-lines=11', '--first-line=10'], $code)[1])
        ->toBe("  [1,\n> 2,\n  3,\n  4]\n")
        ->and(cli(['-', '--lang=json', '--focus-lines=1'], $code)[1])
        ->toBe("[1,\n2,\n3,\n4]\n");
});

test('cli: in color the gutter is tinted and lines outside --focus-lines are dimmed', function () {
    expect(cli(['-', '--lang=json', '--line-numbers', '--highlight-lines=1', '--focus-lines=1', '--color=always'], "[1,\n2]", ['TERM' => 'xterm-256color'])[1])
        ->toBe("\e[1m> 1 │ \e[0m[\e[38;5;111m1\e[0m,\n\e[2m  2 │ \e[0m\e[2m\e[38;5;111m2\e[0;2m]\e[0m\n");
});

test('cli: the line options reach the span renderer as RenderOptions', function () {
    expect(
        cli([
            '-',
            '--lang=json',
            '--renderer=span',
            '--theme=classic',
            '--line-numbers',
            '--first-line=7',
            '--highlight-lines=8',
            '--add-lines=7',
            '--remove-lines=9',
            '--focus-lines=7-8,100',
        ], "[1,\n2,\n3]")[1],
    )
        ->toBe(
            Themes::classic()->styleTag()
            . "\n"
            . '<pre class="hl-block hl-scroll" data-lang="json"><code class="hl-code">'
            . '<span class="hl-line hl-added hl-focused" data-line="7">[<span class="hl-number">1</span>,</span>'
            . "\n"
            . '<span class="hl-line hl-highlighted hl-focused" data-line="8"><span class="hl-number">2</span>,</span>'
            . "\n"
            . '<span class="hl-line hl-removed hl-dimmed" data-line="9"><span class="hl-number">3</span>]</span>'
            . "</code></pre>\n",
        )
        ->and(cli(['-', '--lang=json', '--html-page', '--line-numbers'], '[1]')[1])
        ->toContain('<span class="hl-line" data-line="1">[');
});

test('cli: the block options reach the span renderer, and --title fills its header', function () {
    $out = cli(
        ['-', '--lang=json', '--renderer=span', '--bracket-pairs', '--indent-guides', '--wrap', '--tab-size=2', '--diff-stats', '--title=Config <v2>'],
        "{\n  \"a\": [1]\n}",
    )[1];

    expect($out)
        ->toContain(
            '<figure class="hl-block" data-lang="json" style="--hl-scroll-tab-size:2;--hl-indent-unit:2">',
            // JSON has no added or removed lines, so the diff stats show nothing.
            '<figcaption class="hl-header"><span class="hl-title">Config &lt;v2&gt;</span></figcaption>',
            '<pre class="hl-scroll hl-wrap">',
            '<span class="hl-bracket-1">{</span>',
            '<span class="hl-bracket-2">[</span>',
            '<span class="hl-indent">  </span>',
        )
        ->and(cli(['-', '--lang=json', '--html-page', '--tab-size=3', '--title=Page'], '[1]')[1])
        ->toContain('<title>Page</title>', '<pre class="hl-block hl-scroll" data-lang="json" style="--hl-scroll-tab-size:3">')
        ->not->toContain('<span class="hl-title"');
});

test('cli: --renderer=svg draws an image with the line options, the tab size and a window title', function () {
    [$code, $svg, $err] = cli(['-', '--lang=json', '--renderer=svg', '--line-numbers', '--highlight-lines=1', '--focus-lines=1', '--tab-size=2', '--title=a.json'], "1\n\t2");

    expect([$code, $err])
        ->toBe([0, ''])
        ->and($svg)
        ->toStartWith('<svg xmlns="http://www.w3.org/2000/svg"')
        ->toEndWith("</svg>\n")
        ->toContain(
            'text-anchor="middle">a.json</text>',
            // the highlighted band of line 1, and line 2 dimmed outside the focus
            'fill="#7f7f7f" fill-opacity="0.14"/>',
            '<text x="24.4" y="71.7" opacity="0.45">2</text>',
            // a tab two cells wide: the code starts at 41.2, one cell is 8.4
            '<tspan x="58" fill="#79c0ff">2</tspan>',
        );
});

test('cli: images of several inputs are written one per file under --out-dir', function () {
    $root = cli_tree(['a.json' => '[1]', 'b/c.ini' => 'k=v']);

    try {
        expect(cli(['-r', $root, '--renderer=svg', "--out-dir={$root}/out"]))
            ->toBe([0, '', "highlight: 2 files highlighted, 0 skipped (unknown language), 0 failed\n"])
            ->and(cli_list_tree("{$root}/out"))
            ->toBe(['a.json.svg', 'b/c.ini.svg'])
            ->and(file_get_contents("{$root}/out/a.json.svg"))
            ->toEndWith("</svg>\n")
            ->not
            ->toEndWith("\n\n")
            ->and(cli(['-r', $root, '--renderer=svg']))
            ->toBe([2, '', "highlight: --renderer=svg draws one image per input; pass --out-dir=<dir> for several inputs\n"]);
    } finally {
        cli_remove_tree($root);
    }
});

/** A monospace font on this machine for the png renderer, or null: no font is bundled. */
function cli_font(): ?string
{
    $candidates = [
        '/usr/share/fonts/truetype/dejavu/DejaVuSansMono.ttf',
        '/usr/share/fonts/dejavu/DejaVuSansMono.ttf',
        '/usr/share/fonts/TTF/DejaVuSansMono.ttf',
        '/usr/share/fonts/truetype/liberation/LiberationMono-Regular.ttf',
        '/System/Library/Fonts/Monaco.ttf',
        '/System/Library/Fonts/Menlo.ttc',
    ];

    return array_find($candidates, static fn (string $path): bool => is_file($path) && is_readable($path));
}

test('cli: --renderer=png writes the PNG bytes to --output, a pipe or --out-dir, with nothing added', function () {
    $root = cli_tree(['src/a.json' => '[1]', 'src/b.ini' => 'k=v']);
    $font = (string) cli_font();

    try {
        [$code, $piped, $err] = cli(['-', '--lang=json', '--renderer=png', "--font={$font}", '--line-numbers'], '[1]');
        $size = getimagesizefromstring($piped);

        expect([$code, $err])
            ->toBe([0, ''])
            ->and($piped)
            ->toStartWith("\x89PNG\r\n\x1a\n")
            ->toEndWith("IEND\xae\x42\x60\x82")
            ->and($size === false ? null : $size['mime'])
            ->toBe('image/png')
            ->and(cli(["{$root}/src/a.json", '--renderer=png', "--font={$font}", "--output={$root}/a.png"]))
            ->toBe([0, '', ''])
            ->and(file_get_contents("{$root}/a.png"))
            ->toBe(cli(["{$root}/src/a.json", '--renderer=png', "--font={$font}"])[1])
            ->and(cli(["{$root}/src", '-r', '--renderer=png', "--font={$font}", "--out-dir={$root}/out"]))
            ->toBe([0, '', "highlight: 2 files highlighted, 0 skipped (unknown language), 0 failed\n"])
            ->and(cli_list_tree("{$root}/out"))
            ->toBe(['a.json.png', 'b.ini.png']);
    } finally {
        cli_remove_tree($root);
    }
})->skip(! function_exists('imagettftext') || cli_font() === null, 'needs ext-gd with FreeType and a monospace TrueType font');

test('cli: --renderer=png refuses to write binary data to a terminal', function () {
    $php =
        escapeshellarg(PHP_BINARY)
        . ' '
        . escapeshellarg(dirname(__DIR__) . '/bin/highlight')
        . ' examples/sample.json --renderer=png --font='
        . escapeshellarg((string) cli_font());
    $command = PHP_OS_FAMILY === 'Darwin' ? "script -q /dev/null {$php}" : 'script -qec ' . escapeshellarg($php) . ' /dev/null';
    $process = proc_open($command . ' < /dev/null', [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), ['PATH' => (string) getenv('PATH')]);
    $out = (string) stream_get_contents($pipes[1]);
    proc_close($process);

    expect($out)
        ->toContain('highlight: --renderer=png writes binary data, not text for a terminal; pass --output=<file> or redirect standard output')
        ->not->toContain('PNG');
})->skip(
    ! in_array(PHP_OS_FAMILY, ['Darwin', 'Linux'], true) || trim((string) shell_exec('command -v script')) === '' || ! function_exists('imagettftext') || cli_font() === null,
    'needs the script(1) utility, ext-gd with FreeType and a monospace TrueType font',
);

test('cli: several files print one document, each under its name', function () {
    $root = cli_tree(['a.json' => '[1]', 'b.ini' => 'k=v']);

    try {
        expect(cli(["{$root}/a.json", "{$root}/b.ini"]))
            ->toBe([0, "==> {$root}/a.json <==\n[1]\n\n==> {$root}/b.ini <==\nk=v\n", ''])
            ->and(cli(["{$root}/a.json", "{$root}/a.json", '--renderer=font', '--theme=classic'])[1])
            ->toBe(
                implode("\n", array_fill(
                    0,
                    2,
                    "<figure><figcaption>{$root}/a.json</figcaption><pre><font color=\"#000000\">[</font><font color=\"#6f008a\">1</font><font color=\"#000000\">]</font></pre></figure>",
                ))
                    . "\n",
            )
            ->and(json_decode(cli(["{$root}/a.json", '-', '--renderer=json', '--lang=json'], '[2]')[1], true))
            ->toBe([
                ['file' => "{$root}/a.json", 'tokens' => [['kind' => 'punctuation', 'text' => '['], ['kind' => 'number', 'text' => '1'], ['kind' => 'punctuation', 'text' => ']']]],
                ['file' => 'stdin', 'tokens' => [['kind' => 'punctuation', 'text' => '['], ['kind' => 'number', 'text' => '2'], ['kind' => 'punctuation', 'text' => ']']]],
            ]);

        [$code, $page] = cli(["{$root}/a.json", "{$root}/b.ini", '--html-page']);
        expect($code)
            ->toBe(0)
            ->and($page)
            ->toContain(
                '<title>2 files</title>',
                "<figure class=\"hl-block\" data-lang=\"json\"><figcaption class=\"hl-header\"><span class=\"hl-file-name\">{$root}/a.json</span></figcaption><pre class=\"hl-scroll\"><code class=\"hl-code\">",
                "<figcaption class=\"hl-header\"><span class=\"hl-file-name\">{$root}/b.ini</span></figcaption>",
            )
            ->and(substr_count($page, '<style>'))
            ->toBe(1);
    } finally {
        cli_remove_tree($root);
    }
});

test('cli: a file that cannot be read among several is reported, the rest still print, and the exit is 1', function () {
    $root = cli_tree(['a.json' => '[1]']);

    try {
        expect(cli(["{$root}/missing.json", "{$root}/a.json"]))->toBe([1, "==> {$root}/a.json <==\n[1]\n", "highlight: cannot read '{$root}/missing.json'\n"]);
    } finally {
        cli_remove_tree($root);
    }
});

test('cli: --recursive walks a directory in sorted order, skipping unknown languages and VCS directories', function () {
    $root = cli_tree(['b.json' => '[2]', 'a/c.ini' => 'k=v', 'notes.unknownext' => 'x', '.git/d.json' => '[4]']);

    try {
        expect(cli(['-r', $root]))->toBe([
            0,
            "==> {$root}/a/c.ini <==\nk=v\n\n==> {$root}/b.json <==\n[2]\n",
            "highlight: 2 files highlighted, 1 skipped (unknown language), 0 failed\n",
        ]);
    } finally {
        cli_remove_tree($root);
    }
});

test('cli: --out-dir writes one document per input, keeping relative paths', function () {
    $root = cli_tree(['src/b.json' => '[2]', 'src/a/c.ini' => 'k=v', 'src/notes.unknownext' => 'x']);

    try {
        expect(cli(['--recursive', "{$root}/src", 'examples/sample.json', '--html-page', "--out-dir={$root}/build/"]))
            ->toBe([0, '', "highlight: 3 files highlighted, 1 skipped (unknown language), 0 failed\n"])
            ->and(cli_list_tree("{$root}/build"))
            ->toBe(['a/c.ini.html', 'b.json.html', 'examples/sample.json.html'])
            ->and(file_get_contents("{$root}/build/b.json.html"))
            ->toStartWith('<!doctype html>')
            ->toContain("<title>{$root}/src/b.json</title>", '<pre class="hl-block hl-scroll" data-lang="json"><code class="hl-code">')
            ->toEndWith("</html>\n");

        // Running again with --out-dir inside the walked tree must not pick up its own output.
        expect(cli(['-r', "{$root}/src", '--renderer=json', "--out-dir={$root}/src/out"]))
            ->toBe([0, '', "highlight: 2 files highlighted, 1 skipped (unknown language), 0 failed\n"])
            ->and(cli(['-r', "{$root}/src", '--renderer=json', "--out-dir={$root}/src/out"]))
            ->toBe([0, '', "highlight: 2 files highlighted, 1 skipped (unknown language), 0 failed\n"])
            ->and(cli_list_tree("{$root}/src/out"))
            ->toBe(['a/c.ini.json', 'b.json.json'])
            ->and(cli(["{$root}/src/b.json", "--out-dir={$root}/txt"]))
            ->toBe([0, '', "highlight: 1 file highlighted, 0 skipped (unknown language), 0 failed\n"])
            ->and(file_get_contents("{$root}/txt/b.json.txt"))
            ->toBe("[2]\n");
    } finally {
        cli_remove_tree($root);
    }
});

test('cli: --out-dir reports two inputs that would overwrite each other, and a target it cannot write', function () {
    $root = cli_tree(['one/x.json' => '[1]', 'two/x.json' => '[2]', 'blocker' => '']);

    try {
        expect(cli(["{$root}/one/x.json", "{$root}/two/x.json", "--out-dir={$root}/out"]))
            ->toBe([
                1,
                '',
                "highlight: '{$root}/two/x.json' and '{$root}/one/x.json' would both be written to '{$root}/out/x.json.txt'\nhighlight: 1 file highlighted, 0 skipped (unknown language), 1 failed\n",
            ])
            ->and(cli(["{$root}/one/x.json", "--out-dir={$root}/blocker"]))
            ->toBe([1, '', "highlight: cannot write '{$root}/blocker/x.json.txt'\nhighlight: 0 files highlighted, 0 skipped (unknown language), 1 failed\n"]);
    } finally {
        cli_remove_tree($root);
    }
});

test('cli: -- ends the options, so a file may start with a dash', function () {
    $root = cli_tree(['-x.json' => '[1]']);

    try {
        expect(cli(['--', '-x.json'], php: []))
            ->toBe([1, '', "highlight: cannot read '-x.json'\n"])
            ->and(cli(['--line-numbers', '--', "{$root}/-x.json"]))
            ->toBe([0, "1 │ [1]\n", '']);
    } finally {
        cli_remove_tree($root);
    }
});

test('cli: --pager does nothing when standard output is not a terminal', function () {
    expect(cli(['-', '--lang=json', '-p'], '[1]', ['PAGER' => 'sed s/^/PAGED:/']))
        ->toBe([0, "[1]\n", ''])
        ->and(cli(['-', '--lang=json', '--pager'], '[1]', ['PAGER' => 'sed s/^/PAGED:/']))
        ->toBe([0, "[1]\n", '']);
});

test('cli: --pager pipes colored output through $PAGER on a terminal', function () {
    $php = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/highlight') . ' examples/sample.json --pager';
    $command = PHP_OS_FAMILY === 'Darwin' ? "script -q /dev/null {$php}" : 'script -qec ' . escapeshellarg($php) . ' /dev/null';

    $run = static function (array $env) use ($command): string {
        $process = proc_open($command . ' < /dev/null', [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), [
            'PATH' => (string) getenv('PATH'),
            'TERM' => 'xterm-256color',
            ...$env,
        ]);
        $out = (string) stream_get_contents($pipes[1]);
        proc_close($process);

        return $out;
    };

    expect($run(['PAGER' => 'sed s/^/PAGED:/']))
        ->toContain("PAGED:{\r\n", "\e[38;5;111m\"name\"\e[0m")
        ->and($run(['PAGER' => 'printenv LESS']))
        ->toContain("FRX\r\n")
        ->and($run(['PAGER' => 'printenv LESS', 'LESS' => 'S']))
        ->toContain("S\r\n")
        ->not
        ->toContain("FRX\r\n")
        ->and($run(['PAGER' => 'cat']))
        ->toContain("\e[38;5;111m\"name\"\e[0m");
})->skip(! in_array(PHP_OS_FAMILY, ['Darwin', 'Linux'], true) || trim((string) shell_exec('command -v script')) === '', 'needs the script(1) utility');

test('cli: --help documents every option', function () {
    $help = cli(['--help'])[1];

    foreach ([
        '--lang=',
        '--renderer=',
        '--theme=',
        '--color=',
        '--list',
        '--help',
        '-h',
        '--output=',
        '--html-page',
        '--title=',
        '--font=',
        '--tab-size=',
        '--wrap',
        '--bracket-pairs',
        '--indent-guides',
        '--diff-stats',
        'svg',
        'png',
        '--line-numbers',
        '--first-line=',
        '--highlight-lines=',
        '--add-lines=',
        '--remove-lines=',
        '--focus-lines=',
        '-r, --recursive',
        '--out-dir=',
        '-p, --pager',
        '$PAGER',
        'less -R',
        'EXIT STATUS',
        ' -- ',
    ] as $option) {
        expect($help)->toContain($option);
    }
});
