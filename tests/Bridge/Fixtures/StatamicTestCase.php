<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Tests\Bridge\Fixtures;

use HelgeSverre\Highlighter\Bridge\Laravel\HighlighterServiceProvider as LaravelProvider;
use HelgeSverre\Highlighter\Bridge\Statamic\HighlighterServiceProvider as StatamicProvider;
use Illuminate\Foundation\Application;
use Inertia\ServiceProvider as InertiaProvider;
use Orchestra\Testbench\TestCase;
use Override;
use ReflectionProperty;
use Statamic\Fieldtypes\Bard\Augmentor;
use Statamic\Providers\StatamicServiceProvider;

/**
 * A Laravel application with Statamic and both of this package's providers, the
 * way Statamic's own AddonTestCase sets one up, minus the addon manifest: this
 * package is not an addon. Content is never read, so the Stache stays empty.
 */
abstract class StatamicTestCase extends TestCase
{
    /** @var array<string, mixed> config for the next application, by dotted key */
    public static array $config = [];

    /**
     * Start the test over with an application that has $config set.
     *
     * @param array<string, mixed> $config by dotted key
     */
    public function restartWith(array $config): void
    {
        self::$config = $config;
        self::forgetBard();
        $this->refreshApplication();
    }

    #[Override]
    protected function tearDown(): void
    {
        self::forgetBard();
        self::$config = [];

        parent::tearDown();
    }

    /** Bard keeps its extensions in static properties, beyond any application. */
    private static function forgetBard(): void
    {
        new ReflectionProperty(Augmentor::class, 'extensionReplacements')->setValue(null, []);
    }

    /**
     * @param Application $app
     * @return list<class-string>
     */
    #[Override]
    protected function getPackageProviders($app): array
    {
        return [StatamicServiceProvider::class, InertiaProvider::class, LaravelProvider::class, StatamicProvider::class];
    }

    /** @param Application $app */
    #[Override]
    protected function defineEnvironment($app): void
    {
        $config = $app->make('config');
        $config->set('statamic.stache.watcher', false);
        $config->set('statamic.users.repository', 'file');
        $config->set('statamic.editions.pro', false);
        foreach (self::$config as $key => $value) {
            $config->set($key, $value);
        }
    }
}
