<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

// A grammar that stops advancing must fail its test, not hang the run. The limit is
// CPU time per test; the whole suite takes a few seconds.
uses()->beforeEach(function (): void {
    set_time_limit(20);
})->in(__DIR__);

/**
 * The non-plain tokens of $code as "kind:text" joined by " | " — the whole stream
 * in one comparable string, so a test pins every classification at once.
 */
function tokens(string $language, string $code): string
{
    $out = [];
    foreach (new Highlighter()->tokens($code, $language) as $token) {
        if ($token->kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $token->kind->value . ':' . $token->text;
    }

    return implode(' | ', $out);
}

/**
 * Feed runs straight into a renderer, bypassing the grammars.
 *
 * @param list<array{TokenKind, string}> $runs
 */
function render(Renderer $renderer, array $runs): string
{
    $renderer->open();
    foreach ($runs as [$kind, $text]) {
        $renderer->write($kind, $text);
    }

    return $renderer->flush();
}

/**
 * Run bin/highlight in a clean environment.
 *
 * @param list<string>          $args
 * @param array<string, string> $env
 * @param list<string>          $php  extra arguments for the PHP binary, e.g. ['-d', 'short_open_tag=1']
 * @return array{int, string, string} [exit code, stdout, stderr]
 */
function cli(array $args, string $stdin = '', array $env = [], array $php = []): array
{
    $process = proc_open(
        [PHP_BINARY, ...$php, dirname(__DIR__) . '/bin/highlight', ...$args],
        [['pipe', 'r'], ['pipe', 'w'], ['file', $errors = (string) tempnam(sys_get_temp_dir(), 'hl'), 'w']],
        $pipes,
        dirname(__DIR__),
        ['PATH' => (string) getenv('PATH'), ...$env],
    );
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $code = proc_close($process);
    $stderr = (string) file_get_contents($errors);
    unlink($errors);

    return [$code, $stdout, $stderr];
}

/** @return array<string, string> language id => contents of its examples/ file */
function samples(): array
{
    $files = [
        'php' => 'php',
        'blade' => 'blade.php',
        'twig' => 'twig',
        'html' => 'html',
        'xml' => 'xml',
        'css' => 'css',
        'scss' => 'scss',
        'js' => 'js',
        'ts' => 'ts',
        'jsx' => 'jsx',
        'json' => 'json',
        'yaml' => 'yaml',
        'toml' => 'toml',
        'ini' => 'ini',
        'env' => 'env',
        'markdown' => 'md',
        'python' => 'py',
        'ruby' => 'rb',
        'go' => 'go',
        'rust' => 'rs',
        'java' => 'java',
        'kotlin' => 'kt',
        'swift' => 'swift',
        'c' => 'c',
        'cpp' => 'cpp',
        'csharp' => 'cs',
        'lua' => 'lua',
        'sql' => 'sql',
        'graphql' => 'graphql',
        'bash' => 'sh',
        'dockerfile' => 'dockerfile',
        'makefile' => 'mk',
        'hcl' => 'tf',
        'diff' => 'diff',
        'dart' => 'dart',
        'fsharp' => 'fsx',
        'sema' => 'sema',
        'vue' => 'vue',
        'svelte' => 'svelte',
        'astro' => 'astro',
        'mdx' => 'mdx',
        'json5' => 'json5',
        'csv' => 'csv',
        'tsv' => 'tsv',
        'elixir' => 'ex',
        'zig' => 'zig',
        'haskell' => 'hs',
        'r' => 'R',
        'powershell' => 'ps1',
        'protobuf' => 'proto',
        'regex' => 'regex',
        'nginx' => 'nginx',
        'apache' => 'apacheconf',
        'http' => 'http',
        'scala' => 'scala',
        'nix' => 'nix',
        'latex' => 'tex',
        'text' => 'txt',
    ];

    return array_map(static fn (string $extension): string => (string) file_get_contents(dirname(__DIR__) . '/examples/sample.' . $extension), $files);
}

/**
 * Every run a grammar emits for $code, plain ones included, as "kind:text" — straight
 * from the grammar, with nothing filtered. Use it where plain runs or empty runs matter.
 *
 * @return list<string>
 */
function runs(string $language, string $code): array
{
    $collector = new class implements Renderer {
        /** @var list<string> */
        public array $runs = [];

        public function open(): void {}

        public function write(TokenKind $kind, string $text): void
        {
            $this->runs[] = $kind->value . ':' . $text;
        }

        public function flush(): string
        {
            return '';
        }
    };
    new Highlighter()
        ->languages()
        ->get($language)
        ->tokenize($code, $collector);

    return $collector->runs;
}
