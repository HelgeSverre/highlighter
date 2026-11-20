<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Language;

use HelgeSverre\Highlighter\Grammar\GrammarConfig;

/**
 * Declarative {@see GrammarConfig}s for the languages that a keyword table
 * describes well enough. Each is pure data — the proof that "add a language"
 * usually means "add a list of words", not "write a lexer".
 *
 * (CSS selector structure is approximated; languages whose *tokens* a table can't express — php, fsharp, html/xml — get a
 * hand-written lexer instead.)
 */
final class Configs
{
    /** @return list<string> */
    private static function words(string $list): array
    {
        return preg_split('/\s+/', trim($list), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    public static function javascript(): GrammarConfig
    {
        return new GrammarConfig(
            keywords: self::words('
                break case catch class const continue debugger default delete do else
                export extends finally for function if import in instanceof new return
                super switch this throw try typeof var void while with yield let static
                get set of as async await from
            '),
            types: self::words('
                Object Array String Number Boolean Promise Symbol Map Set WeakMap WeakSet
                Date RegExp Error JSON Math Reflect Proxy BigInt console window document
            '),
            constants: self::words('true false null undefined NaN Infinity globalThis'),
            capitalizedTypes: true,
            stringDelimiters: ['"', "'"],
            multilineStrings: ['`'],
            regexLiterals: true,
        );
    }

    public static function typescript(): GrammarConfig
    {
        return self::typescriptFlavor(jsx: false);
    }

    /** JSX/TSX: the TypeScript tokens, plus JSX elements (tags, attributes, text, `{…}` expressions). */
    public static function jsx(): GrammarConfig
    {
        return self::typescriptFlavor(jsx: true);
    }

    private static function typescriptFlavor(bool $jsx): GrammarConfig
    {
        return new GrammarConfig(
            keywords: self::words('
                break case catch class const continue debugger default delete do else
                export extends finally for function if import in instanceof new return
                super switch this throw try typeof var void while with yield let static
                get set of as async await from
                interface type enum namespace module declare abstract implements
                private public protected readonly is keyof infer satisfies override
                accessor using
            '),
            types: self::words('
                string number boolean any unknown never void object bigint symbol undefined null
                Object Array String Number Boolean Promise Symbol Map Set Record Partial
                Readonly Pick Omit Exclude Extract Awaited Date RegExp Error
            '),
            constants: self::words('true false null undefined NaN Infinity globalThis'),
            capitalizedTypes: true,
            stringDelimiters: ['"', "'"],
            multilineStrings: ['`'],
            regexLiterals: true,
            jsx: $jsx,
        );
    }

    public static function css(): GrammarConfig
    {
        return new GrammarConfig(
            keywords: self::words('
                @media @import @keyframes @font-face @supports @charset @namespace
                @page @container @layer @property !important
            '),
            types: self::words('
                from to and or not only
            '),
            // common property names — hyphens kept as identifier bytes so they stay one token.
            properties: self::words('
                color background background-color background-image background-size background-position
                margin margin-top margin-right margin-bottom margin-left
                padding padding-top padding-right padding-bottom padding-left
                border border-radius border-color border-width border-style box-shadow box-sizing outline
                display position top right bottom left float clear z-index overflow overflow-x overflow-y
                width height min-width max-width min-height max-height
                font font-family font-size font-weight font-style line-height letter-spacing
                text-align text-decoration text-transform white-space word-break
                flex flex-direction flex-wrap flex-grow flex-shrink flex-basis justify-content align-items
                align-self align-content gap grid grid-template-columns grid-template-rows grid-gap
                opacity visibility cursor transition transform animation content
                list-style list-style-type vertical-align object-fit fill stroke
            '),
            constants: self::words('
                none block inline inline-block flex grid inline-flex contents
                absolute relative fixed sticky static
                solid dashed dotted double groove ridge
                bold italic normal underline uppercase lowercase capitalize
                center left right top bottom middle justify
                auto inherit initial unset revert transparent currentColor
                row column wrap nowrap hidden visible scroll
                pointer default move text grab
                red blue green white black gray silver yellow orange purple
            '),
            lineComments: [],
            blockComments: [['/*', '*/']],
            docComment: null,
            stringDelimiters: ['"', "'"],
            operatorChars: '>+~*=/%',
            punctuationChars: '(){}:;,.#&',
            extraIdentifierChars: '-@!',
            // units and percentages belong to the number: 8px, 1fr, 90deg, 50%
            numberSuffixes: 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ%',
            hexColors: true,
            rawArguments: ['url'],
            functionCalls: true,
        );
    }

    public static function dart(): GrammarConfig
    {
        return new GrammarConfig(
            keywords: self::words('
                abstract as assert async await break case catch class const continue
                covariant default deferred do dynamic else enum export extends extension
                external factory final finally for get hide if implements import in
                interface is late library mixin new on operator part required rethrow
                return set show static super switch sync this throw try typedef var void
                while with yield
            '),
            types: self::words('
                int double num bool String List Map Set Iterable Future Stream Object
                Function Symbol Type Null Never dynamic Widget BuildContext Key State
            '),
            constants: self::words('true false null'),
            // '///' must precede '//' so the longer doc-line match wins.
            lineComments: ['///', '//'],
            blockComments: [['/*', '*/']],
            docComment: ['/**', '*/'],
            stringDelimiters: ['"', "'"],
            multilineStrings: ["'''", '"""'],
            capitalizedTypes: true,
        );
    }
}
