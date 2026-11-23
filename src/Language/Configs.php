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
            decorators: true,
            colonNames: true,
            interpolation: ['${', '}'],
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
            decorators: true,
            functionDeclarators: ['function'],
            colonNames: true,
            interpolation: ['${', '}'],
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
            selectors: true,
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
            decorators: true,
            colonNames: true,
        );
    }

    public static function python(): GrammarConfig
    {
        return new GrammarConfig(
            keywords: self::words('
                and as assert async await break class continue def del elif else except
                finally for from global if import in is lambda nonlocal not or pass
                raise return try while with yield
            '),
            types: self::words('
                int float complex bool str bytes bytearray list tuple dict set frozenset
                object type range slice memoryview
            '),
            constants: self::words('True False None NotImplemented Ellipsis __name__ __file__ __doc__ self cls'),
            builtins: self::words('
                abs all any ascii bin breakpoint callable chr classmethod compile delattr dir
                divmod enumerate eval exec filter format getattr globals hasattr hash help hex
                id input isinstance issubclass iter len locals map max min next oct open ord
                pow print property repr reversed round setattr sorted staticmethod sum super
                vars zip __import__
            '),
            lineComments: ['#'],
            blockComments: [],
            docComment: null,
            stringDelimiters: ['"', "'"],
            // Triple-quoted strings (and docstrings) span lines.
            multilineStrings: ['"""', "'''"],
            numberSuffixes: 'jJ',
            capitalizedTypes: true,
            // `match` and `case` are names everywhere except at the head of their statements.
            softKeywords: ['match', 'case'],
            upperCaseConstants: true,
            decorators: true,
            keywordArguments: true,
            // f"{total:.2f}", rb'\d+'
            stringPrefixes: 'rRbBuUfF',
            interpolation: ['{', '}'],
        );
    }

    public static function go(): GrammarConfig
    {
        return new GrammarConfig(
            keywords: self::words('
                break case chan const continue default defer else fallthrough for func go goto
                if import interface map package range return select struct switch type var
            '),
            types: self::words('
                bool byte complex64 complex128 error float32 float64 int int8 int16 int32 int64
                rune string uint uint8 uint16 uint32 uint64 uintptr any comparable
            '),
            constants: self::words('true false nil iota'),
            builtins: self::words('
                append cap clear close complex copy delete imag len make max min new panic
                print println real recover
            '),
            docComment: null,
            stringDelimiters: ['"', "'"],
            // A raw string has no escapes: `C:\` ends at its backtick.
            rawStrings: ['`'],
            numberSuffixes: 'i',
            typeDeclarators: ['type'],
            hoistedTypes: true,
            // Point{X: 1, Y: 2}
            colonNames: true,
            functionDeclarators: ['func'],
        );
    }

    public static function rust(): GrammarConfig
    {
        return new GrammarConfig(
            keywords: self::words('
                as async await break const continue crate dyn else enum extern fn for if impl in
                let loop match mod move mut pub ref return self static struct super trait type
                union unsafe use where while yield macro_rules
            '),
            types: self::words('
                bool char str u8 u16 u32 u64 u128 usize i8 i16 i32 i64 i128 isize f32 f64
                Self String Vec Option Result Box Rc Arc HashMap HashSet
            '),
            constants: self::words('true false'),
            // The doc-line forms are listed first so the longer match wins.
            lineComments: ['///', '//!', '//'],
            docComment: ['/**', '*/'],
            // A string may span lines; `'` is a lifetime unless it closes as a character.
            stringDelimiters: [],
            multilineStrings: ['"'],
            lifetimes: true,
            rawStringPrefix: 'r',
            macroBang: true,
            punctuationChars: '(){}[];,.#',
            // 1u8, 2.5f64, 10usize
            numberSuffixes: 'iusizef0123456789',
            capitalizedTypes: true,
            upperCaseConstants: true,
            memberKeywords: ['await'],
            attributeOpeners: ['#![', '#['],
            functionDeclarators: ['fn'],
            colonNames: true,
        );
    }

    public static function sql(): GrammarConfig
    {
        return new GrammarConfig(
            keywords: self::words('
                add all alter analyze and any as asc begin between by cascade case check column
                commit constraint create cross database default delete desc distinct drop else
                end except exists explain foreign from full grant group having if in index
                inner insert intersect into is join key left like limit not offset on or order
                outer over partition primary references returning revoke right rollback select
                set table then to transaction trigger truncate union unique update using values
                view when where window with recursive lateral ilike replace temporary
                conflict duplicate do nothing only if exists
            '),
            types: self::words('
                bigint binary bit blob boolean bool char date datetime decimal double enum
                float int integer json jsonb numeric real serial smallint text time timestamp
                timestamptz tinyint uuid varchar varbinary
            '),
            constants: self::words('null true false unknown current_date current_time current_timestamp'),
            builtins: self::words('
                avg cast coalesce concat count dense_rank extract first_value greatest ifnull
                lag last_value lead least length lower max min now nullif rank round row_number
                substring sum trim upper abs array_agg ceil date_trunc floor json_agg
                json_build_object jsonb_agg string_agg to_char group_concat date_format
            '),
            lineComments: ['--'],
            docComment: null,
            // Quoted identifiers ("name", `name`) are highlighted like strings.
            stringDelimiters: ["'", '"', '`'],
            caseSensitive: false,
            numberSuffixes: '',
            // A table is a type where it is named, and from there on; `o.total` is a table or alias and its column.
            // `on` names the table of an index (`create index i on orders (…)`); in a join it is followed by a qualifier, a type as well.
            typeDeclarators: ['table', 'from', 'join', 'into', 'update', 'references', 'with', 'on'],
            qualifierTypes: true,
            // What no rule above claims is a column, or the name a column is given.
            bareNamesAreProperties: true,
        );
    }
}
