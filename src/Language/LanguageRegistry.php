<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Language;

use Closure;
use HelgeSverre\Highlighter\Exception\UnknownLanguageException;
use HelgeSverre\Highlighter\Grammar\BladeLexer;
use HelgeSverre\Highlighter\Grammar\DiffLexer;
use HelgeSverre\Highlighter\Grammar\DockerfileLexer;
use HelgeSverre\Highlighter\Grammar\FSharpLexer;
use HelgeSverre\Highlighter\Grammar\Grammar;
use HelgeSverre\Highlighter\Grammar\JsonLexer;
use HelgeSverre\Highlighter\Grammar\KeyValueFlavor;
use HelgeSverre\Highlighter\Grammar\KeyValueLexer;
use HelgeSverre\Highlighter\Grammar\KeywordGrammar;
use HelgeSverre\Highlighter\Grammar\MakefileLexer;
use HelgeSverre\Highlighter\Grammar\MarkdownLexer;
use HelgeSverre\Highlighter\Grammar\MarkupLexer;
use HelgeSverre\Highlighter\Grammar\PhpLexer;
use HelgeSverre\Highlighter\Grammar\SemaLexer;
use HelgeSverre\Highlighter\Grammar\ShellLexer;
use HelgeSverre\Highlighter\Grammar\TwigLexer;
use HelgeSverre\Highlighter\Grammar\YamlLexer;

/**
 * The extensible language catalog: maps an id (and its aliases / file extensions)
 * to a {@see Grammar}. Pre-populated with the built-ins; call {@see register()} to
 * add your own. It is a class rather than an enum precisely so callers can extend
 * it at runtime.
 *
 * Grammars may be registered as factories and are built on first use, so creating
 * a registry costs nothing for the languages a request never touches.
 */
final class LanguageRegistry
{
    /** @var array<string, Grammar|Closure(): Grammar> canonical id → grammar or its factory */
    private array $grammars = [];

    /** @var array<string, string> every lookup name (id and aliases) → canonical id */
    private array $ids = [];

    /** @var array<string, string> file extension (no dot) → canonical id */
    private array $extensions = [];

    /** @var array<string, string> file name without its suffixes (`dockerfile`, `env`) → canonical id */
    private array $filenames = [];

    public function __construct()
    {
        $this->register('php', static fn () => new PhpLexer(), ['php8'], ['php', 'phtml']);
        // Passing $this lets templates, <script>/<style> bodies, fenced code blocks and
        // shell commands delegate to the language they contain.
        $this->register('blade', fn () => new BladeLexer($this), [], ['blade.php']);
        $this->register('twig', fn () => new TwigLexer($this), [], ['twig']);
        $this->register('html', fn () => new MarkupLexer($this), ['htm', 'vue', 'svelte'], ['html', 'htm', 'vue', 'svelte']);
        $this->register('xml', static fn () => new MarkupLexer(), ['svg'], ['xml', 'svg', 'xhtml']);
        $this->register('css', static fn () => new KeywordGrammar(Configs::css()), [], ['css']);
        $this->register('scss', static fn () => new KeywordGrammar(Configs::scss()), ['sass'], ['scss']);
        $this->register('js', static fn () => new KeywordGrammar(Configs::javascript()), ['javascript', 'node'], ['js', 'mjs', 'cjs']);
        $this->register('ts', static fn () => new KeywordGrammar(Configs::typescript()), ['typescript'], ['ts', 'mts', 'cts']);
        $this->register('jsx', static fn () => new KeywordGrammar(Configs::jsx()), ['tsx'], ['jsx', 'tsx']);
        $this->register('json', static fn () => new JsonLexer(), [], ['json']);
        $this->register('yaml', static fn () => new YamlLexer(), ['yml'], ['yaml', 'yml']);
        $this->register('toml', static fn () => new KeyValueLexer(KeyValueFlavor::Toml), [], ['toml']);
        $this->register(
            'ini',
            static fn () => new KeyValueLexer(KeyValueFlavor::Ini),
            ['cfg', 'conf', 'properties'],
            ['ini', 'cfg', 'conf', 'properties', 'editorconfig', 'gitconfig'],
        );
        $this->register('env', static fn () => new KeyValueLexer(KeyValueFlavor::Env), ['dotenv'], ['env'], ['env']);
        $this->register('markdown', fn () => new MarkdownLexer($this), ['md'], ['md', 'markdown', 'mdown', 'mkd']);
        $this->register('python', static fn () => new KeywordGrammar(Configs::python()), ['py'], ['py', 'pyi', 'pyw']);
        $this->register('ruby', static fn () => new KeywordGrammar(Configs::ruby()), ['rb'], ['rb', 'rake', 'gemspec'], ['gemfile', 'rakefile']);
        $this->register('go', static fn () => new KeywordGrammar(Configs::go()), ['golang'], ['go']);
        $this->register('rust', static fn () => new KeywordGrammar(Configs::rust()), ['rs'], ['rs']);
        $this->register('java', static fn () => new KeywordGrammar(Configs::java()), [], ['java']);
        $this->register('kotlin', static fn () => new KeywordGrammar(Configs::kotlin()), ['kt'], ['kt', 'kts']);
        $this->register('swift', static fn () => new KeywordGrammar(Configs::swift()), [], ['swift']);
        $this->register('c', static fn () => new KeywordGrammar(Configs::c()), ['h'], ['c', 'h']);
        $this->register('cpp', static fn () => new KeywordGrammar(Configs::cpp()), ['c++', 'cxx', 'cc'], ['cpp', 'cc', 'cxx', 'hpp', 'hh', 'hxx']);
        $this->register('csharp', static fn () => new KeywordGrammar(Configs::csharp()), ['cs', 'c#'], ['cs']);
        $this->register('lua', static fn () => new KeywordGrammar(Configs::lua()), [], ['lua']);
        $this->register('sql', static fn () => new KeywordGrammar(Configs::sql()), ['mysql', 'pgsql', 'postgres', 'sqlite'], ['sql']);
        $this->register('graphql', static fn () => new KeywordGrammar(Configs::graphql()), ['gql'], ['graphql', 'gql']);
        $this->register('bash', static fn () => new ShellLexer(), ['sh', 'shell', 'zsh'], ['sh', 'bash', 'zsh']);
        $this->register('dockerfile', fn () => new DockerfileLexer($this), ['docker', 'containerfile'], ['dockerfile', 'containerfile'], ['dockerfile', 'containerfile']);
        $this->register('makefile', fn () => new MakefileLexer($this), ['make'], ['mk', 'mak'], ['makefile', 'gnumakefile']);
        $this->register('hcl', static fn () => new KeywordGrammar(Configs::hcl()), ['terraform', 'tf'], ['hcl', 'tf', 'tfvars']);
        $this->register('diff', static fn () => new DiffLexer(), ['patch'], ['diff', 'patch']);
        $this->register('dart', static fn () => new KeywordGrammar(Configs::dart()), [], ['dart']);
        $this->register('fsharp', static fn () => new FSharpLexer(), ['fs', 'f#'], ['fs', 'fsx', 'fsi']);
        $this->register('sema', static fn () => new SemaLexer(), [], ['sema']);
    }

