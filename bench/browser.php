<?php

declare(strict_types=1);

/*
 * What a browser spends on a large block: HTML parse, style and layout for 3,500
 * lines of PHP in one block, as this library and tempest/highlight render it.
 *
 *   php -S localhost:8771 bench/browser.php
 *
 * then open each variant and read the result it prints (the best of 15 runs):
 *
 *   /?v=flat      this library, block() without options
 *   /?v=lines     this library, block() with line numbers
 *   /?v=mode      this library, block() in line mode without line numbers
 *   /?v=tempest   tempest/highlight in a <pre>
 *   /?v=gutter    tempest/highlight with its gutter
 *   /?v=hlphp     highlight.php in a <pre><code>
 *
 * Each variant is a page of its own, so only its own stylesheet is loaded.
 */

use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use Highlight\Highlighter as HighlightPhp;
use Tempest\Highlight\Highlighter as Tempest;

require dirname(__DIR__) . '/vendor/autoload.php';

$sample = rtrim((string) file_get_contents(dirname(__DIR__) . '/examples/sample.php'));
$lines = explode("\n", $sample);
$code = implode("\n", array_slice(array_merge(...array_fill(0, (int) ceil(3_500 / count($lines)), $lines)), 0, 3_500));

$variant = is_string($_GET['v'] ?? null) ? $_GET['v'] : 'flat';
$highlighter = new Highlighter();
$tempestCss = dirname(__DIR__) . '/vendor/tempest/highlight/src/Themes/Css/github-dark-default.css';
$highlightPhpCss = dirname(__DIR__) . '/vendor/scrivo/highlight.php/styles/github.css';
[$css, $html] = match ($variant) {
    'lines' => [$highlighter->css(), $highlighter->block($code, 'php', new RenderOptions(lineNumbers: true))],
    'mode' => [$highlighter->css(), $highlighter->block($code, 'php', new RenderOptions())],
    'tempest' => [(string) file_get_contents($tempestCss), '<pre>' . new Tempest()->parse($code, 'php') . '</pre>'],
    'gutter' => [
        (string) file_get_contents($tempestCss),
        '<pre>'
            . new Tempest()
                ->withGutter()
                ->parse($code, 'php')
            . '</pre>',
    ],
    'hlphp' => [
        (string) file_get_contents($highlightPhpCss),
        '<pre><code class="hljs php">' . new HighlightPhp()->highlight('php', $code)->value . '</code></pre>',
    ],
    default => [$highlighter->css(), $highlighter->block($code, 'php')],
};

header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="en">
<meta charset="utf-8">
<title>browser benchmark: <?= htmlspecialchars($variant) ?></title>
<style><?= $css ?></style>
<pre id="result">running…</pre>
<script>
  const html = <?= json_encode($html, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
  const run = () => {
    const host = document.createElement("div");
    document.body.append(host);
    const start = performance.now();
    host.innerHTML = html;
    host.getBoundingClientRect(); // forces style and layout
    const time = performance.now() - start;
    host.remove();
    return time;
  };
  requestAnimationFrame(() => {
    run(); // warm-up
    const times = Array.from({ length: 15 }, run);
    window.benchResult = Math.min(...times);
    document.getElementById("result").textContent = `<?= htmlspecialchars($variant) ?>: ${window.benchResult.toFixed(1)} ms`;
  });
</script>
