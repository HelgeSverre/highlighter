<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use WeakMap;

use function array_key_exists;
use function substr;

/**
 * Code of another language inside a string, shared by every grammar: a PHP heredoc
 * `<<<SQL`, a Ruby or shell heredoc `<<~SQL`, a tagged template `` sql`…` ``, a regex
 * literal. The host finds the string and an explicit signal of its language; this
 * resolves the signal to a grammar and writes the string's content with it.
 *
 * A host asks for a grammar only where a signal stands, so an ordinary string costs
 * nothing here. Names are resolved through the registry once per registry and
 * name, unknown ones included.
 *
 * Interpolations stay the host's: the host passes them as holes, the runs it wrote
 * for them, and the embedded grammar reads the content with each hole filled by
 * same-length filler ({@see RegionSplicer}), so a string around an interpolation
 * still reads as one string.
 *
 * Embedding goes two levels deep ({@see MAX_DEPTH}): code embedded in a string may
 * itself embed code once more (a tagged template inside a `<<<JS` heredoc), and
 * inside that every string stays a string. The embedded grammar reads through a copy of itself, so a grammar that is
 * busy further out (`<<RUBY` in Ruby, a Dockerfile in a heredoc in a Dockerfile)
 * keeps its state.
 */
final class EmbeddedCode
{
    /** How many embedded regions may be open inside one another. */
    public const int MAX_DEPTH = 2;

    private static int $depth = 0;

    /** @var WeakMap<LanguageRegistry, array<string, Grammar|false>>|null each registry's names => grammar, or false for none */
    private static ?WeakMap $grammars = null;

    /**
     * The grammar a name stands for in $languages: a language id or alias, in any
     * case (`SQL`, `html`, `GQL`). Null without a registry, for an unknown name, and
     * inside code that is already embedded as deep as embedding goes.
     */
    public static function grammar(?LanguageRegistry $languages, string $name): ?Grammar
    {
        if ($languages === null || self::$depth >= self::MAX_DEPTH || $name === '') {
            return null;
        }
        self::$grammars ??= new WeakMap();
        $known = self::$grammars[$languages] ?? [];
        if (! array_key_exists($name, $known)) {
            // Plain text is no reason to stop colouring a string as a string.
            $grammar = $languages->tryGet($name);
            $known[$name] = $grammar === null || $grammar instanceof PlainLexer ? false : $grammar;
            self::$grammars[$languages] = $known;
        }

        return $known[$name] ?: null;
    }

    /**
     * Write `$code[$from, $to)` as code in $grammar. Each hole is a stretch of the
     * host's own code in there, `[start, end, runs]` in offsets of $code, in order and
     * not overlapping; its runs are written in place of the filler the embedded
     * grammar reads there, and must hold exactly its bytes.
     *
     * @param list<array{int, int, list<array{\HelgeSverre\Highlighter\TokenKind, string}>}> $holes
     */
    public static function write(Grammar $grammar, string $code, int $from, int $to, Renderer $out, array $holes = []): void
    {
        if ($to <= $from) {
            return;
        }
        $reader = clone $grammar;
        self::$depth++;
        try {
            $content = substr($code, $from, $to - $from);
            if ($holes === []) {
                $reader->tokenize($content, $out);

                return;
            }
            $regions = [];
            foreach ($holes as $index => [$start, $end]) {
                $regions[] = [$start - $from, $end - $from, $index];
            }
            RegionSplicer::tokenize(
                $reader,
                $content,
                $regions,
                static function (array $region, Renderer $out) use ($holes): void {
                    foreach ($holes[$region[2]][2] as [$kind, $text]) {
                        $out->write($kind, $text);
                    }
                },
                $out,
            );
        } finally {
            self::$depth--;
        }
    }
}
