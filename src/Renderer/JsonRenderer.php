<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

use HelgeSverre\Highlighter\TokenKind;

/**
 * Emits the token stream as JSON: `[{"kind":"keyword","text":"function"}, …]`.
 *
 * Proves the renderer seam is fully decoupled from HTML — feed this to an editor,
 * a diff tool, or a test. It's the natural home for any other output format you
 * need. (Unlike the streaming HTML/ANSI renderers this one keeps a small array,
 * since structured output is its whole point.)
 */
final class JsonRenderer implements Renderer
{
    /** @var list<array{kind: string, text: string}> */
    private array $tokens = [];

    public function __construct(
        private readonly int $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    ) {}

    public function open(): void
    {
        $this->tokens = [];
    }

    public function write(TokenKind $kind, string $text): void
    {
        $this->tokens[] = ['kind' => $kind->value, 'text' => $text];
    }

    public function flush(): string
    {
        $out = json_encode($this->tokens, $this->flags) ?: '[]';
        $this->tokens = [];

        return $out;
    }
}
