<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Renderer;

use HelgeSverre\Highlighter\Theme\Theme;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Emits HTML `<span class="hl-…">` runs that pair with {@see Theme::$css}. Returns
 * the inner HTML of the code: wrap it in
 * `<pre class="hl-block hl-scroll"><code class="hl-code">`, or let
 * {@see \HelgeSverre\Highlighter\Highlighter::block()} do it. The stylesheet declares
 * its colours on `hl-block`, so the markup belongs inside an element with that class.
 *
 * The output is kept small, because DOM size is what a browser pays for:
 *
 *  - plain runs are emitted bare;
 *  - adjacent runs of the same kind share one span;
 *  - given a {@see Theme}, kinds that theme styles exactly like plain text
 *    ({@see Theme::unstyledKinds()}, typically punctuation) are emitted bare too.
 *    The theme also supplies the class prefix, so markup and stylesheet always agree.
 *
 * Without a theme every non-plain kind keeps its span and the prefix is `hl-` — use
 * that when you write the CSS yourself.
 *
 * Pass {@see RenderOptions} for line mode: each source line becomes
 * `<span class="hl-line …">…</span>` followed by a real newline, carrying line-state
 * classes and an optional line number and line anchor; collapsible ranges wrap their
 * lines in `<details>`. Tokens that straddle a newline are split so every line is
 * self-contained, and the text content stays identical to the source. (A trailing
 * newline does not produce an empty last line.) Header options are ignored here:
 * the header is part of the block, not of the code.
 *
 * Two line-mode options split runs further, and only when they are on:
 * bracket pairs give every (), [] and {} of a punctuation run its own span with a
 * nesting-depth class ({@see BracketPairs}), and indent guides wrap the leading
 * whitespace of each line in an indent element ({@see IndentGuides}).
 *
 * In line mode a line also takes a state from the kind of its first run, so a diff
 * marks its own lines ({@see DiffRenderer}, {@see LineBuffer::close()}), and inline
 * changes are spans around the runs inside them.
 */
final class SpanRenderer implements DiffRenderer
{
    private const int ESCAPE = ENT_QUOTES | ENT_SUBSTITUTE;

    private readonly string $classPrefix;

    /** @var array<string, string> kind value => opening tag, or '' for a bare kind */
    private readonly array $openTags;

    /** Finished lines; null in flat mode. */
    private readonly ?LineBuffer $lines;

    /** Measures each line's leading whitespace; null outside wrap mode. */
    private readonly ?LineIndent $indent;

    /** Bracket nesting; null unless bracket pairs are on. */
    private readonly ?BracketPairs $brackets;

    /** The indent element of each line; null unless indent guides are on. */
    private readonly ?IndentGuides $guides;

    /** Whether bracket pairs or indent guides split runs; one flag keeps the hot path to one check. */
    private readonly bool $split;

    /** The current line in line mode; the whole document otherwise. */
    private string $current = '';

    /** Raw text of the run being accumulated, and its opening tag. */
    private string $pending = '';

    private string $pendingTag = '';

    public function __construct(?Theme $theme = null, ?RenderOptions $options = null)
    {
        $this->classPrefix = $theme !== null ? $theme->classPrefix : 'hl-';

        $bare = $theme !== null ? $theme->unstyledKinds() : [TokenKind::Plain];
        $tags = [];
        foreach (TokenKind::cases() as $kind) {
            $tags[$kind->value] = in_array($kind, $bare, true) ? '' : '<span class="' . $this->classPrefix . $kind->value . '">';
        }
        $this->openTags = $tags;
        $this->lines = $options !== null ? new LineBuffer($options, $this->classPrefix) : null;
        $this->indent = $options?->wrap === true ? new LineIndent($this->classPrefix) : null;
        $punctuation = $tags[TokenKind::Punctuation->value] !== '' ? $this->classPrefix . TokenKind::Punctuation->value : '';
        $this->brackets = $options?->bracketPairs === true ? new BracketPairs($this->classPrefix, $options->bracketLevels, $punctuation) : null;
        $this->guides = $options?->indentGuides === true ? new IndentGuides($this->classPrefix) : null;
        $this->split = $this->brackets !== null || $this->guides !== null;
    }

    public function open(): void
    {
        $this->current = '';
        $this->pending = '';
        $this->pendingTag = '';
        $this->lines?->reset();
        $this->indent?->reset();
        $this->brackets?->reset();
        $this->guides?->reset();
    }

