<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Symfony;

use HelgeSverre\Highlighter\Bridge\BlockOptions;
use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\Twig\HighlighterExtension;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Theme\Theme;
use HelgeSverre\Highlighter\Theme\Themes;
use Override;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Twig\Environment;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Symfony integration. Enable it in `config/bundles.php`, then configure it in
 * `config/packages/highlighter.yaml`:
 *
 *     highlighter:
 *         theme: auto              # github-dark (default), github-light, classic, auto
 *         strict: true             # unknown option names in templates throw; default %kernel.debug%
 *         options:                 # defaults for every block, named as in RenderOptions
 *             lineNumbers: true
 *             copyButton: true
 *
 * It registers {@see Highlighter} (autowirable, also as the `highlighter` service),
 * {@see CodeBlocks}, and, when twig/twig is installed, the Twig extension (filter
 * `highlight`, tag `{% highlight %}`, function `highlight_css()`), tagged so
 * TwigBundle picks it up. Services are built on first use.
 */
final class HighlighterBundle extends AbstractBundle
{
    protected string $extensionAlias = 'highlighter';

    #[Override]
    public function configure(DefinitionConfigurator $definition): void
    {
        // The tree fixes the option names; each value is checked by BlockOptions
        // as the tree is finalized, so an error names its path in the config.
        $options = $definition
            ->rootNode()
            ->children()
            ->enumNode('theme')
            ->values(Themes::names())
            ->defaultValue('github-dark')
            ->end()
            ->booleanNode('strict')
            ->info('Whether a block option name that does not exist throws; option values never do.')
            ->defaultValue('%kernel.debug%')
            ->end()
            ->arrayNode('options')
            ->normalizeKeys(false)
            ->addDefaultsIfNotSet()
            ->children();
        foreach (BlockOptions::names() as $name) {
            $options
                ->variableNode($name)
                ->validate()
                ->always(static function (mixed $value) use ($name): mixed {
                    if ($value !== null) {
                        BlockOptions::validate([$name => $value]);
                    }

                    return $value;
                })
                ->end()
                ->end();
        }
    }

    /**
     * @param array{theme: string, strict: bool|string, options: array<string, mixed>} $config
     */
    #[Override]
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $options = array_filter($config['options'], static fn (mixed $value): bool => $value !== null);
        BlockOptions::validate($options);

        $services = $container->services();

        $services
            ->set('highlighter.theme', Theme::class)
            ->factory([CodeBlocks::class, 'theme'])
            ->args([$config['theme']]);

        $services->set(Highlighter::class)
            ->args([inline_service(LanguageRegistry::class), service('highlighter.theme')]);
        $services->alias('highlighter', Highlighter::class)->public();

        $services->set(CodeBlocks::class)
            ->args([service(Highlighter::class), $options, $config['strict']]);

        if (class_exists(Environment::class)) {
            $services
                ->set(HighlighterExtension::class)
                ->args([service(Highlighter::class), $options, $config['strict']])
                ->tag('twig.extension');
        }
    }
}
