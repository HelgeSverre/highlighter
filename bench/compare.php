<?php

declare(strict_types=1);

/*
 * Compares this library with tempest/highlight on the examples/ samples.
 *
 *   composer compare            one row per language: time, spans, share of characters colored
 *   composer compare -- css go  the text that only one of the two colors, for those languages
 *
 * "Colored" is the share of non-whitespace characters inside a token span. It
 * measures coverage on our own samples, not correctness: a wrong color counts as
 * much as a right one, so read the per-language differences before drawing conclusions.
 */

use HelgeSverre\Highlighter\Highlighter;
use Tempest\Highlight\Highlighter as Tempest;

require dirname(__DIR__) . '/vendor/autoload.php';

/** language id here => [sample file, language id in tempest/highlight] */
const SAMPLES = [
    'php' => ['sample.php', 'php'],
    'blade' => ['sample.blade.php', 'blade'],
    'twig' => ['sample.twig', 'twig'],
    'html' => ['sample.html', 'html'],
    'xml' => ['sample.xml', 'xml'],
    'css' => ['sample.css', 'css'],
    'js' => ['sample.js', 'js'],
    'ts' => ['sample.ts', 'ts'],
    'jsx' => ['sample.jsx', 'jsx'],
    'json' => ['sample.json', 'json'],
    'yaml' => ['sample.yaml', 'yaml'],
    'markdown' => ['sample.md', 'md'],
    'python' => ['sample.py', 'python'],
    'go' => ['sample.go', 'go'],
    'rust' => ['sample.rs', 'rust'],
    'sql' => ['sample.sql', 'sql'],
    'bash' => ['sample.sh', 'bash'],
    'sema' => ['sample.sema', 'sema'],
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
        preg_match('/class="(?:hl-)?([^"]*)"/', $part, $match);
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
$details = array_slice($argv, 1);

if ($details === []) {
    printf("%-9s | %8s %8s | %6s %6s | %s\n", 'language', 'ours', 'tempest', 'spans', 'spans', 'colored (ours / tempest)');
}

foreach (SAMPLES as $language => [$file, $tempestLanguage]) {
    if ($details !== [] && ! in_array($language, $details, true)) {
        continue;
    }

    $source = rtrim(str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__) . '/examples/' . $file)));
    [$mine, $myText] = classes($ours->highlight($source, $language));
    [$theirs, $theirText] = classes($tempest->parse($source, $tempestLanguage));

    // Coverage, and the runs only one side colors. Skipped when either output does not reproduce the source.
    $comparable = $myText === $source && $theirText === $source;
    $total = 0;
    $coloredMine = 0;
    $coloredTheirs = 0;
    $onlyMine = [];
    $onlyTheirs = [];
    $length = strlen($source);
    for ($i = 0; $comparable && $i < $length; $i = $end) {
        $end = $i + 1;
        if (trim($source[$i]) === '') {
            continue;
        }
        while ($end < $length && trim($source[$end]) !== '' && $mine[$end] === $mine[$i] && $theirs[$end] === $theirs[$i]) {
            $end++;
        }
        $total += $end - $i;
        $coloredMine += $mine[$i] !== '' ? $end - $i : 0;
        $coloredTheirs += $theirs[$i] !== '' ? $end - $i : 0;
        $run = substr($source, $i, min($end - $i, 24));
        if ($mine[$i] === '' && $theirs[$i] !== '') {
            $onlyTheirs["{$theirs[$i]}:{$run}"] = ($onlyTheirs["{$theirs[$i]}:{$run}"] ?? 0) + 1;
        } elseif ($mine[$i] !== '' && $theirs[$i] === '') {
            $onlyMine["{$mine[$i]}:{$run}"] = ($onlyMine["{$mine[$i]}:{$run}"] ?? 0) + 1;
        }
    }
    $coverage = match (true) {
        $comparable => sprintf('%d%% / %d%%', (100 * $coloredMine) / max(1, $total), (100 * $coloredTheirs) / max(1, $total)),
        $myText !== $source => 'our output does not reproduce the source',
        default => 'tempest output does not reproduce the source',
    };

    if ($details !== []) {
        printf("%s: colored %s\n  tempest only: %s\n  ours only:    %s\n\n", $language, $coverage, listing($onlyTheirs), listing($onlyMine));
        continue;
    }

    // Timing on about 30 KB of the sample.
    $code = str_repeat($source . "\n", (int) max(1, ceil(30_000 / strlen($source))));
    $myHtml = '';
    $theirHtml = '';
    $myTime = best(static function () use ($ours, $code, $language, &$myHtml): void {
        $myHtml = $ours->highlight($code, $language);
    }, 15);
    $theirTime = best(static function () use ($tempest, $code, $tempestLanguage, &$theirHtml): void {
        $theirHtml = $tempest->parse($code, $tempestLanguage);
    }, 3);

    printf(
        "%-9s | %5.1f ms %5.1f ms | %6d %6d | %s\n",
        $language,
        $myTime,
        $theirTime,
        substr_count($myHtml, '<span'),
        substr_count($theirHtml, '<span'),
        $coverage,
    );
}
