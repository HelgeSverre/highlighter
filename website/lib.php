<?php

declare(strict_types=1);

/*
 * The helpers every page of the site uses. Every code sample on the site goes through
 * code() or blocks(), so it is highlighted by the library when the page is requested.
 */

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Cli\Command;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Theme\Themes;

require_once __DIR__ . '/../vendor/autoload.php';

const REPO = 'https://github.com/HelgeSverre/highlighter';

const DOCS = REPO . '/blob/main/docs/';

/** Path => [nav label, page file]. The order is the order of the navigation. */
const PAGES = [
    '/' => ['Overview', 'home'],
    '/languages' => ['Languages', 'languages'],
    '/themes' => ['Themes', 'themes'],
    '/blocks' => ['Blocks', 'blocks'],
    '/integrations' => ['Integrations', 'integrations'],
    '/extending' => ['Extending', 'extending'],
];

/** The try-it form takes at most this many bytes of code. */
const TRY_LIMIT = 20 * 1024;

/**
 * Request-wide counters for the footer: adds to the blocks rendered and the seconds spent
 * in the library, and returns both totals.
 *
 * @return array{int, float}
 */
function stats(int $blocks = 0, float $seconds = 0.0): array
{
    static $totalBlocks = 0;
    static $totalSeconds = 0.0;
    $totalBlocks += $blocks;
    $totalSeconds += $seconds;

    return [$totalBlocks, $totalSeconds];
}

/** The site's highlighter: the `auto` theme, so blocks follow the reader's colour scheme as the page does. */
function highlighter(): Highlighter
{
    static $highlighter = null;

    return $highlighter ??= new Highlighter(theme: Themes::auto());
}

/** The bridges' shared front end on the same highlighter, for options given as strings. */
function blocks(): CodeBlocks
{
    static $blocks = null;

    return $blocks ??= new CodeBlocks(highlighter());
}

/** A highlighted block in the site's frame, timed for the footer. */
function code(string $language, string $source, ?RenderOptions $options = null): string
{
    return frame(timed(static fn (): string => highlighter()->block($source, $language, $options)));
}

/** The site's frame around a block: a hairline, the monospace font and the code size. */
function frame(string $block): string
{
    return '<div class="code">' . $block . '</div>';
}

