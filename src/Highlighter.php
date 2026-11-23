<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter;

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\AnsiRenderer;
use HelgeSverre\Highlighter\Renderer\ColorDepth;
use HelgeSverre\Highlighter\Renderer\IndentGuides;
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
 *     echo $highlighter->block($code, 'php');        // <pre class="hl-block hl-scroll" …><code class="hl-code">…</code></pre>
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
     * TERM) — and no color at all when standard output is not a terminal, so piping
     * to a file or another program yields plain text unless FORCE_COLOR is set.
     */
    public static function forTerminal(?Theme $theme = null): self
    {
        $theme ??= Themes::default();

        // STDOUT exists only on the command line; elsewhere there is no stream to inspect.
        $depth = defined('STDOUT') ? ColorDepth::forStream(STDOUT) : ColorDepth::fromEnvironment();

        return new self(theme: $theme, defaultRenderer: new AnsiRenderer($theme, $depth));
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
     * A complete, styled code block. Without options it is
     * `<pre class="hl-block hl-scroll" data-lang="…"><code class="hl-code">…</code></pre>`.
     * Pass {@see RenderOptions} for line numbers, line states, line anchors,
     * collapsible ranges, wrap mode, bracket pairs, indent guides and a header with
     * title, file name, diff stats, language badge and copy button (with
     * indent guides the detected indent unit goes on the block); with a header the block becomes a
     * `<figure>` whose `<figcaption>` is the header. `docs/block-anatomy.md` names
     * every part. Pair it with {@see styleTag()} (or {@see css()}) once per page.
     *
     * @throws Exception\UnknownLanguageException
     */
    #[NoDiscard('this returns the highlighted block')]
    public function block(string $code, string $language, ?RenderOptions $options = null): string
    {
        // Always this theme's own span renderer, whatever the default renderer is, so
        // the block and the stylesheet agree.
        $renderer = $options === null ? $this->spanRenderer : new SpanRenderer($this->theme, $options);
        $p = $this->theme->classPrefix;
        $html = '<code class="' . $p . 'code">' . $this->highlight($code, $language, $renderer) . '</code>';
        $id = $this->languages->idOf($language) ?? $language;
        $data = ' data-lang="' . self::escape($id) . '"';
        if ($options === null) {
            return '<pre class="' . $p . 'block ' . $p . 'scroll"' . $data . '>' . $html . '</pre>';
        }

        $style = '';
        if ($options->lineNumbers) {
            // Size the gutter to the widest line number, so code stays aligned past line 999.
            $digits = strlen((string) ($options->firstLine + substr_count($html, "\n")));
            if ($digits > 3) {
                $style .= ';--' . $p . 'gutter-width:' . $digits . 'ch';
            }
        }
        if ($options->tabSize !== null) {
            $style .= ';--' . $p . 'scroll-tab-size:' . $options->tabSize;
        }
        if ($options->indentGuides) {
            $style .= ';--' . $p . 'indent-unit:' . IndentGuides::unit(Source::normalize($code), $p);
        }
        if ($style !== '') {
            $data .= ' style="' . substr($style, 1) . '"';
        }
        $scroll = $p . 'scroll' . ($options->wrap ? ' ' . $p . 'wrap' : '');

        if (! $options->hasHeader()) {
            return '<pre class="' . $p . 'block ' . $scroll . '"' . $data . '>' . $html . '</pre>';
        }

        return '<figure class="' . $p . 'block"' . $data . '>' . $this->header($options, $id, $html) . '<pre class="' . $scroll . '">' . $html . '</pre></figure>';
    }

    /**
     * The complete stylesheet for this highlighter's HTML output: token colors,
     * the `.hl-block` container, line-mode rules and (for a dual theme) the dark palette.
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

    /**
     * The `<figcaption>` header: title, file name, diff stats, language badge, then the toolbar.
     *
     * @param string $code the rendered code, whose added and removed lines the diff stats count
     */
    private function header(RenderOptions $options, string $languageId, string $code): string
    {
        $p = $this->theme->classPrefix;
        $header = '<figcaption class="' . $p . 'header">';
        if ($options->title !== null) {
            $header .= '<span class="' . $p . 'title">' . self::escape($options->title) . '</span>';
        }
        if ($options->fileName !== null) {
            $header .= '<span class="' . $p . 'file-name">' . self::escape($options->fileName) . '</span>';
        }
        if ($options->diffStats) {
            // Counted from the markup, where every line state is final. Token text is
            // escaped, so only a line element can contain this attribute.
            $q = preg_quote($p, '/');
            $counts = [];
            foreach (['added', 'removed'] as $state) {
                $counts[$state] = (int) preg_match_all('/<span class="' . $q . 'line(?: [^"]*)? ' . $q . $state . '[ "]/', $code);
            }
            $header .=
                '<span class="'
                . $p
                . 'diff-stats"><span class="'
                . $p
                . 'diff-stats-added">+'
                . $counts['added']
                . '</span> <span class="'
                . $p
                . 'diff-stats-removed">-'
                . $counts['removed']
                . '</span></span>';
        }
        if ($options->languageBadge !== false) {
            $badge = $options->languageBadge === true ? $languageId : $options->languageBadge;
            $header .= '<span class="' . $p . 'language-badge">' . self::escape($badge) . '</span>';
        }
        if ($options->copyButton) {
            // Hidden until a script wires it up, so a page without one never shows a
            // button that does nothing. docs/block-anatomy.md has the script.
            $header .= '<div class="' . $p . 'toolbar"><button type="button" class="' . $p . 'copy-button" hidden>' . self::escape($options->copyLabel) . '</button></div>';
        }

        return $header . '</figcaption>';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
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
