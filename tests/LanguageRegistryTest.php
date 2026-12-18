<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Exception\HighlighterException;
use HelgeSverre\Highlighter\Exception\UnknownLanguageException;
use HelgeSverre\Highlighter\Grammar\Grammar;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/** A grammar that emits its whole input as one run of $kind. */
function grammar_of(TokenKind $kind): Grammar
{
    return new readonly class($kind) implements Grammar {
        public function __construct(
            private TokenKind $kind,
        ) {}

        public function tokenize(string $code, Renderer $out): void
        {
            $out->write($this->kind, $code);
        }
    };
}

test('languages resolve by id, alias and file extension, case-insensitively', function () {
    $registry = new LanguageRegistry();

    expect($registry->get('JavaScript'))
        ->toBe($registry->get('js'))
        ->and($registry->get('f#'))
        ->toBe($registry->get('fsharp'))
        ->and([$registry->idOf('JavaScript'), $registry->idOf('f#'), $registry->idOf('cobol')])
        ->toBe(['js', 'fsharp', null])
        ->and($registry->has('TSX'))
        ->toBeTrue()
        ->and($registry->has('cobol'))
        ->toBeFalse()
        ->and($registry->tryGet('cobol'))
        ->toBeNull()
        ->and(array_map($registry->detect(...), ['a.phtml', 'a.mjs', 'a.cts', 'a.tsx', 'a.htm', 'a.svg', 'a.css', 'a.dart', 'a.fsi', 'a.json', 'a.sema', 'a.mkd']))
        ->toBe(['php', 'js', 'ts', 'jsx', 'html', 'xml', 'css', 'dart', 'fsharp', 'json', 'sema', 'markdown'])
        ->and(array_map($registry->detect(...), ['a.pyi', 'a.go', 'a.rs', 'a.sql', 'a.zsh', 'a.yml', 'a.twig']))
        ->toBe(['python', 'go', 'rust', 'sql', 'bash', 'yaml', 'twig'])
        // the longest registered extension wins, in any case and behind any directory
        ->and(array_map($registry->detect(...), ['view.blade.php', '/v.1/Mail.Blade.PHP', 'blade.php', 'a.blade', 'a.php.bak', '.php']))
        ->toBe(['blade', 'blade', 'php', null, null, 'php'])
        // a name can identify the language with no extension, or before an unknown one
        ->and(array_map($registry->detect(...), ['Dockerfile', 'docker/Dockerfile.dev', 'Makefile', 'GNUmakefile', '.env', '.env.local', 'Gemfile', 'go.mod', 'env.php']))
        ->toBe(['dockerfile', 'dockerfile', 'makefile', 'makefile', 'env', 'env', 'ruby', null, 'php'])
        ->and(array_map($registry->detect(...), ['a.kt', 'a.hpp', 'a.cs', 'a.tf', 'a.vue', 'a.patch', 'build.mk', 'Cargo.toml', '.editorconfig']))
        ->toBe(['kotlin', 'cpp', 'csharp', 'hcl', 'vue', 'diff', 'makefile', 'toml', 'ini'])
        ->and(array_map($registry->detect(...), [
            'App.svelte',
            'index.astro',
            'post.mdx',
            'tsconfig.jsonc',
            'a.tsv',
            'mix.exs',
            'build.zig.zon',
            'Main.hs',
            'plot.R',
            '.Rprofile',
            'run.ps1',
            'api.proto',
        ]))
        ->toBe(['svelte', 'astro', 'mdx', 'json5', 'tsv', 'elixir', 'zig', 'haskell', 'r', 'r', 'powershell', 'protobuf'])
        // a whole file name beats its extension
        ->and(array_map($registry->detect(...), [
            'nginx.conf',
            '/etc/apache2/apache2.conf',
            'httpd.conf',
            'tsconfig.json',
            '.eslintrc.json',
            '.babelrc',
            'my.conf',
            'package.json',
            '.htaccess',
        ]))
        ->toBe(['nginx', 'apache', 'apache', 'json5', 'json5', 'json5', 'ini', 'json', 'apache'])
        ->and($registry->detect('notes.FSX'))
        ->toBe('fsharp')
        ->and($registry->detect('/a/b/index.d.ts'))
        ->toBe('ts')
        ->and($registry->detect('README'))
        ->toBeNull()
        ->and($registry->detect('archive.unknownext'))
        ->toBeNull();
});

test('an unknown language throws the package exception, naming it', function () {
    expect(fn () => new LanguageRegistry()->get('cobol'))
        ->toThrow(UnknownLanguageException::class, "'cobol'")
        ->and(new UnknownLanguageException('x'))
        ->toBeInstanceOf(HighlighterException::class);
});

test('a language can be registered at runtime, with aliases and extensions', function () {
    $registry = new LanguageRegistry();
    $registry->register('Toy', grammar_of(TokenKind::Keyword), aliases: ['T'], extensions: ['.toy', 'TOY2']);
    $highlighter = new Highlighter($registry);

    expect($highlighter->highlight('hi', 'toy'))
        ->toBe('<span class="hl-keyword">hi</span>')
        ->and($highlighter->highlight('hi', 't'))
        ->toBe('<span class="hl-keyword">hi</span>')
        ->and($registry->detect('game.toy2'))
        ->toBe('toy')
        ->and($registry->detect('game.toy'))
        ->toBe('toy')
        ->and($registry->ids())
        ->toBe([...array_keys(samples()), 'toy']);
});

