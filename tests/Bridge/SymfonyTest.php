<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Tests\Bridge\Fixtures\HighlighterTestKernel;
use HelgeSverre\Highlighter\Tests\Bridge\Fixtures\TemporaryDirectory;
use HelgeSverre\Highlighter\Theme\Themes;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Twig\Environment;

/**
 * @param array<string, mixed>  $config
 * @param array<string, string> $templates
 */
function symfony_kernel(array $config = [], array $templates = []): HighlighterTestKernel
{
    $kernel = new HighlighterTestKernel($config, $templates);
    $kernel->boot();

    return $kernel;
}

afterAll(static fn () => TemporaryDirectory::remove(TemporaryDirectory::path('symfony')));

test('the bundle registers the highlighter with the default theme when it is not configured', function () {
    $container = symfony_kernel()->getContainer();

    expect($container->get(Highlighter::class))
        ->toBeInstanceOf(Highlighter::class)
        ->and($container->get('highlighter'))
        ->toBe($container->get(Highlighter::class))
        ->and($container->get(Highlighter::class)->theme()->name)
        ->toBe('github-dark');
});

test('the configured theme and options reach the highlighter and the blocks', function () {
    $container = symfony_kernel(['theme' => 'github-light', 'options' => ['lineNumbers' => true, 'highlight' => '2']])->getContainer();
    $blocks = $container->get(CodeBlocks::class);

    expect($blocks)
        ->toBeInstanceOf(CodeBlocks::class)
        ->and($blocks->highlighter)
        ->toBe($container->get(Highlighter::class))
        ->and($blocks->block("a\nb", 'js'))
        ->toBe(new Highlighter(theme: Themes::githubLight())->block("a\nb", 'js', new RenderOptions(lineNumbers: true, highlight: [2])));
});

test('TwigBundle picks up the extension, so templates can use the filter, the tag and highlight_css', function () {
    $kernel = symfony_kernel(['theme' => 'classic', 'options' => ['firstLine' => 3]], [
        'page.html.twig' => "<style>{{ highlight_css() }}</style>{{ code|highlight('js') }}{% highlight 'css' with { lineNumbers: true } %}\n    a { b: c }\n{% endhighlight %}",
    ]);
    $twig = $kernel->getContainer()->get('twig');
    $highlighter = new Highlighter(theme: Themes::classic());

    expect($twig)
        ->toBeInstanceOf(Environment::class)
        ->and($twig->render('page.html.twig', ['code' => 'let a;']))
        ->toBe(
            '<style>' . Themes::classic()->css . '</style>' . $highlighter->block('let a;', 'js')
                . $highlighter->block('a { b: c }', 'css', new RenderOptions(lineNumbers: true, firstLine: 3)),
        );
});

test('an unknown theme is rejected while the container is built', function () {
    expect(static fn () => symfony_kernel(['theme' => 'solarized']))->toThrow(InvalidConfigurationException::class, 'solarized');
});

test('an unknown option is rejected while the container is built', function () {
    expect(static fn () => symfony_kernel(['options' => ['line_numbers' => true]]))->toThrow(InvalidConfigurationException::class, 'line_numbers');
});

test('an option value the highlighter cannot take is rejected while the container is built, naming its config path', function (array $options, string $message) {
    expect(static fn () => symfony_kernel(['options' => $options]))->toThrow(InvalidConfigurationException::class, $message);
})->with([
    'a first line of 0' => [
        ['firstLine' => 0],
        'Invalid configuration for path "highlighter.options.firstLine": Highlighter option \'firstLine\' takes a whole number from 1 to 999,999,999, got int 0.',
    ],
    'a tab size out of range' => [
        ['tabSize' => 99],
        'Invalid configuration for path "highlighter.options.tabSize": Highlighter option \'tabSize\' takes a whole number from 1 to 16, got int 99.',
    ],
    'a stray negative in a line list' => [
        ['highlight' => '3-4,6,-8'],
        "Highlighter option 'highlight' takes line numbers and ranges, such as '1,3-5', got string '3-4,6,-8', in which string '-8' is not one.",
    ],
    'a flag as a word nobody knows' => [['lineNumbers' => 'maybe'], 'Invalid configuration for path "highlighter.options.lineNumbers"'],
    'a range of words' => [
        ['highlight' => 'a-b'],
        "path \"highlighter.options.highlight\": Highlighter option 'highlight' takes line numbers and ranges, such as '1,3-5', got string 'a-b'.",
    ],
]);

test('the services are built on first use, not when the container boots', function () {
    $container = symfony_kernel()->getContainer();

    expect($container->initialized(Highlighter::class))->toBeFalse();
    $container->get(CodeBlocks::class);
    expect($container->initialized(Highlighter::class))->toBeTrue();
});

test('strict follows kernel.debug unless the config sets it', function () {
    expect(symfony_kernel()->getContainer()->get(CodeBlocks::class)->strict)
        ->toBe(symfony_kernel()->isDebug())
        ->and(symfony_kernel(['strict' => true])->getContainer()->get(CodeBlocks::class)->strict)
        ->toBeTrue()
        ->and(symfony_kernel(['strict' => false])->getContainer()->get(CodeBlocks::class)->strict)
        ->toBeFalse();
});