/** @param callable(): string $render */
function timed(callable $render): string
{
    $start = hrtime(true);
    $html = $render();
    stats(1, (hrtime(true) - $start) / 1e9);

    return $html;
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Named arguments as the PHP that passes them, so a page can show the exact call that
 * made a block: `['lineNumbers' => true]` is `new RenderOptions(lineNumbers: true)`.
 *
 * @param array<string, mixed> $arguments
 */
function php_call(string $callee, array $arguments, string $indent = '', int $before = 0): string
{
    $parts = [];
    foreach ($arguments as $name => $value) {
        $parts[] = $name . ': ' . php_value($value);
    }
    $flat = $callee . '(' . implode(', ', $parts) . ')';
    if (($before + strlen($indent . $flat)) <= 66) {
        return $flat;
    }

    return $callee . "(\n" . $indent . '    ' . implode(",\n" . $indent . '    ', $parts) . ",\n" . $indent . ')';
}

function php_value(mixed $value): string
{
    return match (true) {
        is_bool($value) => $value ? 'true' : 'false',
        is_array($value) => '[' . implode(', ', array_map(php_value(...), $value)) . ']',
        is_string($value) => var_export($value, true),
        default => (string) $value,
    };
}

/**
 * Every language the registry knows, read at request time.
 *
 * LanguageRegistry has no public listing of aliases, extensions and file names, so this
 * reads its private maps; the ids and grammars come from its public API.
 *
 * @return array<string, array{aliases: list<string>, extensions: list<string>, filenames: list<string>, grammar: string, sample: ?string}>
 */
function languages(): array
{
    static $languages = null;
    if ($languages !== null) {
        return $languages;
    }

    $registry = highlighter()->languages();
    $read = static fn (string $property): array => new ReflectionProperty(LanguageRegistry::class, $property)->getValue($registry);
    $samples = samples();

    $languages = [];
    foreach ($registry->ids() as $id) {
        $languages[$id] = [
            'aliases' => [],
            'extensions' => [],
            'filenames' => [],
            'grammar' => new ReflectionClass($registry->get($id))->getShortName(),
            'sample' => $samples[$id] ?? null,
        ];
    }
    foreach ($read('ids') as $name => $id) {
        if ($name === $id || ! array_key_exists($id, $languages)) {
            continue;
        }
        $languages[$id]['aliases'][] = (string) $name;
    }
    foreach (['extensions', 'filenames'] as $property) {
        foreach ($read($property) as $name => $id) {
            if (! array_key_exists($id, $languages)) {
                continue;
            }
            $languages[$id][$property][] = (string) $name;
        }
    }

    return $languages;
}

/**
 * The sample file for each language under examples/, found the way the CLI finds a
 * language: by its file name.
 *
 * @return array<string, string> language id => path
 */
function samples(): array
{
    $registry = highlighter()->languages();
    $samples = [];
    $files = glob(dirname(__DIR__) . '/examples/sample.*') ?: [];
    sort($files);
    foreach ($files as $file) {
        $id = $registry->detect(basename($file));
        if ($id !== null) {
            $samples[$id] ??= $file;
        }
    }

    return $samples;
}

/**
 * Runs bin/highlight's command in this process, with $stdin as standard input.
 *
 * @param list<string> $arguments
 * @return array{string, int} standard output and the exit status
 */
function cli(array $arguments, string $stdin = ''): array
{
    putenv('COLORTERM=truecolor');
    $in = fopen('php://memory', 'r+');
    $out = fopen('php://memory', 'w+');
    $err = fopen('php://memory', 'w+');
    if ($in === false || $out === false || $err === false) {
        return ['', 1];
    }
    fwrite($in, $stdin);
    rewind($in);
    $status = new Command($in, $out, $err)->run($arguments);
    rewind($out);

    return [(string) stream_get_contents($out), $status];
}

/** SGR escapes (bold, dim, italic, 24-bit foreground) as styled spans, everything else as escaped text. */
function ansi_to_html(string $ansi): string
{
    $html = '';
    $style = [];
    $parts = preg_split('/\e\[([0-9;]*)m/', $ansi, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
    foreach ($parts as $i => $part) {
        if (($i % 2) === 0) {
            $text = e($part);
            $html .= $style === [] || $part === '' ? $text : '<span style="' . implode(';', $style) . '">' . $text . '</span>';

            continue;
        }
        $codes = $part === '' ? ['0'] : explode(';', $part);
        while ($codes !== []) {
            $code = array_shift($codes);
            if ($code === '38' && ($codes[0] ?? '') === '2') {
                [, $r, $g, $b] = array_pad(array_splice($codes, 0, 4), 4, '0');
                $style['color'] = 'color:rgb(' . (int) $r . ',' . (int) $g . ',' . (int) $b . ')';
            } elseif ($code === '0') {
                $style = [];
            } elseif ($code === '1') {
                $style['weight'] = 'font-weight:700';
            } elseif ($code === '2') {
                $style['opacity'] = 'opacity:.55';
            } elseif ($code === '3') {
                $style['italic'] = 'font-style:italic';
            }
        }
    }

    return $html;
}

/** A terminal transcript: the command as typed, then its output. */
function terminal(string $command, string $output, bool $ansi = false): string
{
    return '<div class="terminal"><pre><span class="prompt" aria-hidden="true">$ </span>' . e($command) . "\n" . ($ansi ? ansi_to_html($output) : e($output)) . '</pre></div>';
}

/** What the try-it form holds before anyone types into it. */
const TRY_SAMPLE = <<<'PHP'
    <?php

    enum Status: string
    {
        case Draft = 'draft';
        case Sent = 'sent';

        public function label(): string
        {
            return ucfirst($this->value);
        }
    }
    PHP;

/** The block options the try-it form offers: RenderOptions flag => label. */
const TRY_FLAGS = [
    'lineNumbers' => 'line numbers',
    'bracketPairs' => 'bracket pairs',
    'indentGuides' => 'indent guides',
    'wrap' => 'wrap',
];

/**
 * The try-it form's fields, each checked against what the library knows; anything else
 * falls back to a default. No value from the request ever names a file.
 *
 * @param array<array-key, mixed> $input
 * @return array{code: ?string, lang: string, theme: string, flags: list<string>}
 */
function try_input(array $input): array
{
    $pick = static fn (mixed $value, array $allowed, string $fallback): string => is_string($value) && in_array($value, $allowed, true) ? $value : $fallback;

    return [
        'code' => is_string($input['code'] ?? null) ? $input['code'] : null,
        'lang' => $pick($input['lang'] ?? null, highlighter()->languages()->ids(), 'php'),
        'theme' => $pick($input['theme'] ?? null, Themes::names(), 'auto'),
        'flags' => array_values(array_filter(array_keys(TRY_FLAGS), static fn (string $flag): bool => ($input[$flag] ?? null) === '1')),
    ];
}

/**
 * The block for a try-it request, or why there is none. The theme gets the class prefix
 * `try-`, so its stylesheet can sit on the page next to the site's own.
 *
 * @param array{code: ?string, lang: string, theme: string, flags: list<string>} $try
 * @return array{html: string, error: string}
 */
function try_render(array $try): array
{
    if ($try['code'] === null) {
        return ['html' => '', 'error' => ''];
    }
    if (strlen($try['code']) > TRY_LIMIT) {
        return [
            'html' => '',
            'error' =>
                'That is ' . number_format(strlen($try['code'])) . ' bytes. The form takes up to ' . number_format(TRY_LIMIT) . ' bytes (20 KB); the library itself has no limit.',
        ];
    }
    $theme = (Themes::byName($try['theme']) ?? Themes::auto())->withClassPrefix('try-');
    $flags = array_fill_keys($try['flags'], true);
    $options = $flags === [] ? null : new RenderOptions(...$flags);
    $highlighter = new Highlighter(highlighter()->languages(), $theme);
    $html = timed(static fn (): string => $highlighter->block($try['code'], $try['lang'], $options));

    return ['html' => '<style>' . $theme->css . '</style>' . $html, 'error' => ''];
}

/** A link to a file in the repository's docs/ folder. */
function doc(string $file, string $label, string $anchor = ''): string
{
    return '<a href="' . e(DOCS . $file . ($anchor !== '' ? '#' . $anchor : '')) . '">' . e($label) . '</a>';
}

/**
 * Renders pages/<name>.php inside the layout. A page sets $title and $lede and echoes
 * its body.
 *
 * @param array<string, mixed> $vars
 */
function render(string $name, string $path, array $vars = []): void
{
    $title = '';
    $lede = '';
    $head = '';
    extract($vars);
    ob_start();
    require __DIR__ . '/pages/' . $name . '.php';
    $content = (string) ob_get_clean();
    require __DIR__ . '/partials/layout.php';
}