test('re-registering an id replaces its grammar for every alias', function () {
    $registry = new LanguageRegistry();
    $registry->register('js', grammar_of(TokenKind::Comment));
    $highlighter = new Highlighter($registry);

    expect($highlighter->highlight('x', 'javascript'))->toBe('<span class="hl-comment">x</span>')->and($registry->ids())->toHaveCount(58);
});

test('diff-<language> is a diff read in that language, for every language but diff itself', function () {
    $registry = new LanguageRegistry();

    expect($registry->tryGet('diff-php'))
        ->toBeInstanceOf(HelgeSverre\Highlighter\Grammar\DiffLexer::class)
        ->and($registry->tryGet('DIFF-JavaScript'))
        ->toBeInstanceOf(HelgeSverre\Highlighter\Grammar\DiffLexer::class)
        ->and($registry->tryGet('diff-nope'))
        ->toBeNull()
        ->and($registry->tryGet('diff-diff'))
        ->toBeNull()
        ->and($registry->tryGet('diff-patch'))
        ->toBeNull()
        ->and($registry->has('diff-php'))
        ->toBeTrue()
        ->and($registry->has('diff-nope'))
        ->toBeFalse()
        ->and($registry->idOf('diff-javascript'))
        ->toBe('diff-js')
        ->and($registry->ids())
        ->not->toContain('diff-php');
});

test('registering a name that was an alias makes it a language of its own', function () {
    $registry = new LanguageRegistry();
    $registry->register('tsx', grammar_of(TokenKind::Type));
    $highlighter = new Highlighter($registry);

    expect($registry->ids())
        ->toContain('tsx')
        ->and($highlighter->highlight('x', 'tsx'))
        ->toBe('<span class="hl-type">x</span>')
        ->and($highlighter->highlight('x', 'jsx'))
        ->toBe('x');
});

test('a grammar factory runs once, and only when the language is first used', function () {
    $calls = 0;
    $registry = new LanguageRegistry();
    $registry->register('lazy', function () use (&$calls) {
        $calls++;

        return grammar_of(TokenKind::Number);
    });

    expect($calls)
        ->toBe(0)
        ->and($registry->has('lazy'))
        ->toBeTrue()
        ->and($calls)
        ->toBe(0)
        ->and($registry->get('lazy'))
        ->toBe($registry->get('lazy'))
        ->and($calls)
        ->toBe(1);
});

test('an alias that names an existing language replaces it, with its aliases and extensions', function () {
    $registry = new LanguageRegistry();
    $registry->register('typescript', grammar_of(TokenKind::Type), aliases: ['ts']);
    $highlighter = new Highlighter($registry);

    expect($registry->ids())
        ->toContain('typescript')
        ->not
        ->toContain('ts')
        ->and($highlighter->highlight('x', 'ts'))
        ->toBe('<span class="hl-type">x</span>')
        ->and($highlighter->highlight('x', 'TypeScript'))
        ->toBe('<span class="hl-type">x</span>')
        ->and($registry->detect('a.mts'))
        ->toBe('typescript');
});

test('text is plain text: one run, under the names people write for it, and no reason to stop colouring a heredoc', function () {
    $highlighter = new Highlighter();

    expect($highlighter->highlight('if (true) "x" 1', 'text'))
        ->toBe('if (true) &quot;x&quot; 1')
        ->and($highlighter->languages()->idOf('plaintext'))
        ->toBe('text')
        ->and($highlighter->languages()->idOf('txt'))
        ->toBe('text')
        ->and($highlighter->languages()->detect('deploy.log'))
        ->toBe('text')
        ->and($highlighter->highlight("<?php \$a = <<<TEXT\nhello\nTEXT;", 'php'))
        ->toContain('<span class="hl-string">');
});

test('a language label resolves as people write it: id, alias, derived diff id, class name or file extension', function (string $label, ?string $id) {
    expect(new LanguageRegistry()->resolve($label))->toBe($id);
})->with([
    'an id' => ['php', 'php'],
    'an alias, with whitespace and capitals' => [' JavaScript ', 'js'],
    'a class name' => ['language-ts', 'ts'],
    'a short class name' => ['LANG-jsonc', 'json5'],
    'a dotted extension' => ['.mjs', 'js'],
    'a compound extension' => ['.Blade.PHP', 'blade'],
    'an extension without its dot' => ['hpp', 'cpp'],
    'a template extension' => ['phtml', 'php'],
    'a derived diff id' => ['diff-javascript', 'diff-js'],
    'an unknown name' => ['nope', null],
    'nothing' => ['', null],
    'a prefix alone' => ['language-', null],
    'a dot alone' => ['.', null],
]);

test('the catalog lists every language, in order, with its aliases, extensions and file names', function () {
    $registry = new LanguageRegistry();
    $registry->register('acme', grammar_of(TokenKind::Keyword), ['acme-lang'], ['.acm'], ['Acmefile']);
    $catalog = $registry->catalog();

    expect(array_keys($catalog))
        ->toBe($registry->ids())
        ->and($catalog['js'])
        ->toBe(['aliases' => ['javascript', 'node'], 'extensions' => ['js', 'mjs', 'cjs'], 'filenames' => []])
        ->and($catalog['blade']['extensions'])
        ->toBe(['blade.php'])
        ->and($catalog['acme'])
        ->toBe(['aliases' => ['acme-lang'], 'extensions' => ['acm'], 'filenames' => ['acmefile']]);
});
