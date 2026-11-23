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
        Themes::classic()->styleTag() . "\n" . '<pre class="hl-code" data-lang="json"><code>[<span class="hl-constant">true</span>]</code></pre>' . "\n",
    ],
    'font' => ['font', '<pre><font color="#000000">[</font><font color="#a52a2a">true</font><font color="#000000">]</font></pre>' . "\n"],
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
            "Languages:\n  php, blade, twig, html, xml, css, scss, js, ts, jsx, json, yaml, toml, ini, env, markdown, python, ruby, go, rust, java, kotlin, swift, c, cpp, csharp, lua, sql, graphql, bash, dockerfile, makefile, hcl, diff, dart, fsharp, sema\nRenderers:\n  ansi, span, font, json\nThemes:\n  github-dark, github-light, classic, auto\n",
        )
        ->and($help)
        ->toContain('github-dark, github-light, classic, auto', 'ansi, span, font, json', '--color=<when>')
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
    'two files' => [['a.php', 'b.php'], 'expected one file, got 2'],
    'unknown theme' => [['-', '--lang=json', '--theme=nope'], "unknown theme 'nope' (one of: github-dark, github-light, classic, auto)"],
    'unknown renderer' => [['-', '--lang=json', '--renderer=pdf'], "unknown renderer 'pdf' (one of: ansi, span, font, json)"],
    'unknown color mode' => [['-', '--lang=json', '--color=maybe'], "unknown --color 'maybe' (one of: auto, always, never)"],
    'stdin without a language' => [['-'], 'reading from stdin needs --lang=<id>'],
    'undetectable extension' => [['justfile'], "cannot detect the language of 'justfile'; pass --lang=<id>"],
]);

test('cli: input that cannot be highlighted exits 1', function (array $args, string $message) {
    expect(cli($args, '[1]'))->toBe([1, '', "highlight: {$message}\n"]);
})->with([
    'missing file' => [['nope.php'], "cannot read 'nope.php'"],
    'a directory' => [['src', '--lang=php'], "cannot read 'src'"],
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
