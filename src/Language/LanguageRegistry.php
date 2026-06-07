<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Language;

use HelgeSverre\Highlighter\Exception\UnknownLanguageException;
use HelgeSverre\Highlighter\Grammar\FSharpLexer;
use HelgeSverre\Highlighter\Grammar\Grammar;
use HelgeSverre\Highlighter\Grammar\JsonLexer;
use HelgeSverre\Highlighter\Grammar\KeywordGrammar;
use HelgeSverre\Highlighter\Grammar\MarkdownLexer;
use HelgeSverre\Highlighter\Grammar\MarkupLexer;
use HelgeSverre\Highlighter\Grammar\PhpLexer;

/**
 * The extensible language catalog: maps an id (and its aliases / file extensions)
 * to a {@see Grammar}. Pre-populated with the built-ins; call {@see register()} to
 * add your own. It is a class rather than an enum precisely so callers can extend
 * it at runtime.
 */
final class LanguageRegistry
{
    /**
     * Every lookup name (id and aliases) → grammar. Internal; read it through
     * {@see get()}, {@see tryGet()}, {@see has()} and {@see ids()}.
     *
     * @var array<string, Grammar>
     */
    private array $byName = [];

    /** @var array<string, string> file extension (no dot) → canonical id */
    private array $byExtension = [];

    /** @var list<string> canonical ids in registration order, for listing/UI */
    private array $ids = [];

    public function __construct()
    {
        $markup = new MarkupLexer();

        $this->register('php', new PhpLexer(), ['php8'], ['php', 'phtml']);
        $this->register('js', new KeywordGrammar(Configs::javascript()), ['javascript', 'node'], ['js', 'mjs', 'cjs']);
        $this->register('ts', new KeywordGrammar(Configs::typescript()), ['typescript'], ['ts', 'mts']);
        $this->register('jsx', new KeywordGrammar(Configs::jsx()), ['tsx'], ['jsx', 'tsx']);
        $this->register('html', $markup, ['htm'], ['html', 'htm']);
        $this->register('xml', $markup, ['svg'], ['xml', 'svg', 'xhtml']);
        $this->register('css', new KeywordGrammar(Configs::css()), [], ['css']);
        $this->register('dart', new KeywordGrammar(Configs::dart()), [], ['dart']);
        $this->register('fsharp', new FSharpLexer(), ['fs', 'f#'], ['fs', 'fsx', 'fsi']);
        $this->register('json', new JsonLexer(), [], ['json']);
        // Passing $this lets fenced code blocks delegate to the named language.
        $this->register('markdown', new MarkdownLexer($this), ['md'], ['md', 'markdown', 'mdown', 'mkd']);
    }

    /**
     * @param list<string> $aliases
     * @param list<string> $extensions
     */
    public function register(string $id, Grammar $grammar, array $aliases = [], array $extensions = []): void
    {
        $id = strtolower($id);
        if (! array_key_exists($id, $this->byName)) {
            $this->ids[] = $id;
        }
        $this->byName[$id] = $grammar;
        foreach ($aliases as $alias) {
            $this->byName[strtolower($alias)] = $grammar;
        }
        foreach ($extensions as $extension) {
            $this->byExtension[strtolower(ltrim($extension, '.'))] = $id;
        }
    }

    public function get(string $idOrAlias): Grammar
    {
        return $this->byName[strtolower($idOrAlias)] ?? throw UnknownLanguageException::forId($idOrAlias);
    }

    /** Like {@see get()}, but returns null instead of throwing for an unknown language. */
    public function tryGet(string $idOrAlias): ?Grammar
    {
        return $this->byName[strtolower($idOrAlias)] ?? null;
    }

    public function has(string $idOrAlias): bool
    {
        return array_key_exists(strtolower($idOrAlias), $this->byName);
    }

    /** Resolve a grammar from a filename's extension, or null if unknown. */
    public function forFilename(string $filename): ?Grammar
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $id = $this->byExtension[$extension] ?? null;

        return $id !== null ? $this->byName[$id] : null;
    }

    /** @return list<string> the canonical ids, for `--list` and the demo's picker */
    public function ids(): array
    {
        return $this->ids;
    }
}
