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
use HelgeSverre\Highlighter\Theme\DarkMode;
use HelgeSverre\Highlighter\Theme\Theme;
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

    private const string RESET = "\e[0m";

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
            'ansi' => $this->decorateAnsi($this->highlighter->highlight($code, $language, new AnsiRenderer($theme, $this->depth))),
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
            'page' => self::htmlPage($this->highlighter->theme(), $title, $body),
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
            'page' => self::htmlPage($this->highlighter->theme(), $title, $blocks()),
            // Font tags come without a stylesheet, so the figure is plain markup.
            'font' => implode("\n", array_map(
                static fn (array $file): string => '<figure><figcaption>' . self::escape($file[0]) . '</figcaption>' . $file[1] . '</figure>',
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

    /**
     * Put a gutter in front of each line of ANSI output: a marker column (`>` highlighted,
     * `+` added, `-` removed) when any line is marked, then the line number. With color,
     * the gutter is tinted and lines outside the focus are dimmed.
     *
     * This relies on {@see AnsiRenderer} closing every color before a newline, so each
     * line can be decorated on its own.
     */
    private function decorateAnsi(string $ansi): string
    {
        $block = $this->block;
        $color = $this->depth !== ColorDepth::NoColor;
        $markers = $block->hasMarkers();
        $dimming = $color && ! $block->focus->isEmpty();
        if (! $block->lineNumbers && ! $markers && ! $dimming) {
            return $ansi;
        }

        $lines = explode("\n", $ansi);
        $width = strlen((string) ($block->firstLine + count($lines) - 1));
        foreach ($lines as $index => $line) {
            $number = $block->firstLine + $index;
            [$marker, $sgr] = match (true) {
                $block->remove->contains($number) => ['-', '31'],
                $block->add->contains($number) => ['+', '32'],
                $block->highlight->contains($number) => ['>', '1'],
                default => [' ', '2'],
            };
            $gutter = ($markers ? $marker . ' ' : '') . ($block->lineNumbers ? str_pad((string) $number, $width, ' ', STR_PAD_LEFT) . " \u{2502} " : '');
            if ($dimming && ! $block->focus->contains($number)) {
                // A reset inside the line would end the dimming, so each one dims again.
                $line = "\e[2m" . str_replace(self::RESET, "\e[0;2m", $line) . self::RESET;
            }
            $lines[$index] = ($color && $gutter !== '' ? "\e[{$sgr}m{$gutter}" . self::RESET : $gutter) . $line;
        }

        return implode("\n", $lines);
    }

    /**
     * A standalone HTML document around highlighted blocks: the theme's stylesheet
     * inlined, page colors taken from the theme, nothing loaded from elsewhere.
     */
    private static function htmlPage(Theme $theme, string $title, string $body): string
    {
        $p = $theme->classPrefix;
        $dark = $theme->darkMode === DarkMode::Media ? $theme->dark : null;
        $rules = [
            ':root{color-scheme:' . match (true) {
                    $dark !== null => 'light dark',
                    $theme->isDark => 'dark',
                    default => 'light',
                }
                . '}',
            "body{margin:0;background:{$theme->background};color:{$theme->foreground}}",
            // The theme pads the code and scrolls the block; the page sets only what a
            // fragment leaves to its host: the font, the tab size, and blocks edge to edge.
            ".{$p}block{--{$p}block-margin:0;--{$p}scroll-tab-size:4;font:13px/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace}",
        ];
        if ($dark !== null) {
            $rules[] = "@media (prefers-color-scheme:dark){body{background:{$dark->background};color:{$dark->foreground}}}";
        }

        return implode("\n", [
            '<!doctype html>',
            '<html lang="en">',
            '<head>',
            '<meta charset="utf-8">',
            '<meta name="viewport" content="width=device-width, initial-scale=1">',
            '<title>' . self::escape($title) . '</title>',
            '<style>',
            ...$rules,
            $theme->css,
            '</style>',
            '</head>',
            '<body>',
            $body,
            '</body>',
            '</html>',
        ]);
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
