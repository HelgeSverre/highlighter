<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

use HelgeSverre\Highlighter\Theme\Theme;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Emits HTML `<span class="hl-…">` runs that pair with {@see Theme::$css}. Returns
 * inner HTML — wrap it in `<pre class="hl-code"><code>`, or let
 * {@see \HelgeSverre\Highlighter\Highlighter::block()} do it.
 *
 * The output is kept small, because DOM size is what a browser pays for:
 *
 *  - plain runs are emitted bare;
 *  - adjacent runs of the same kind share one span;
 *  - given a {@see Theme}, kinds that theme styles exactly like plain text
 *    ({@see Theme::unstyledKinds()}, typically punctuation) are emitted bare too.
 *    The theme also supplies the class prefix, so markup and stylesheet always agree.
 *
 * Without a theme every non-plain kind keeps its span and the prefix is `hl-` — use
 * that when you write the CSS yourself.
 *
 * Pass {@see RenderOptions} for line mode: each source line becomes
 * `<span class="hl-line …">…</span>` followed by a real newline, carrying an optional
 * gutter number and decoration classes. Tokens that straddle a newline are split so
 * every line is self-contained, and the text content stays identical to the source.
 * (A trailing newline does not produce an empty last line.)
 */
final class SpanRenderer implements Renderer
{
    private const int ESCAPE = ENT_QUOTES | ENT_SUBSTITUTE;

    private readonly string $classPrefix;

    /** @var array<string, string> kind value => opening tag, or '' for a bare kind */
    private readonly array $openTags;

    /** Finished lines (line mode only). */
    private string $buffer = '';

    /** The current line in line mode; the whole document otherwise. */
    private string $current = '';

    /** Raw text of the run being accumulated, and its opening tag. */
    private string $pending = '';

    private string $pendingTag = '';

    private int $line;

    private bool $lineOpen = false;

    public function __construct(
        ?Theme $theme = null,
        private readonly ?RenderOptions $options = null,
    ) {
        $this->classPrefix = $theme !== null ? $theme->classPrefix : 'hl-';

        $bare = $theme !== null ? $theme->unstyledKinds() : [TokenKind::Plain];
        $tags = [];
        foreach (TokenKind::cases() as $kind) {
            $tags[$kind->value] = in_array($kind, $bare, true) ? '' : '<span class="' . $this->classPrefix . $kind->value . '">';
        }
        $this->openTags = $tags;
        $this->line = $options !== null ? $options->firstLine : 1;
    }

    public function open(): void
    {
        $this->buffer = '';
        $this->current = '';
        $this->pending = '';
        $this->pendingTag = '';
        $this->lineOpen = false;
        $this->line = $this->options !== null ? $this->options->firstLine : 1;
    }

    public function write(TokenKind $kind, string $text): void
    {
        $tag = $this->openTags[$kind->value];

        if ($this->options === null) {
            // Flat mode, the hot path: extend the pending run, or emit it and start anew.
            if ($tag === $this->pendingTag) {
                $this->pending .= $text;

                return;
            }
            if ($this->pending !== '') {
                $escaped = htmlspecialchars($this->pending, self::ESCAPE, 'UTF-8');
                $this->current .= $this->pendingTag === '' ? $escaped : $this->pendingTag . $escaped . '</span>';
            }
            $this->pendingTag = $tag;
            $this->pending = $text;

            return;
        }

        if (! str_contains($text, "\n")) {
            if ($text !== '') {
                $this->run($tag, $text);
            }

            return;
        }

        // Line mode: split so a run never crosses a line boundary.
        $segments = explode("\n", $text);
        $last = count($segments) - 1;
        foreach ($segments as $index => $segment) {
            if ($segment !== '') {
                $this->run($tag, $segment);
            }
            if ($index !== $last) {
                $this->closeLine();
            }
        }
    }

    public function flush(): string
    {
        $this->emitPending();
        if ($this->options !== null) {
            if ($this->current !== '') {
                $this->closeLine(); // the final line has no trailing newline
            }
            $out = $this->buffer;
        } else {
            $out = $this->current;
        }
        $this->open();

        return $out;
    }

    /** Append to the pending run when the kind repeats; otherwise start a new one. */
    private function run(string $tag, string $text): void
    {
        if ($tag === $this->pendingTag) {
            $this->pending .= $text;

            return;
        }
        $this->emitPending();
        $this->pendingTag = $tag;
        $this->pending = $text;
    }

    private function emitPending(): void
    {
        if ($this->pending === '') {
            return;
        }
        $escaped = htmlspecialchars($this->pending, self::ESCAPE, 'UTF-8');
        $this->current .= $this->pendingTag === '' ? $escaped : $this->pendingTag . $escaped . '</span>';
        $this->pending = '';
    }

    private function closeLine(): void
    {
        $options = $this->options;
        assert($options !== null, 'closeLine runs only in line mode');

        $this->emitPending();
        $this->pendingTag = '';

        // Lines are inline and separated by real newlines: blank lines keep their
        // height, copied text keeps its line breaks, and no per-line box is laid out.
        $this->buffer .=
            ($this->lineOpen ? "\n" : '')
            . '<span class="'
            . $options->lineClasses($this->line, $this->classPrefix)
            . '"'
            . ($options->lineNumbers ? ' data-line="' . $this->line . '"' : '')
            . '>'
            . $this->current
            . '</span>';
        $this->current = '';
        $this->lineOpen = true;
        $this->line++;
    }
}
