<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Exception\UnknownLanguageException;
use HelgeSverre\Highlighter\Grammar\Grammar;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\AnsiRenderer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\Theme\Themes;
use HelgeSverre\Highlighter\TokenKind;

test('highlight() returns span HTML by default', function () {
    $out = new Highlighter()->highlight('<?php echo $x;', 'php');

    expect($out)->toContain('<span class="hl-keyword">echo</span>')->and($out)->toContain('<span class="hl-variable">$x</span>');
});

test('every built-in language highlights without error', function () {
    $hl = new Highlighter();
    foreach ($hl->languages()->ids() as $id) {
        expect($hl->highlight('x = 1', $id))->toBeString();
    }
});

test('input newlines are normalized (CRLF and CR become LF)', function () {
    $out = new Highlighter()->highlight("a\r\nb\rc", 'js');

    expect($out)->toBe("a\nb\nc");
});

test('an unknown language throws UnknownLanguageException', function () {
    (void) new Highlighter()->highlight('x', 'cobol');
})->throws(UnknownLanguageException::class);

test('tryGet returns null for an unknown language and a grammar for a known one', function () {
    $registry = new Highlighter()->languages();

    expect($registry->tryGet('cobol'))->toBeNull()->and($registry->tryGet('php'))->toBeInstanceOf(Grammar::class);
});

test('named constructors: default() and forTerminal()', function () {
    expect(Highlighter::default()->highlight('<?php $x;', 'php'))->toContain('<span class="hl-variable">');

    // forTerminal defaults the renderer to ANSI, so output carries escape codes.
    $ansi = Highlighter::forTerminal()->highlight('<?php $x;', 'php');
    expect($ansi)
        ->toContain("\e[")
        // ...and an explicit renderer still overrides the per-instance default.
        ->and(Highlighter::forTerminal()->highlight('<?php $x;', 'php', new AnsiRenderer(Themes::classic())))
        ->toContain("\e[");
});

test('tokens() returns the stream as Token objects', function () {
    $tokens = new Highlighter()->tokens('<?php $x = 1;', 'php');

    expect($tokens)
        ->toBeArray()
        ->and($tokens[0])
        ->toBeInstanceOf(HelgeSverre\Highlighter\Token::class)
        ->and(array_filter($tokens, fn ($t) => $t->kind === TokenKind::Variable && $t->text === '$x'))
        ->not->toBeEmpty();
});

test('the registry is extensible at runtime', function () {
    $registry = new LanguageRegistry();
    $registry->register(
        'toy',
        new class implements Grammar {
            public function tokenize(string $code, Renderer $out): void
            {
                $out->write(TokenKind::Keyword, $code);
            }
        },
        aliases: ['t'],
        extensions: ['toy'],
    );

    $hl = new Highlighter($registry);

    expect($hl->highlight('hello', 'toy'))
        ->toBe('<span class="hl-keyword">hello</span>')
        ->and($hl->highlight('hello', 't'))
        ->toBe('<span class="hl-keyword">hello</span>')
        ->and($registry->forFilename('game.toy'))
        ->not->toBeNull();
});

test('languages resolve by alias and by file extension', function () {
    $registry = new LanguageRegistry();

    expect($registry->has('javascript'))
        ->toBeTrue()
        ->and($registry->get('f#'))
        ->toBeInstanceOf(Grammar::class)
        ->and($registry->forFilename('notes.fsx'))
        ->not
        ->toBeNull()
        ->and($registry->forFilename('archive.unknownext'))
        ->toBeNull();
});
