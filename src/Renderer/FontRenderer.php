<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

use HelgeSverre\Highlighter\Theme\Theme;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Emits inline `<font color="…">` runs straight from the {@see Theme} —
 * self-contained, stylesheet-free HTML. Colors come from the theme; bold/italic
 * become `<b>`/`<i>`.
 */
final class FontRenderer implements Renderer
{
    private string $buffer = '';

    public function __construct(
        private readonly Theme $theme,
    ) {}

    public function open(): void
    {
        $this->buffer = '';
    }

    public function write(TokenKind $kind, string $text): void
    {
        $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        if ($kind === TokenKind::Plain) {
            $this->buffer .= $escaped;

            return;
        }

        $style = $this->theme->style($kind);
        $html = '<font color="' . $style->color . '">' . $escaped . '</font>';
        if ($style->bold) {
            $html = "<b>{$html}</b>";
        }
        if ($style->italic) {
            $html = "<i>{$html}</i>";
        }

        $this->buffer .= $html;
    }

    public function flush(): string
    {
        $out = $this->buffer;
        $this->buffer = '';

        return $out;
    }
}
