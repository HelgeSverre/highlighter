<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\Grammar;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Run a grammar over $code and return its runs as [kind, text] pairs, using a
 * tiny collecting renderer. The whole test suite is built on this.
 *
 * @return list<array{string, string}>
 */
function collect(Grammar $grammar, string $code): array
{
    $collector = new class implements Renderer {
        /** @var list<array{string, string}> */
        public array $runs = [];

        public function open(): void
        {
            $this->runs = [];
        }

        public function write(TokenKind $kind, string $text): void
        {
            $this->runs[] = [$kind->value, $text];
        }

        public function flush(): string
        {
            return '';
        }
    };

    $grammar->tokenize($code, $collector);

    return $collector->runs;
}

/**
 * @param  list<array{string, string}>  $runs
 */
function has_token(array $runs, string $kind, string $text): bool
{
    foreach ($runs as [$runKind, $runText]) {
        if ($runKind === $kind && $runText === $text) {
            return true;
        }
    }

    return false;
}

/**
 * The non-plain runs as "kind:text", for asserting on token sequences without
 * being brittle about whitespace.
 *
 * @param  list<array{string, string}>  $runs
 * @return list<string>
 */
function significant(array $runs): array
{
    $out = [];
    foreach ($runs as [$kind, $text]) {
        if (! ($kind !== 'plain' && trim($text) !== '')) {
            continue;
        }

        $out[] = "{$kind}:{$text}";
    }

    return $out;
}
