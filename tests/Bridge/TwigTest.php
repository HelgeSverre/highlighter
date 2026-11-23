<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use HelgeSverre\Highlighter\Bridge\Twig\HighlighterExtension;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Theme\Themes;
use Twig\Environment;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;
use Twig\Loader\ArrayLoader;

/**
 * $template rendered by a real Twig environment with HTML autoescaping on.
 *
 * @param array<string, mixed> $context
 * @param array<string, mixed> $environment Twig options
 */
function twig_render(string $template, array $context = [], ?HighlighterExtension $extension = new HighlighterExtension(), array $environment = []): string
{
    $twig = new Environment(new ArrayLoader(['page' => $template]), ['autoescape' => 'html', 'strict_variables' => true, ...$environment]);
    if ($extension !== null) {
        $twig->addExtension($extension);
    }

    return $twig->render('page', $context);
}

test('the filter highlights a variable as a complete block that is not escaped again', function () {
    $code = '<?php echo "<b>";';

    expect(twig_render('{{ code|highlight("php") }}', ['code' => $code]))
        ->toBe(new Highlighter()->block($code, 'php'));
});

test('the filter takes options named as in RenderOptions', function () {
    $code = "a\nb\nc";

    expect(twig_render("{{ code|highlight('js', { lineNumbers: true, firstLine: 3, highlight: '4-5' }) }}", ['code' => $code]))
        ->toBe(new Highlighter()->block($code, 'js', new RenderOptions(lineNumbers: true, firstLine: 3, highlight: [4, 5])));
});

test('the filter highlights the language from a variable, and an unknown one as plain text', function () {
    $html = twig_render('{{ code|highlight(lang) }}', ['code' => '<x>', 'lang' => 'klingon']);

    expect($html)->toContain('data-lang="text"', '&lt;x&gt;')->not->toContain('<x>');
});

test('the tag highlights its body, dedented, with options after with', function () {
    $template = <<<'TWIG'
        <div>
            {% highlight 'php' with { lineNumbers: true } %}
                <?php
                if ($a) {
                    echo 1;
                }
            {% endhighlight %}
        </div>
        TWIG;

    $expected = new Highlighter()->block("<?php\nif (\$a) {\n    echo 1;\n}", 'php', new RenderOptions(lineNumbers: true));

    expect(twig_render($template))->toBe("<div>\n    {$expected}</div>");
});

test('the tag prints values inside its body raw, so the highlighter escapes them exactly once', function () {
    $template = "{% highlight 'html' %}<p>{{ text }}</p>{% endhighlight %}";

    expect(twig_render($template, ['text' => '<b>&']))
        ->toBe(new Highlighter()->block('<p><b>&</p>', 'html'));
});

test('the tag body still runs as Twig, and verbatim keeps Twig syntax literal', function () {
    $template = "{% highlight 'twig' %}{% verbatim %}{{ name|upper }}{% endverbatim %}{% for i in 1..2 %}{{ i }}{% endfor %}{% endhighlight %}";

    expect(twig_render($template))->toBe(new Highlighter()->block('{{ name|upper }}12', 'twig'));
});

test('the tag leaves autoescaping on for the rest of the template', function () {
    $template = "{% highlight 'js' %}x{% endhighlight %}{{ after }}";

    expect(twig_render($template, ['after' => '<i>']))->toEndWith('&lt;i&gt;');
});

test('the tag works when templates compile with yield and when they do not', function (bool $useYield) {
    $template = "{% highlight lang with opts %}  a = 1\n  b = 2{% endhighlight %}";
    $context = ['lang' => 'python', 'opts' => ['focus' => 2]];

    expect(twig_render($template, $context, environment: ['use_yield' => $useYield]))
        ->toBe(new Highlighter()->block("a = 1\nb = 2", 'python', new RenderOptions(focus: [2])));
})->with(['yield' => [true], 'echo' => [false]]);

test('the tag can sit inside blocks, loops and includes', function () {
    $twig = new Environment(new ArrayLoader([
        'base' => '{% block body %}{% endblock %}',
        'child' => "{% extends 'base' %}{% block body %}{% for l in langs %}{% include 'part' %}{% endfor %}{% endblock %}",
        'part' => '{% highlight l %}x{% endhighlight %}',
    ]));
    $twig->addExtension(new HighlighterExtension());

    $highlighter = new Highlighter();
    expect($twig->render('child', ['langs' => ['js', 'css']]))->toBe($highlighter->block('x', 'js') . $highlighter->block('x', 'css'));
});

