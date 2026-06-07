<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter;

/**
 * An immutable (kind, text) pair.
 *
 * The hot path never materializes these — grammars stream runs straight to a
 * {@see \HelgeSverre\Highlighter\Renderer\Renderer}. {@see Token} exists for the
 * programmatic API ({@see Highlighter::tokens()}) when a caller wants the token
 * stream as data instead of rendered output.
 */
final readonly class Token
{
    public function __construct(
        public TokenKind $kind,
        public string $text,
    ) {}
}
