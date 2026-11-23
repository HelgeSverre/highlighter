<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Tests\Bridge\Fixtures\StatamicTestCase;
use HelgeSverre\Highlighter\Tests\Bridge\Fixtures\TemporaryDirectory;
use HelgeSverre\Highlighter\Theme\Themes;
use Statamic\Facades\Antlers;
use Statamic\Facades\Markdown;
use Statamic\Fields\Field;
use Statamic\Fields\Value;

uses(StatamicTestCase::class);

/**
 * $template rendered as an `.antlers.html` view, the way Statamic renders a site's
 * templates. Antlers answers a template without a line break in `\r\n` style, so
 * one is added and taken off again.
 *
 * @param array<string, mixed> $data
 */
function antlers_render(string $template, array $data = []): string
{
    $template .= "\n";
    static $views = 0;
    $dir = TemporaryDirectory::path('antlers');
    if (! is_dir($dir)) {
        mkdir($dir, 0o777, true);
    }
    $name = 'page_' . ++$views;
    file_put_contents("{$dir}/{$name}.antlers.html", $template);
    app('view')->addLocation($dir);

    return substr(view($name, $data)->render(), 0, -1);
}

/** A field value as Statamic hands it to a template, augmented by its fieldtype. */
function statamic_value(mixed $raw, array $config): Value
{
    return new Value($raw, 'field', new Field('field', $config)->fieldtype());
}

/** @param array<string, mixed> $config by dotted key */
function statamic_with(array $config): void
{
    test()->restartWith($config);
}

afterAll(static fn () => TemporaryDirectory::remove(TemporaryDirectory::path('antlers')));

test('the tag pair highlights its body as literal code, dedented, with options in snake case', function () {
    $template = <<<'ANTLERS'
        <div>
            {{ highlight lang="php" line_numbers="true" highlight="2" }}
                <?php echo "{{ title }}";
                {{ if true }}{{ /if }}
            {{ /highlight }}
        </div>
        ANTLERS;

    $code = "<?php echo \"{{ title }}\";\n{{ if true }}{{ /if }}";
    $expected = new Highlighter()->block($code, 'php', new RenderOptions(lineNumbers: true, highlight: [2]));

    expect(antlers_render($template, ['title' => 'Not printed']))->toBe("<div>\n    {$expected}\n</div>");
});

test('the part after the colon is the language, and options may be written as their own names or in kebab case', function () {
    $html = antlers_render("{{ highlight:js copyButton=\"true\" first-line=\"3\" focus=\"3\" }}let a = '<b>';{{ /highlight:js }}");

    expect($html)->toBe(new Highlighter()->block("let a = '<b>';", 'js', new RenderOptions(copyButton: true, firstLine: 3, focus: [3])));
});

test('the single tag takes code from a variable and options as an array, which its parameters override', function () {
    $html = antlers_render('{{ highlight :code="snippet" language="python" :options="opts" wrap="false" }}', [
        'snippet' => 'x = 1',
        'opts' => ['wrap' => true, 'lineNumbers' => true],
    ]);

    expect($html)->toBe(new Highlighter()->block('x = 1', 'python', new RenderOptions(lineNumbers: true)));
});

test('a Code field brings its own mode as the language, and its code as written', function () {
    $php = statamic_value('<?php echo 1;', ['type' => 'code', 'mode' => 'php']);
    $html = statamic_value('<p>hi</p>', ['type' => 'code']);
    $expectedPhp = new Highlighter()->block('<?php echo 1;', 'php');

    expect(antlers_render('{{ snippet | highlight }}|{{ highlight :code="snippet" }}', ['snippet' => $php]))
        ->toBe("{$expectedPhp}|{$expectedPhp}")
        ->and(antlers_render('{{ snippet | highlight }}', ['snippet' => $html]))
        ->toBe(new Highlighter()->block('<p>hi</p>', 'html'))
        ->and(antlers_render('{{ snippet | highlight:text }}', ['snippet' => $html]))
        ->toContain('data-lang="text"');
});

