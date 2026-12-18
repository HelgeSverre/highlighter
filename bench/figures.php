<?php

declare(strict_types=1);

/*
 * The timings the README quotes besides `composer bench` and `composer compare`:
 *
 *   composer figures
 *
 * Every figure is the best of many runs, so a busy machine shifts it less than a mean.
 * Run it with OPcache and JIT off, as the README states.
 */

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Highlighter;
use Highlight\Highlighter as HighlightPhp;
use Tempest\Highlight\Highlighter as Tempest;

$started = hrtime(true);
require dirname(__DIR__) . '/vendor/autoload.php';

// The first block in a process loads and compiles the classes it needs: without
// OPcache that is paid on every request.
$examples = dirname(__DIR__) . '/examples/';
$php = rtrim(str_replace("\r\n", "\n", (string) file_get_contents($examples . 'sample.php')));
// sample.php is shorter than 40 lines: it goes on with its code again, without a second open tag.
$lines = explode("\n", $php);
$snippet = implode("\n", array_slice([...$lines, ...array_slice($lines, 1), ...array_slice($lines, 1)], 0, 40));
$firstStart = hrtime(true);
(void) new Highlighter()->block($snippet, 'php');
$first = (hrtime(true) - $firstStart) / 1e6;

/** The best time of $times runs of $run, in milliseconds. */
function best(callable $run, int $times): float
{
    $best = INF;
    for ($i = 0; $i < $times; $i++) {
        $start = hrtime(true);
        $run();
        $best = min($best, (hrtime(true) - $start) / 1e6);
    }

    return $best;
}

$highlighter = new Highlighter();
$registry = $highlighter->languages();

// A 40-line snippet as a block.
$snippetTime = best(static fn () => $highlighter->block($snippet, 'php'), 500);

// A Markdown page's code: 40 fenced blocks of 5 lines, taken from the samples in turn,
// rendered the way the bridges render them.
$blocks = new CodeBlocks($highlighter);
$fences = [];
foreach (['php', 'js', 'ts', 'py', 'sh', 'json', 'yaml', 'css', 'html', 'sql'] as $extension) {
    $source = (string) file_get_contents($examples . 'sample.' . $extension);
    $lines = array_values(array_filter(explode("\n", $source), static fn (string $line): bool => trim($line) !== ''));
    for ($at = 0; count($fences) < 40 && ($at + 5) <= count($lines) && $at < 20; $at += 5) {
        $fences[] = [implode("\n", array_slice($lines, $at, 5)), $registry->detect('sample.' . $extension) ?? 'text'];
    }
}
$fences = array_slice([...$fences, ...$fences], 0, 40); // the samples give 38; two repeat
$pageTime = best(static function () use ($blocks, $fences): void {
    foreach ($fences as [$code, $language]) {
        (void) $blocks->block($code, $language);
    }
}, 300);

// Reading one cached block back from disk.
$cached = tempnam(sys_get_temp_dir(), 'hl-');
file_put_contents($cached, $blocks->block($fences[0][0], $fences[0][1]));
$readTime = best(static fn () => file_get_contents($cached), 2000);
unlink($cached);

// A cold highlighter: construct one and highlight the first 640 bytes or less of sample.php, cut at a line end.
$small = substr($php, 0, (int) strrpos(substr($php, 0, 640), "\n"));
$cold = best(static fn () => new Highlighter()->highlight($small, 'php'), 500);
$tempestCold = class_exists(Tempest::class) ? best(static fn () => new Tempest()->parse($small, 'php'), 500) : NAN;
$highlightPhpCold = class_exists(HighlightPhp::class) ? best(static fn () => new HighlightPhp()->highlight('php', $small)->value, 500) : NAN;

printf("first block in a fresh process (class loading included): %.2f ms\n", $first);
printf("%d-line PHP snippet as a block:                          %.3f ms\n", substr_count($snippet, "\n") + 1, $snippetTime);
printf("40 fenced blocks of 5 lines:                             %.3f ms (%.4f ms a block)\n", $pageTime, $pageTime / 40);
printf("reading one cached block from disk:                      %.4f ms\n", $readTime);
printf("cold start, %d-byte PHP snippet:                        %.3f ms (tempest: %.3f ms, highlight.php: %.3f ms)\n\n", strlen($small), $cold, $tempestCold, $highlightPhpCold);

// About 30 KB of every sample, as bench/compare.php times the languages it compares.
$compared = ['php', 'blade', 'twig', 'html', 'xml', 'css', 'js', 'ts', 'jsx', 'json', 'yaml', 'markdown', 'python', 'go', 'rust', 'sql', 'bash', 'sema'];
$seen = [];
foreach (glob($examples . 'sample.*') ?: [] as $file) {
    $id = $registry->detect(basename($file));
    if ($id === null || $id === 'text' || array_key_exists($id, $seen) || in_array($id, $compared, true)) {
        continue;
    }
    $seen[$id] = true;
    $source = rtrim(str_replace("\r\n", "\n", (string) file_get_contents($file)));
    $code = str_repeat($source . "\n", (int) max(1, ceil(30_000 / strlen($source))));
    printf("%-11s %4.1f ms\n", $id, best(static fn () => $highlighter->highlight($code, $id), 15));
}

printf("\n(total %.1f s)\n", (hrtime(true) - $started) / 1e9);
