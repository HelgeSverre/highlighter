<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;

/**
 * Tokenizes source for one language. This is the other swappable half of the
 * engine. Two strategies implement it and co-exist behind this single seam:
 *
 *  - {@see KeywordGrammar} — declarative, driven by a {@see GrammarConfig}. No
 *    code per language; good enough for most curly-brace languages.
 *  - hand-written lexers ({@see \HelgeSverre\Highlighter\Grammar\PhpLexer},
 *    {@see FSharpLexer}, {@see MarkupLexer}) — for languages whose tokens a
 *    keyword table cannot express (F#'s `'a'` char vs `'a` type variable,
 *    nested `(* *)` comments, HTML tag structure, …).
 *
 * Implementations MUST scan `$code` in a single pass and emit whole runs to
 * `$out` — append to a buffer, never build an intermediate array of tokens.
 */
interface Grammar
{
    public function tokenize(string $code, Renderer $out): void;
}