    public function write(TokenKind $kind, string $text): void
    {
        $tag = $this->openTags[$kind->value];

        if ($this->lines === null) {
            // Flat mode, the hot path: extend the pending run, or emit it and start anew.
            if ($tag === $this->pendingTag) {
                $this->pending .= $text;

                return;
            }
            if ($this->pending !== '') {
                $escaped = htmlspecialchars($this->pending, self::ESCAPE, 'UTF-8');
                $this->current .= $this->pendingTag === '' ? $escaped : $this->pendingTag . $escaped . '</span>';
            }
            $this->pendingTag = $tag;
            $this->pending = $text;

            return;
        }

        if (! str_contains($text, "\n")) {
            if ($text === '') {
                return;
            }
            $this->lines->firstKind ??= $kind;
            if ($this->split) {
                $this->segment($kind, $tag, $text);
            } else {
                $this->indent?->measure($text);
                $this->run($tag, $text);
            }

            return;
        }

        // Line mode: split so a run never crosses a line boundary.
        $segments = explode("\n", $text);
        $last = count($segments) - 1;
        foreach ($segments as $index => $segment) {
            if ($segment !== '') {
                $this->lines->firstKind ??= $kind;
            }
            if ($segment !== '' && $this->split) {
                $this->segment($kind, $tag, $segment);
            } elseif ($segment !== '') {
                $this->indent?->measure($segment);
                $this->run($tag, $segment);
            }
            if ($index !== $last) {
                $this->closeLine($this->lines);
            }
        }
    }

    public function flush(): string
    {
        $this->emitPending();
        if ($this->lines !== null) {
            if ($this->current !== '') {
                $this->closeLine($this->lines); // the final line has no trailing newline
            }
            $out = $this->lines->finish();
        } else {
            $out = $this->current;
        }
        $this->open();

        return $out;
    }

    public function drawsLineStates(): bool
    {
        return $this->lines !== null;
    }

    /** An inline change exists in line mode only, where it is closed with its line at the latest. */
    public function openInlineChange(): void
    {
        if ($this->lines === null || $this->lines->inChange) {
            return;
        }
        $this->emitPending();
        $this->current .= '<span class="' . $this->classPrefix . 'inline-change">';
        $this->lines->inChange = true;
    }

    public function closeInlineChange(): void
    {
        if ($this->lines === null || ! $this->lines->inChange) {
            return;
        }
        $this->emitPending();
        $this->current .= '</span>';
        $this->lines->inChange = false;
    }

    /** One non-empty piece of a token that lies on a single line. */
    private function segment(TokenKind $kind, string $tag, string $text): void
    {
        $this->indent?->measure($text);
        if ($this->guides !== null) {
            $indent = $this->guides->split($text);
            if ($indent > 0) {
                $this->run($this->guides->tag, substr($text, 0, $indent));
                if ($indent === strlen($text)) {
                    return;
                }
                $text = substr($text, $indent);
            }
        }
        if ($this->brackets !== null && $kind === TokenKind::Punctuation && strpbrk($text, '()[]{}') !== false) {
            $this->bracketRuns($this->brackets, $tag, $text);

            return;
        }
        $this->run($tag, $text);
    }

    /** Give each bracket of a punctuation run its own depth tag; the rest keeps the run's. */
    private function bracketRuns(BracketPairs $brackets, string $tag, string $text): void
    {
        $length = strlen($text);
        $offset = 0;
        while ($offset < $length) {
            $other = strcspn($text, '()[]{}', $offset);
            if ($other > 0) {
                $this->run($tag, substr($text, $offset, $other));
                $offset += $other;
                if ($offset === $length) {
                    return;
                }
            }
            $this->run($brackets->tag($text[$offset]), $text[$offset]);
            $offset++;
        }
    }

    /** Append to the pending run when the kind repeats; otherwise start a new one. */
    private function run(string $tag, string $text): void
    {
        if ($tag === $this->pendingTag) {
            $this->pending .= $text;

            return;
        }
        $this->emitPending();
        $this->pendingTag = $tag;
        $this->pending = $text;
    }

    private function emitPending(): void
    {
        if ($this->pending === '') {
            return;
        }
        $escaped = htmlspecialchars($this->pending, self::ESCAPE, 'UTF-8');
        $this->current .= $this->pendingTag === '' ? $escaped : $this->pendingTag . $escaped . '</span>';
        $this->pending = '';
    }

    private function closeLine(LineBuffer $lines): void
    {
        $this->closeInlineChange(); // a change never spans lines; this keeps every line's markup balanced
        $this->emitPending();
        $this->pendingTag = '';
        $lines->close($this->current, $this->indent?->take() ?? '');
        $this->current = '';
        $this->guides?->reset();
    }
}
