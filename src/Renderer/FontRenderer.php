<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

use HelgeSverre\Highlighter\Theme\Theme;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Emits inline `<font color="…">` runs straight from the {@see Theme} —
 * self-contained, stylesheet-free HTML. Colors come from the theme; bold/italic
 * become `<b>`/`<i>`. Plain runs are emitted bare.
 */
final class FontRenderer implements Renderer
{
    /** @var array<string, array{string, string}> kind value => [open, close] */
    private readonly array $tags;

    private string $buffer = '';

    public function __construct(Theme $theme)
    {
        $tags = [];
        foreach (TokenKind::cases() as $kind) {
            $style = $theme->style($kind);
            // <font color> takes #rrggbb only; a short or alpha hex would be misread.
            $open = sprintf('<font color="#%02x%02x%02x">', ...$style->rgb());
            $close = '</font>';
            if ($style->bold) {
                $open = '<b>' . $open;
                $close .= '</b>';
            }
            if ($style->italic) {
                $open = '<i>' . $open;
                $close .= '</i>';
            }
            $tags[$kind->value] = [$open, $close];
        }
        $tags[TokenKind::Plain->value] = ['', ''];
        $this->tags = $tags;
    }

    public function open(): void
    {
        $this->buffer = '';
    }

    public function write(TokenKind $kind, string $text): void
    {
        if ($text === '') {
            return;
        }
        [$open, $close] = $this->tags[$kind->value];
        $this->buffer .= $open . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . $close;
    }

    public function flush(): string
    {
        $out = $this->buffer;
        $this->buffer = '';

        return $out;
    }
}
