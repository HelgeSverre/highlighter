<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\Fluid\ViewHelpers\CssViewHelper;
use HelgeSverre\Highlighter\Bridge\Fluid\ViewHelpers\HighlightViewHelper;
use HelgeSverre\Highlighter\Bridge\Fluid\ViewHelpers\StylesViewHelper;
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

test('an undeclared argument is Fluid\'s own error, and an unknown name in options is ignored', function () {
    expect(static fn () => fluid_render('<hl:highlight language="js" code="x" colour="red" />'))
        ->toThrow(UndeclaredArgumentException::class, 'colour')
        ->and(fluid_render('<hl:highlight language="js" code="x" options="{colour: 1}" />'))
        ->toBe(new Highlighter()->block('x', 'js'));
});

test('an unknown name in options is an error with an injected strict CodeBlocks', function () {
    $helper = new HighlightViewHelper(new CodeBlocks(strict: true));
    $helper->setArguments(['code' => 'x', 'language' => 'js', 'options' => ['colour' => 1]]);

    expect(static fn () => $helper->render())->toThrow(InvalidOptionException::class, "Unknown highlighter option 'colour'");
});

test('values of any type, as content fields give them, never throw', function (bool $compiled) {
    $variables = ['year' => 2024, 'list' => ['a', 'b'], 'blank' => '', 'minus' => -1];

    expect(fluid_render('<hl:highlight language="js" code="x" title="{year}" lineNumbers="{0: 1}" highlight="{minus}" tabSize="{list}" />', $variables, $compiled))
        ->toBe(new Highlighter()->block('x', 'js', new RenderOptions(title: '2024')))
        ->and(fluid_render('<hl:highlight language="{list}" code="{list}" options="{blank}" />', $variables, $compiled))
        ->toBe(new Highlighter()->block('', 'text'))
        ->and(fluid_render('<hl:highlight language=" PHP " code="{year}" />', $variables, $compiled))
        ->toBe(new Highlighter()->block('2024', 'php'));
})->with(['interpreted' => false, 'compiled' => true]);

test('a blank argument keeps an injected default instead of switching it off', function () {
    $helper = new HighlightViewHelper(new CodeBlocks(options: ['lineNumbers' => true]));
    $helper->setArguments(['code' => 'x', 'language' => 'js', 'lineNumbers' => '', 'highlight' => '']);

    expect($helper->render())->toBe(new Highlighter()->block('x', 'js', new RenderOptions(lineNumbers: true)));
});

test('an option string that cannot be read, as an editor might type it, is dropped', function () {
    expect(fluid_render('<hl:highlight language="js" code="a" highlight="3-4,6,-8" tabSize="banana" />'))
        ->toBe(new Highlighter()->block('a', 'js'));
});

test('the stylesheet helpers print a built-in theme, with or without the style element', function () {
    expect(fluid_render('<hl:styles theme="classic" />'))
        ->toBe(Themes::classic()->styleTag())
        ->and(fluid_render('<hl:styles />'))
        ->toBe(new Highlighter()->styleTag())
        ->and(fluid_render('<hl:css theme="auto" />'))
        ->toBe(Themes::auto()->css)
        ->and(fluid_render('{hl:css()}'))
        ->toBe(new Highlighter()->css())
        ->and(static fn () => fluid_render('<hl:css theme="solarized" />'))
        ->toThrow(InvalidOptionException::class, "Unknown highlighter theme 'solarized'");
});

test('a block takes no theme of its own, since a theme stylesheet styles every block on the page', function () {
    expect(static fn () => fluid_render('<hl:highlight language="js" code="a" theme="classic" />'))
        ->toThrow(
            InvalidOptionException::class,
            '<hl:highlight> takes no theme: every theme renders the same markup, and the theme\'s stylesheet, printed once per page, styles every block. Set the theme there: <hl:styles theme="…" />',
        );
});

test('the stylesheet helpers print the theme of an injected CodeBlocks', function () {
    $blocks = new CodeBlocks(new Highlighter(theme: Themes::classic()));
    $styles = new StylesViewHelper($blocks);
    $styles->setArguments([]);
    $css = new CssViewHelper($blocks);
    $css->setArguments([]);

    expect($styles->render())->toBe(Themes::classic()->styleTag())->and($css->render())->toBe(Themes::classic()->css);
});

test('an injected CodeBlocks gives every block its default options', function () {
    $helper = new HighlightViewHelper(new CodeBlocks(options: ['lineNumbers' => true]));
    $helper->setArguments(['language' => 'js', 'code' => 'a', 'options' => []]);

    expect($helper->render())->toBe(new Highlighter()->block('a', 'js', new RenderOptions(lineNumbers: true)));
});

test('a language badge given as 1 or 0, as Fluid passes it, is switched on or off', function () {
    expect(fluid_render('<hl:highlight language="js" code="a" languageBadge="1" />'))
        ->toBe(new Highlighter()->block('a', 'js', new RenderOptions(languageBadge: true)))
        ->and(fluid_render('<hl:highlight language="js" code="a" languageBadge="0" lineNumbers="1" />'))
        ->toBe(new Highlighter()->block('a', 'js', new RenderOptions(lineNumbers: true)))
        ->and(fluid_render('<hl:highlight language="js" code="a" languageBadge="JavaScript" />'))
        ->toBe(new Highlighter()->block('a', 'js', new RenderOptions(languageBadge: 'JavaScript')));
});
