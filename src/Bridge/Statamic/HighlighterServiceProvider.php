<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Statamic;

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\CommonMark\HighlighterExtension;
use Illuminate\Support\ServiceProvider;
use Statamic\Facades\Markdown;
use Statamic\Fieldtypes\Bard\Augmentor;
use Statamic\Statamic;
use Tiptap\Core\Node;

/**
 * Statamic integration, discovered automatically through composer.json next to
 * {@see \HelgeSverre\Highlighter\Bridge\Laravel\HighlighterServiceProvider}, whose
 * `config/highlighter.php` and singletons it uses. In an application without
 * Statamic it does nothing.
 *
 *  - the `{{ highlight }}` tag ({@see HighlightTags}), with `{{ highlight:styles }}`;
 *  - the `highlight` modifier ({@see HighlightModifier});
 *  - with `statamic.markdown` on, the CommonMark extension on Statamic's default
 *    Markdown parser: Markdown fields, the `markdown` modifier and tag;
 *  - with `statamic.bard` on, Bard code blocks ({@see BardCodeBlock}).
 *
 * This package is a library, not a Statamic addon, so it registers the way an
 * application's own service provider does, once Statamic has booted, as addons do.
 */
final class HighlighterServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! class_exists(Statamic::class)) {
            return;
        }

        $app = $this->app;
        $extend = static function () use ($app): void {
            HighlightTags::register();
            HighlightModifier::register();

            $config = $app->make('config');
            if ($config->get('highlighter.statamic.markdown', true)) {
                Markdown::addExtension(static fn (): HighlighterExtension => $app->make(HighlighterExtension::class));
            }
            if ($config->get('highlighter.statamic.bard', true)) {
                Augmentor::replaceExtension('codeBlock', static fn (?Node $existing): BardCodeBlock => new BardCodeBlock($app->make(CodeBlocks::class), $existing));
            }
        };

        // Booted callbacks run once; a provider registered after that runs at once.
        if (Statamic::hasBooted()) {
            $extend();
        } else {
            Statamic::booted($extend);
        }
    }
}
