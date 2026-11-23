<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\AnsiRenderer;
use HelgeSverre\Highlighter\Renderer\FontRenderer;
use HelgeSverre\Highlighter\Renderer\JsonRenderer;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Theme\Theme;
use HelgeSverre\Highlighter\Theme\Themes;

require __DIR__ . '/../vendor/autoload.php';

/** Language id => the example file extension under examples/. */
const EXAMPLE_EXT = [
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

const RENDERERS = [
    'span' => 'HTML <span> + CSS',
    'font' => 'Inline <font> tags',
    'ansi' => 'ANSI (terminal)',
    'json' => 'JSON token stream',
];

// The demo's own static files, served through this script so the page works the same
// at "/" (public/ as the document root) and at "/demo" (behind website/router.php).
const ASSETS = [
    'xterm.js' => ['assets/xterm/xterm.min.js', 'text/javascript; charset=utf-8'],
    'xterm.css' => ['assets/xterm/xterm.min.css', 'text/css; charset=utf-8'],
];

if (array_key_exists('asset', $_GET)) {
    $asset = is_string($_GET['asset']) ? ASSETS[$_GET['asset']] ?? null : null;
    if ($asset === null) {
        http_response_code(404);
        exit();
    }
    header('Content-Type: ' . $asset[1]);
    header('Cache-Control: public, max-age=604800');
    readfile(__DIR__ . '/' . $asset[0]);
    exit();
}

// The page loads with GET; live updates POST, so large inputs are not cut off by URL limits.
$input = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? $_POST : $_GET;

$themeName = pick($input['theme'] ?? null, Themes::names(), 'github-dark');
$theme = Themes::byName($themeName) ?? Themes::default();
$highlighter = new Highlighter(theme: $theme);
$languageIds = $highlighter->languages()->ids();

$lang = pick($input['lang'] ?? null, $languageIds, 'php');
$rendererName = pick($input['renderer'] ?? null, array_keys(RENDERERS), 'span');
// Line mode and the block options apply to the <span> renderer only.
$lineNumbers = array_key_exists('lines', $input);
$bracketPairs = array_key_exists('brackets', $input);
$indentGuides = array_key_exists('guides', $input);
$blockOptions = $lineNumbers || $bracketPairs || $indentGuides
    ? new RenderOptions(lineNumbers: $lineNumbers, bracketPairs: $bracketPairs, indentGuides: $indentGuides)
    : null;

$code = is_string($input['code'] ?? null) ? $input['code'] : '';
if (array_key_exists('load', $input) || trim($code) === '') {
    $code = load_example($lang);
}
if (strlen($code) > 200_000) {
    $code = substr($code, 0, 200_000); // demo guardrail
}

// Run the engine once; keep both the raw emitted bytes and a browser-displayable form.
$failure = null;
try {
    $emitted = match ($rendererName) {
        'font' => $highlighter->highlight($code, $lang, new FontRenderer($theme)),
        'ansi' => $highlighter->highlight($code, $lang, new AnsiRenderer($theme)),
        'json' => $highlighter->highlight($code, $lang, new JsonRenderer()),
        default => $highlighter->block($code, $lang, $blockOptions),
    };
} catch (Throwable $e) {
    http_response_code(500);
    $emitted = '';
    $failure = 'Highlighting failed: ' . $e->getMessage();
}

[$display, $rawLabel] = $failure !== null
    ? ['<pre class="output-code">' . e($failure) . '</pre>', 'Error']
    : present($rendererName, $emitted, $theme);

if (array_key_exists('ajax', $input)) {
    header('Content-Type: application/json');
    echo json_encode([
        'code' => $code,
        'lang' => $lang,
        'display' => $display,
        'rawLabel' => $rawLabel,
        'emitted' => $rendererName === 'ansi' ? str_replace("\e", '␛', $emitted) : $emitted,
        'css' => $highlighter->css(),
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    exit();
}

/** Render the emitted output into something the browser can show for each renderer. */
function present(string $rendererName, string $emitted, Theme $theme): array
{
    // The span renderer's block styles itself through the theme stylesheet (dark
    // palette included). The other renderers carry inline colors from the theme's
    // light palette, so their preview is pinned to that palette's background.
    $inline = '<pre class="output-code" style="background:' . $theme->background . ';color:' . $theme->plain()->color . '">';

    return match ($rendererName) {
        'font' => [$inline . $emitted . '</pre>', 'Emitted HTML'],
        // A real terminal emulator (xterm.js) renders the escapes in the browser. The
        // server-side conversion inside is the fallback when the script cannot load.
        'ansi' => [
            '<div class="terminal" data-ansi="'
                . base64_encode($emitted)
                . '" data-background="'
                . $theme->background
                . '" data-foreground="'
                . $theme->plain()->color
                . '">'
                . $inline
                . ansi_to_html($emitted)
                . '</pre></div>',
            'Emitted ANSI (escapes shown as ␛)',
        ],
        'json' => [$inline . e($emitted) . '</pre>', 'Emitted JSON'],
        default => [$emitted, 'Emitted HTML'],
    };
}

/** Convert the ANSI renderer's SGR escapes into inline-styled spans for preview. */
function ansi_to_html(string $ansi): string
{
    $style = '';
    $html = '';
    $parts = preg_split('/\e\[([0-9;]*)m/', $ansi, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
    foreach ($parts as $i => $part) {
        if (($i % 2) === 1) {
            $style = sgr_to_css($part);

            continue;
        }
        if ($part === '') {
            continue;
        }
        $escaped = htmlspecialchars($part, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html .= $style !== '' ? "<span style=\"{$style}\">{$escaped}</span>" : $escaped;
    }

    return $html;
}

function sgr_to_css(string $params): string
{
    if ($params === '' || $params === '0') {
        return '';
    }
    $codes = explode(';', $params);
    $css = '';
    for ($i = 0, $n = count($codes); $i < $n; $i++) {
        if ($codes[$i] === '38' && ($codes[$i + 1] ?? '') === '2') {
            $r = (int) ($codes[$i + 2] ?? 0);
            $g = (int) ($codes[$i + 3] ?? 0);
            $b = (int) ($codes[$i + 4] ?? 0);
            $css .= "color:rgb({$r},{$g},{$b});";
            $i += 4;
        } elseif ($codes[$i] === '1') {
            $css .= 'font-weight:bold;';
        } elseif ($codes[$i] === '3') {
            $css .= 'font-style:italic;';
        }
    }

    return $css;
}

function load_example(string $lang): string
{
    $ext = EXAMPLE_EXT[$lang] ?? null;
    if ($ext === null) {
        return '';
    }

    $file = __DIR__ . "/../examples/sample.{$ext}";

    return is_readable($file) ? (string) file_get_contents($file) : '';
}

/** @param list<string> $allowed */
function pick(mixed $value, array $allowed, string $fallback): string
{
    return is_string($value) && in_array($value, $allowed, true) ? $value : $fallback;
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Highlighter Demo</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&family=JetBrains+Mono:ital,wght@0,400..800;1,400..800&display=swap" rel="stylesheet">
<style>
  :root {
    --brand: #facc15;
    --brand-dark: #eab308;
    --ink: #18181b;
    --muted: #71717a;
    --line: #e4e4e7;
    --panel: #ffffff;
    --bg: #fafafa;
    --accent: #bef264;
    --mono: "JetBrains Mono", ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;
    --code-font-size: 14px;
    --code-line-height: 22px;
    --code-padding: 1.5rem;
  }
  @media (prefers-color-scheme: dark) {
    :root {
      --ink: #f4f4f5;
      --muted: #a1a1aa;
      --line: #27272a;
      --panel: #18181b;
      --bg: #09090b;
      --accent: #bef264;
    }
  }
  * { box-sizing: border-box; }
  html, body { height: 100%; margin: 0; }
  body {
    background: var(--bg);
    color: var(--ink);
    font: 14px/1.6 Inter, system-ui, -apple-system, sans-serif;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    -webkit-font-smoothing: antialiased;
  }
  header {
    padding: 1.5rem 2rem;
    border-bottom: 1px solid var(--line);
    background: var(--panel);
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 2rem;
    flex-shrink: 0;
  }
  .brand {
    margin: 0;
    font-size: 1.25rem;
    font-weight: 700;
    letter-spacing: -0.02em;
    display: flex;
    align-items: center;
    color: var(--ink);
    text-decoration: none;
    gap: 0.5rem;
  }
  .logo-mark {
    font-family: var(--mono);
    font-weight: 900;
    color: var(--brand);
    font-size: 1.25rem;
  }
  .brand a {
    color: inherit;
    text-decoration: none;
  }
  .brand a:hover { opacity: 0.8; }
  .brand .slash { color: var(--muted); margin: 0 0.25rem; font-weight: 400; }
  
  main {
    flex: 1;
    display: flex;
    flex-direction: column;
    padding: 1.5rem;
    min-height: 0;
  }
  form { display: contents; }
  .controls {
    display: flex; flex-wrap: wrap; gap: 1rem 1.5rem; align-items: center;
  }
  .field { display: flex; align-items: center; gap: 0.75rem; }
  .field label { font-size: 0.625rem; text-transform: uppercase; letter-spacing: 0.1em; color: var(--muted); font-weight: 800; }
  select, button, input[type="checkbox"] {
    font: inherit; font-size: 0.8125rem; padding: 0.5rem 0.75rem;
    border: 1px solid var(--line); border-radius: 0.5rem; background: var(--panel); color: var(--ink);
    outline: none;
    transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
  }
  select:hover, button:hover {
    border-color: var(--muted);
  }
  select:focus-visible, button:focus-visible, input:focus-visible {
    border-color: var(--brand);
    box-shadow: 0 0 0 3px rgba(250, 204, 21, 0.2);
  }
  label.check { cursor: pointer; display: flex; align-items: center; gap: 0.5rem; font-size: 0.8125rem; color: var(--ink); font-weight: 500; }
  label.check .hint { color: var(--muted); font-size: 0.625rem; font-weight: 700; }
  
  button { cursor: pointer; font-weight: 600; }
  button:hover { background: var(--bg); }
  button.primary { 
    background: var(--brand); 
    color: var(--ink); 
    border-color: var(--brand);
    padding: 0.625rem 1.5rem;
    box-shadow: 0 4px 6px -1px rgba(250, 204, 21, 0.2);
  }
  button.primary:hover { 
    background: var(--brand-dark); 
    border-color: var(--brand-dark); 
    transform: translateY(-1px);
    box-shadow: 0 10px 15px -3px rgba(250, 204, 21, 0.3);
  }
  .js-enabled button.primary { display: none; }
  button.ghost { background: transparent; border: 1px solid transparent; padding: 0.5rem 0.75rem; color: var(--muted); font-size: 0.75rem; }
  button.ghost:hover { color: var(--ink); background: var(--bg); border-color: var(--line); }

  .grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 1.5rem;
    flex: 1;
    min-height: 0;
    margin-top: 1.5rem;
  }
  @media (max-width: 900px) {
    .grid { grid-template-columns: 1fr; overflow-y: auto; }
    body { overflow-y: auto; height: auto; }
    html { height: auto; }
  }
  .panel {
    display: flex;
    flex-direction: column;
    border: 1px solid var(--line);
    border-radius: 1rem;
    overflow: hidden;
    background: var(--panel);
    min-height: 0;
    box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);
  }
  .panel-head {
    display: flex; justify-content: space-between; align-items: center;
    padding: 0.75rem 1.25rem; border-bottom: 1px solid var(--line);
    font-size: 0.625rem; text-transform: uppercase; letter-spacing: 0.1em; color: var(--muted);
    background: var(--bg);
    font-weight: 800;
  }
  .panel-actions { display: flex; align-items: center; gap: 0.5rem; }
  .btn-action {
    background: var(--panel); border: 1px solid var(--line); border-radius: 0.375rem;
    color: var(--muted); font-size: 0.625rem; padding: 0.25rem 0.625rem; cursor: pointer;
    text-transform: uppercase; font-weight: 800; transition: all 0.2s;
  }
  .btn-action:hover, .btn-action:focus-visible { border-color: var(--muted); color: var(--ink); }
  .btn-action.active { background: var(--brand); color: white; border-color: var(--brand); }
  
  .output-stack { flex: 1; display: flex; flex-direction: column; overflow: hidden; }
  
  textarea {
    flex: 1; width: 100%; resize: none; border: 0; outline: 0;
    padding: var(--code-padding); font-family: var(--mono); font-size: var(--code-font-size); line-height: var(--code-line-height);
    color: var(--ink); background: transparent; tab-size: 4;
  }
  textarea:focus-visible { box-shadow: inset 0 0 0 1px var(--line); }

  .output {
    flex: 1;
    overflow: auto;
    display: flex;
  }
  .raw-output {
    margin: 0; padding: var(--code-padding); font-family: var(--mono); font-size: var(--code-font-size); line-height: var(--code-line-height);
    white-space: pre; tab-size: 4; flex: 1; overflow: auto; background: #0d1117; color: #e6edf3;
  }
.output-code {
  flex: 1;
  margin: 0;
  padding: var(--code-padding);
  font-family: var(--mono);
  font-size: var(--code-font-size);
  line-height: var(--code-line-height);
  white-space: pre;
  tab-size: 4;
}
/* The theme stylesheet pads the code and scrolls the block; only its size and font are set here. */
.output > .hl-block {
  flex: 1;
  --hl-block-margin: 0;
  --hl-code-padding-block: var(--code-padding);
  --hl-code-padding-inline: var(--code-padding);
  --hl-scroll-tab-size: 4;
  font-family: var(--mono);
  font-size: var(--code-font-size);
  line-height: var(--code-line-height);
}
.output > .terminal {
  flex: 1;
  padding: var(--code-padding);
  overflow: auto;
}
.output > .terminal > .output-code {
  padding: 0;
}
.output pre * {
  font-family: inherit;
  font-size: inherit;
  line-height: inherit;
}
</style>
<?php /* The complete stylesheet for the active theme: container, tokens, line rules, dark palette. */ ?>
<style id="theme-css"><?= $highlighter->css() ?></style>
<?php /* xterm.js renders the ANSI renderer's output in a real terminal emulator. */ ?>
<link rel="stylesheet" href="?asset=xterm.css">
<script src="?asset=xterm.js" defer></script>
<script>
// Replace each ANSI preview with a terminal showing the exact bytes the renderer emitted.
function mountTerminals() {
    if (typeof Terminal === 'undefined') return; // script blocked or offline: keep the fallback

    document.querySelectorAll('.terminal[data-ansi]').forEach((host) => {
        const bytes = Uint8Array.from(atob(host.dataset.ansi), (c) => c.charCodeAt(0));
        const text = new TextDecoder().decode(bytes);
        const lines = text.replace(/\x1b\[[0-9;]*m/g, '').split('\n');
        const styles = getComputedStyle(document.documentElement);

        const terminal = new Terminal({
            rows: Math.max(lines.length, 1),
            cols: Math.max(80, ...lines.map((line) => line.length + 1)),
            convertEol: true,
            disableStdin: true,
            cursorBlink: false,
            cursorInactiveStyle: 'none',
            scrollback: 0,
            fontFamily: styles.getPropertyValue('--mono'),
            fontSize: parseInt(styles.getPropertyValue('--code-font-size'), 10) || 14,
            theme: { background: host.dataset.background, foreground: host.dataset.foreground, cursor: host.dataset.background },
        });

        host.removeAttribute('data-ansi');
        host.replaceChildren();
        host.style.background = host.dataset.background;
        terminal.open(host);
        terminal.write('\x1b[?25l' + text); // hide the cursor, then the output
    });
}
async function update(loadExample = false) {
    const form = document.querySelector('form');
    const formData = new FormData(form);
    const params = new URLSearchParams(formData);
    params.set('ajax', '1');
    if (loadExample) params.set('load', '1');

    // POST, so large inputs are not limited by URL length. The server answers with
    // JSON on failure too; a dropped connection or anything else is reported in place.
    let data;
    try {
        const response = await fetch(location.pathname, { method: 'POST', body: params });
        data = await response.json();
    } catch (error) {
        document.querySelector('.output').textContent = 'Request failed: ' + error.message;
        return;
    }

    if (loadExample) {
        document.querySelector('textarea[name="code"]').value = data.code;
    }

    const output = document.querySelector('.output');
    output.innerHTML = data.display;
    mountTerminals();
    document.getElementById('theme-css').textContent = data.css;
    document.querySelector('.raw-output').textContent = data.emitted;
    document.querySelector('.panel:first-child .panel-head span:last-child').textContent = data.lang;
    const rendererSelect = document.getElementById('renderer');
    const rendererLabel = rendererSelect.options[rendererSelect.selectedIndex].text;
    document.querySelector('#output-panel .panel-actions > span').textContent = rendererLabel;
}

let timeout;
function debouncedUpdate() {
    clearTimeout(timeout);
    timeout = setTimeout(() => update(), 200);
}

document.addEventListener('DOMContentLoaded', () => {
    mountTerminals();
    document.body.classList.add('js-enabled');
    const textarea = document.querySelector('textarea[name="code"]');
    textarea.addEventListener('input', debouncedUpdate);

    // Auto-update on control changes
    document.querySelectorAll('select, input[type="checkbox"]').forEach(el => {
        el.addEventListener('change', (e) => {
            const isLang = e.target.id === 'lang';
            update(isLang);
        });
    });

    const toggleRaw = document.getElementById('toggle-raw');
    const copyBtn = document.getElementById('copy-btn');
    const outputDiv = document.querySelector('.output');
    const rawOutputPre = document.querySelector('.raw-output');

    toggleRaw.addEventListener('click', () => {
        const isRaw = rawOutputPre.style.display !== 'none';
        if (isRaw) {
            rawOutputPre.style.display = 'none';
            outputDiv.style.display = 'block';
            toggleRaw.classList.remove('active');
            copyBtn.style.display = 'none';
        } else {
            rawOutputPre.style.display = 'block';
            outputDiv.style.display = 'none';
            toggleRaw.classList.add('active');
            copyBtn.style.display = 'inline-block';
        }
    });

    copyBtn.addEventListener('click', () => {
        navigator.clipboard.writeText(rawOutputPre.textContent);
        const originalText = copyBtn.textContent;
        copyBtn.textContent = 'Copied!';
        setTimeout(() => copyBtn.textContent = originalText, 1500);
    });
});
</script>
</head>
<body>
<form method="get" action="">
<header>
  <a href="/" class="brand">
    <div class="logo-mark">/</div>
    Highlighter
  </a>

    <div class="controls">
      <nav style="display: flex; gap: 1.5rem; margin-right: 1.5rem;">
        <a href="/extending.html" style="color: var(--muted); text-decoration: none; font-size: 0.875rem; font-weight: 600;">Docs</a>
        <a href="https://github.com/helgesverre/highlighter" style="color: var(--muted); text-decoration: none; font-size: 0.875rem; font-weight: 600;">GitHub</a>
      </nav>
      <div class="field">
        <label for="lang">Language</label>
        <select id="lang" name="lang">
          <?php foreach ($languageIds as $id): ?>
            <option value="<?= e($id) ?>"<?= $id === $lang ? ' selected' : '' ?>><?= e($id) ?></option>
          <?php endforeach ?>
        </select>
      </div>
      <div class="field">
        <label for="renderer">Renderer</label>
        <select id="renderer" name="renderer">
          <?php foreach (RENDERERS as $key => $label): ?>
            <option value="<?= e($key) ?>"<?= $key === $rendererName ? ' selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach ?>
        </select>
      </div>
      <div class="field">
        <label for="theme">Theme</label>
        <select id="theme" name="theme">
          <?php foreach (Themes::names() as $name): ?>
            <option value="<?= e($name) ?>"<?= $name === $themeName ? ' selected' : '' ?>><?= e($name) ?></option>
          <?php endforeach ?>
        </select>
      </div>
      <div class="field">
        <label class="check"><input type="checkbox" id="lines" name="lines" value="1"<?= $lineNumbers ? ' checked' : '' ?>> numbers <span class="hint">(span)</span></label>
        <label class="check"><input type="checkbox" id="brackets" name="brackets" value="1"<?= $bracketPairs ? ' checked' : '' ?>> brackets <span class="hint">(span)</span></label>
        <label class="check"><input type="checkbox" id="guides" name="guides" value="1"<?= $indentGuides ? ' checked' : '' ?>> guides <span class="hint">(span)</span></label>
      </div>
      <button type="submit" name="load" value="1" class="ghost" onclick="update(true); return false;" title="Replace the editor with this language's example">↺ Load example</button>
      <button type="submit" class="primary">Highlight</button>
    </div>
</header>

<main>
    <div class="grid">
      <div class="panel">
        <div class="panel-head"><span>Source</span><span><?= e($lang) ?></span></div>
        <textarea name="code" spellcheck="false" autocapitalize="off" autocomplete="off" placeholder="Paste code here..."><?= e($code) ?></textarea>
      </div>
      <div class="panel" id="output-panel">
        <div class="panel-head">
            <span>Output</span>
            <div class="panel-actions">
                <button type="button" class="btn-action" id="copy-btn" title="Copy raw output" style="display: none;">Copy</button>
                <button type="button" class="btn-action" id="toggle-raw" title="Toggle raw view">Raw</button>
                <span><?= e(RENDERERS[$rendererName]) ?></span>
            </div>
        </div>
        <div class="output-stack">
            <div class="output"><?= $display ?></div>
            <pre class="raw-output" style="display: none;"><?= e($rendererName === 'ansi' ? str_replace("\e", '␛', $emitted) : $emitted) ?></pre>
        </div>
      </div>
    </div>

</main>
</form>
</body>
</html>