    /**
     * Register (or replace) a language. Re-registering an id replaces its grammar
     * for every alias; an alias or extension given here is re-pointed to this id,
     * and an alias that names an existing language replaces that language.
     *
     * @param Grammar|Closure(): Grammar $grammar    a grammar, or a factory called on first use
     * @param list<string>               $aliases
     * @param list<string>               $extensions with or without the leading dot
     * @param list<string>               $filenames  names that identify the language with no extension, or before one: 'dockerfile' matches `Dockerfile` and `Dockerfile.dev`
     */
    public function register(string $id, Grammar|Closure $grammar, array $aliases = [], array $extensions = [], array $filenames = []): void
    {
        $id = strtolower($id);
        $this->grammars[$id] = $grammar;
        $this->ids[$id] = $id;
        foreach ($aliases as $alias) {
            $alias = strtolower($alias);
            if ($alias !== $id && array_key_exists($alias, $this->grammars)) {
                // The alias takes over a name that was a language of its own: that
                // language is replaced, along with everything that pointed at it.
                unset($this->grammars[$alias]);
                $this->ids = array_map(static fn (string $target): string => $target === $alias ? $id : $target, $this->ids);
                $this->extensions = array_map(static fn (string $target): string => $target === $alias ? $id : $target, $this->extensions);
                $this->filenames = array_map(static fn (string $target): string => $target === $alias ? $id : $target, $this->filenames);
            }
            $this->ids[$alias] = $id;
        }
        foreach ($extensions as $extension) {
            $this->extensions[strtolower(ltrim($extension, '.'))] = $id;
        }
        foreach ($filenames as $filename) {
            $this->filenames[strtolower(ltrim($filename, '.'))] = $id;
        }
    }

    /** @throws UnknownLanguageException */
    public function get(string $idOrAlias): Grammar
    {
        return $this->tryGet($idOrAlias) ?? throw UnknownLanguageException::forId($idOrAlias);
    }

    /** Like {@see get()}, but returns null instead of throwing for an unknown language. */
    public function tryGet(string $idOrAlias): ?Grammar
    {
        $id = $this->ids[strtolower($idOrAlias)] ?? null;
        if ($id === null) {
            return null;
        }

        $grammar = $this->grammars[$id];
        if ($grammar instanceof Closure) {
            $grammar = $grammar();
            $this->grammars[$id] = $grammar;
        }

        return $grammar;
    }

    /** The canonical id behind an id or alias (`'javascript'` → `'js'`), or null if unknown. */
    public function idOf(string $idOrAlias): ?string
    {
        return $this->ids[strtolower($idOrAlias)] ?? null;
    }

    public function has(string $idOrAlias): bool
    {
        return array_key_exists(strtolower($idOrAlias), $this->ids);
    }

    /**
     * The canonical language id for a filename, from its extension or, failing that,
     * from the name itself (`Dockerfile`, `.env.local`) — pass it to
     * {@see \HelgeSverre\Highlighter\Highlighter::highlight()}. Null if unknown.
     */
    public function detect(string $filename): ?string
    {
        // The longest registered extension wins, so `view.blade.php` is Blade, not PHP.
        $name = strtolower(basename($filename));
        $dot = strpos($name, '.');
        while ($dot !== false) {
            $id = $this->extensions[substr($name, $dot + 1)] ?? null;
            if ($id !== null) {
                return $id;
            }
            $dot = strpos($name, '.', $dot + 1);
        }

        // No extension matched: the name itself may say it, as in `Dockerfile`,
        // `Dockerfile.dev`, `Makefile` and `.env.local`.
        $stem = ltrim($name, '.');

        return $this->filenames[strstr($stem, '.', true) ?: $stem] ?? null;
    }

    /** @return list<string> the canonical ids in registration order, for `--list` and pickers */
    public function ids(): array
    {
        return array_map(strval(...), array_keys($this->grammars));
    }
}
