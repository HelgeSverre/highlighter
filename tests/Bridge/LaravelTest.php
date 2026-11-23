<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Bridge\BlockOptions;
use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\CommonMark\HighlighterExtension;
use HelgeSverre\Highlighter\Bridge\Laravel\BladeTemplate;
use HelgeSverre\Highlighter\Bridge\Laravel\HighlightComponent;
use HelgeSverre\Highlighter\Bridge\Laravel\HighlighterServiceProvider;
use HelgeSverre\Highlighter\Bridge\Laravel\UnreadableHighlightException;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Tests\Bridge\Fixtures\TemporaryDirectory;
use HelgeSverre\Highlighter\Theme\Themes;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\View\Factory;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\ViewException;
use Illuminate\View\ViewServiceProvider;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\MarkdownConverter;

/**
 * A container wired the way a Laravel application wires views: config, files,
 * events, Laravel's own ViewServiceProvider, then this package's provider. The
 * application class itself (illuminate/foundation) is not installed, so the few
 * methods the providers call on it are stood in for here.
 *
 * @param array<string, mixed> $config the `highlighter` config, merged over the package defaults
 */
function laravel_app(array $config = []): Container
{
    $dir = TemporaryDirectory::path('blade');
    foreach ([$dir, "{$dir}/compiled"] as $path) {
        if (is_dir($path)) {
            continue;
        }
        mkdir($path, 0o777, true);
    }

    $app = new class extends Container {
        public function configPath(string $path = ''): string
        {
            return '/app/config/' . $path;
        }

        public function publicPath(string $path = ''): string
        {
            return '/app/public/' . $path;
        }

        public function terminating(callable $callback): static
        {
            return $this;
        }
    };
    Container::setInstance($app);

    $settings = ['view' => ['paths' => [$dir], 'compiled' => "{$dir}/compiled"]];
    if ($config !== []) {
        $settings['highlighter'] = $config;
    }
    $app->instance('config', new Repository($settings));
    $app->singleton('files', static fn (): Filesystem => new Filesystem());
    $app->singleton('events', static fn (Container $app): Dispatcher => new Dispatcher($app));
    $app->alias('view', Factory::class);

    new ViewServiceProvider($app)->register();
    $provider = new HighlighterServiceProvider($app);
    $provider->register();
    $provider->boot();

    return $app;
}

/**
 * $template rendered as a Blade view file through the real view factory.
 *
 * @param array<string, mixed> $data
 */
function blade_render(string $template, array $data = [], ?Container $app = null): string
{
    static $views = 0;
    $app ??= laravel_app();
    $name = 'page' . getmypid() . '_' . ++$views;
    $dir = $app->make('config')->get('view.paths')[0];
    file_put_contents("{$dir}/{$name}.blade.php", $template);

    return $app->make('view')->make($name, $data)->render();
}

afterAll(static fn () => TemporaryDirectory::remove(TemporaryDirectory::path('blade')));

test('the provider binds one Highlighter and one CodeBlocks, built only when first resolved', function () {
    $app = laravel_app();

    expect($app->resolved(Highlighter::class))
        ->toBeFalse()
        ->and($app->make(Highlighter::class))
        ->toBe($app->make(Highlighter::class))
        ->and($app->make(CodeBlocks::class)->highlighter)
        ->toBe($app->make(Highlighter::class))
        ->and($app->make(Highlighter::class)->theme()->name)
        ->toBe('github-dark');
});

test('the config picks the theme and the default options for every block', function () {
    $app = laravel_app(['theme' => 'classic', 'options' => ['lineNumbers' => true]]);

    expect($app->make(Highlighter::class)->theme()->name)
        ->toBe('classic')
        ->and($app->make(CodeBlocks::class)->block('a', 'js'))
        ->toBe(new Highlighter(theme: Themes::classic())->block('a', 'js', new RenderOptions(lineNumbers: true)));
});

