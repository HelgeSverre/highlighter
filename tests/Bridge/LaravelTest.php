<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\CommonMark\HighlighterExtension;
use HelgeSverre\Highlighter\Bridge\Laravel\BladeTemplate;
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

test('a directive without arguments or without @endhighlight is left to Blade', function () {
    expect(blade_render('@highlight a @endhighlight'))
        ->toBe('@highlight a @endhighlight')
        ->and(blade_render("@highlight('js') never closed"))
        ->toBe("@highlight('js') never closed")
        ->and(blade_render('user@highlight(x)@endhighlight'))
        ->toBe('user@highlight(x)@endhighlight');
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
]);
test('a component attribute that is not an option is an error', function () {
    expect(static fn () => blade_render('<x-highlight language="js" class="big">x</x-highlight>'))
        ->toThrow(ViewException::class, "Unknown highlighter option 'class'");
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
    $time = static function (string $input): float {
        $best = INF;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $start = hrtime(true);
            BladeTemplate::compile($input);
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
                    ->and(str_contains($strip($template), $strip((string) $body)))
                    ->toBeTrue(var_export($template, true));
            }
        }
    } finally {
        restore_error_handler();
    }
});
