<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bench;

use HelgeSverre\Highlighter\Highlighter;
use PhpBench\Attributes as Bench;

/**
 * Benchmarks for the engine across its three tokenization strategies: the native
 * PHP lexer, a hand-written lexer (F#), and the config-driven scanner (JS), plus
 * Markdown (which nests other grammars).
 */
#[Bench\BeforeMethods('setUp')]
#[Bench\Revs(50)]
#[Bench\Iterations(5)]
#[Bench\OutputTimeUnit('milliseconds', precision: 4)]
final class HighlightBench
{
    private Highlighter $highlighter;

    private string $php = '';

    private string $fsharp = '';

    private string $bigJs = '';        // config-grammar path, scaled up

    private string $markdown = '';

    public function setUp(): void
    {
        $this->highlighter = new Highlighter();

        $examples = __DIR__ . '/../examples/';
        $this->php = (string) file_get_contents($examples . 'sample.php');
        $this->fsharp = (string) file_get_contents($examples . 'sample.fsx');
        $this->bigJs = str_repeat((string) file_get_contents($examples . 'sample.js'), 50);
        $this->markdown = (string) file_get_contents($examples . 'sample.md');
    }

    public function benchPhpLexer(): void
    {
        (void) $this->highlighter->highlight($this->php, 'php');
    }

    public function benchFSharpLexer(): void
    {
        (void) $this->highlighter->highlight($this->fsharp, 'fsharp');
    }

    public function benchConfigGrammarLargeJs(): void
    {
        (void) $this->highlighter->highlight($this->bigJs, 'js');
    }

    public function benchMarkdownWithEmbeddedCode(): void
    {
        (void) $this->highlighter->highlight($this->markdown, 'markdown');
    }
}