test('the provider binds one CommonMark extension built from the same config', function () {
    $app = laravel_app(['options' => ['lineNumbers' => true]]);
    $environment = new Environment();
    $environment->addExtension(new CommonMarkCoreExtension());
    $environment->addExtension($app->make(HighlighterExtension::class));

    expect($app->make(HighlighterExtension::class))
        ->toBe($app->make(HighlighterExtension::class))
        ->and(
            new MarkdownConverter($environment)
                ->convert("```js\na\n```")
                ->getContent(),
        )
        ->toBe(new Highlighter()->block('a', 'js', new RenderOptions(lineNumbers: true)) . "\n");
});

test('the package config fills in what the application config leaves out', function () {
    $app = laravel_app(['options' => ['wrap' => true]]);

    expect($app->make('config')->get('highlighter'))->toBe([
        'theme' => 'github-dark',
        'options' => ['wrap' => true],
        'strict' => null,
        'statamic' => ['markdown' => true, 'bard' => true],
    ]);
});

test('an unknown theme in the config fails when the highlighter is resolved', function () {
    $app = laravel_app(['theme' => 'solarized']);

    expect(static fn () => $app->make(Highlighter::class))->toThrow(InvalidArgumentException::class, "Unknown highlighter theme 'solarized'");
});

test('the config and one stylesheet per built-in theme are publishable', function () {
    laravel_app();
    $config = ServiceProvider::pathsToPublish(HighlighterServiceProvider::class, 'highlighter-config');
    $css = ServiceProvider::pathsToPublish(HighlighterServiceProvider::class, 'highlighter-css');

    expect(array_values($config))
        ->toBe(['/app/config/highlighter.php'])
        ->and(is_file((string) array_key_first($config)))
        ->toBeTrue()
        ->and(array_values($css))
        ->toBe(['/app/public/vendor/highlighter']);

    $files = glob(array_key_first($css) . '/*.css') ?: [];
    expect(array_map(static fn (string $file): string => basename($file, '.css'), $files))->toEqualCanonicalizing(Themes::names());
});

test('each published stylesheet is its theme\'s current CSS', function (string $name) {
    $file = dirname(__DIR__, 2) . "/src/Bridge/Laravel/resources/css/{$name}.css";
    $css = (Themes::byName($name)->css ?? '') . "\n";
    // The files are generated: run with HIGHLIGHTER_WRITE_CSS=1 after a theme change.
    if (getenv('HIGHLIGHTER_WRITE_CSS') === '1') {
        file_put_contents($file, $css);
    }

    // Compared as a bool: a diff of two minified stylesheets is unreadable.
    expect(file_get_contents($file) === $css)->toBeTrue("{$name}.css is out of date; rerun this test with HIGHLIGHTER_WRITE_CSS=1");
})->with(Themes::names());

test('the directive highlights its body as literal code, dedented, with options', function () {
    $template = <<<'BLADE'
        <div>
            @highlight('php', ['lineNumbers' => true, 'highlight' => '2'])
                <?php echo "{{ $name }}"; ?>
                @if ($x) {!! $y !!} @endif
            @endhighlight
        </div>
        BLADE;

    $code = "<?php echo \"{{ \$name }}\"; ?>\n@if (\$x) {!! \$y !!} @endif";
    $expected = new Highlighter()->block($code, 'php', new RenderOptions(lineNumbers: true, highlight: [2]));

    expect(blade_render($template))->toBe("<div>\n    {$expected}\n</div>");
});

test('the directive takes its language and options from view data', function () {
    $html = blade_render("@highlight(\$lang, \$opts)\nx = 1\n@endhighlight", ['lang' => 'python', 'opts' => ['focus' => [1]]]);

    expect($html)->toBe(new Highlighter()->block('x = 1', 'python', new RenderOptions(focus: [1])));
});

test('the directive keeps the line break that follows it', function () {
    expect(blade_render("@highlight('js')a@endhighlight\nafter"))->toBe(new Highlighter()->block('a', 'js') . "\nafter");
});

test('two directives, and Blade around them, compile independently', function () {
    $html = blade_render("@if (true)@highlight('js')a@endhighlight @endif|{{ \$v }}|@highlight('css')b@endhighlight", ['v' => '<i>']);

    expect($html)->toBe(new Highlighter()->block('a', 'js') . ' |&lt;i&gt;|' . new Highlighter()->block('b', 'css'));
});

