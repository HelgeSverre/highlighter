<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Tests\Bridge\Fixtures;

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\Symfony\HighlighterBundle;
use HelgeSverre\Highlighter\Bridge\Twig\HighlighterExtension;
use HelgeSverre\Highlighter\Highlighter;
use Override;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel;

/**
 * A Symfony kernel with TwigBundle and this bundle, configured from arrays as a
 * `config/packages/*.yaml` file would configure them. Its services are made
 * public so the test can fetch them.
 */
final class HighlighterTestKernel extends Kernel
{
    /**
     * @param array<string, mixed>  $highlighter
     * @param array<string, string> $templates   name => Twig source
     */
    public function __construct(
        private readonly array $highlighter = [],
        private readonly array $templates = [],
    ) {
        parent::__construct('test', true);
    }

    #[Override]
    public function registerBundles(): iterable
    {
        return [new TwigBundle(), new HighlighterBundle()];
    }

    #[Override]
    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $templates = $this->getCacheDir() . '/templates';
        if (! is_dir($templates)) {
            mkdir($templates, 0o777, true);
        }
        foreach ($this->templates as $name => $source) {
            file_put_contents("{$templates}/{$name}", $source);
        }

        $loader->load(function (ContainerBuilder $container) use ($templates): void {
            // A parameter FrameworkBundle would set, which TwigBundle reads.
            $container->setParameter('kernel.enabled_locales', []);
            $container->loadFromExtension('twig', ['default_path' => $templates, 'strict_variables' => true]);
            if ($this->highlighter !== []) {
                $container->loadFromExtension('highlighter', $this->highlighter);
            }
        });
    }

    #[Override]
    public function getProjectDir(): string
    {
        return dirname(__DIR__, 3);
    }

    #[Override]
    public function getCacheDir(): string
    {
        return TemporaryDirectory::path('symfony') . '/' . md5(serialize([$this->highlighter, $this->templates]));
    }

    #[Override]
    public function getLogDir(): string
    {
        return $this->getCacheDir() . '/log';
    }

    #[Override]
    protected function build(ContainerBuilder $container): void
    {
        // TwigBundle decorates FrameworkBundle's error renderer, which is not
        // installed here; nothing else of FrameworkBundle is needed.
        $container->addCompilerPass(new class implements CompilerPassInterface {
            #[Override]
            public function process(ContainerBuilder $container): void
            {
                $container->removeDefinition('twig.error_renderer.html');
            }
        });
        $container->addCompilerPass(new class implements CompilerPassInterface {
            #[Override]
            public function process(ContainerBuilder $container): void
            {
                foreach ([Highlighter::class, CodeBlocks::class, HighlighterExtension::class, 'twig'] as $id) {
                    $container->findDefinition($id)->setPublic(true);
                }
            }
        });
    }
}
