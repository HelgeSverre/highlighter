<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter;

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\AnsiRenderer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\Renderer\SpanRenderer;
use HelgeSverre\Highlighter\Support\Source;
use HelgeSverre\Highlighter\Theme\Theme;
use HelgeSverre\Highlighter\Theme\Themes;
use NoDiscard;

/**
 * The one class most callers touch. Pick a language, hand it code, get rendered
 * output. The renderer is swappable per call; the theme and language registry are
 * fixed per instance (clone or construct a new one to vary them).
 *
 *     echo new Highlighter()->highlight($code, 'php');                  // <span> + CSS
 *     echo new Highlighter()->highlight($code, 'fsharp', new AnsiRenderer($theme));
 */
final class Highlighter
{
    private readonly Theme $theme;

    public function __construct(
        private readonly LanguageRegistry $languages = new LanguageRegistry(),
        ?Theme $theme = null,
        private readonly ?Renderer $defaultRenderer = null,
    ) {
        $this->theme = $theme ?? Themes::default();
    }

    /** A ready-to-use highlighter: span+CSS output, default theme. */
    public static function default(): self
    {
        return new self();
    }

    /** A highlighter wired for the terminal: ANSI output, using $theme (or the default). */
    public static function forTerminal(?Theme $theme = null): self
    {
        $theme ??= Themes::default();

        return new self(theme: $theme, defaultRenderer: new AnsiRenderer($theme));
    }

    /**
     * Highlight $code as $language. Defaults to a {@see SpanRenderer}; pass any
     * {@see Renderer} to target HTML font tags, ANSI, JSON, or your own format.
     * Returning the rendered output is the whole point — discarding it is a bug,
     * hence #[\NoDiscard].
     */
    #[NoDiscard('this returns the highlighted output')]
    public function highlight(string $code, string $language, ?Renderer $renderer = null): string
    {
        $grammar = $this->languages->get($language);
        $renderer ??= $this->defaultRenderer ?? new SpanRenderer();

        $renderer->open();
        $grammar->tokenize(Source::normalize($code), $renderer);

        return $renderer->flush();
    }

    /**
     * The token stream as data, for tooling that wants tokens rather than markup.
     *
     * @return list<Token>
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
                $this->tokens[] = new Token($kind, $text);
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
