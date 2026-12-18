<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use Closure;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Lets a host grammar tokenize a document that has regions of another language
 * spliced into it — template constructs in HTML — without losing the host's state
 * across them: in `<a class="x {{ $y }} z">` the attribute value goes on after the
 * expression, which lexing the HTML in separate chunks could not know.
 *
 * The host is given the whole source with every region overwritten by same-length
 * filler, so its offsets equal the original's. This class sits between the host and
 * the real renderer and counts the bytes the host writes: outside a region it passes
 * the original bytes on under the host's kind, and where a run reaches a region it
 * calls back for that region's own tokens instead of the filler.
 *
 * It never trusts the text the host writes, only its length, so the output is the
 * original source even when that source already contains the filler byte.
 *
 * @internal
 */
final class RegionSplicer implements Renderer
{
    /**
     * SUBSTITUTE: a control byte no host grammar gives a meaning to. It is not a name
     * character, so `<` + filler stays text and filler never joins a neighboring word
     * into a different token, and it is not whitespace, a quote or `>`, so in a tag it
     * is one attribute-shaped run and in a quoted value or a script it is inert.
     */
    public const string FILLER = "\x1A";

    /** How many bytes the host has written. */
    private int $offset = 0;

    /** How many bytes of the original have been passed on. */
    private int $emitted = 0;

    /** Index of the first region not yet emitted. */
    private int $next = 0;

    /**
     * @param list<list<int>>                  $regions
     * @param Closure(list<int>, Renderer): void $emit
     */
    private function __construct(
        private readonly string $code,
        private readonly array $regions,
        private readonly Closure $emit,
        private readonly Renderer $out,
    ) {}

    /**
     * Tokenize $code with $host, replacing each region by what $emit writes for it.
     * When $host is null, gaps outside the regions are emitted as plain text.
     *
     * @param list<list<int>>                  $regions [start, end, …] in source order, not empty and not
     *                                                  overlapping; the rest of each entry is the caller's own
     * @param Closure(list<int>, Renderer): void $emit  must write exactly the bytes from start to end
     */
    public static function tokenize(?Grammar $host, string $code, array $regions, Closure $emit, Renderer $out): void
    {
        if ($host === null) {
            $at = 0;
            foreach ($regions as $region) {
                if ($region[0] > $at) {
                    $out->write(TokenKind::Plain, substr($code, $at, $region[0] - $at));
                }
                $emit($region, $out);
                $at = $region[1];
            }
            if ($at < strlen($code)) {
                $out->write(TokenKind::Plain, substr($code, $at));
            }

            return;
        }
        if ($regions === []) {
            $host->tokenize($code, $out);

            return;
        }

        // Built from pieces: overwriting the regions in place would copy the string once per region.
        $parts = [];
        $at = 0;
        foreach ($regions as $region) {
            $parts[] = substr($code, $at, $region[0] - $at);
            $parts[] = str_repeat(self::FILLER, $region[1] - $region[0]);
            $at = $region[1];
        }
        $parts[] = substr($code, $at);

        $splicer = new self($code, $regions, $emit, $out);
        $host->tokenize(implode('', $parts), $splicer);
        // A host that stopped short still leaves a complete document.
        $splicer->advance(TokenKind::Plain, strlen($code));
    }

    public function open(): void {}

    public function write(TokenKind $kind, string $text): void
    {
        $this->offset += strlen($text);
        $this->advance($kind, min($this->offset, strlen($this->code)));
    }

    public function flush(): string
    {
        return '';
    }

    /** Pass on the original up to $end: gaps under $kind, regions through the callback. */
    private function advance(TokenKind $kind, int $end): void
    {
        // A region is emitted whole by the first run that touches it, so $emitted may already
        // be past $end: the host is then still writing the filler of that region.
        $pos = $this->emitted;
        while ($pos < $end) {
            $region = $this->regions[$this->next] ?? null;
            if ($region === null || $region[0] >= $end) {
                $this->out->write($kind, substr($this->code, $pos, $end - $pos));
                $pos = $end;
                break;
            }
            if ($region[0] > $pos) {
                $this->out->write($kind, substr($this->code, $pos, $region[0] - $pos));
            }
            ($this->emit)($region, $this->out);
            $pos = $region[1];
            $this->next++;
        }
        $this->emitted = $pos;
    }
}
