<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

/**
 * A renderer that can show what a diff means beyond token colours: the state of each
 * diff line and the changed stretches inside it.
 *
 * A grammar still speaks to it only through {@see Renderer::write()} for text. The
 * line state travels in the token stream itself: a line whose first run is
 * {@see \HelgeSverre\Highlighter\TokenKind::Inserted} is an added line, one whose
 * first run is {@see \HelgeSverre\Highlighter\TokenKind::Deleted} a removed line. That
 * lets {@see \HelgeSverre\Highlighter\Grammar\DiffLexer} write a `+` marker as an
 * inserted run and the rest of the line in the colours of the file's own language,
 * and still have the whole line shown as added.
 *
 * The lexer does that only when {@see drawsLineStates()} says the line state will be
 * seen. Every other renderer, and this one when it says no, gets a plain diff, whose
 * changed lines are coloured as a whole, so a diff never reads worse than before.
 *
 * An inline change cannot travel as a token kind, since the text inside it keeps its
 * language kind; it is bracketed by {@see openInlineChange()} and
 * {@see closeInlineChange()} instead. Both are called on the same line, between
 * writes, and never nested.
 */
interface DiffRenderer extends Renderer
{
    /** Whether lines are rendered as elements that show the state their first run gives them. */
    public function drawsLineStates(): bool;

    /** The runs written from here on, up to {@see closeInlineChange()}, are the part of a changed line that changed. */
    public function openInlineChange(): void;

    public function closeInlineChange(): void;
}
