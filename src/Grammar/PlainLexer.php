<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;
use Override;

/**
 * Plain text: the whole input is one plain run. It is the `text` language, for
 * output that is no code at all (a log, a directory listing) but should sit in
 * the same block as code does.
 */
final class PlainLexer implements Grammar
{
    #[Override]
    public function tokenize(string $code, Renderer $out): void
    {
        if ($code !== '') {
            $out->write(TokenKind::Plain, $code);
        }
    }
}
