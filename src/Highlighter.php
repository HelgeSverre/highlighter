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
    /** The bidirectional embedding, override and isolate controls, U+202A to U+202E and U+2066 to U+2069. */
    private const array HEADER_CONTROLS = ["\u{202A}", "\u{202B}", "\u{202C}", "\u{202D}", "\u{202E}", "\u{2066}", "\u{2067}", "\u{2068}", "\u{2069}"];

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
        return $this->renderNormalized(Source::normalize($code), $language, $renderer ?? $this->defaultRenderer);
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
        $normalized = Source::normalize($code);
        $id = $this->languages->idOf($language) ?? $language;
        $renderOptions = $options ?? ($id === 'diff' || str_starts_with($id, 'diff-') ? new RenderOptions() : null);
        $renderer = $renderOptions === null ? $this->spanRenderer : new SpanRenderer($this->theme, $renderOptions);
        $p = $this->theme->classPrefix;
        $html = '<code class="' . $p . 'code">' . $this->renderNormalized($normalized, $language, $renderer) . '</code>';
        $data = ' data-lang="' . self::escape($id) . '"';
        if ($options === null) {
            return '<pre class="' . $p . 'block ' . $p . 'scroll"' . $data . '>' . $html . '</pre>';
        }

        $stats = $renderer->lastLineStats();
        $style = '';
        if ($options->lineNumbers) {
            // Size the gutter to the widest line number, so code stays aligned past line 999.
            $digits = strlen((string) ($options->firstLine + max(0, $stats['lines'] - 1)));
            if ($digits > 3) {
                $style .= ';--' . $p . 'gutter-width:' . $digits . 'ch';
            }
        }
        if ($options->tabSize !== null) {
            $style .= ';--' . $p . 'scroll-tab-size:' . $options->tabSize;
        }
        if ($options->indentGuides) {
            $style .= ';--' . $p . 'indent-unit:' . IndentGuides::unit($normalized, $p);
        }
        if ($style !== '') {
            $data .= ' style="' . substr($style, 1) . '"';
        }
        $scroll = $p . 'scroll' . ($options->wrap ? ' ' . $p . 'wrap' : '');

        $header = $this->header($options, $id, $stats['added'], $stats['removed']);
        if ($header === null) {
            return '<pre class="' . $p . 'block ' . $scroll . '"' . $data . '>' . $html . '</pre>';
        }

        return '<figure class="' . $p . 'block"' . $data . '>' . $header . '<pre class="' . $scroll . '">' . $html . '</pre></figure>';
    }

    /**
     * Highlight a short inline code fragment as `<code class="hl-inline" data-lang="…">…</code>`.
     * Uses this highlighter's theme span renderer so inline code matches {@see css()}.
     *
     * @throws Exception\UnknownLanguageException
     */
    #[NoDiscard('this returns the highlighted inline code')]
    public function inline(string $code, string $language): string
    {
        $id = $this->languages->idOf($language) ?? $language;
        $html = $this->renderNormalized(Source::normalize($code), $language, $this->spanRenderer);

        return '<code class="' . $this->theme->classPrefix . 'inline" data-lang="' . self::escape($id) . '">' . $html . '</code>';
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

    private function renderNormalized(string $normalized, string $language, Renderer $renderer): string
    {
        $grammar = $this->languages->get($language);

        $renderer->open();
        try {
            $grammar->tokenize($normalized, $renderer);
        } catch (Throwable $e) {
            $renderer->open(); // never leave half a document in a reusable renderer
            throw $e;
        }

        return $renderer->flush();
    }

    /**
     * The `<figcaption>` header: title, file name, diff stats, language badge, then
     * the toolbar; null when none of them has anything to show. Text that is empty
     * or only whitespace is not set, and diff stats of a block without a single
     * added or removed line show nothing.
     */
    private function header(RenderOptions $options, string $languageId, int $addedLines, int $removedLines): ?string
    {
        $p = $this->theme->classPrefix;
        $header = '';
        if (self::isSet($options->title)) {
            $header .= '<span class="' . $p . 'title">' . self::headerText($options->title) . '</span>';
        }
        if (self::isSet($options->fileName)) {
            $header .= '<span class="' . $p . 'file-name">' . self::headerText($options->fileName) . '</span>';
        }
        if ($options->diffStats && ($addedLines + $removedLines) > 0) {
            $header .=
                '<span class="'
                . $p
                . 'diff-stats"><span class="'
                . $p
                . 'diff-stats-added">+'
                . $addedLines
                . '</span> <span class="'
                . $p
                . 'diff-stats-removed">-'
                . $removedLines
                . '</span></span>';
        }
        $badge = $options->languageBadge === true ? $languageId : $options->languageBadge;
        if (is_string($badge) && self::isSet($badge)) {
            $header .= '<span class="' . $p . 'language-badge">' . self::headerText($badge) . '</span>';
        }
        if ($options->copyButton) {
            // Hidden until a script wires it up, so a page without one never shows a
            // button that does nothing. docs/block-anatomy.md has the script.
            $label = self::isSet($options->copyLabel) ? $options->copyLabel : 'Copy';
            $header .= '<div class="' . $p . 'toolbar"><button type="button" class="' . $p . 'copy-button" hidden>' . self::headerText($label) . '</button></div>';
        }

        return $header === '' ? null : '<figcaption class="' . $p . 'header">' . $header . '</figcaption>';
    }

    /** Whether header text is set: given, and not only whitespace. */
    private static function isSet(?string $text): bool
    {
        return $text !== null && trim($text) !== '';
    }

    /**
     * Header text, escaped. Bidirectional override and isolate controls are
     * removed, so a title cannot reorder what the reader sees around it (code
     * keeps them: there they are part of the source), and a NUL byte becomes
     * U+FFFD, as the HTML parser would make it.
     */
    private static function headerText(string $text): string
    {
        // Compared as bytes, so text that is not valid UTF-8 is cleaned the same way.
        return self::escape(str_contains($text, "\0") || str_contains($text, "\xE2") ? str_replace(self::HEADER_CONTROLS, '', str_replace("\0", "\u{FFFD}", $text)) : $text);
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
