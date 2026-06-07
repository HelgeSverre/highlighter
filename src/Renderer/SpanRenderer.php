<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

use HelgeSverre\Highlighter\TokenKind;

/**
 * Emits HTML `<span class="hl-…">` runs, pairing with a stylesheet from
 * {@see \HelgeSverre\Highlighter\Theme\Theme::$css}. Plain runs are emitted bare
 * (no wrapping span) so the output stays lean; the container element sets the
 * base text color. Returns inner HTML — wrap it in your own `<pre><code>`.
 *
 * Pass {@see RenderOptions} to switch into line mode: each source line is wrapped in
 * `<span class="hl-line …"><span class="hl-content">…</span></span>` carrying an
 * optional gutter number and decoration classes (highlight/diff/focus). Tokens that
 * straddle a newline are split so every line is self-contained. Without options the
 * output is flat inner HTML, unchanged.
 */
final class SpanRenderer implements Renderer
{
    private string $buffer = '';

    private string $lineBuffer = '';

    private int $line = 1;

    public function __construct(
        private readonly string $classPrefix = 'hl-',
        private readonly ?RenderOptions $options = null,
    ) {}

    public function open(): void
    {
        $this->buffer = '';
        $this->lineBuffer = '';
        $this->line = $this->options !== null ? $this->options->firstLine : 1;
    }

    public function write(TokenKind $kind, string $text): void
    {
        if ($this->options === null) {
            $this->buffer .= $this->span($kind, $text);

            return;
        }

        // Line mode: split on newlines so a run never crosses a line boundary.
        $segments = explode("\n", $text);
        $lastIndex = count($segments) - 1;
        foreach ($segments as $index => $segment) {
            if ($segment !== '') {
                $this->lineBuffer .= $this->span($kind, $segment);
            }
            if ($index !== $lastIndex) {
                $this->closeLine();
            }
        }
    }

    public function flush(): string
    {
        if ($this->options !== null && $this->lineBuffer !== '') {
            $this->closeLine(); // the final line has no trailing newline
        }

        $out = $this->buffer;
        $this->buffer = '';
        $this->lineBuffer = '';
        $this->line = $this->options !== null ? $this->options->firstLine : 1;

        return $out;
    }

    /** One styled (or bare, for Plain) escaped run. */
    private function span(TokenKind $kind, string $text): string
    {
        $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        if ($kind === TokenKind::Plain) {
            return $escaped;
        }

        return '<span class="' . $kind->cssClass($this->classPrefix) . '">' . $escaped . '</span>';
    }

    private function closeLine(): void
    {
        $options = $this->options;
        assert($options !== null, 'closeLine runs only in line mode');

        $classes = $options->lineClasses($this->line, $this->classPrefix);
        $dataLine = $options->lineNumbers ? ' data-line="' . $this->line . '"' : '';

        // Keep line wrappers contiguous; emitting literal newlines here can create
        // extra visual rows inside <pre> containers that preserve whitespace.
        $this->buffer .= '<span class="' . $classes . '"' . $dataLine . '><span class="' . $this->classPrefix . 'content">' . $this->lineBuffer . '</span></span>';
        $this->lineBuffer = '';
        $this->line++;
    }
}
