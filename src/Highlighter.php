<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter;

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\AnsiRenderer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Renderer\SpanRenderer;
use HelgeSverre\Highlighter\Support\Source;
use HelgeSverre\Highlighter\Theme\Theme;
use HelgeSverre\Highlighter\Theme\Themes;
use NoDiscard;
use Throwable;

/**
 * The one class most callers touch. Pick a language, hand it code, get rendered
 * output — and the stylesheet that goes with it.
 *
 *     $highlighter = new Highlighter();
 *     echo $highlighter->styleTag();                 // <style>…</style>, once per page
 *     echo $highlighter->block($code, 'php');        // <pre class="hl-code"><code>…</code></pre>
 *     echo $highlighter->highlight($code, 'php');    // just the inner HTML
 *
 * The theme is fixed per instance (register more languages through
 * {@see languages()}); the renderer is swappable per call (`highlight($code, 'php', new AnsiRenderer($theme))`).
 */
final class Highlighter
{
    private readonly Theme $theme;

    private readonly Renderer $defaultRenderer;

    /** The renderer whose markup matches {@see css()}: this theme's prefix and bare kinds. */
    private readonly SpanRenderer $spanRenderer;

    /**
     * @param Renderer|null $defaultRenderer what {@see highlight()} uses when not given one;
     *                                       defaults to a {@see SpanRenderer} for $theme
     */
    public function __construct(
        private readonly LanguageRegistry $languages = new LanguageRegistry(),
        ?Theme $theme = null,
        ?Renderer $defaultRenderer = null,
    ) {
        $this->theme = $theme ?? Themes::default();
        $this->spanRenderer = new SpanRenderer($this->theme);
        $this->defaultRenderer = $defaultRenderer ?? $this->spanRenderer;
    }

    /**
     * A highlighter wired for the terminal: ANSI output in $theme (or the default),
     * at the color depth the environment supports (NO_COLOR, FORCE_COLOR, COLORTERM,
     * TERM). It does not check that the output is a terminal — for that, build the
     * renderer with {@see \HelgeSverre\Highlighter\Renderer\ColorDepth::forStream()}.
     */
    public static function forTerminal(?Theme $theme = null): self
    {
        $theme ??= Themes::default();

        return new self(theme: $theme, defaultRenderer: AnsiRenderer::fromEnvironment($theme));
    }

    /**
     * Highlight $code as $language. Uses this highlighter's default renderer (HTML
     * spans matching {@see css()}); pass any {@see Renderer} to target ANSI, JSON,
     * `<font>` tags, or your own format.
     *
     * Line endings are normalized to `\n` and trailing whitespace is trimmed.
     *
     * @throws Exception\UnknownLanguageException
     */
    #[NoDiscard('this returns the highlighted output')]
    public function highlight(string $code, string $language, ?Renderer $renderer = null): string
    {
        $grammar = $this->languages->get($language);
        $renderer ??= $this->defaultRenderer;

        $renderer->open();
        try {
            $grammar->tokenize(Source::normalize($code), $renderer);
        } catch (Throwable $e) {
            $renderer->open(); // never leave half a document in a reusable renderer
            throw $e;
        }

        return $renderer->flush();
    }

    /**
     * A complete, styled code block: `<pre class="hl-code" data-lang="…"><code>…</code></pre>`.
     * Pass {@see RenderOptions} for line numbers, highlighted lines, diffs and focus.
     * Pair it with {@see styleTag()} (or {@see css()}) once per page.
     *
     * @throws Exception\UnknownLanguageException
     */
    #[NoDiscard('this returns the highlighted block')]
    public function block(string $code, string $language, ?RenderOptions $options = null): string
    {
        // Always this theme's own span renderer, whatever the default renderer is, so
        // the block and the stylesheet agree.
        $renderer = $options === null ? $this->spanRenderer : new SpanRenderer($this->theme, $options);

        return (
            '<pre class="'
            . $this->theme->classPrefix
            . 'code" data-lang="'
            . htmlspecialchars(strtolower($language), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '"><code>'
            . $this->highlight($code, $language, $renderer)
            . '</code></pre>'
        );
    }

    /**
     * The complete stylesheet for this highlighter's HTML output: token colors,
     * the `.hl-code` container, line-mode rules and (for a dual theme) the dark palette.
     */
    public function css(): string
    {
        return $this->theme->css;
    }

    /** {@see css()} wrapped in a `<style>` element — echo it once per page. */
    public function styleTag(): string
    {
        return $this->theme->styleTag();
    }

    /**
     * The token stream as data, for tooling that wants tokens rather than markup.
     * Concatenating every token's text gives back the (normalized) input.
     *
     * @return list<Token>
     * @throws Exception\UnknownLanguageException
     */
    #[NoDiscard]
    public function tokens(string $code, string $language): array
    {
        $collector = new class implements Renderer {
            /** @var list<Token> */
            public array $tokens = [];

            public function open(): void
            {
                $this->tokens = [];
            }

            public function write(TokenKind $kind, string $text): void
            {
                if ($text !== '') {
                    $this->tokens[] = new Token($kind, $text);
                }
            }

            public function flush(): string
            {
                return '';
            }
        };

        $this->languages->get($language)->tokenize(Source::normalize($code), $collector);

        return $collector->tokens;
    }

    public function theme(): Theme
    {
        return $this->theme;
    }

    public function languages(): LanguageRegistry
    {
        return $this->languages;
    }
}