test('highlight_css prints the theme stylesheet unescaped', function () {
    $extension = new HighlighterExtension(new Highlighter(theme: Themes::auto()));

    expect(twig_render('<style>{{ highlight_css() }}</style>', extension: $extension))
        ->toBe('<style>' . Themes::auto()->css . '</style>');
});

test('options given to the extension apply to every block, and a block\'s own options win', function () {
    $extension = new HighlighterExtension(options: ['lineNumbers' => true, 'firstLine' => 7]);
    $highlighter = new Highlighter();

    expect(twig_render("{{ 'a'|highlight('js') }}|{% highlight 'js' with { firstLine: 1 } %}a{% endhighlight %}", extension: $extension))
        ->toBe(
            $highlighter->block('a', 'js', new RenderOptions(lineNumbers: true, firstLine: 7)) . '|' . $highlighter->block('a', 'js', new RenderOptions(lineNumbers: true)),
        );
});

test('the filter accepts null and numbers as code', function () {
    expect(twig_render('{{ nothing|highlight("js") }}{{ 42|highlight("js") }}', ['nothing' => null]))
        ->toBe(new Highlighter()->block('', 'js') . new Highlighter()->block('42', 'js'));
});

test('an unknown option is ignored, or fails the render with the option named in strict mode', function () {
    expect(twig_render("{{ 'a'|highlight('js', { lineNumber: true }) }}"))
        ->toBe(new Highlighter()->block('a', 'js'))
        ->and(static fn () => twig_render("{{ 'a'|highlight('js', { lineNumber: true }) }}", extension: new HighlighterExtension(strict: true)))
        ->toThrow(RuntimeError::class, "Unknown highlighter option 'lineNumber'");
});

test('values of any type never fail the render, in strict mode too', function () {
    $strict = new HighlighterExtension(strict: true);

    expect(twig_render("{{ 'a'|highlight('js', { highlight: -1, wrap: 2, title: false, tabSize: [4] }) }}", extension: $strict))
        ->toBe(new Highlighter()->block('a', 'js'))
        ->and(twig_render("{{ 'a'|highlight('js', 'not options') }}{% highlight 'js' with 5 %}a{% endhighlight %}", extension: $strict))
        ->toBe(new Highlighter()->block('a', 'js') . new Highlighter()->block('a', 'js'))
        ->and(twig_render('{% highlight 42 %}a{% endhighlight %}{{ list|highlight(list) }}', ['list' => ['a']]))
        ->toBe(new Highlighter()->block('a', 'text') . new Highlighter()->block('', 'text'));
});

test('a language is read as people write it', function (string $language) {
    expect(twig_render('{{ code|highlight(lang) }}', ['code' => '$a', 'lang' => $language]))->toBe(new Highlighter()->block('$a', 'php'));
})->with([' php ', "php\n", 'PHP', 'language-php', '.php']);

test('an empty or missing language renders as plain text, like an unknown one', function () {
    $plain = new CodeBlocks()->block('<a>', 'no-such-language');

    expect(twig_render("{{ '<a>'|highlight }}"))
        ->toBe($plain)
        ->and(twig_render('{{ code|highlight(lang) }}', ['code' => '<a>', 'lang' => '']))
        ->toBe($plain)
        ->and(twig_render('{{ code|highlight(lang) }}', ['code' => '<a>', 'lang' => null]))
        ->toBe($plain)
        ->and(twig_render('{% highlight lang %}<a>{% endhighlight %}', ['lang' => null]))
        ->toBe($plain);
});

test('a tag that is never closed is a syntax error', function () {
    expect(static fn () => twig_render("{% highlight 'php' %}echo 1;"))->toThrow(SyntaxError::class);
});

test('invalid extension options fail when the extension is built', function () {
    expect(static fn () => new HighlighterExtension(options: ['copy' => true]))->toThrow(InvalidOptionException::class);
});

test('a Craft-style registration on an existing environment works the same way', function () {
    // Craft's View::registerTwigExtension() adds the extension to the site and
    // control panel environments with addExtension(); this is that call.
    $twig = new Environment(new ArrayLoader(['entry' => '{{ entry.code|highlight(entry.lang) }}']));
    $twig->addExtension(new HighlighterExtension(new Highlighter(theme: Themes::githubLight())));

    expect($twig->render('entry', ['entry' => ['code' => 'a', 'lang' => 'js']]))
        ->toBe(new Highlighter(theme: Themes::githubLight())->block('a', 'js'));
});
