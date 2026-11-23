<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Laravel;

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\CommonMark\HighlighterExtension;
use HelgeSverre\Highlighter\Highlighter;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Compilers\BladeCompiler;
use Override;

/**
 * Laravel integration, discovered automatically through composer.json:
 *
 *  - {@see Highlighter} and {@see CodeBlocks} as singletons, built from
 *    `config/highlighter.php` (`theme`, and default `options` for every block),
 *    and the CommonMark {@see HighlighterExtension} built from the same config,
 *    for any Markdown converter the application sets up;
 *  - `@highlight('php', ['lineNumbers' => true]) … @endhighlight`;
 *  - `<x-highlight language="php" :line-numbers="true"> … </x-highlight>`;
 *  - `@highlightStyles`, the theme's `<style>` element, once per page.
 *
 * Publish the config with `php artisan vendor:publish --tag=highlighter-config`,
 * and a static stylesheet for each built-in theme with `--tag=highlighter-css`
 * (into `public/vendor/highlighter/`).
 *
 * Nothing is built until it is used: the highlighter when first resolved, the Blade
 * syntax when Blade's compiler is.
 */
final class HighlighterServiceProvider extends ServiceProvider
{
    private const string CONFIG = __DIR__ . '/resources/config/highlighter.php';

    private const string CSS = __DIR__ . '/resources/css';

    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(self::CONFIG, 'highlighter');

        $this->app->singleton(Highlighter::class, static function (Container $app): Highlighter {
            $theme = $app->make('config')->get('highlighter.theme') ?? 'github-dark';

            return new Highlighter(theme: CodeBlocks::theme((string) $theme));
        });
        $this->app->singleton(CodeBlocks::class, static fn (Container $app): CodeBlocks => new CodeBlocks(
            $app->make(Highlighter::class),
            self::options($app),
            self::strict($app),
        ));
        // Only built when asked for, so league/commonmark stays optional.
        $this->app->singleton(HighlighterExtension::class, static fn (Container $app): HighlighterExtension => new HighlighterExtension(
            $app->make(Highlighter::class),
            self::options($app),
        ));
    }

    /** @return array<array-key, mixed> the configured default options for every block */
    private static function options(Container $app): array
    {
        return (array) ($app->make('config')->get('highlighter.options') ?? []);
    }

    /**
     * Whether an option name that does not exist throws: the config's `strict`, or
     * when that is null, `app.debug`, so a typo fails while developing and a name
     * an editor typed into content never takes a production page down.
     */
    private static function strict(Container $app): bool
    {
        $config = $app->make('config');

        return (bool) ($config->get('highlighter.strict') ?? $config->get('app.debug', false));
    }

    public function boot(): void
    {
        $this->publishes([self::CONFIG => $this->app->configPath('highlighter.php')], 'highlighter-config');
        $this->publishes([self::CSS => $this->app->publicPath('vendor/highlighter')], 'highlighter-css');

        $this->callAfterResolving('blade.compiler', static function (BladeCompiler $blade): void {
            // Laravel before 10 (Winter CMS runs on 9) has no hook to read a template before
            // Blade does, so there the directive and the component are not offered; the
            // bindings, the configuration and @highlightStyles still are.
            if (method_exists($blade, 'prepareStringsForCompilationUsing')) {
                $blade->prepareStringsForCompilationUsing(BladeTemplate::compile(...));
                $blade->component(HighlightComponent::class, 'highlight');
            }
            $blade->directive('highlightStyles', static fn (): string => '<?php echo $__env->getContainer()->make(\\' . CodeBlocks::class . '::class)->styleTag(); ?>');
        });
    }
}