test('verbatim blocks, comments and @@highlight are not treated as highlight blocks', function () {
    $template = "@verbatim@highlight('js')a@endhighlight@endverbatim|{{-- @highlight('js')b@endhighlight --}}|@@highlight('js')";

    expect(blade_render($template))->toBe("@highlight('js')a@endhighlight||@highlight('js')");
});

test('a directive without arguments is plain text, and one without any @endhighlight is left to Blade', function () {
    expect(blade_render('@highlight a @endhighlight'))
        ->toBe(new Highlighter()->block('a', 'text'))
        ->and(blade_render("@highlight\n<?php define('HIGHLIGHTER_BODY_RAN_3', true); ?>\n@endhighlight"))
        ->toBe(new Highlighter()->block("<?php define('HIGHLIGHTER_BODY_RAN_3', true); ?>", 'text'))
        ->and(defined('HIGHLIGHTER_BODY_RAN_3'))
        ->toBeFalse()
        ->and(blade_render("@highlight('js') never closed"))
        ->toBe("@highlight('js') never closed")
        ->and(blade_render('user@highlight(x) and more'))
        ->toBe('user@highlight(x) and more');
});

test('the argument list may start after whitespace or on the next line', function () {
    expect(blade_render("@highlight   ('js')a@endhighlight|@highlight\n('js')b@endhighlight|@highlight\r\n\t('js')c@endhighlight"))
        ->toBe(new Highlighter()->block('a', 'js') . '|' . new Highlighter()->block('b', 'js') . '|' . new Highlighter()->block('c', 'js'));
});

test('blocks nest, so a body may show the directive itself', function () {
    $template = "@highlight('blade')\n@highlight('js')\n<?php define('HIGHLIGHTER_BODY_RAN_4', true); ?>\n@endhighlight\ntail {{ 1 }}\n@endhighlight";

    expect(blade_render($template))
        ->toBe(new Highlighter()->block("@highlight('js')\n<?php define('HIGHLIGHTER_BODY_RAN_4', true); ?>\n@endhighlight\ntail {{ 1 }}", 'blade'))
        ->and(defined('HIGHLIGHTER_BODY_RAN_4'))
        ->toBeFalse();
});

test('@@endhighlight and @@highlight in a body are the literal text', function () {
    expect(blade_render("@highlight('php')\n\$closer = '@@endhighlight'; \$opener = '@@highlight';\n@endhighlight"))
        ->toBe(new Highlighter()->block("\$closer = '@endhighlight'; \$opener = '@highlight';", 'php'));
});

test('a body that holds its own @endhighlight fails the compile at the closer left over, and nothing after it runs', function (string $template, int $line) {
    expect(static fn () => blade_render($template))
        ->toThrow(
            UnreadableHighlightException::class,
            "The @endhighlight on line {$line} of the template closes no block. If it is part of a body, that body ended at an earlier @endhighlight: write @@endhighlight for the literal text.",
        )
        ->and(defined('HIGHLIGHTER_BODY_RAN_5'))
        ->toBeFalse();
})->with([
    'in a string' => ["@highlight('php')\n<?php \$closer = '@endhighlight'; ?>\n<?php define('HIGHLIGHTER_BODY_RAN_5', true); ?>\n@endhighlight", 4],
    'written after a word' => ["@highlight('php')\necho 1;x@endhighlight\n<?php define('HIGHLIGHTER_BODY_RAN_5', true); ?>\n@endhighlight", 4],
    'after @@highlight' => ["@@highlight('php')\n{{ define('HIGHLIGHTER_BODY_RAN_5', true) }}\n@endhighlight", 3],
]);

test('an opener no closer balances fails the compile', function () {
    expect(static fn () => blade_render("@highlight('php')\nouter\n@highlight('js')\ninner\n@endhighlight\n<?php define('HIGHLIGHTER_BODY_RAN_6', true); ?>"))
        ->toThrow(UnreadableHighlightException::class, 'The @highlight on line 1 of the template has no @endhighlight that closes it')
        ->and(defined('HIGHLIGHTER_BODY_RAN_6'))
        ->toBeFalse();
});

