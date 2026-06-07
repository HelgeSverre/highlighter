<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

use HelgeSverre\Highlighter\TokenKind;

/**
 * Turns a stream of token-runs into output. This is the swappable half of the
 * engine: the same grammar feeds an HTML renderer, an ANSI renderer for a TTY,
 * a JSON renderer for tooling, or anything else you implement.
 *
 * Contract:
 *  - {@see open()} is called once before any {@see write()}.
 *  - {@see write()} is called once per *run* (a whole keyword, a whole comment,
 *    a whole plain stretch) — never per character. Implementations append to an
 *    internal buffer and own any escaping appropriate to their target.
 *  - {@see flush()} returns the finished output and resets the buffer so the
 *    instance can be reused.
 */
interface Renderer
{
    public function open(): void;

    public function write(TokenKind $kind, string $text): void;

    public function flush(): string;
}
