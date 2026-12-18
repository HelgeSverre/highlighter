<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\CommonMark\CodeBlockRenderer;
use HelgeSverre\Highlighter\Bridge\CommonMark\HighlighterExtension;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Theme\Themes;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;

/** $markdown as HTML, through CommonMark core plus $extension (none: plain CommonMark). */
function commonmark_html(string $markdown, ?HighlighterExtension $extension = new HighlighterExtension()): string
{
    $environment = new Environment();
    $environment->addExtension(new CommonMarkCoreExtension());
    if ($extension !== null) {
        $environment->addExtension($extension);
    }

    return new MarkdownConverter($environment)
        ->convert($markdown)
        ->getContent();
}

test('a document renders its prose as CommonMark does and its fenced code through the highlighter', function () {
    $markdown = <<<'MD'
        # Hello

        Some *prose* first.

        ```php
        <?php
        echo "hi";
        ```

        And after.
        MD;

    expect(commonmark_html($markdown))
        ->toBe(
            "<h1>Hello</h1>\n"
            . "<p>Some <em>prose</em> first.</p>\n"
            . '<pre class="hl-block hl-scroll" data-lang="php"><code class="hl-code"><span class="hl-annotation">&lt;?php'
            . "\n"
            . '</span><span class="hl-keyword">echo</span> <span class="hl-string">&quot;hi&quot;</span>;</code></pre>'
            . "\n"
            . "<p>And after.</p>\n",
        );
});

test('the info string carries highlighted lines and line numbers', function () {
    $markdown = <<<'MD'
        ```php {2} showLineNumbers
        $a = 1;
        $b = 2;
        ```
        MD;

    expect(commonmark_html($markdown))
        ->toBe(
            '<pre class="hl-block hl-scroll" data-lang="php"><code class="hl-code">'
            . '<span class="hl-line" data-line="1"><span class="hl-variable">$a</span> <span class="hl-operator">=</span> <span class="hl-number">1</span>;</span>'
            . "\n"
            . '<span class="hl-line hl-highlighted" data-line="2"><span class="hl-variable">$b</span> <span class="hl-operator">=</span> <span class="hl-number">2</span>;</span>'
            . "</code></pre>\n",
        );
});

test('diff markers count gutter numbers, so they follow the gutter start', function () {
    $markdown = <<<'MD'
        ```json showLineNumbers{9} ins={10} del={11}
        {
          "a": 1,
          "b": 2
        }
        ```
        MD;

    expect(commonmark_html($markdown))
        ->toBe(
            '<pre class="hl-block hl-scroll" data-lang="json"><code class="hl-code">'
            . '<span class="hl-line" data-line="9">{</span>'
            . "\n"
            . '<span class="hl-line hl-added" data-line="10">  <span class="hl-property">&quot;a&quot;</span><span class="hl-operator">:</span> <span class="hl-number">1</span>,</span>'
            . "\n"
            . '<span class="hl-line hl-removed" data-line="11">  <span class="hl-property">&quot;b&quot;</span><span class="hl-operator">:</span> <span class="hl-number">2</span></span>'
            . "\n"
            . '<span class="hl-line" data-line="12">}</span>'
            . "</code></pre>\n",
        );
});

test('title and file name build the header, and collapse and wrap reach the scroll area', function () {
    $markdown = <<<'MD'
        ```php title="Create a user" filename="app/User.php" collapse={2-3} wrap
        $a;
        $b;
        $c;
        ```
        MD;

    expect(commonmark_html($markdown))
        ->toBe(
            '<figure class="hl-block" data-lang="php"><figcaption class="hl-header"><span class="hl-title">Create a user</span><span class="hl-file-name">app/User.php</span></figcaption>'
            . '<pre class="hl-scroll hl-wrap"><code class="hl-code"><span class="hl-line"><span class="hl-variable">$a</span>;</span>'
            . "\n"
            . '<details class="hl-collapsible"><summary class="hl-collapsible-summary" data-line-count="2"></summary><span class="hl-line"><span class="hl-variable">$b</span>;</span>'
            . "\n"
            . '<span class="hl-line"><span class="hl-variable">$c</span>;</span></details></code></pre></figure>'
            . "\n",
        );
});

test('a fence renders as Highlighter::block with the options its info string names', function () {
    $markdown = "```php showLineNumbers{10} {11} lineAnchors=demo-L bracketPairs indentGuides tabSize=4 languageBadge copyButton\nf(\$a);\n    g([1]);\n```";
    $options = new RenderOptions(
        lineNumbers: true,
        firstLine: 10,
        highlight: [11],
        lineAnchors: 'demo-L',
        bracketPairs: true,
        indentGuides: true,
        tabSize: 4,
        languageBadge: true,
        copyButton: true,
    );

    expect(commonmark_html($markdown))->toBe(new Highlighter()->block("f(\$a);\n    g([1]);", 'php', $options) . "\n");
});

