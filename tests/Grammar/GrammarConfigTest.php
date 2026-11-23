<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Exception\HighlighterException;
use HelgeSverre\Highlighter\Exception\InvalidGrammarConfigException;
use HelgeSverre\Highlighter\Grammar\GrammarConfig;
use HelgeSverre\Highlighter\TokenKind;

test('fromArray rejects malformed specs with the package exception, naming the key', function (array $spec, string $key) {
    expect(fn () => GrammarConfig::fromArray($spec))
        ->toThrow(InvalidGrammarConfigException::class, $key);
})->with([
    'unknown key' => [['keywords' => ['fn'], 'keywrods' => ['typo']], 'keywrods'],
    'word list as a string' => [['keywords' => 'if else'], 'keywords'],
    'word list of non-strings' => [['types' => [1, 2]], 'types'],
    'nested word list' => [['constants' => [['x']]], 'constants'],
    'flat block comment' => [['blockComments' => ['/*', '*/']], 'blockComments'],
    'block comment as a string' => [['blockComments' => '/* */'], 'blockComments'],
    'keyed block comment pair' => [['blockComments' => [['open' => '/*', 'close' => '*/']]], 'blockComments'],
    'empty block comment closer' => [['blockComments' => [['/*', '']]], 'blockComments'],
    'doc comment as a string' => [['docComment' => '/**'], 'docComment'],
    'one-sided doc comment' => [['docComment' => ['/**']], 'docComment'],
    'empty line comment token' => [['lineComments' => ['']], 'lineComments'],
    'line comment token with a line break' => [['lineComments' => ["\n#"]], 'lineComments'],
    'keyed block comment list' => [['blockComments' => ['a' => ['/*', '*/']]], 'blockComments'],
    'non-string line comment token' => [['lineComments' => [7]], 'lineComments'],
    'multi-byte single-line delimiter' => [['stringDelimiters' => ['"string-escape:\\* | string-escape:\\*""']], 'stringDelimiters'],
    'empty multi-line delimiter' => [['multilineStrings' => ['']], 'multilineStrings'],
    'multi-byte escape' => [['escape' => '\\\\'], 'escape'],
    'escape as a number' => [['escape' => 5], 'escape'],
    'operators as a list' => [['operatorChars' => ['+']], 'operatorChars'],
    'flag as a string' => [['caseSensitive' => 'false'], 'caseSensitive'],
    'flag as a number' => [['numbers' => 0], 'numbers'],
    'raw string prefix longer than a letter' => [['rawStringPrefix' => 'br'], 'rawStringPrefix'],
    'raw string prefix that is not a letter' => [['rawStringPrefix' => '#'], 'rawStringPrefix'],
    'lifetimes as a string' => [['lifetimes' => 'yes'], 'lifetimes'],
    'empty raw string delimiter' => [['rawStrings' => ['']], 'rawStrings'],
    'empty soft keyword' => [['softKeywords' => ['']], 'softKeywords'],
    'interpolation that is not a pair' => [['interpolation' => ['${']], 'interpolation'],
    'interpolation whose opener does not end with a brace' => [['interpolation' => ['<%', '}']], 'interpolation'],
    'interpolation as a string' => [['interpolation' => '${}'], 'interpolation'],
    'interpolation whose closer does not match its opener' => [['interpolation' => ['\\(', '}']], 'interpolation'],
    'type suffixes that are not strings' => [['typeSuffixes' => [1]], 'typeSuffixes'],
    'heredocs that are not a boolean' => [['heredocs' => 'yes'], 'heredocs'],
    'string prefixes that are not letters' => [['stringPrefixes' => 'r1'], 'stringPrefixes'],
    'non-string attribute opener' => [['attributeOpeners' => [1]], 'attributeOpeners'],
    'type declarators as a string' => [['typeDeclarators' => 'type'], 'typeDeclarators'],
    'non-string member keyword' => [['memberKeywords' => [1]], 'memberKeywords'],
    'decorators as a number' => [['decorators' => 1], 'decorators'],
    'line doc comment opener that is not a line comment opener' => [['lineDocComments' => ['///']], 'lineDocComments'],
    'empty line doc comment opener' => [['lineDocComments' => ['']], 'lineDocComments'],
    'line doc comments as a string' => [['lineDocComments' => '///'], 'lineDocComments'],
    'quoted identifier byte longer than one byte' => [['quotedIdentifiers' => '@@'], 'quotedIdentifiers'],
    'quoted identifier byte that starts a name' => [['quotedIdentifiers' => 'r'], 'quotedIdentifiers'],
    'quoted identifier byte that is the quote' => [['quotedIdentifiers' => '"'], 'quotedIdentifiers'],
    'interpolator prefixes without an interpolation pair' => [['interpolatorPrefixes' => true], 'interpolatorPrefixes'],
    'backtick names where a backtick is no identifier byte' => [['backtickNames' => true], 'backtickNames'],
    'labels without colon names' => [['colonLabels' => true], 'colonLabels'],
    'block calls as a string' => [['blockCalls' => 'yes'], 'blockCalls'],
    'template tags as a list' => [['templateTags' => ['sql']], 'templateTags'],
    'template tag that is not a name' => [['templateTags' => ['a b' => 'sql']], 'templateTags'],
    'template tag with an empty language' => [['templateTags' => ['sql' => '']], 'templateTags'],
    'template tags as a string' => [['templateTags' => 'sql'], 'templateTags'],
    'template comments as a string' => [['templateComments' => 'yes'], 'templateComments'],
    'language comments as a number' => [['languageComments' => 1], 'languageComments'],
    'regex calls that are not strings' => [['regexCalls' => [1]], 'regexCalls'],
    'empty regex call' => [['regexCalls' => ['']], 'regexCalls'],
    'a parameter shape that is not one of the three' => [['parameterNames' => 'name: Type'], 'parameterNames'],
    'parameter names as a list' => [['parameterNames' => ['last']], 'parameterNames'],
    'an arrow that is neither => nor ->' => [['arrowParameters' => '~>'], 'arrowParameters'],
    'an empty lambda keyword' => [['lambdaKeywords' => ['']], 'lambdaKeywords'],
    'lambda keywords as a string' => [['lambdaKeywords' => 'lambda'], 'lambdaKeywords'],
    'pipe parameters as a string' => [['pipeParameters' => 'yes'], 'pipeParameters'],
]);

