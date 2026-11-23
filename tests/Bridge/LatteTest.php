<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use HelgeSverre\Highlighter\Bridge\Latte\HighlighterExtension;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Theme\Themes;
use Latte\CompileException;
use Latte\Engine;
use Latte\Loaders\StringLoader;

/**
 * $template rendered by a real Latte engine, compiled in memory.
 *
 * @param array<string, mixed> $parameters
 */
function latte_render(string $template, array $parameters = [], HighlighterExtension $extension = new HighlighterExtension()): string
{
    $latte = new Engine();
    $latte->setLoader(new StringLoader());
    $latte->addExtension($extension);

    return $latte->renderToString($template, $parameters);
}

test('the filter highlights a variable as a complete block that is not escaped again', function () {
    $code = '<?php echo "<b>";';

    expect(latte_render("{\$code|highlight: 'php'}", ['code' => $code]))->toBe(new Highlighter()->block($code, 'php'));
});

test('the filter takes options as named arguments or arrays, the language unquoted or from a variable', function () {
    $code = "a\nb\nc";
    $expected = new Highlighter()->block($code, 'js', new RenderOptions(lineNumbers: true, firstLine: 3, highlight: [4, 5]));

    expect(latte_render("{\$code|highlight: js, lineNumbers: true, firstLine: 3, highlight: '4-5'}", ['code' => $code]))
        ->toBe($expected)
        ->and(latte_render('{$code|highlight: $lang, $options}', ['code' => $code, 'lang' => 'js', 'options' => ['lineNumbers' => true, 'firstLine' => 3, 'highlight' => '4-5']]))
        ->toBe($expected);
});

test('the filter renders code without a language, or in an unknown one, as plain text', function () {
    expect(latte_render('{$code|highlight}', ['code' => '<x>']))
        ->toContain('data-lang="text"', '&lt;x&gt;')
        ->and(latte_render("{\$code|highlight: 'klingon'}", ['code' => '<x>']))
        ->toContain('data-lang="text"', '&lt;x&gt;')
        ->not->toContain('<x>');
});

test('in an attribute, the filter\'s output is escaped as text like any HTML value', function () {
    expect(latte_render("<a title=\"{\$code|highlight: 'js'}\">", ['code' => '"<b>"']))->toBe('<a title="&quot;&lt;b&gt;&quot;">');
});

test('the tag highlights its body as literal code, dedented, in place of the tag', function () {
    $template = <<<'LATTE'
        <div>
            {highlight php, lineNumbers: true, highlight: '2'}
                <?php echo "{$name}";
                {if $x}<b>{/if} <div n:if="1">
            {/highlight}
        </div>
        {$name}
        LATTE;

    $code = "<?php echo \"{\$name}\";\n{if \$x}<b>{/if} <div n:if=\"1\">";
    $expected = new Highlighter()->block($code, 'php', new RenderOptions(lineNumbers: true, highlight: [2]));

    expect(latte_render($template, ['name' => '<i>']))->toBe("<div>\n    {$expected}\n</div>\n&lt;i&gt;");
});

test('the tag takes its language and options from expressions, spread arrays included', function () {
    $html = latte_render('{highlight $lang, ...$options}x = 1{/highlight}', ['lang' => 'python', 'options' => ['wrap' => true]]);

    expect($html)->toBe(new Highlighter()->block('x = 1', 'python', new RenderOptions(wrap: true)));
});

test('the tag without a language renders its body as plain text', function () {
    expect(latte_render('{highlight}<b>{/highlight}'))->toContain('data-lang="text"', '&lt;b&gt;');
});

test('the tag may only stand in HTML text, and not as an attribute', function () {
    expect(static fn () => latte_render('<script>{highlight js}a{/highlight}</script>'))
        ->toThrow(CompileException::class, '{highlight} is allowed only in HTML text')
        ->and(static fn () => latte_render('<pre n:highlight="js">a</pre>'))
        ->toThrow(CompileException::class, 'n:highlight is not supported');
});

test('an unknown option is ignored, or an error in strict mode, and a value that cannot be read never throws', function () {
    $strict = new HighlighterExtension(strict: true);

    expect(latte_render("{\$c|highlight: 'js', colour: 'red'}", ['c' => 'x']))
        ->toBe(new Highlighter()->block('x', 'js'))
        ->and(static fn () => latte_render("{\$c|highlight: 'js', colour: 'red'}", ['c' => 'x'], $strict))
        ->toThrow(InvalidOptionException::class, "Unknown highlighter option 'colour'")
        ->and(latte_render('{highlight js, highlight: -1, wrap: 2, title: false}x{/highlight}', extension: $strict))
        ->toBe(new Highlighter()->block('x', 'js'))
        ->and(latte_render("{highlight js, highlight: '3-4,6,-8', tabSize: 'banana'}x{/highlight}"))
        ->toBe(new Highlighter()->block('x', 'js'))
        ->and(latte_render('{$c|highlight: 1}', ['c' => 'x']))
        ->toBe(new Highlighter()->block('x', 'text'))
        ->and(latte_render("{\$c|highlight: ' PHP ', 'not options'}", ['c' => '$x']))
        ->toBe(new Highlighter()->block('$x', 'php'))
        ->and(latte_render('{$c|highlight: php}', ['c' => ['a']]))
        ->toBe(new Highlighter()->block('', 'php'));
});

test('options given to the extension apply to every block, and a block\'s own win', function () {
    $extension = new HighlighterExtension(options: ['lineNumbers' => true, 'wrap' => true]);

    expect(latte_render("{\$c|highlight: 'js', wrap: false}", ['c' => 'a'], $extension))
        ->toBe(new Highlighter()->block('a', 'js', new RenderOptions(lineNumbers: true)))
        ->and(static fn () => new HighlighterExtension(options: ['nope' => 1]))
        ->toThrow(InvalidOptionException::class, "Unknown highlighter option 'nope'");
});

test('the styles function prints the theme\'s style element', function () {
    $extension = new HighlighterExtension(new Highlighter(theme: Themes::auto()));

    expect(latte_render('{highlightStyles()}', extension: $extension))->toBe(Themes::auto()->styleTag());
});

test('a compiled template with the tag runs again from cache', function () {
    $dir = sys_get_temp_dir() . '/highlighter-latte-' . getmypid();
    $latte = new Engine();
    $latte->setLoader(new StringLoader());
    $latte->setCacheDirectory($dir);
    $latte->addExtension(new HighlighterExtension());

    try {
        $first = $latte->renderToString('{highlight js}let a;{/highlight}');
        $second = $latte->renderToString('{highlight js}let a;{/highlight}');
    } finally {
        array_map(unlink(...), glob("{$dir}/*") ?: []);
        is_dir($dir) && rmdir($dir);
    }

    expect($second)->toBe($first)->toBe(new Highlighter()->block('let a;', 'js'));
});
