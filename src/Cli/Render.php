<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Cli;

use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\AnsiRenderer;
use HelgeSverre\Highlighter\Renderer\ColorDepth;
use HelgeSverre\Highlighter\Renderer\FontRenderer;
use HelgeSverre\Highlighter\Renderer\ImageOptions;
use HelgeSverre\Highlighter\Renderer\JsonRenderer;
use HelgeSverre\Highlighter\Renderer\PngRenderer;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Renderer\SvgRenderer;
use LogicException;

/**
 * Turns source into the CLI's output formats. A body is one file's highlighted
 * output; a document is what gets printed or written: one body made self-contained
 * ({@see document()}), or several bodies with their file names ({@see combined()}).
 *
 * The title means one thing per format: the header title of every span block, the
 * window title bar of an image, and the `<title>` of an HTML page (which
 * {@see Command} passes to {@see document()} and {@see combined()} instead).
 *
 * @internal
 */
final readonly class Render
{
    /** Formats whose document is an image: one per input, never combined. */
    public const array IMAGES = ['svg', 'png'];

    /**
     * @param 'ansi'|'span'|'font'|'json'|'svg'|'png'|'page' $format 'page' is --html-page
     * @param string|null                                    $font   the font file, for png
     */
    public function __construct(
        private Highlighter $highlighter,
        private string $format,
        private ColorDepth $depth,
        private BlockOptions $block,
        private ?string $title = null,
        private ?string $font = null,
    ) {}

    /**
     * @param string|null $fileName the name shown in the block header, for output that holds several files
     * @throws \HelgeSverre\Highlighter\Exception\HighlighterException for an unknown language, or an image that cannot be drawn
     */
    public function body(string $code, string $language, ?string $fileName = null): string
    {
        $theme = $this->highlighter->theme();

        return match ($this->format) {
            'ansi' => $this->block->decorateAnsi(
                $this->highlighter->highlight($code, $language, new AnsiRenderer($theme, $this->depth)),
                $this->depth !== ColorDepth::NoColor,
            ),
            'span' => $this->highlighter->block($code, $language, $this->spanOptions($code, $this->title, $fileName)),
            'page' => $this->highlighter->block($code, $language, $this->spanOptions($code, null, $fileName)),
            'font' => '<pre>' . $this->highlighter->highlight($code, $language, new FontRenderer($theme)) . '</pre>',
            'json' => $this->highlighter->highlight($code, $language, new JsonRenderer()),
            'svg' => $this->highlighter->highlight($code, $language, new SvgRenderer($theme, $this->imageLines($code), $this->imageOptions())),
            'png' => $this->highlighter->highlight($code, $language, new PngRenderer($theme, (string) $this->font, $this->imageLines($code), $this->imageOptions())),
        };
    }

    /** One body as a self-contained document. */
    public function document(string $title, string $body): string
    {
        return match ($this->format) {
            // A self-contained fragment: the stylesheet, then the block.
            'span' => $this->highlighter->styleTag() . "\n" . $body,
            'page' => HtmlPage::render($this->highlighter->theme(), $title, $body),
            default => $body,
        };
    }

    /** @param list<array{string, string}> $bodies file name and body, in order; span and page bodies already carry the name */
    public function combined(string $title, array $bodies): string
    {
        $blocks = static fn (): string => implode("\n", array_column($bodies, 1));

        return match ($this->format) {
            'ansi' => implode("\n\n", array_map(fn (array $file): string => $this->header($file[0]) . "\n" . $file[1], $bodies)),
            'span' => $this->highlighter->styleTag() . "\n" . $blocks(),
            'page' => HtmlPage::render($this->highlighter->theme(), $title, $blocks()),
            // Font tags come without a stylesheet, so the figure is plain markup.
            'font' => implode("\n", array_map(
                static fn (array $file): string => '<figure><figcaption>' . HtmlPage::escape($file[0]) . '</figcaption>' . $file[1] . '</figure>',
                $bodies,
            )),
            'json' => self::json($bodies),
            'svg', 'png' => throw new LogicException('An image holds one file; the command writes one per input.'),
        };
    }

    /** The document with the line end that text output gets; an image is written as it is. */
    public function terminated(string $document): string
    {
        return in_array($this->format, self::IMAGES, true) ? $document : $document . "\n";
    }

    /** What --out-dir appends to each file name. */
    public function extension(): string
    {
        return match ($this->format) {
            'ansi' => '.txt',
            'json' => '.json',
            'svg' => '.svg',
            'png' => '.png',
            default => '.html',
        };
    }

    /** Options for a span block, or null so a block without any flag stays in flat mode. */
    private function spanOptions(string $code, ?string $title, ?string $fileName): ?RenderOptions
    {
        if (! $this->block->active() && $title === null && $fileName === null) {
            return null;
        }

        return $this->block->forSource($code, $title, $fileName);
    }

    private function imageLines(string $code): ?RenderOptions
    {
        return $this->block->hasLineFlags() ? $this->block->forSource($code) : null;
    }

    private function imageOptions(): ImageOptions
    {
        return new ImageOptions(tabWidth: $this->block->tabSize ?? 4, windowTitle: $this->title);
    }

    /** A `head`-style file header, bold on a color terminal. */
    private function header(string $name): string
    {
        // A file name is not trusted to drive the terminal any more than file contents are.
        $header = '==> ' . preg_replace('/[\x00-\x1f\x7f]/', '?', $name) . ' <==';

        return $this->depth === ColorDepth::NoColor ? $header : "\e[1m{$header}\e[0m";
    }

    /** @param list<array{string, string}> $bodies */
    private static function json(array $bodies): string
    {
        $files = array_map(static fn (array $file): array => ['file' => $file[0], 'tokens' => json_decode($file[1], true, flags: JSON_THROW_ON_ERROR)], $bodies);

        return json_encode($files, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
}
