<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Language;

use Closure;
use HelgeSverre\Highlighter\Exception\UnknownLanguageException;
use HelgeSverre\Highlighter\Grammar\ApacheLexer;
use HelgeSverre\Highlighter\Grammar\BladeLexer;
use HelgeSverre\Highlighter\Grammar\CsvLexer;
use HelgeSverre\Highlighter\Grammar\DiffLexer;
use HelgeSverre\Highlighter\Grammar\DockerfileLexer;
use HelgeSverre\Highlighter\Grammar\ElixirLexer;
use HelgeSverre\Highlighter\Grammar\FSharpLexer;
use HelgeSverre\Highlighter\Grammar\Grammar;
use HelgeSverre\Highlighter\Grammar\HaskellLexer;
use HelgeSverre\Highlighter\Grammar\HttpLexer;
use HelgeSverre\Highlighter\Grammar\JsonLexer;
use HelgeSverre\Highlighter\Grammar\KeyValueFlavor;
use HelgeSverre\Highlighter\Grammar\KeyValueLexer;
use HelgeSverre\Highlighter\Grammar\KeywordGrammar;
use HelgeSverre\Highlighter\Grammar\LatexLexer;
use HelgeSverre\Highlighter\Grammar\MakefileLexer;
use HelgeSverre\Highlighter\Grammar\MarkdownLexer;
use HelgeSverre\Highlighter\Grammar\MarkupFlavor;
use HelgeSverre\Highlighter\Grammar\MarkupLexer;
use HelgeSverre\Highlighter\Grammar\NginxLexer;
use HelgeSverre\Highlighter\Grammar\NixLexer;
use HelgeSverre\Highlighter\Grammar\PhpLexer;
use HelgeSverre\Highlighter\Grammar\PlainLexer;
use HelgeSverre\Highlighter\Grammar\PowerShellLexer;
use HelgeSverre\Highlighter\Grammar\RegexLexer;
use HelgeSverre\Highlighter\Grammar\RLexer;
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
        $this->register('php', fn () => new PhpLexer($this), ['php8'], ['php', 'phtml']);
        // Passing $this lets templates, <script>/<style> bodies, fenced code blocks and
        // shell commands delegate to the language they contain.
        $this->register('blade', fn () => new BladeLexer($this), [], ['blade.php']);
        $this->register('twig', fn () => new TwigLexer($this), [], ['twig']);
        $this->register('html', fn () => new MarkupLexer($this), ['htm'], ['html', 'htm']);
        $this->register('xml', fn () => new MarkupLexer($this, MarkupFlavor::Xml), ['svg'], ['xml', 'svg', 'xhtml']);
        $this->register('css', static fn () => new KeywordGrammar(Configs::css()), [], ['css']);
        $this->register('scss', static fn () => new KeywordGrammar(Configs::scss()), ['sass'], ['scss']);
        $this->register('js', fn () => new KeywordGrammar(Configs::javascript(), $this), ['javascript', 'node'], ['js', 'mjs', 'cjs']);
        $this->register('ts', fn () => new KeywordGrammar(Configs::typescript(), $this), ['typescript'], ['ts', 'mts', 'cts']);
        $this->register('jsx', fn () => new KeywordGrammar(Configs::jsx(), $this), ['tsx'], ['jsx', 'tsx']);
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
        $this->register('python', fn () => new KeywordGrammar(Configs::python(), $this), ['py'], ['py', 'pyi', 'pyw']);
        $this->register('ruby', fn () => new KeywordGrammar(Configs::ruby(), $this), ['rb'], ['rb', 'rake', 'gemspec'], ['gemfile', 'rakefile']);
        $this->register('go', fn () => new KeywordGrammar(Configs::go(), $this), ['golang'], ['go']);
        $this->register('rust', fn () => new KeywordGrammar(Configs::rust(), $this), ['rs'], ['rs']);
        $this->register('java', fn () => new KeywordGrammar(Configs::java(), $this), [], ['java']);
        $this->register('kotlin', fn () => new KeywordGrammar(Configs::kotlin(), $this), ['kt'], ['kt', 'kts']);
        $this->register('swift', static fn () => new KeywordGrammar(Configs::swift()), [], ['swift']);
        $this->register('c', static fn () => new KeywordGrammar(Configs::c()), ['h'], ['c', 'h']);
        $this->register('cpp', static fn () => new KeywordGrammar(Configs::cpp()), ['c++', 'cxx', 'cc'], ['cpp', 'cc', 'cxx', 'hpp', 'hh', 'hxx']);
        $this->register('csharp', static fn () => new KeywordGrammar(Configs::csharp()), ['cs', 'c#'], ['cs']);
        $this->register('lua', static fn () => new KeywordGrammar(Configs::lua()), [], ['lua']);
        $this->register('sql', static fn () => new KeywordGrammar(Configs::sql()), ['mysql', 'pgsql', 'postgres', 'sqlite'], ['sql']);
        $this->register('graphql', static fn () => new KeywordGrammar(Configs::graphql()), ['gql'], ['graphql', 'gql']);
        $this->register('bash', fn () => new ShellLexer($this), ['sh', 'shell', 'zsh'], ['sh', 'bash', 'zsh']);
        $this->register('dockerfile', fn () => new DockerfileLexer($this), ['docker', 'containerfile'], ['dockerfile', 'containerfile'], ['dockerfile', 'containerfile']);
        $this->register('makefile', fn () => new MakefileLexer($this), ['make'], ['mk', 'mak'], ['makefile', 'gnumakefile']);
        $this->register('hcl', fn () => new KeywordGrammar(Configs::hcl(), $this), ['terraform', 'tf'], ['hcl', 'tf', 'tfvars']);
        $this->register('diff', fn () => new DiffLexer($this), ['patch'], ['diff', 'patch']);
        $this->register('dart', static fn () => new KeywordGrammar(Configs::dart()), [], ['dart']);
        $this->register('fsharp', static fn () => new FSharpLexer(), ['fs', 'f#'], ['fs', 'fsx', 'fsi']);
        $this->register('sema', static fn () => new SemaLexer(), [], ['sema']);
        $this->register('vue', fn () => new MarkupLexer($this, MarkupFlavor::Vue), [], ['vue']);
        $this->register('svelte', fn () => new MarkupLexer($this, MarkupFlavor::Svelte), [], ['svelte']);
        $this->register('astro', fn () => new MarkupLexer($this, MarkupFlavor::Astro), [], ['astro']);
        $this->register('mdx', fn () => new MarkdownLexer($this, mdx: true), [], ['mdx']);
        $this->register(
            'json5',
            static fn () => new JsonLexer(relaxed: true),
            ['jsonc'],
            ['json5', 'jsonc'],
            ['tsconfig.json', 'jsconfig.json', 'babelrc', 'eslintrc.json', 'devcontainer.json'],
        );
        $this->register('csv', static fn () => new CsvLexer(), [], ['csv']);
        $this->register('tsv', static fn () => new CsvLexer("\t"), ['tab'], ['tsv', 'tab']);
        $this->register('elixir', static fn () => new ElixirLexer(), ['ex', 'exs'], ['ex', 'exs']);
        $this->register('zig', static fn () => new KeywordGrammar(Configs::zig()), [], ['zig', 'zon']);
        $this->register('haskell', static fn () => new HaskellLexer(), ['hs'], ['hs']);
        $this->register('r', static fn () => new RLexer(), ['rscript'], ['r'], ['rprofile']);
        $this->register('powershell', static fn () => new PowerShellLexer(), ['ps1', 'pwsh', 'ps', 'posh'], ['ps1', 'psm1', 'psd1']);
        $this->register('protobuf', static fn () => new KeywordGrammar(Configs::protobuf()), ['proto', 'proto3'], ['proto']);
        $this->register('regex', static fn () => new RegexLexer(), ['regexp', 'pcre'], ['regex', 'regexp']);
        $this->register('nginx', static fn () => new NginxLexer(), ['nginxconf'], ['nginx'], ['nginx', 'nginx.conf']);
        $this->register(
            'apache',
            static fn () => new ApacheLexer(),
            ['apacheconf', 'htaccess', 'httpd'],
            ['apacheconf'],
            ['htaccess', 'httpd', 'apache2', 'httpd.conf', 'apache2.conf'],
        );
        $this->register('http', fn () => new HttpLexer($this), ['rest'], ['http', 'rest']);
        $this->register('scala', fn () => new KeywordGrammar(Configs::scala(), $this), ['sc'], ['scala', 'sc']);
        $this->register('nix', static fn () => new NixLexer(), [], ['nix']);
        $this->register('latex', static fn () => new LatexLexer(), ['tex'], ['tex', 'ltx', 'sty', 'cls']);
        $this->register('text', static fn () => new PlainLexer(), ['plain', 'plaintext', 'txt'], ['txt', 'text', 'log']);
    }

    /**
     * Register (or replace) a language. Re-registering an id replaces its grammar
     * for every alias; an alias or extension given here is re-pointed to this id,
     * and an alias that names an existing language replaces that language.
     *
     * @param Grammar|Closure(): Grammar $grammar    a grammar, or a factory called on first use
     * @param list<string>               $aliases
     * @param list<string>               $extensions with or without the leading dot
     * @param list<string>               $filenames  names that identify the language with no extension, or before one: 'dockerfile' matches `Dockerfile` and `Dockerfile.dev`; a name with a dot ('nginx.conf') matches that whole file name only, ahead of its extension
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
        $name = strtolower($idOrAlias);
        $id = $this->ids[$name] ?? null;
        if ($id === null) {
            $inner = $this->diffed($name);

            return $inner === null ? null : new DiffLexer($this, $inner);
        }

        $grammar = $this->grammars[$id];
        if ($grammar instanceof Closure) {
            $grammar = $grammar();
            $this->grammars[$id] = $grammar;
        }

        return $grammar;
    }

    /** The canonical id behind an id or alias (`'javascript'` → `'js'`, `'diff-javascript'` → `'diff-js'`), or null if unknown. */
    public function idOf(string $idOrAlias): ?string
    {
        $name = strtolower($idOrAlias);
        $inner = array_key_exists($name, $this->ids) ? null : $this->diffed($name);

        return $inner === null ? $this->ids[$name] ?? null : 'diff-' . $inner;
    }

    /**
     * The canonical id behind a language label as people write it, or null if unknown:
     * an id or alias as {@see idOf()} reads it, then a registered file extension. The
     * label is read by {@see label()} first, so `PHP`, `language-php`, `.php`, `mjs`,
     * `.blade.php` and `diff-javascript` all resolve.
     */
    public function resolve(string $label): ?string
    {
        $name = self::label($label);
        if ($name === '') {
            return null;
        }

        return $this->idOf($name) ?? $this->extensions[$name] ?? null;
    }

    /**
     * A language label without what surrounds the name: whitespace (newlines too), a
     * leading `language-` or `lang-` (a CSS class) and a leading `.` (a file extension),
     * in any case. So `' PHP '`, `"php\n"`, `language-php` and `.php` are all `php`.
     */
    public static function label(string $label): string
    {
        $name = strtolower(trim($label));
        $name = match (true) {
            str_starts_with($name, 'language-') => substr($name, 9),
            str_starts_with($name, 'lang-') => substr($name, 5),
            default => $name,
        };

        return str_starts_with($name, '.') ? substr($name, 1) : $name;
    }

    public function has(string $idOrAlias): bool
    {
        $name = strtolower($idOrAlias);

        return array_key_exists($name, $this->ids) || $this->diffed($name) !== null;
    }

    /**
     * `diff-php` is a diff whose lines are read as PHP, whatever its file headers say:
     * the canonical id of the language named after `diff-`, or null when $name is not
     * of that form. Such ids are derived, not registered, so {@see ids()} does not list them.
     */
    private function diffed(string $name): ?string
    {
        $inner = str_starts_with($name, 'diff-') ? $this->ids[substr($name, 5)] ?? null : null;

        return $inner === 'diff' ? null : $inner;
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
        // A whole name beats its extension: `nginx.conf` is not INI, `tsconfig.json` allows comments.
        $id = $this->filenames[ltrim($name, '.')] ?? null;
        if ($id !== null) {
            return $id;
        }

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

    /**
     * Every registered language with its aliases, file extensions and file names,
     * in registration order.
     *
     * @return array<string, array{aliases: list<string>, extensions: list<string>, filenames: list<string>}>
     */
    public function catalog(): array
    {
        $catalog = [];
        foreach (array_keys($this->grammars) as $id) {
            $catalog[(string) $id] = ['aliases' => [], 'extensions' => [], 'filenames' => []];
        }
        foreach ($this->ids as $name => $id) {
            if (! ($name !== $id && array_key_exists($id, $catalog))) {
                continue;
            }

            $catalog[$id]['aliases'][] = (string) $name;
        }
        foreach ($this->extensions as $extension => $id) {
            if (! array_key_exists($id, $catalog)) {
                continue;
            }

            $catalog[$id]['extensions'][] = (string) $extension;
        }
        foreach ($this->filenames as $filename => $id) {
            if (! array_key_exists($id, $catalog)) {
                continue;
            }

            $catalog[$id]['filenames'][] = (string) $filename;
        }

        return $catalog;
    }
}
