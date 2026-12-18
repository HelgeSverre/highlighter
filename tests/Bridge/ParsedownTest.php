<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use HelgeSverre\Highlighter\Bridge\Parsedown\HighlightedParsedown;
use HelgeSverre\Highlighter\Bridge\Parsedown\HighlightedParsedownExtra;
use HelgeSverre\Highlighter\Bridge\Parsedown\HighlightsCodeBlocks;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Theme\Themes;

test('fenced code is highlighted with the language and options of its info string', function () {
    $markdown = "Intro\n\n```php {2} title=\"Hello\" showLineNumbers\n<?php\necho '<b>';\n```\n\nAfter";
    $expected = new Highlighter()->block("<?php\necho '<b>';", 'php', new RenderOptions(lineNumbers: true, highlight: [2], title: 'Hello'));

    expect(new HighlightedParsedown()->text($markdown))
        ->toBe("<p>Intro</p>\n{$expected}\n<p>After</p>")
        ->and(new HighlightedParsedownExtra()->text($markdown))
        ->toBe("<p>Intro</p>\n{$expected}\n<p>After</p>");
});

test('tilde fences, longer fences and blank lines inside the code are read as Parsedown reads them', function () {
    $code = "a = 1\n\n\nb = 2\n```";

    expect(new HighlightedParsedown()->text("~~~~python\n{$code}\n~~~~"))->toBe(new Highlighter()->block($code, 'python'));
});

test('code in a language the highlighter does not know, or without one, renders as Parsedown renders it', function () {
    expect(new HighlightedParsedown()->text("```klingon\n<b>\n```\n\n```\n<i>\n```\n\n    <u>"))
        ->toBe("<pre><code class=\"language-klingon\">&lt;b&gt;</code></pre>\n<pre><code>&lt;i&gt;</code></pre>\n<pre><code>&lt;u&gt;</code></pre>");
});

test('indented code, and fences without a language, use the default language', function () {
    $parser = new HighlightedParsedown(defaultLanguage: 'js');

    expect($parser->text("    let a;\n\n```\nlet b;\n```"))->toBe(new Highlighter()->block('let a;', 'js') . "\n" . new Highlighter()->block('let b;', 'js'));
});

test('a default language is read as a fence language is, and one the highlighter does not know fails at once', function () {
    expect(new HighlightedParsedown(defaultLanguage: '.JS')->text('    let a;'))
        ->toBe(new Highlighter()->block('let a;', 'js'))
        ->and(static fn () => new HighlightedParsedown(defaultLanguage: 'klingon'))
        ->toThrow(InvalidOptionException::class, "Unknown default language 'klingon'");
});

test('a text fence is a block of plain text, and a fence language is read as people write it', function () {
    expect(new HighlightedParsedown()->text("```text\n<b>\n```\n\n```language-php\n\$a\n```"))
        ->toBe(new Highlighter()->block('<b>', 'text') . "\n" . new Highlighter()->block('$a', 'php'));
});

test('highlighted blocks survive safe mode, which still escapes the author\'s own HTML', function () {
    $parser = new HighlightedParsedown()->setSafeMode(true);

    expect($parser->text("<script>x</script>\n\n```js\nlet a = '<b>';\n```"))
        ->toBe("<p>&lt;script&gt;x&lt;/script&gt;</p>\n" . new Highlighter()->block("let a = '<b>';", 'js'));
});

test('options given to the parser apply to every block, the info string wins, and bad ones fail at once', function () {
    $parser = new HighlightedParsedown(new Highlighter(theme: Themes::classic()), ['lineNumbers' => true, 'wrap' => true]);

    expect($parser->text("```js wrap=false\na\n```"))
        ->toBe(new Highlighter(theme: Themes::classic())->block('a', 'js', new RenderOptions(lineNumbers: true)))
        ->and(static fn () => new HighlightedParsedownExtra(options: ['colour' => 'red']))
        ->toThrow(InvalidOptionException::class, "Unknown highlighter option 'colour'");
});

test('the trait highlights code in a Parsedown subclass of your own once it is given CodeBlocks', function () {
    $parser = new class extends Parsedown {
        use HighlightsCodeBlocks;
    };

    expect($parser->text("```js\na\n```"))
        ->toBe('<pre><code class="language-js">a</code></pre>')
        ->and($parser->highlightCodeWith(new CodeBlocks())->text("```js\na\n```"))
        ->toBe(new Highlighter()->block('a', 'js'));
});

test('an unclosed fence at the end of the document is highlighted too', function () {
    expect(new HighlightedParsedown()->text("```js\nlet a;"))->toBe(new Highlighter()->block('let a;', 'js'));
});

test('inline code ending in a language marker is highlighted as the CommonMark bridge highlights it', function () {
    $inline = new Highlighter()->inline('$user->save()', 'php');

    expect(new HighlightedParsedown()->text('Call `$user->save(){:php}` now.'))
        ->toBe("<p>Call {$inline} now.</p>")
        ->and(new HighlightedParsedownExtra()->text('Call `$user->save(){:language-php}` now.'))
        ->toBe("<p>Call {$inline} now.</p>")
        ->and(new HighlightedParsedown()->text('A `$a{:klingon}` and a `$b`.'))
        ->toBe('<p>A <code>$a{:klingon}</code> and a <code>$b</code>.</p>')
        ->and(new HighlightedParsedown(inlineCode: false)->text('Call `$a{:php}` now.'))
        ->toBe('<p>Call <code>$a{:php}</code> now.</p>');
});

test('a diff block reads its language and inline changes with or without block options, as Highlighter::block() does', function () {
    $code = "-echo 41;\n+echo 42;";
    $body = static function (string $html): string {
        preg_match('~<code class="hl-code">.*</code>~s', $html, $m);

        return $m[0] ?? '';
    };
    $bare = $body(new HighlightedParsedown()->text("```diff-php\n{$code}\n```"));

    expect($bare)
        ->toContain('<span class="hl-keyword">echo</span>', 'hl-line hl-removed', 'hl-line hl-added')
        ->and($body(new HighlightedParsedown()->text("```diff-php title=\"source\"\n{$code}\n```")))
        ->toBe($bare)
        ->and($body(new Highlighter()->block($code, 'diff-php')))
        ->toBe($bare);
});
