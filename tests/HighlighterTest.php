<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Exception\UnknownLanguageException;
use HelgeSverre\Highlighter\Grammar\Grammar;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\AnsiRenderer;
use HelgeSverre\Highlighter\Renderer\ColorDepth;
use HelgeSverre\Highlighter\Renderer\JsonRenderer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Renderer\SpanRenderer;
use HelgeSverre\Highlighter\Theme\Style;
use HelgeSverre\Highlighter\Theme\Themes;
use HelgeSverre\Highlighter\Token;
use HelgeSverre\Highlighter\TokenKind;

test('highlight() returns span HTML matching the highlighter theme', function () {
    expect(new Highlighter()->highlight('<?php echo $x + 1;', 'php'))
        ->toBe(
            '<span class="hl-annotation">&lt;?php </span><span class="hl-keyword">echo</span> <span class="hl-variable">$x</span> <span class="hl-operator">+</span> <span class="hl-number">1</span>;',
        );
});

test('the theme decides the markup: its prefix, and which kinds need a span', function () {
    $theme = Themes::classic()->withClassPrefix('c-')->withStyle(TokenKind::Punctuation, new Style('#999'));

    // classic leaves operators plain; this theme colors punctuation.
    expect(new Highlighter(theme: $theme)->highlight('$x + 1;', 'php'))
        ->toBe('<span class="c-variable">$x</span> + <span class="c-number">1</span><span class="c-punctuation">;</span>');
});

test('input is normalized: CRLF and CR become LF, trailing whitespace is trimmed', function () {
    $highlighter = new Highlighter();

    expect($highlighter->highlight("a\r\nb\rc \n\n", 'js'))
        ->toBe("a\nb\nc")
        ->and($highlighter->tokens("a\r\n", 'js'))
        ->toEqual([new Token(TokenKind::Plain, 'a')]);
});

test('an unknown language throws UnknownLanguageException from every entry point', function (Closure $call) {
    expect($call)->toThrow(UnknownLanguageException::class);
})->with([
    fn () => new Highlighter()->highlight('x', 'cobol'),
    fn () => new Highlighter()->block('x', 'cobol'),
    fn () => new Highlighter()->tokens('x', 'cobol'),
]);

test('tokens() returns the stream as Token objects', function () {
    expect(new Highlighter()->tokens('$x = 1;', 'php'))->toEqual([
        new Token(TokenKind::Variable, '$x'),
        new Token(TokenKind::Plain, ' '),
        new Token(TokenKind::Operator, '='),
        new Token(TokenKind::Plain, ' '),
        new Token(TokenKind::Number, '1'),
        new Token(TokenKind::Punctuation, ';'),
    ]);
});

test('block() wraps the output in a styled, labelled pre/code', function () {
    expect(new Highlighter()->block('$x;', 'PHP'))->toBe('<pre class="hl-block hl-scroll" data-lang="php"><code class="hl-code"><span class="hl-variable">$x</span>;</code></pre>');
});

test('block() with options renders line mode', function () {
    expect(new Highlighter()->block("a\n\nb", 'js', new RenderOptions(lineNumbers: true, highlight: [3])))
        ->toBe(
            '<pre class="hl-block hl-scroll" data-lang="js"><code class="hl-code"><span class="hl-line" data-line="1">a</span>'
            . "\n"
            . '<span class="hl-line" data-line="2"></span>'
            . "\n"
            . '<span class="hl-line hl-highlighted" data-line="3">b</span></code></pre>',
        );
});

test('block() always renders HTML, even on a terminal highlighter', function () {
    expect(Highlighter::forTerminal()->block('$x;', 'php'))
        ->toBe('<pre class="hl-block hl-scroll" data-lang="php"><code class="hl-code"><span class="hl-variable">$x</span>;</code></pre>');
});

test('css() is the theme stylesheet and styleTag() wraps it', function () {
    $highlighter = new Highlighter(theme: Themes::classic());

    expect($highlighter->css())
        ->toBe(Themes::classic()->css)
        ->toContain('--hl-block-background:#fffdf7;--hl-block-color:#000000;')
        ->and($highlighter->styleTag())
        ->toBe("<style>\n" . Themes::classic()->css . "\n</style>");
});

test('a per-call renderer overrides the default renderer', function () {
    $highlighter = new Highlighter(defaultRenderer: new JsonRenderer(0));

    expect($highlighter->highlight('1', 'json'))
        ->toBe('[{"kind":"number","text":"1"}]')
        ->and($highlighter->highlight('1', 'json', new SpanRenderer()))
        ->toBe('<span class="hl-number">1</span>');
});

test('forTerminal() renders ANSI in the given theme at the detected depth', function () {
    $saved = [getenv('NO_COLOR'), getenv('COLORTERM'), getenv('TERM'), getenv('FORCE_COLOR')];

    try {
        putenv('NO_COLOR');
        putenv('FORCE_COLOR=1'); // the test's stdout may or may not be a terminal
        putenv('COLORTERM=truecolor');
        putenv('TERM=xterm');
        // classic keywords are #0000ff.
        expect(Highlighter::forTerminal(Themes::classic())->highlight('<?php echo 1;', 'php'))->toContain("\e[38;2;0;0;255mecho\e[0m");

        putenv('NO_COLOR=1');
        expect(Highlighter::forTerminal()->highlight('<?php echo 1;', 'php'))->toBe('<?php echo 1;');
    } finally {
        foreach (['NO_COLOR', 'COLORTERM', 'TERM', 'FORCE_COLOR'] as $i => $name) {
            putenv($saved[$i] === false ? $name : "{$name}={$saved[$i]}");
        }
    }
});