test('a diff-<language> fence reads the diff in that language', function () {
    $diff = "@@ -1 +1 @@\n-\$a = 1;\n+\$a = 2;";

    expect(commonmark_html("```diff-php diffStats\n{$diff}\n```"))
        ->toBe(new Highlighter()->block($diff, 'diff-php', new RenderOptions(diffStats: true)) . "\n")
        ->toContain('data-lang="diff-php"', 'hl-diff-stats');
});

test('default options apply to every block, and the info string wins over them', function () {
    $extension = new HighlighterExtension(options: ['lineNumbers' => true, 'copyButton' => true]);
    $highlighter = new Highlighter();

    expect(commonmark_html("```php\n\$a\n```", $extension))
        ->toBe($highlighter->block('$a', 'php', new RenderOptions(lineNumbers: true, copyButton: true)) . "\n")
        ->and(commonmark_html("```php showLineNumbers=false copyButton=false\n\$a\n```", $extension))
        ->toBe($highlighter->block('$a', 'php') . "\n");
});

test('default options are checked when the extension is built, like the other bridges', function () {
    expect(static fn () => new HighlighterExtension(options: ['lineNumber' => true]))
        ->toThrow(InvalidOptionException::class, "Unknown highlighter option 'lineNumber'")
        ->and(static fn () => new HighlighterExtension(options: ['collapse' => '1-3,3-4']))
        ->toThrow(InvalidOptionException::class, 'overlap');
});

test('code blocks nested in lists and quotes are highlighted, with aliases resolved', function () {
    $markdown = <<<'MD'
        1. Run this:

           ```sh
           composer install
           ```

        > ```JavaScript
        > let a = "<b>";
        > ```
        MD;

    expect(commonmark_html($markdown))
        ->toBe(
            "<ol>\n<li>\n<p>Run this:</p>\n"
            . '<pre class="hl-block hl-scroll" data-lang="bash"><code class="hl-code"><span class="hl-function">composer</span> install</code></pre>'
            . "\n"
            . "</li>\n</ol>\n"
            . "<blockquote>\n"
            . '<pre class="hl-block hl-scroll" data-lang="js"><code class="hl-code"><span class="hl-keyword">let</span> a <span class="hl-operator">=</span> <span class="hl-string">&quot;&lt;b&gt;&quot;</span>;</code></pre>'
            . "\n"
            . "</blockquote>\n",
        );
});

test('an unknown language, a fence without one and indented code render exactly as plain CommonMark', function () {
    $markdown = <<<'MD'
        ```klingon {1} title="x"
        <qapla'> & "batlh"
        ```

        ```
        <no language>
        ```

            indented <code>
        MD;

    expect(commonmark_html($markdown))
        ->toBe(commonmark_html($markdown, null))
        ->toBe(
            "<pre><code class=\"language-klingon\">&lt;qapla'&gt; &amp; &quot;batlh&quot;\n</code></pre>\n"
            . "<pre><code>&lt;no language&gt;\n</code></pre>\n"
            . "<pre><code>indented &lt;code&gt;\n</code></pre>\n",
        );
});

test('a default language highlights indented code and fences without a language, not unknown ones', function () {
    $markdown = <<<'MD'
            $a = 1;

        ```
        $b
        ```

        ```klingon
        $c
        ```
        MD;

    expect(commonmark_html($markdown, new HighlighterExtension(defaultLanguage: 'php')))
        ->toBe(
            '<pre class="hl-block hl-scroll" data-lang="php"><code class="hl-code"><span class="hl-variable">$a</span> <span class="hl-operator">=</span> <span class="hl-number">1</span>;</code></pre>'
            . "\n"
            . '<pre class="hl-block hl-scroll" data-lang="php"><code class="hl-code"><span class="hl-variable">$b</span></code></pre>'
            . "\n"
            . "<pre><code class=\"language-klingon\">\$c\n</code></pre>\n",
        );
});

test('a default language is read as a fence language is, and one the highlighter does not know fails at once', function () {
    expect(commonmark_html("    \$a", new HighlighterExtension(defaultLanguage: ' Language-PHP ')))
        ->toBe(new Highlighter()->block('$a', 'php') . "\n")
        ->and(static fn () => new HighlighterExtension(defaultLanguage: 'klingon'))
        ->toThrow(InvalidOptionException::class, "Unknown default language 'klingon'")
        ->and(static fn () => new CodeBlockRenderer(new CodeBlocks(), 'klingon'))
        ->toThrow(InvalidOptionException::class, "Unknown default language 'klingon'");
});

test('a text fence is a block of plain text, and so are its aliases; none is no language', function (string $language) {
    expect(commonmark_html("```{$language} {1}\n<b> & x\n```"))->toBe(new Highlighter()->block('<b> & x', 'text', new RenderOptions(highlight: [1])) . "\n");
})->with(['text', 'plain', 'plaintext', 'txt', 'TEXT']);

test('a none fence is left to CommonMark', function () {
    expect(commonmark_html("```none\nx\n```"))->toBe("<pre><code class=\"language-none\">x\n</code></pre>\n");
});

test('a fence language is read as people write it', function (string $info) {
    expect(commonmark_html("```{$info}\n\$a\n```"))->toBe(new Highlighter()->block('$a', 'php') . "\n");
})->with(['PHP', 'language-php', '.php', 'Language-PHP']);