test('the modifier takes the language, flags to switch on, and arrays of options', function () {
    $data = ['code' => "let a = 1;\nlet b = 2;", 'opts' => ['highlight' => '2']];

    expect(antlers_render('{{ code | highlight:js }}', $data))
        ->toBe(new Highlighter()->block($data['code'], 'js'))
        ->and(antlers_render('{{ code | highlight:js:line_numbers:wrap }}', $data))
        ->toBe(new Highlighter()->block($data['code'], 'js', new RenderOptions(lineNumbers: true, wrap: true)))
        ->and(antlers_render("{{ code | highlight('js', opts) }}", $data))
        ->toBe(new Highlighter()->block($data['code'], 'js', new RenderOptions(highlight: [2])));
});

test('code without a language, or in one the highlighter does not know, renders as plain text', function () {
    expect(antlers_render('{{ code | highlight }}', ['code' => '<b>']))
        ->toContain('data-lang="text"', '&lt;b&gt;')
        ->and(antlers_render('{{ highlight lang="klingon" }}<b>{{ /highlight }}'))
        ->toContain('data-lang="text"', '&lt;b&gt;');
});

test('an option the bridges do not know is an error with app.debug on, and ignored with it off', function () {
    statamic_with(['app.debug' => true]);

    expect(static fn () => antlers_render('{{ highlight lang="js" class="big" }}x{{ /highlight }}'))
        ->toThrow(Exception::class, "Unknown highlighter option 'class'")
        ->and(static fn () => antlers_render('{{ code | highlight:js:numbers }}', ['code' => 'x']))
        ->toThrow(Exception::class, "Unknown highlighter option 'numbers'");

    statamic_with(['app.debug' => false]);

    expect(antlers_render('{{ code | highlight:js:numbers }}', ['code' => 'x']))
        ->toBe(new Highlighter()->block('x', 'js'))
        ->and(antlers_render('{{ highlight:php banana="1" }}$a{{ /highlight:php }}'))
        ->toBe(new Highlighter()->block('$a', 'php'));
});

test('the strict config wins over app.debug', function () {
    statamic_with(['app.debug' => true, 'highlighter.strict' => false]);

    expect(antlers_render('{{ highlight:php banana="1" }}$a{{ /highlight:php }}'))->toBe(new Highlighter()->block('$a', 'php'));

    statamic_with(['app.debug' => false, 'highlighter.strict' => true]);

    expect(static fn () => antlers_render('{{ highlight:php banana="1" }}$a{{ /highlight:php }}'))->toThrow(Exception::class, "Unknown highlighter option 'banana'");
});

test('values Antlers turns into booleans and numbers never fail the page, with app.debug on', function () {
    statamic_with(['app.debug' => true]);
    $data = ['caption' => true, 'zero' => 0, 'minus' => -1, 'two' => 2, 'year' => 2024, 'list' => ['1'], 'code' => ['not', 'code']];

    expect(antlers_render('{{ highlight:php :title="caption" :highlight="zero" :first_line="minus" :wrap="two" }}$a{{ /highlight:php }}', $data))
        ->toBe(new Highlighter()->block('$a', 'php'))
        ->and(antlers_render('{{ highlight:php :title="year" :tab_size="list" :options="year" }}$a{{ /highlight:php }}', $data))
        ->toBe(new Highlighter()->block('$a', 'php', new RenderOptions(title: '2024')))
        ->and(antlers_render('{{ highlight :code="code" lang="php" }}', $data))
        ->toBe(new Highlighter()->block('', 'php'))
        ->and(antlers_render('{{ code | highlight:php }}', $data))
        ->toBe(new Highlighter()->block('', 'php'))
        ->and(antlers_render('{{ highlight lang=" PHP " }}$a{{ /highlight }}'))
        ->toBe(new Highlighter()->block('$a', 'php'));
});

test('the config sets the theme and the default options for every block', function () {
    statamic_with(['highlighter.theme' => 'classic', 'highlighter.options' => ['lineNumbers' => true]]);

    expect(antlers_render('{{ highlight:styles }}{{ highlight:js }}a{{ /highlight:js }}'))
        ->toBe(Themes::classic()->styleTag() . new Highlighter(theme: Themes::classic())->block('a', 'js', new RenderOptions(lineNumbers: true)));
});

