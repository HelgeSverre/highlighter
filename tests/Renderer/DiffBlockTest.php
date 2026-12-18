<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\DiffLexer;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\RenderOptions;

test('diff stats in the header count the added and removed lines, after the file name', function () {
    $code = "--- a/x\n+++ b/x\n@@ -1,2 +1,3 @@\n-a\n-b\n+c\n+d\n+e";

    expect(new Highlighter()->block($code, 'diff', new RenderOptions(fileName: 'x', diffStats: true, languageBadge: true)))
        ->toContain(
            '<figcaption class="hl-header"><span class="hl-file-name">x</span>'
            . '<span class="hl-diff-stats"><span class="hl-diff-stats-added">+3</span> <span class="hl-diff-stats-removed">-2</span></span>'
            . '<span class="hl-language-badge">diff</span></figcaption>',
        )
        // Lines the options add or remove count too, once each.
        ->and(new Highlighter()->block("+a\n-b", 'diff', new RenderOptions(diffStats: true, add: [1], remove: [1])))
        ->toContain('<span class="hl-diff-stats-added">+1</span> <span class="hl-diff-stats-removed">-2</span>')
        ->and(new Highlighter()->block('x', 'js', new RenderOptions(diffStats: true, add: [1])))
        ->toStartWith(
            '<figure class="hl-block" data-lang="js"><figcaption class="hl-header"><span class="hl-diff-stats"><span class="hl-diff-stats-added">+1</span> <span class="hl-diff-stats-removed">-0</span></span></figcaption>',
        );
});

test('a diff in a language reads its files in their own colours, with line states, inline changes and the text unchanged', function () {
    $registry = new LanguageRegistry();
    $registry->register('diff', static fn () => new DiffLexer($registry));
    $registry->register('diff-php', static fn () => new DiffLexer($registry, 'php'));
    $code = "@@ -1 +1 @@ function f()\n-    return \$a + 1;\n+    return \$a + 2;\n";
    $block = new Highlighter($registry)->block($code, 'diff-php', new RenderOptions(lineNumbers: true));

    expect($block)
        ->toContain(
            '<span class="hl-line hl-hunk-header" data-line="1"><span class="hl-diff-range">@@ -1 +1 @@</span> <span class="hl-keyword">function</span> <span class="hl-function-definition">f</span>()</span>',
        )
        ->toContain(
            '<span class="hl-line hl-removed" data-line="2"><span class="hl-deleted">-</span>    <span class="hl-keyword">return</span> <span class="hl-variable">$a</span> <span class="hl-operator">+</span> <span class="hl-inline-change"><span class="hl-number">1</span></span>;</span>',
        )
        ->toContain('<span class="hl-line hl-added" data-line="3"><span class="hl-inserted">+</span>    <span class="hl-keyword">return</span>')
        ->and(html_entity_decode(strip_tags($block)))
        ->toBe(rtrim($code))
        // Even without options, block() renders diffs in line mode with language syntax and inline changes.
        ->and(new Highlighter($registry)->block($code, 'diff-php'))
        ->toContain('<span class="hl-line hl-removed"><span class="hl-deleted">-</span>    <span class="hl-keyword">return</span>')
        ->and(new Highlighter($registry)->block($code, 'diff-php', new RenderOptions(title: 'source')))
        ->toContain('<span class="hl-line hl-removed"><span class="hl-deleted">-</span>    <span class="hl-keyword">return</span>')
        // Direct highlight() with a flat renderer still stays flat.
        ->and(new Highlighter($registry)->highlight($code, 'diff-php'))
        ->toContain('<span class="hl-deleted">-    return $a + 1;</span>');
});