test('a parenthesis in a comment or heredoc in the arguments does not end them', function (string $arguments, ?RenderOptions $options) {
    expect(blade_render("@highlight({$arguments})\nx\n@endhighlight"))->toBe(new Highlighter()->block('x', 'js', $options));
})->with([
    'a line comment' => ["'js' // a ) here\n", null],
    'a hash comment' => ["'js', # it's )\n['wrap' => true]", new RenderOptions(wrap: true)],
    'a block comment' => ["'js' /* ) @endhighlight */", null],
    'a heredoc' => ["'js', ['title' => <<<EOT\n  a) b\n  EOT]", new RenderOptions(title: 'a) b')],
    'a nowdoc' => ["'js', ['title' => <<<'EOT'\n@endhighlight )\nEOT]", new RenderOptions(title: '@endhighlight )')],
    'a division' => ["'js', ['tabSize' => 8/2]", new RenderOptions(tabSize: 4)],
]);

test('highlight syntax in echoes, @php blocks and PHP is left alone', function () {
    expect(blade_render("{{ '@highlight(\"php\") x @endhighlight' }}|{!! '@endhighlight' !!}|@{{ '@highlight' }}"))
        ->toBe('@highlight(&quot;php&quot;) x @endhighlight|@endhighlight|{{ \'@highlight\' }}')
        ->and(blade_render("@php \$x = \"@highlight('php') y @endhighlight\"; @endphp\n{!! \$x !!}"))
        ->toBe("@highlight('php') y @endhighlight")
        ->and(blade_render("<?php echo '@highlight x @endhighlight'; ?>|<?PHP echo '@endhighlight'; ?>"))
        ->toBe('@highlight x @endhighlight|@endhighlight');
});

test('a block in an HTML attribute value fails the compile', function () {
    expect(static fn () => blade_render("<div>\n<div title=\"@highlight('php') {{ 1 }} @endhighlight\"></div>"))
        ->toThrow(UnreadableHighlightException::class, 'The @highlight on line 2 of the template stands inside an HTML attribute value')
        ->and(blade_render("<p>a < b</p> <p title=\"x\">@highlight('js')y@endhighlight</p>"))
        ->toBe('<p>a < b</p> <p title="x">' . new Highlighter()->block('y', 'js') . '</p>');
});

test('directive arguments may hold @highlight, @endhighlight and brackets in strings, and the body still never runs', function () {
    $template = "@highlight('php', ['title' => 'about @highlight and @endhighlight (or )'])\n<?php define('HIGHLIGHTER_BODY_RAN_1', true); ?>\nHi {{ 1 + 1 }}\n@endhighlight";

    $html = blade_render($template);

    expect(defined('HIGHLIGHTER_BODY_RAN_1'))
        ->toBeFalse()
        ->and($html)
        ->toBe(new Highlighter()->block(
            "<?php define('HIGHLIGHTER_BODY_RAN_1', true); ?>\nHi {{ 1 + 1 }}",
            'php',
            new RenderOptions(title: 'about @highlight and @endhighlight (or )'),
        ));
});

test('a directive whose arguments cannot be read before its @endhighlight fails instead of compiling its body', function (string $template) {
    expect(static fn () => blade_render($template))
        ->toThrow(UnreadableHighlightException::class, 'The arguments of @highlight on line 2 of the template are not closed')
        ->and(defined('HIGHLIGHTER_BODY_RAN_2'))
        ->toBeFalse();
})->with([
    'unclosed list' => ["x\n@highlight('php'\n<?php define('HIGHLIGHTER_BODY_RAN_2', true); ?>\n@endhighlight"],
    'unclosed string' => ["x\n@highlight('php)\n<?php define('HIGHLIGHTER_BODY_RAN_2', true); ?>\n@endhighlight"],
    'too long' => ["x\n@highlight('php', [" . str_repeat('1, ', 1000) . "])\n<?php define('HIGHLIGHTER_BODY_RAN_2', true); ?>\n@endhighlight"],
]);
test('the component highlights its body as literal code with kebab-case options', function () {
    $template = <<<'BLADE'
        <x-highlight language="php" :line-numbers="true" first-line="5" highlight="6">
            <?php
            echo '{{ $not_blade }}';
        </x-highlight>
        BLADE;

    expect(blade_render($template))
        ->toBe(new Highlighter()->block("<?php\necho '{{ \$not_blade }}';", 'php', new RenderOptions(lineNumbers: true, firstLine: 5, highlight: [6])));
});

