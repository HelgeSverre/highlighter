<?php

declare(strict_types=1);

/*
 * Compares this library with tempest/highlight and highlight.php on the examples/ samples.
 *
 *   composer compare            one row per language: time, spans, share of characters colored
 *   composer compare -- css go  the text that only one of the three colors, for those languages
 *
 * "Colored" is the share of non-whitespace characters inside a token span. It
 * measures coverage on our own samples, not correctness: a wrong color counts as
 * much as a right one, so read the per-language differences before drawing conclusions.
 * highlight.php has no grammar for blade or sema, which show n/a.
 */

use HelgeSverre\Highlighter\Highlighter;
use Highlight\Highlighter as HighlightPhp;
use Tempest\Highlight\Highlighter as Tempest;

require dirname(__DIR__) . '/vendor/autoload.php';

/** language id here => [sample file, language id in tempest/highlight, language id in highlight.php] */
const SAMPLES = [
    'php' => ['sample.php', 'php', 'php'],
    'blade' => ['sample.blade.php', 'blade', null],
    'twig' => ['sample.twig', 'twig', 'twig'],
    'html' => ['sample.html', 'html', 'html'],
    'xml' => ['sample.xml', 'xml', 'xml'],
    'css' => ['sample.css', 'css', 'css'],
    'js' => ['sample.js', 'js', 'js'],
    'ts' => ['sample.ts', 'ts', 'ts'],
    'jsx' => ['sample.jsx', 'jsx', 'jsx'],
    'json' => ['sample.json', 'json', 'json'],
    'yaml' => ['sample.yaml', 'yaml', 'yaml'],
    'markdown' => ['sample.md', 'md', 'md'],
    'python' => ['sample.py', 'python', 'python'],
    'go' => ['sample.go', 'go', 'go'],
    'rust' => ['sample.rs', 'rust', 'rust'],
    'sql' => ['sample.sql', 'sql', 'sql'],
    'bash' => ['sample.sh', 'bash', 'bash'],
    'sema' => ['sample.sema', 'sema', null],
];