test('a grammar that throws leaves a shared renderer clean for the next call', function () {
    $registry = new LanguageRegistry();
    $registry->register('boom', new class implements Grammar {
        public function tokenize(string $code, Renderer $out): void
        {
            $out->write(TokenKind::Keyword, 'secret');
            $out->write(TokenKind::Plain, "\n");

            throw new RuntimeException('boom');
        }
    });
    $renderer = new SpanRenderer(null, new RenderOptions());
    $highlighter = new Highlighter($registry, defaultRenderer: $renderer);

    expect(fn () => $highlighter->highlight('x', 'boom'))
        ->toThrow(RuntimeException::class, 'boom')
        ->and($renderer->flush())
        ->toBe('')
        ->and($highlighter->highlight('1', 'json'))
        ->toBe('<span class="hl-line"><span class="hl-number">1</span></span>');
});

test('markdown nests other grammars into the same renderer, with continuous line numbers', function () {
    $html = new Highlighter()->highlight("# T\n```json\n[1]\n```", 'markdown', new AnsiRenderer(Themes::githubDark(), ColorDepth::NoColor));

    expect($html)
        ->toBe("# T\n```json\n[1]\n```")
        ->and(new Highlighter()->block("# T\n```json\n[1]\n```", 'markdown', new RenderOptions(lineNumbers: true)))
        ->toContain('<span class="hl-line" data-line="3">[<span class="hl-number">1</span>]</span>');
});

test('forTerminal() keeps the given theme for css() and block()', function () {
    $highlighter = Highlighter::forTerminal(Themes::classic()->withClassPrefix('t-'));

    expect($highlighter->theme()->name)
        ->toBe('classic')
        ->and($highlighter->css())
        ->toContain(':where(.t-block,.t-inline){--t-block-background:#fffdf7')
        ->and($highlighter->block('1', 'json'))
        ->toBe('<pre class="t-block t-scroll" data-lang="json"><code class="t-code"><span class="t-number">1</span></code></pre>');
});

test('block() uses the theme renderer even when the default renderer is another span renderer', function () {
    $theme = Themes::classic()->withClassPrefix('c-');
    $highlighter = new Highlighter(theme: $theme, defaultRenderer: new SpanRenderer(null, new RenderOptions(lineNumbers: true)));

    expect($highlighter->block('[1]', 'json'))
        ->toBe('<pre class="c-block c-scroll" data-lang="json"><code class="c-code">[<span class="c-number">1</span>]</code></pre>')
        ->and($highlighter->highlight('1', 'json'))
        ->toBe('<span class="hl-line" data-line="1"><span class="hl-number">1</span></span>');
});

test('block() labels the block with the canonical language id, whatever alias was used', function () {
    expect(new Highlighter()->block('1', 'JavaScript'))->toStartWith('<pre class="hl-block hl-scroll" data-lang="js"><code class="hl-code">');
});

test('block() widens the gutter once line numbers pass three digits', function () {
    $code = str_repeat("x\n", 1200);
    $highlighter = new Highlighter();

    expect($highlighter->block($code, 'json', new RenderOptions(lineNumbers: true)))
        ->toStartWith('<pre class="hl-block hl-scroll" data-lang="json" style="--hl-gutter-width:4ch"><code class="hl-code">')
        ->and($highlighter->block("x\ny", 'json', new RenderOptions(lineNumbers: true, firstLine: 99_999)))
        ->toStartWith('<pre class="hl-block hl-scroll" data-lang="json" style="--hl-gutter-width:6ch"><code class="hl-code">')
        ->and($highlighter->block($code, 'json', new RenderOptions()))
        ->toStartWith('<pre class="hl-block hl-scroll" data-lang="json"><code class="hl-code">')
        ->and($highlighter->block('x', 'json', new RenderOptions(lineNumbers: true)))
        ->toStartWith('<pre class="hl-block hl-scroll" data-lang="json"><code class="hl-code">')
        ->and($highlighter->css())
        ->toContain('min-width:var(--hl-gutter-width)');
});

test('block() escapes the language name it puts in data-lang', function () {
    $registry = new LanguageRegistry();
    $registry->register('a"<b', new HelgeSverre\Highlighter\Grammar\JsonLexer());

    expect(new Highlighter($registry)->block('1', 'A"<b'))->toStartWith('<pre class="hl-block hl-scroll" data-lang="a&quot;&lt;b"><code class="hl-code">');
});

test('highlight() opens the renderer first, so runs written to it earlier are not included', function () {
    $renderer = new JsonRenderer(0);
    $renderer->write(TokenKind::Keyword, 'stale');

    expect(new Highlighter()->highlight('1', 'json', $renderer))->toBe('[{"kind":"number","text":"1"}]');
});

test('inline() highlights a fragment in an inline element named by the canonical id', function () {
    expect(new Highlighter()->inline('$a <b>', 'PHP'))
        ->toBe('<code class="hl-inline" data-lang="php"><span class="hl-variable">$a</span> <span class="hl-operator">&lt;</span>b<span class="hl-operator">&gt;</span></code>')
        ->and(new Highlighter(theme: Themes::githubDark()->withClassPrefix('x-'))->inline('1', 'javascript'))
        ->toBe('<code class="x-inline" data-lang="js"><span class="x-number">1</span></code>')
        ->and(fn () => new Highlighter()->inline('a', 'klingon'))
        ->toThrow(UnknownLanguageException::class);
});
