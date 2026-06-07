<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Exception\HighlighterException;
use HelgeSverre\Highlighter\Exception\InvalidGrammarConfigException;
use HelgeSverre\Highlighter\Grammar\GrammarConfig;

test('fromArray rejects unknown keys at the boundary', function () {
    GrammarConfig::fromArray(['keywords' => ['fn'], 'keywrods' => ['typo']]);
})->throws(InvalidGrammarConfigException::class, 'keywrods');

test('fromArray rejects malformed blockComments shape', function () {
    GrammarConfig::fromArray(['blockComments' => ['/*', '*/']]); // flat, should be [['/*', '*/']]
})->throws(InvalidGrammarConfigException::class, 'blockComments');

test('fromArray rejects a malformed docComment shape', function () {
    GrammarConfig::fromArray(['docComment' => '/**']);
})->throws(InvalidGrammarConfigException::class, 'docComment');

test('config exceptions are catchable via the package marker interface', function () {
    try {
        GrammarConfig::fromArray(['nope' => 1]);
        $this->fail('expected an exception');
    } catch (HighlighterException $e) {
        expect($e)->toBeInstanceOf(InvalidGrammarConfigException::class);
    }
});

test('a valid fromArray spec still builds', function () {
    $config = GrammarConfig::fromArray([
        'keywords' => ['fn'],
        'blockComments' => [['/*', '*/']],
        'docComment' => null,
    ]);

    expect($config->lookup)->toHaveKey('fn');
});
