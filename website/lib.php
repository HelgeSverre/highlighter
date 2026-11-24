<?php

declare(strict_types=1);

/*
 * The helpers every page of the site uses. Every code sample on the site goes through
 * code() or blocks(), so it is highlighted by the library when the page is requested.
 */

use HelgeSverre\Highlighter\Bridge\BlockOptions;
use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Cli\Command;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\AnsiRenderer;
use HelgeSverre\Highlighter\Renderer\FontRenderer;
use HelgeSverre\Highlighter\Renderer\JsonRenderer;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Renderer\SvgRenderer;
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
    '/playground' => ['Playground', 'playground'],
];

/** The playground takes at most this many bytes of code. */
const PLAYGROUND_LIMIT = 20 * 1024;

/** The playground's renderers: name => label. PNG needs a font file, so it is not offered. */
const RENDERERS = [
    'span' => 'HTML spans',
    'font' => 'HTML <font>',
    'ansi' => 'ANSI',
    'json' => 'JSON tokens',
    'svg' => 'SVG',
];

/** Block options as form controls: the flags are checkboxes, the rest text fields. */
const BLOCK_FLAGS = [
    'lineNumbers' => 'line numbers',
    'wrap' => 'wrap',
    'languageBadge' => 'badge',
    'copyButton' => 'copy button',
    'bracketPairs' => 'bracket pairs',
    'indentGuides' => 'indent guides',
];

const BLOCK_TEXTS = [
    'title' => 'title',
    'fileName' => 'file name',
    'highlight' => 'highlight',
    'focus' => 'focus',
    'collapse' => 'collapse',
];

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

/** A highlighted block in the site's frame. */
function code(string $language, string $source, ?RenderOptions $options = null): string
{
    return frame(highlighter()->block($source, $language, $options));
}