test('fenced code in Markdown is highlighted with its info string, everywhere Statamic parses Markdown', function () {
    $markdown = "```php {2} title=\"Hello\"\n<?php\necho 1;\n```";
    $expected = new Highlighter()->block("<?php\necho 1;", 'php', new RenderOptions(highlight: [2], title: 'Hello'));

    expect(Markdown::parse($markdown))
        ->toBe($expected . "\n")
        ->and((string) statamic_value($markdown, ['type' => 'markdown', 'automatic_links' => true])->value())
        ->toBe($expected . "\n")
        ->and(antlers_render('{{ text | markdown }}', ['text' => $markdown]))
        ->toBe($expected . "\n")
        ->and(antlers_render("{{ markdown }}\n```js\nlet a;\n```\n{{ /markdown }}"))
        ->toBe(new Highlighter()->block('let a;', 'js') . "\n")
        ->and(Markdown::parse('`$a{:php}`'))
        ->toBe("<p><code class=\"hl-inline\" data-lang=\"php\"><span class=\"hl-variable\">\$a</span></code></p>\n");
});

test('Markdown keeps Statamic\'s own output for code in a language the highlighter does not know', function () {
    expect(Markdown::parse("```klingon\n<b>\n```"))->toBe("<pre><code class=\"language-klingon\">&lt;b&gt;\n</code></pre>\n");
});

test('Markdown is left alone when the config switches it off', function () {
    statamic_with(['highlighter.statamic.markdown' => false]);

    expect(Markdown::parse("```php\necho 1;\n```"))->toBe("<pre><code class=\"language-php\">echo 1;\n</code></pre>\n");
});

test('Bard code blocks with a known language are highlighted, the rest render as before', function () {
    $html = statamic_value([
        ['type' => 'codeBlock', 'attrs' => ['language' => 'php'], 'content' => [['type' => 'text', 'text' => "<?php\necho 1;"]]],
        ['type' => 'codeBlock', 'attrs' => ['language' => null], 'content' => [['type' => 'text', 'text' => '<b>']]],
        ['type' => 'codeBlock', 'attrs' => ['language' => 'klingon'], 'content' => [['type' => 'text', 'text' => 'x']]],
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'hi']]],
    ], ['type' => 'bard'])->value();

    expect($html)->toBe(
        new Highlighter()->block("<?php\necho 1;", 'php') . '<pre><code>&lt;b&gt;</code></pre><pre><code class="language-klingon">x</code></pre><p>hi</p>',
    );
});

test('Bard code blocks are left alone when the config switches them off', function () {
    statamic_with(['highlighter.statamic.bard' => false]);

    $html = statamic_value([
        ['type' => 'codeBlock', 'attrs' => ['language' => 'php'], 'content' => [['type' => 'text', 'text' => 'echo 1;']]],
    ], ['type' => 'bard'])->value();

    expect($html)->toBe('<pre><code class="language-php">echo 1;</code></pre>');
});

test('in content, the tag and modifier run only where the site allows them, as for any tag Statamic does not ship', function () {
    $content = '{{ code | highlight:js }}{{ highlight:js }}b{{ /highlight:js }}';
    $expected = new Highlighter()->block('a', 'js') . new Highlighter()->block('b', 'js');

    expect((string) Antlers::parse($content, ['code' => 'a']))
        ->toBe('a')
        ->and((string) Antlers::parse($content, ['code' => 'a'], trusted: true))
        ->toBe($expected);

    statamic_with([
        'statamic.antlers.allowedContentTags' => ['@default', 'highlight:*'],
        'statamic.antlers.allowedContentModifiers' => ['@default', 'highlight'],
    ]);

    expect((string) Antlers::parse($content, ['code' => 'a']))->toBe($expected);
});

test('the tag and modifier resolve the package\'s CodeBlocks from the container', function () {
    expect(app(CodeBlocks::class))
        ->toBe(app(CodeBlocks::class))
        ->and(app('statamic.tags')->get('highlight'))
        ->toBe(HelgeSverre\Highlighter\Bridge\Statamic\HighlightTags::class);
});
