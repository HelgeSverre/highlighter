<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Tests\Bridge\Fixtures\TemporaryDirectory;
use HelgeSverre\Highlighter\Theme\Themes;
use TYPO3Fluid\Fluid\Core\Cache\SimpleFileCache;
use TYPO3Fluid\Fluid\Core\ViewHelper\UndeclaredArgumentException;
use TYPO3Fluid\Fluid\View\TemplateView;

/**
 * $template rendered by a standalone Fluid view, with the view helpers' namespace
 * imported in the template, as a site would. With $compiled, the template is
 * compiled to PHP and rendered from that, twice, as from Fluid's cache.
 *
 * @param array<string, mixed> $variables
 */
function fluid_render(string $template, array $variables = [], bool $compiled = false): string
{
    $render = static function (?SimpleFileCache $cache) use ($template, $variables): string {
        $view = new TemplateView();
        if ($cache !== null) {
            $view->getRenderingContext()->setCache($cache);
        }
        $view
            ->getRenderingContext()
            ->getTemplatePaths()
            ->setTemplateSource('{namespace hl=HelgeSverre\Highlighter\Bridge\Fluid\ViewHelpers}' . $template);
        $view->assignMultiple($variables);

        return (string) $view->render();
    };
    if (! $compiled) {
        return $render(null);
    }

    $dir = TemporaryDirectory::path('fluid');
    if (! is_dir($dir)) {
        mkdir($dir, 0o777, true);
    }
    $first = $render(new SimpleFileCache($dir));
    expect($render(new SimpleFileCache($dir)))->toBe($first);

    return $first;
}

afterAll(static fn () => TemporaryDirectory::remove(TemporaryDirectory::path('fluid')));

test('the view helper highlights its body, dedented, without escaping what Fluid prints into it first', function (bool $compiled) {
    $template = <<<'FLUID'
        <div>
            <hl:highlight language="php" lineNumbers="1" highlight="2">
                <?php echo '<b>';
                echo "{name}";
            </hl:highlight>
        </div>
        FLUID;

    $expected = new Highlighter()->block("<?php echo '<b>';\necho \"<i>\";", 'php', new RenderOptions(lineNumbers: true, highlight: [2]));

    expect(fluid_render($template, ['name' => '<i>'], $compiled))->toBe("<div>\n    {$expected}\n</div>");
})->with(['interpreted' => false, 'compiled' => true]);

test('the view helper takes code from an argument, options as an array, and named options that win', function (bool $compiled) {
    $html = fluid_render(
        '<hl:highlight language="{lang}" code="{code}" options="{wrap: 1, lineNumbers: 1}" wrap="0" copyButton="{true}" />',
        [
            'lang' => 'js',
            'code' => "let a = '<b>';",
        ],
        $compiled,
    );

    expect($html)->toBe(new Highlighter()->block("let a = '<b>';", 'js', new RenderOptions(lineNumbers: true, copyButton: true)));
})->with(['interpreted' => false, 'compiled' => true]);

test('the view helper works inline, with the code piped in', function () {
    expect(fluid_render("{code -> hl:highlight(language: 'js', highlight: '1')}", ['code' => 'let a;']))
        ->toBe(new Highlighter()->block('let a;', 'js', new RenderOptions(highlight: [1])));
});

test('braces in the body that are not Fluid stay code', function () {
    expect(fluid_render('<hl:highlight language="js">let o = {a: 1};</hl:highlight>'))->toBe(new Highlighter()->block('let o = {a: 1};', 'js'));
});

test('code without a language, or in one the highlighter does not know, renders as plain text', function () {
    expect(fluid_render('<hl:highlight code="{code}" />', ['code' => '<b>']))
        ->toContain('data-lang="text"', '&lt;b&gt;')
        ->and(fluid_render('<hl:highlight language="klingon" code="{code}" />', ['code' => '<b>']))
        ->toContain('data-lang="text"', '&lt;b&gt;')
        ->not->toContain('<b>');
});

test('an unknown option or a bad value is an error', function () {
    expect(static fn () => fluid_render('<hl:highlight language="js" code="x" colour="red" />'))
        ->toThrow(UndeclaredArgumentException::class, 'colour')
        ->and(static fn () => fluid_render('<hl:highlight language="js" code="x" options="{colour: 1}" />'))
        ->toThrow(InvalidOptionException::class, "Unknown highlighter option 'colour'")
        ->and(static fn () => fluid_render('<hl:highlight language="js" code="x" highlight="a" />'))
        ->toThrow(InvalidOptionException::class, "Highlighter option 'highlight'")
        ->and(static fn () => fluid_render('<hl:highlight language="js" code="x" theme="solarized" />'))
        ->toThrow(InvalidOptionException::class, "Unknown highlighter theme 'solarized'");
});

test('the theme argument picks the theme of the block and of the stylesheet', function () {
    expect(fluid_render('<hl:styles theme="classic" /><hl:highlight language="js" code="a" theme="classic" />'))
        ->toBe(Themes::classic()->styleTag() . new Highlighter(theme: Themes::classic())->block('a', 'js'))
        ->and(fluid_render('<hl:styles />'))
        ->toBe(new Highlighter()->styleTag());
});
