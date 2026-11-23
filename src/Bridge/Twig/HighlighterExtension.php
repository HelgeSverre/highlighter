<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Twig;

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use HelgeSverre\Highlighter\Bridge\Snippet;
use HelgeSverre\Highlighter\Highlighter;
use Override;
use Stringable;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Highlighting for Twig templates:
 *
 *     <style>{{ highlight_css() }}</style>
 *     {{ snippet.code|highlight(snippet.language, { lineNumbers: true }) }}
 *     {% highlight 'php' with { highlight: '2-3' } %}
 *         <?php
 *         echo 'hi';
 *     {% endhighlight %}
 *
 * A language the highlighter does not know, an empty one or none renders as plain
 * text (see {@see CodeBlocks}), since the language often comes from content.
 *
 * The options are the {@see \HelgeSverre\Highlighter\Renderer\RenderOptions} names
 * (see {@see \HelgeSverre\Highlighter\Bridge\BlockOptions}); options given here
 * apply to every block, and a block's own options win.
 *
 * The tag's body is code, not HTML: it is dedented (see {@see Snippet::dedent()}),
 * and `{{ }}` inside it prints values unescaped, since the highlighter escapes the
 * whole block. Twig still runs the body, so code that contains Twig syntax itself
 * goes inside `{% verbatim %}…{% endverbatim %}`, or through the filter.
 *
 * Register it with `$twig->addExtension(new HighlighterExtension())`. In Symfony,
 * {@see \HelgeSverre\Highlighter\Bridge\Symfony\HighlighterBundle} does that. In
 * Craft CMS, register it from a module's or plugin's `init()`:
 *
 *     \Craft::$app->getView()->registerTwigExtension(new HighlighterExtension());
 *
 * twig/twig is not a dependency of this package: require it yourself.
 */
final class HighlighterExtension extends AbstractExtension
{
    private readonly CodeBlocks $blocks;

    /**
     * @param array<array-key, mixed> $options defaults for every block
     * @throws InvalidOptionException
     */
    public function __construct(?Highlighter $highlighter = null, array $options = [])
    {
        $this->blocks = new CodeBlocks($highlighter ?? new Highlighter(), $options);
    }

    #[Override]
    public function getFilters(): array
    {
        return [new TwigFilter('highlight', $this->filter(...), ['is_safe' => ['html']])];
    }

    #[Override]
    public function getFunctions(): array
    {
        // Theme CSS holds no markup, so it is safe to print inside <style> unescaped.
        return [new TwigFunction('highlight_css', $this->blocks->css(...), ['is_safe' => ['html', 'css']])];
    }

    #[Override]
    public function getTokenParsers(): array
    {
        return [new HighlightTokenParser()];
    }

    /**
     * The `{% highlight %}` tag's output; the compiled template calls it.
     *
     * @param array<array-key, mixed>|null $options
     * @throws InvalidOptionException
     */
    public function tag(string $body, mixed $language, ?array $options = null): string
    {
        return $this->blocks->block(Snippet::dedent($body), self::language($language), $options ?? []);
    }

    /**
     * @param array<array-key, mixed>|null $options
     * @throws InvalidOptionException
     */
    private function filter(string|Stringable|int|float|null $code, mixed $language = null, ?array $options = null): string
    {
        return $this->blocks->block((string) $code, self::language($language), $options ?? []);
    }

    private static function language(mixed $language): string
    {
        if ($language instanceof Stringable) {
            $language = (string) $language;
        }
        if ($language === null) {
            return '';
        }
        if (! is_string($language)) {
            throw InvalidOptionException::language($language);
        }

        return $language;
    }
}