/** The token class of every byte of the highlighted text ('' outside any span), and the text itself. */
function classes(string $html): array
{
    $classes = [];
    $text = '';
    $stack = [];
    foreach (preg_split('/(<[^>]+>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
        if ($part[0] !== '<') {
            $decoded = html_entity_decode($part, ENT_QUOTES | ENT_HTML5);
            $text .= $decoded;
            array_push($classes, ...array_fill(0, strlen($decoded), end($stack) ?: ''));
            continue;
        }
        if ($part[1] === '/') {
            array_pop($stack);
            continue;
        }
        // A span without a token class colors nothing: highlight.php wraps an embedded
        // language in one (`<span class="xml">`), with the colored tokens inside it.
        preg_match('/class="(?:hljs|hl)-([^"]*)"/', $part, $match);
        $stack[] = $match[1] ?? '';
    }

    return [$classes, $text];
}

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

function percent(bool $reproduces, int $colored, int $total): string
{
    return $reproduces ? sprintf('%d%%', (100 * $colored) / max(1, $total)) : 'alters text';
}

/** @param array<string, int> $counts */
function listing(array $counts): string
{
    arsort($counts);
    $items = [];
    foreach (array_slice($counts, 0, 20, true) as $item => $count) {
        $items[] = $item . ($count > 1 ? " ×{$count}" : '');
    }

    return $items === [] ? '(nothing)' : implode('   ', $items);
}

$ours = new Highlighter();
$tempest = new Tempest();
$highlightPhp = new HighlightPhp();
$details = array_slice($argv, 1);

if ($details === []) {
    printf("%-9s | %8s %8s %8s | %6s %6s %6s | %s\n", 'language', 'ours', 'tempest', 'hl.php', 'spans', 'spans', 'spans', 'colored (ours / tempest / hl.php)');
}

foreach (SAMPLES as $language => [$file, $tempestLanguage, $highlightPhpLanguage]) {
    if ($details !== [] && ! in_array($language, $details, true)) {
        continue;
    }

    $source = rtrim(str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__) . '/examples/' . $file)));
    [$mine, $myText] = classes($ours->highlight($source, $language));
    [$theirs, $theirText] = classes($tempest->parse($source, $tempestLanguage));
    $highlightPhpHtml = $highlightPhpLanguage === null ? '' : $highlightPhp->highlight($highlightPhpLanguage, $source)->value;
    [$highlightPhpClasses, $highlightPhpText] = $highlightPhpLanguage === null ? [[], null] : classes($highlightPhpHtml);

    $myOk = $myText === $source;
    $theirOk = $theirText === $source;
    $highlightPhpOk = $highlightPhpLanguage !== null && $highlightPhpText === $source;

    // Coverage, and the runs only one side colors. Skipped when a compared output does not reproduce the source.
    $total = 0;
    $coloredMine = 0;
    $coloredTheirs = 0;
    $coloredHighlightPhp = 0;
    $length = strlen($source);
    for ($i = 0; $i < $length; $i++) {
        if (trim($source[$i]) === '') {
            continue;
        }
        $total++;
        $coloredMine += $myOk && ($mine[$i] ?? '') !== '' ? 1 : 0;
        $coloredTheirs += $theirOk && ($theirs[$i] ?? '') !== '' ? 1 : 0;
        $coloredHighlightPhp += $highlightPhpOk && ($highlightPhpClasses[$i] ?? '') !== '' ? 1 : 0;
    }
    $coverage = implode(' / ', [
        percent($myOk, $coloredMine, $total),
        percent($theirOk, $coloredTheirs, $total),
        $highlightPhpLanguage === null ? 'n/a' : percent($highlightPhpOk, $coloredHighlightPhp, $total),
    ]);

    $comparable = $myOk && $theirOk && ($highlightPhpLanguage === null || $highlightPhpOk);
    $onlyMine = [];
    $onlyTempest = [];
    $onlyHighlightPhp = [];
    for ($i = 0; $comparable && $i < $length; $i = $end) {
        $end = $i + 1;
        if (trim($source[$i]) === '') {
            continue;
        }
        while (
            $end < $length
            && trim($source[$end]) !== ''
            && $mine[$end] === $mine[$i]
            && $theirs[$end] === $theirs[$i]
            && ($highlightPhpLanguage === null || $highlightPhpClasses[$end] === $highlightPhpClasses[$i])
        ) {
            $end++;
        }
        $mineColored = $mine[$i] !== '';
        $theirsColored = $theirs[$i] !== '';
        $highlightPhpColored = $highlightPhpLanguage !== null && $highlightPhpClasses[$i] !== '';
        $run = substr($source, $i, min($end - $i, 24));
        if ($mineColored && ! $theirsColored && ! $highlightPhpColored) {
            $onlyMine["{$mine[$i]}:{$run}"] = ($onlyMine["{$mine[$i]}:{$run}"] ?? 0) + 1;
        } elseif ($theirsColored && ! $mineColored && ! $highlightPhpColored) {
            $onlyTempest["{$theirs[$i]}:{$run}"] = ($onlyTempest["{$theirs[$i]}:{$run}"] ?? 0) + 1;
        } elseif ($highlightPhpColored && ! $mineColored && ! $theirsColored) {
            $onlyHighlightPhp["{$highlightPhpClasses[$i]}:{$run}"] = ($onlyHighlightPhp["{$highlightPhpClasses[$i]}:{$run}"] ?? 0) + 1;
        }
    }

    if ($details !== []) {
        printf(
            "%s: colored %s\n  %-19s %s\n  %-19s %s\n  %-19s %s\n\n",
            $language,
            $coverage,
            'tempest only:',
            listing($onlyTempest),
            'highlight.php only:',
            listing($onlyHighlightPhp),
            'ours only:',
            listing($onlyMine),
        );
        continue;
    }

    // Timing on about 30 KB of the sample.
    $code = str_repeat($source . "\n", (int) max(1, ceil(30_000 / strlen($source))));
    $myHtml = '';
    $theirHtml = '';
    $highlightPhpHtml = '';
    $myTime = best(static function () use ($ours, $code, $language, &$myHtml): void {
        $myHtml = $ours->highlight($code, $language);
    }, 15);
    $theirTime = best(static function () use ($tempest, $code, $tempestLanguage, &$theirHtml): void {
        $theirHtml = $tempest->parse($code, $tempestLanguage);
    }, 3);
    if ($highlightPhpLanguage === null) {
        $highlightPhpTime = null;
    } else {
        $highlightPhpTime = best(static function () use ($highlightPhp, $code, $highlightPhpLanguage, &$highlightPhpHtml): void {
            $highlightPhpHtml = $highlightPhp->highlight($highlightPhpLanguage, $code)->value;
        }, 3);
    }

    printf(
        "%-9s | %8s %8s %8s | %6s %6s %6s | %s\n",
        $language,
        sprintf('%5.1f ms', $myTime),
        sprintf('%5.1f ms', $theirTime),
        $highlightPhpTime === null ? 'n/a' : sprintf('%5.1f ms', $highlightPhpTime),
        substr_count($myHtml, '<span'),
        substr_count($theirHtml, '<span'),
        $highlightPhpLanguage === null ? '-' : substr_count($highlightPhpHtml, '<span'),
        $coverage,
    );
}
