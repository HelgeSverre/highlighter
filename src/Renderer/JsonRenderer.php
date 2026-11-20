<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

use HelgeSverre\Highlighter\TokenKind;

/**
 * Emits the token stream as JSON: `[{"kind":"keyword","text":"function"}, …]`.
 *
 * Proves the renderer seam is fully decoupled from HTML — feed this to an editor,
 * a diff tool, or a test. (Unlike the streaming HTML/ANSI renderers this one keeps
 * a small array, since structured output is its whole point.)
 *
 * Bytes that are not valid UTF-8 are replaced with U+FFFD, so encoding never fails.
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
        if ($text === '') {
            return;
        }
        $this->tokens[] = ['kind' => $kind->value, 'text' => $text];
    }

    public function flush(): string
    {
        $tokens = $this->tokens;
        $this->tokens = [];

        return json_encode($tokens, ($this->flags & ~JSON_INVALID_UTF8_IGNORE) | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
}