test('the language options accept what their languages need', function () {
    $config = GrammarConfig::fromArray([
        'lineComments' => ['///', '//!', '//'],
        'lineDocComments' => ['///', '//!'],
        'quotedIdentifiers' => '@',
        'interpolation' => ['${', '}'],
        'interpolatorPrefixes' => true,
        'extraIdentifierChars' => '`',
        'backtickNames' => true,
        'colonNames' => true,
        'colonLabels' => true,
        'blockCalls' => true,
    ]);

    expect($config->lineDocComments)
        ->toBe(['///', '//!'])
        ->and($config->quotedIdentifiers)
        ->toBe('@')
        ->and($config->interpolatorPrefixes && $config->backtickNames && $config->colonLabels && $config->blockCalls)
        ->toBeTrue();
});

test('the parameter options accept every shape and arrow, also from JSON', function (string $shape, string $arrow) {
    $config = GrammarConfig::fromJson(json_encode([
        'functionDeclarators' => ['def'],
        'parameterNames' => $shape,
        'arrowParameters' => $arrow,
        'lambdaKeywords' => ['lambda'],
        'pipeParameters' => true,
    ], JSON_THROW_ON_ERROR));

    expect($config->parameterNames)
        ->toBe($shape)
        ->and($config->arrowParameters)
        ->toBe($arrow)
        ->and($config->lambdaKeywords)
        ->toBe(['lambda'])
        ->and($config->pipeParameters)
        ->toBeTrue();
})->with([
    'last, fat arrow' => ['last', '=>'],
    'colon, thin arrow' => ['colon', '->'],
    'first, no arrow' => ['first', ''],
    'none' => ['', ''],
]);

test('config errors are catchable through the package marker interface', function () {
    try {
        GrammarConfig::fromArray(['nope' => 1]);
        $this->fail('expected an exception');
    } catch (HighlighterException $e) {
        expect($e->getMessage())->toBe('Unknown GrammarConfig key(s): nope.');
    }
});

test('the constructor validates too, so both entry points are covered', function () {
    new GrammarConfig(blockComments: [['/*']]);
})->throws(InvalidGrammarConfigException::class, 'blockComments');

test('fromJson names the problem: malformed JSON, or JSON that is not an object', function () {
    expect(fn () => GrammarConfig::fromJson('{nope'))
        ->toThrow(InvalidGrammarConfigException::class, 'GrammarConfig JSON is malformed')
        ->and(fn () => GrammarConfig::fromJson('[["a"]]'))
        ->toThrow(InvalidGrammarConfigException::class, 'GrammarConfig JSON must be an object.')
        ->and(GrammarConfig::fromJson('{}')->lineComments)
        ->toBe(['//'])
        ->and(GrammarConfig::fromJson('[]')->lineComments)
        ->toBe(['//']);
});

test('fromJson rejects invalid JSON and non-objects with the package exception', function (string $json) {
    expect(fn () => GrammarConfig::fromJson($json))->toThrow(InvalidGrammarConfigException::class);
})->with(['{nope', '1', '"x"', 'null', '["keywords"]', '[[]]']);

test('a property name that is also in another list keeps that list\'s kind in the lookup', function () {
    $config = new GrammarConfig(constants: ['flex'], properties: ['flex', 'color']);

    expect($config->lookup)->toBe(['flex' => TokenKind::Constant, 'color' => TokenKind::Property])->and($config->propertyNames)->toBe(['flex' => true, 'color' => true]);
});

test('word lists fold into one lookup; later lists win; case folding follows caseSensitive', function () {
    $config = GrammarConfig::fromJson('{"keywords": ["If", "x"], "types": ["x"], "builtins": ["len"], "properties": ["color"], "docComment": null, "caseSensitive": false}');

    expect($config->lookup)
        ->toBe([
            'if' => TokenKind::Keyword,
            'x' => TokenKind::Type,
            'len' => TokenKind::Function,
            'color' => TokenKind::Property,
        ])
        ->and($config->docComment)
        ->toBeNull()
        ->and($config->lineComments)
        ->toBe(['//']);
});