test('the component takes code from a variable, options as an array, and attributes written as option names', function () {
    $html = blade_render(
        '<x-highlight :language="$lang" :code="$code" :options="[\'wrap\' => true]" copyButton />',
        ['lang' => 'js', 'code' => "let a = '<b>';"],
    );

    expect($html)->toBe(new Highlighter()->block("let a = '<b>';", 'js', new RenderOptions(wrap: true, copyButton: true)));
});

test('the component attributes may hold quotes and angle brackets', function () {
    $html = blade_render("<x-highlight language=\"js\" :highlight=\"1 > 0 ? [1] : []\" title='a \"b\" > c'>x</x-highlight>");

    expect($html)->toBe(new Highlighter()->block('x', 'js', new RenderOptions(highlight: [1], title: 'a "b" > c')));
});

test('a component tag with a body that cannot be read fails instead of compiling its body', function (string $template, string $message) {
    expect(static fn () => blade_render($template))->toThrow(UnreadableHighlightException::class, $message);
})->with([
    'closing tag in an attribute' => ['<x-highlight language="js" title="about </x-highlight>"><?php exit; ?></x-highlight>', 'An attribute of the <x-highlight> tag on line 1'],
    'opening tag in an attribute' => ['<x-highlight language="js" title="<x-highlight">{{ 1 }}</x-highlight>', 'An attribute of the <x-highlight> tag on line 1'],
    'tag that does not end' => ["\n<x-highlight language=\"js\" <x-highlight>{{ 1 }}</x-highlight>", 'The <x-highlight> tag on line 2'],
    'tag left open before code' => ["<x-highlight language=\"php\"\n<?php exit; ?>\n</x-highlight>", 'The <x-highlight> tag on line 1'],
    'no closing tag' => ["<x-highlight language=\"php\">\n<?php exit; ?>\n", 'The <x-highlight> on line 1 of the template has no </x-highlight> that closes it'],
    'a closing tag in the body' => [
        "<x-highlight language=\"php\">\n<?php echo '</x-highlight>'; ?>\n{{ 1 }}\n</x-highlight>",
        'The </x-highlight> on line 4 of the template closes no block',
    ],
    'a closing tag after a self-closing one' => [
        "<x-highlight language=\"php\" code=\"x\" />\n{{ 1 }}\n</x-highlight>",
        'The </x-highlight> on line 3 of the template closes no block',
    ],
    'in an attribute value' => ['<div title="<x-highlight>a</x-highlight>"></div>', 'The <x-highlight> on line 1 of the template stands inside an HTML attribute value'],
]);

test('component tags nest, so a body may show the component itself', function () {
    $template = "<x-highlight language=\"blade\">\n<x-highlight language=\"js\">{{ 1 }}</x-highlight>\n<x-highlight code=\"a\" />\n</x-highlight>";

    expect(blade_render($template))->toBe(new Highlighter()->block("<x-highlight language=\"js\">{{ 1 }}</x-highlight>\n<x-highlight code=\"a\" />", 'blade'));
});

test('the x: spelling of the component tag is read too', function () {
    expect(blade_render('<x:highlight language="js">{{ 1 }}</x:highlight>'))->toBe(new Highlighter()->block('{{ 1 }}', 'js'));
});