test('an inline marker language is read as a fence language is', function (string $marker) {
    expect(commonmark_html("`\$a{:{$marker}}`"))->toBe('<p><code class="hl-inline" data-lang="php"><span class="hl-variable">$a</span></code></p>' . "\n");
})->with(['PHP', 'language-php', '.php']);

test('inline code is not a block: it takes neither the block class nor the code class', function () {
    expect(commonmark_html('`$a{:php}`'))
        ->toBe('<p><code class="hl-inline" data-lang="php"><span class="hl-variable">$a</span></code></p>' . "\n")
        ->not->toContain('hl-block')
        ->not->toContain('hl-code');
});

test('inline code ending in a language marker is highlighted and the marker removed', function () {
    expect(commonmark_html('Call `$user->save(){:php}` now.'))
        ->toBe(
            '<p>Call <code class="hl-inline" data-lang="php"><span class="hl-variable">$user</span><span class="hl-operator">-&gt;</span><span class="hl-function">save</span>()</code> now.</p>'
            . "\n",
        );
});

test('inline code without a usable marker renders as plain CommonMark', function (string $markdown) {
    expect(commonmark_html($markdown))->toBe(commonmark_html($markdown, null));
})->with([
    'no marker' => ['A `<b>` tag.'],
    'unknown language' => ['A `x{:klingon}` word.'],
    'the marker alone' => ['Write `{:php}` after the code.'],
    'an empty language' => ['A `x{:}` word.'],
    'a space in the language' => ['A `x{:p hp}` word.'],
    'a marker not at the end' => ['A `x{:php} y` word.'],
]);

test('inline highlighting can be switched off', function () {
    $markdown = 'Call `$a{:php}` now.';

    expect(commonmark_html($markdown, new HighlighterExtension(inlineCode: false)))->toBe(commonmark_html($markdown, null))->toContain('<code>$a{:php}</code>');
});

test('the theme of the given highlighter supplies the class prefix', function () {
    $highlighter = new Highlighter(theme: Themes::githubDark()->withClassPrefix('x-'));

    expect(commonmark_html("```php\n\$a\n```\n\n`\$b{:php}`", new HighlighterExtension($highlighter)))
        ->toBe(
            '<pre class="x-block x-scroll" data-lang="php"><code class="x-code"><span class="x-variable">$a</span></code></pre>'
            . "\n"
            . '<p><code class="x-inline" data-lang="php"><span class="x-variable">$b</span></code></p>'
            . "\n",
        );
});

test('a highlighter whose default renderer is ANSI still produces HTML', function () {
    $html = commonmark_html("```php\n\$a\n```\n\n`\$b{:php}`", new HighlighterExtension(Highlighter::forTerminal()));

    expect($html)
        ->not
        ->toContain("\e")
        ->toContain('<span class="hl-variable">$a</span>')
        ->toContain('<span class="hl-variable">$b</span>');
});

test('the extension takes precedence whichever order the extensions are added in', function () {
    $environment = new Environment();
    $environment->addExtension(new HighlighterExtension());
    $environment->addExtension(new GithubFlavoredMarkdownExtension());
    $environment->addExtension(new CommonMarkCoreExtension());

    expect(
        new MarkdownConverter($environment)
            ->convert("- [x] done\n\n```php\n\$a\n```")
            ->getContent(),
    )
        ->toContain('<input checked="" disabled="" type="checkbox"> done')
        ->toContain('<pre class="hl-block hl-scroll" data-lang="php"><code class="hl-code"><span class="hl-variable">$a</span></code></pre>');
});

test('markup in code and in the language name is escaped', function () {
    $markdown = "```html\n<script>alert(\"x\")</script>\n```\n\n```<img src=x onerror=alert(1)>\nz\n```";

    expect(commonmark_html($markdown))
        ->not->toContain('<script>')
        ->not->toContain('<img')->toContain('&lt;/<span class="hl-tag">script</span>&gt;');
});

test('a hostile document renders without errors and keeps every code byte', function () {
    $code = str_repeat("{ \"' /* <!-- \${ `", 2_000);
    $markdown = "```php {1-99999999999} showLineNumbers{0} title=\"\n" . $code . "\n```\n\n`" . str_repeat('{:', 5_000) . '{:php}`';

    $html = commonmark_html($markdown);

    expect(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5))->toContain(rtrim($code));
});

test('a diff block reads its language and inline changes with or without block options', function () {
    $code = "-echo 41;\n+echo 42;";
    $body = static function (string $html): string {
        preg_match('~<code class="hl-code">.*</code>~s', $html, $m);

        return $m[0] ?? '';
    };
    $bare = $body(commonmark_html("```diff-php\n{$code}\n```"));

    expect($bare)
        ->toContain('<span class="hl-keyword">echo</span>', 'hl-line hl-removed', 'hl-line hl-added')
        ->and($body(commonmark_html("```diff-php title=\"source\"\n{$code}\n```")))
        ->toBe($bare)
        ->and($body(new Highlighter()->block($code, 'diff-php')))
        ->toBe($bare);
});