/** The site's frame around a block: a hairline, the monospace font and the code size. */
function frame(string $block): string
{
    return '<div class="code">' . $block . '</div>';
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

/**
 * The block options a form sent. Without the form's `set` field, $defaults. Flags are on
 * or off; texts are kept as typed, at most 120 bytes. CodeBlocks and BlockOptions read
 * them as the bridges read options from content: what they cannot read is dropped, and
 * nothing here can throw.
 *
 * @param array<array-key, mixed> $input
 * @param array<string, bool|string> $defaults
 * @return array<string, bool|string>
 */
function block_state(array $input, array $defaults = []): array
{
    if (($input['set'] ?? null) !== '1') {
        return $defaults + array_fill_keys(array_keys(BLOCK_FLAGS), false) + array_fill_keys(array_keys(BLOCK_TEXTS), '');
    }
    $state = [];
    foreach (array_keys(BLOCK_FLAGS) as $flag) {
        $state[$flag] = ($input[$flag] ?? null) === '1';
    }
    foreach (array_keys(BLOCK_TEXTS) as $text) {
        $state[$text] = is_string($input[$text] ?? null) ? substr($input[$text], 0, 120) : '';
    }

    return $state;
}

/**
 * The options that are set, for CodeBlocks::block() and BlockOptions::resolve().
 *
 * @param array<string, bool|string> $state
 * @return array<string, bool|string>
 */
function block_given(array $state): array
{
    return array_filter($state, static fn (bool|string $value): bool => $value !== false && $value !== '');
}

/**
 * The playground's fields, each checked against what the library knows; anything else
 * falls back to a default. No value from the request ever names a file.
 *
 * @param array<array-key, mixed> $input
 * @return array{code: string, lang: string, theme: string, renderer: string, block: array<string, bool|string>, loaded: bool}
 */
function playground_input(array $input): array
{
    $pick = static fn (mixed $value, array $allowed, string $fallback): string => is_string($value) && in_array($value, $allowed, true) ? $value : $fallback;
    $lang = $pick($input['lang'] ?? null, highlighter()->languages()->ids(), 'php');
    $code = is_string($input['code'] ?? null) ? $input['code'] : null;
    $load = $code === null || ($input['load'] ?? null) === '1';
    if ($load) {
        $sample = samples()[$lang] ?? null;
        $code = $sample !== null ? (string) file_get_contents($sample) : '';
    }

    return [
        'code' => (string) $code,
        'lang' => $lang,
        'theme' => $pick($input['theme'] ?? null, Themes::names(), 'auto'),
        'renderer' => $pick($input['renderer'] ?? null, array_keys(RENDERERS), 'span'),
        'block' => block_state($input),
        'loaded' => $load,
    ];
}

/**
 * The playground's output: what the renderer emitted, a view of it the page can show,
 * and the token stream. The shown view uses the theme under the class prefix `pg-`,
 * so its stylesheet sits next to the site's own; the raw output keeps `hl-`.
 *
 * @param array{code: string, lang: string, theme: string, renderer: string, block: array<string, bool|string>, loaded: bool} $playground
 * @return array{error: string, shown: string, raw: string, rawLanguage: string, tokens: list<array{string, string}>, more: int}
 */
function playground_render(array $playground): array
{
    $result = ['error' => '', 'shown' => '', 'raw' => '', 'rawLanguage' => 'text', 'tokens' => [], 'more' => 0];
    $code = $playground['code'];
    if (strlen($code) > PLAYGROUND_LIMIT) {
        return ['error' => 'That is ' . number_format(strlen($code)) . ' bytes; the playground takes up to ' . number_format(PLAYGROUND_LIMIT) . ' (20 KB).'] + $result;
    }
    if (trim($code) === '') {
        return ['error' => 'Nothing to highlight. Type or paste code, or load the sample for this language.'] + $result;
    }

    $registry = highlighter()->languages();
    $theme = Themes::byName($playground['theme']) ?? Themes::auto();
    $shownTheme = $theme->withClassPrefix('pg-');
    $lang = $playground['lang'];
    $options = BlockOptions::resolve(block_given($playground['block']), substr_count($code, "\n") + 1);
    $highlighter = new Highlighter($registry, $theme);
    $paper = 'background:' . $theme->background . ';color:' . $theme->plain()->color;

    try {
        [$raw, $shown, $rawLanguage] = match ($playground['renderer']) {
            'font' => [$out = $highlighter->highlight($code, $lang, new FontRenderer($theme)), '<pre class="pg-pre" style="' . $paper . '">' . $out . '</pre>', 'html'],
            'ansi' => [
                $out = $highlighter->highlight($code, $lang, new AnsiRenderer($theme)),
                '<div class="pg-terminal" data-ansi="'
                    . base64_encode($out)
                    . '" data-background="'
                    . $theme->background
                    . '" data-foreground="'
                    . $theme->plain()->color
                    . '">'
                    . '<pre class="pg-pre" style="'
                    . $paper
                    . '">'
                    . ansi_to_html($out)
                    . '</pre></div>',
                'text',
            ],
            'json' => [$out = $highlighter->highlight($code, $lang, new JsonRenderer()), code('json', $out), 'json'],
            'svg' => [$out = $highlighter->highlight($code, $lang, new SvgRenderer($theme, $options)), '<div class="figure-svg">' . $out . '</div>', 'xml'],
            default => [
                $highlighter->block($code, $lang, $options),
                '<style>' . $shownTheme->css . '</style>' . frame(new Highlighter($registry, $shownTheme)->block($code, $lang, $options)),
                'html',
            ],
        };
    } catch (Throwable $exception) {
        return ['error' => 'Highlighting failed: ' . $exception->getMessage()] + $result;
    }

    $tokens = [];
    foreach (highlighter()->tokens($code, $lang) as $token) {
        $tokens[] = [$token->kind->value, $token->text];
    }
    $limit = 2000;

    return [
        'error' => '',
        'shown' => $shown,
        // Escape bytes are shown as the symbol for them, so the raw view stays text.
        'raw' => str_replace("\e", '␛', $raw),
        'rawLanguage' => $rawLanguage,
        'tokens' => array_slice($tokens, 0, $limit),
        'more' => max(0, count($tokens) - $limit),
    ];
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
    $wide = false;
    extract($vars);
    ob_start();
    require __DIR__ . '/pages/' . $name . '.php';
    $content = (string) ob_get_clean();
    require __DIR__ . '/partials/layout.php';
}