test(':code wins over a body, and both are an error in strict mode', function () {
    $template = "<x-highlight language=\"js\" :code=\"'from code'\">from body</x-highlight>";

    expect(blade_render($template))
        ->toBe(new Highlighter()->block('from code', 'js'))
        ->and(static fn () => blade_render($template, app: laravel_app(['strict' => true])))
        ->toThrow(ViewException::class, '<x-highlight> takes its code from :code or from its body, not both.');
});
test('a component attribute that is not an option is ignored, or an error in strict mode, which follows app.debug', function () {
    expect(blade_render('<x-highlight language="js" class="big">x</x-highlight>'))
        ->toBe(new Highlighter()->block('x', 'js'))
        ->and(static fn () => blade_render('<x-highlight language="js" class="big">x</x-highlight>', app: laravel_app(['strict' => true])))
        ->toThrow(ViewException::class, "Unknown highlighter option 'class'");

    $app = laravel_app();
    $app->make('config')->set('app.debug', true);

    expect(static fn () => blade_render("@highlight('js', ['colour' => 1])x@endhighlight", app: $app))->toThrow(ViewException::class, "Unknown highlighter option 'colour'");
});

test('the strict config wins over app.debug', function () {
    $app = laravel_app(['strict' => false]);
    $app->make('config')->set('app.debug', true);

    expect($app->make(CodeBlocks::class)->strict)->toBeFalse();
});

test('component values of any type, null language and code included, never fail the page', function () {
    $html = blade_render(
        '<x-highlight :language="$none" :code="$none" :title="$flag" :highlight="$zero" :first-line="$minus" :wrap="$two" :options="$none" />'
        . '<x-highlight language=" PHP " :code="$year" :title="$year" />',
        ['none' => null, 'flag' => true, 'zero' => 0, 'minus' => -1, 'two' => 2, 'year' => 2024],
        laravel_app(['strict' => true]),
    );

    expect($html)->toBe(new Highlighter()->block('', 'text') . new Highlighter()->block('2024', 'php', new RenderOptions(title: '2024')));
});

test('a blank component attribute keeps the configured default', function () {
    expect(blade_render('<x-highlight language="js" line-numbers="" highlight="banana">x</x-highlight>', app: laravel_app(['options' => ['lineNumbers' => true]])))
        ->toBe(new Highlighter()->block('x', 'js', new RenderOptions(lineNumbers: true)));
});

test('every block option is a component parameter, so Blade passes its value without escaping it', function () {
    $parameters = array_map(
        static fn (ReflectionParameter $parameter): string => $parameter->getName(),
        new ReflectionMethod(HighlightComponent::class, '__construct')->getParameters(),
    );

    expect($parameters)->toContain(...BlockOptions::names());
});

test('strings given as attributes are escaped exactly once in the block', function (string $text) {
    $expected = new Highlighter()->block('x', 'js', new RenderOptions(title: $text, fileName: $text, languageBadge: $text, copyButton: true, copyLabel: $text));
    $template =
        '<x-highlight language="js" :title="$t" :file-name="$t" :language-badge="$t" copy-button :copy-label="$t">x</x-highlight>'
        . '<x-highlight language="js" :code="\'x\'" :options="[\'title\' => $t, \'fileName\' => $t, \'languageBadge\' => $t, \'copyButton\' => true, \'copyLabel\' => $t]" />';

    expect(blade_render($template, ['t' => $text]))->toBe($expected . $expected);
})->with(['Tom & Jerry', '<script>alert(1)</script>', 'say "hi" & \'bye\'', '&amp; already an entity', '&lt;b&gt;']);

test('a literal attribute string is escaped exactly once too', function () {
    expect(blade_render('<x-highlight language="js" title="Tom & Jerry <b>" file-name="a&amp;b">x</x-highlight>'))
        ->toBe(new Highlighter()->block('x', 'js', new RenderOptions(title: 'Tom & Jerry <b>', fileName: 'a&amp;b')));
});

test('code in an unknown language renders as plain text', function () {
    expect(blade_render("@highlight('klingon')<b>@endhighlight"))->toContain('data-lang="text"', '&lt;b&gt;');
});

test('the styles directive prints the configured theme\'s style element', function () {
    expect(blade_render('@highlightStyles', app: laravel_app(['theme' => 'auto'])))->toBe(Themes::auto()->styleTag());
});

test('templates without highlight syntax pass through untouched', function () {
    $template = "@if(\$a) {{ \$b }} @endif <x-other /> @highlightStyles";

    expect(BladeTemplate::compile($template))->toBe($template);
});

test('the body is carried base64-encoded, so no template syntax survives in it', function () {
    $compiled = BladeTemplate::compile("@highlight('php')<?php ?> {{ \$a }} @if <x-y>@endhighlight<x-highlight language='a'>@php</x-highlight>");

    expect($compiled)->not->toContain('{{', '@if', '<?php ?>', '@php', '<x-y>')->toContain(base64_encode('<?php ?> {{ $a }} @if <x-y>'), base64_encode('@php'));
});

test('stray openers scale linearly', function (string $unit) {
    // How long it takes to fail counts as much as how long it takes to pass.
    $compiles = static function (string $input): bool {
        try {
            BladeTemplate::compile($input);

            return true;
        } catch (UnreadableHighlightException) {
            return false;
        }
    };
    $time = static function (string $input) use ($compiles): float {
        $best = INF;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $start = hrtime(true);
            $compiles($input);
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    };

    $small = $time(str_repeat($unit, (int) (8_192 / strlen($unit))));
    $large = $time(str_repeat($unit, (int) (32_768 / strlen($unit))));

    expect($large)->toBeLessThan(max(1.0, $small * 10), "{$small} ms at 8 KB, {$large} ms at 32 KB");
})->with([
    'unclosed directives' => ["@highlight('js')"],
    'unbalanced arguments' => ['@highlight(('],
    'unclosed quotes in arguments' => ["@highlight('"],
    'unclosed component tags' => ['<x-highlight '],
    'open component tags without a closing tag' => ['<x-highlight>'],
    'unclosed attribute quotes' => ['<x-highlight a="'],
    'unclosed comments' => ['{{-- @highlight'],
    'unclosed verbatim' => ['@verbatim @highlight'],
    'directives closed once at the end' => ["@highlight('js') "],
    'component tags, each closed' => ['<x-highlight a="b">c</x-highlight>'],
]);

test('any template compiles without warnings, and every carried body is a piece of the template', function () {
    mt_srand(11);
    $atoms = [
        '@highlight',
        "@highlight('js')",
        '@endhighlight',
        '<x-highlight',
        '<x-highlight>',
        '</x-highlight>',
        ' />',
        '>',
        '(',
        ')',
        "'",
        '"',
        '\\',
        '{{--',
        '--}}',
        '@verbatim',
        '@endverbatim',
        '@@',
        '@',
        'x',
        ' ',
        "\n",
        "\xff",
    ];
    $strip = static fn (string $s): string => str_replace([' ', "\t", "\n", "\r"], '', $s);
    // A body reads @@highlight and @@endhighlight as the literal text, one @ shorter.
    $unescape = static fn (string $s): string => str_replace(['@@endhighlight', '@@highlight'], ['@endhighlight', '@highlight'], $s);
    set_error_handler(static function (int $errno, string $message): never {
        throw new ErrorException($message, 0, $errno);
    });
    try {
        for ($i = 0; $i < 3_000; $i++) {
            $template = '';
            for ($j = mt_rand(1, 24); $j > 0; $j--) {
                $template .= $atoms[mt_rand(0, count($atoms) - 1)];
            }
            try {
                $compiled = BladeTemplate::compile($template);
            } catch (UnreadableHighlightException) {
                continue;
            }
            preg_match_all("/base64_decode\\('([^']*)'\\)/", $compiled, $bodies);
            foreach ($bodies[1] as $encoded) {
                $body = base64_decode($encoded, true);

                expect($body)
                    ->toBeString()
                    ->and(str_contains($strip($template), $strip((string) $body)) || str_contains($strip($unescape($template)), $strip((string) $body)))
                    ->toBeTrue(var_export($template, true));
            }
        }
    } finally {
        restore_error_handler();
    }
});

test('the bare word @highlight in a body is text, not a nested block', function () {
    $template = "@highlight('php')\n<?php echo \"@highlight directive, highlight\";\n@endhighlight";

    expect(BladeTemplate::compile($template))->not->toContain('@endhighlight')->not->toContain("\n<?php echo \"@highlight");
});

test('a theme name is read like a language name: case and spaces around it do not matter', function () {
    expect(CodeBlocks::theme(' AUTO '))->toEqual(CodeBlocks::theme('auto'));
});
