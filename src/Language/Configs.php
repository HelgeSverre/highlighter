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
    /**
     * The tags of tagged templates whose language is certain: lit's `html`, `svg` and
     * `css`, styled-components and emotion, graphql-tag, and the SQL builders
     * (`sql` of postgres.js, slonik and Prisma).
     */
    private const array TEMPLATE_TAGS = [
        'sql' => 'sql',
        'html' => 'html',
        'svg' => 'xml',
        'css' => 'css',
        'styled.' => 'css',
        'styled(' => 'css',
        'keyframes' => 'css',
        'createGlobalStyle' => 'css',
        'injectGlobal' => 'css',
        'gql' => 'graphql',
        'graphql' => 'graphql',
        'md' => 'markdown',
        'markdown' => 'markdown',
    ];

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
            functionDeclarators: ['function'],
            colonNames: true,
            interpolation: ['${', '}'],
            parameterNames: 'last',
            // class methods: greet(name) { … }
            braceDefinitions: true,
            arrowParameters: '=>',
            // @param {string} name
            docTags: 'jsdoc',
            // sql`SELECT …`, styled.div`color: red`, /* html */ `<p>…</p>`
            templateTags: self::TEMPLATE_TAGS,
            templateComments: true,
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
            // (a: number, b = 1, ...rest), ({ id }: Props) => …
            parameterNames: 'last',
            // class methods: load(path: string): void { … }
            braceDefinitions: true,
            arrowParameters: '=>',
            // TSDoc: @param name, @returns {Type}
            docTags: 'jsdoc',
            templateTags: self::TEMPLATE_TAGS,
            templateComments: true,
        );
    }

    public static function css(): GrammarConfig
    {
        return self::stylesheet(scss: false);
    }

    /** SCSS: the CSS tokens, plus `$variables` and line comments. */
    public static function scss(): GrammarConfig
    {
        return self::stylesheet(scss: true);
    }

    private static function stylesheet(bool $scss): GrammarConfig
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
            lineComments: $scss ? ['//'] : [],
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
            sigils: $scss ? ['$' => 'variable'] : [],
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
            parameterNames: 'last',
            // int add(int a, int b) { … }
            braceDefinitions: true,
            // 'total: ${order.total}'
            interpolation: ['${', '}'],
            interpolatedStrings: ['"', "'"],
            // 'Hello $name'
            interpolatedNames: true,
            nestedComments: true,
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
            functionDeclarators: ['def'],
            // def f(a, b: int = 1, *args, **kwargs), lambda x, y=0: …
            parameterNames: 'last',
            lambdaKeywords: ['lambda'],
            // re.compile(r"^(?P<name>\w+)$")
            regexCalls: ['re.compile', 're.match', 're.fullmatch', 're.search', 're.sub', 're.subn', 're.split', 're.findall', 're.finditer'],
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
            // func (s *Server) Handle(w http.ResponseWriter, a, b int)
            parameterNames: 'first',
            // regexp.MustCompile(`^\d+$`)
            regexCalls: ['regexp.MustCompile', 'regexp.Compile', 'regexp.MustCompilePOSIX', 'regexp.CompilePOSIX', 'regexp.Match', 'regexp.MatchString'],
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
            nestedComments: true,
            upperCaseConstants: true,
            memberKeywords: ['await'],
            attributeOpeners: ['#![', '#['],
            // std::fs::read
            pathQualifiers: true,
            functionDeclarators: ['fn'],
            colonNames: true,
            // `///` documents the next item, `//!` the enclosing one; `////` is a plain comment.
            lineDocComments: ['///', '//!'],
            // fn f(mut x: i32, (a, b): (i32, i32)), |acc, x| acc + x
            parameterNames: 'colon',
            pipeParameters: true,
            // Regex::new(r"^\d+$")
            regexCalls: ['Regex::new', 'RegexBuilder::new'],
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
                conflict duplicate do nothing only if exists function procedure returns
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
            // create function total(…) returns int
            functionDeclarators: ['function', 'procedure'],
            // PostgreSQL: as $$ select 1 $$, as $body$ … $body$, where id = $1
            dollarQuotes: true,
        );
    }

    public static function java(): GrammarConfig
    {
        return new GrammarConfig(
            keywords: self::words('
                abstract assert break case catch class const continue default do else enum
                extends final finally for goto if implements import instanceof interface native
                new package private protected public return static strictfp super switch
                synchronized this throw throws transient try volatile while var record sealed
                permits yield
            '),
            types: self::words('
                boolean byte char double float int long short void String Object Integer Long
                Double Boolean List Map Set Optional
            '),
            constants: self::words('true false null'),
            stringDelimiters: ['"', "'"],
            // text blocks
            multilineStrings: ['"""'],
            numberSuffixes: 'fFdDlL',
            capitalizedTypes: true,
            upperCaseConstants: true,
            // @Override, @Test
            decorators: true,
            parameterNames: 'last',
            // int add(int a, int b) { … }
            braceDefinitions: true,
            // @param name, @throws IOException, {@link Foo}
            docTags: 'javadoc',
            // IntelliJ's `// language=SQL` before a text block
            languageComments: true,
        );
    }

    public static function kotlin(): GrammarConfig
    {
        return new GrammarConfig(
            keywords: self::words('
                abstract actual annotation as break by catch class companion const constructor
                continue crossinline data do else enum expect external final finally for fun
                if import in infix init inline inner interface internal is lateinit noinline
                object open operator out override package private protected public reified
                return sealed super suspend tailrec this throw try typealias val var vararg
                when where while
            '),
            types: self::words('
                Int Long Short Byte Float Double Boolean Char String Unit Any Nothing List Map
                Set Array Pair
            '),
            constants: self::words('true false null'),
            stringDelimiters: ['"', "'"],
            multilineStrings: ['"""'],
            numberSuffixes: 'fFLuU',
            capitalizedTypes: true,
            upperCaseConstants: true,
            decorators: true,
            functionDeclarators: ['fun'],
            // val name: String, fun f(count: Int)
            colonNames: true,
            parameterNames: 'colon',
            // xs.map { x -> x * 2 }, { a: Int, b: Int -> a + b }
            closureParameters: '->',
            // "total: ${order.total}"
            interpolation: ['${', '}'],
            interpolatedStrings: ['"'],
            // "Hello $name"
            interpolatedNames: true,
            nestedComments: true,
            // KDoc: @param name, @throws IllegalStateException
            docTags: 'javadoc',
            // IntelliJ's `// language=SQL` before a string
            languageComments: true,
        );
    }

    public static function swift(): GrammarConfig
    {
        return new GrammarConfig(
            keywords: self::words('
                actor any as associatedtype async await break case catch class continue default
                defer deinit do else enum extension fallthrough fileprivate final for func guard
                if import in indirect init inout internal is lazy let mutating nonmutating open
                operator override private protocol public repeat required rethrows return self
                Self some static struct subscript super switch throw throws try typealias
                unowned var weak where while
            '),
            types: self::words('
                Int Double Float Bool String Character Array Dictionary Set Optional Void Any
                AnyObject Never Result
            '),
            constants: self::words('true false nil'),
            stringDelimiters: ['"'],
            multilineStrings: ['"""'],
            // "Hello \(name)"
            interpolation: ['\\(', ')'],
            interpolatedStrings: ['"'],
            nestedComments: true,
            numberSuffixes: '',
            capitalizedTypes: true,
            // @State, @objc
            decorators: true,
            functionDeclarators: ['func'],
            // let count: Int, move(to: point)
            colonNames: true,
            // func move(to point: Point): the label `to` is not the parameter
            parameterNames: 'colon',
            // xs.map { x in x * 2 }, { [weak self] (a: Int, b: Int) -> Int in a + b }
            closureParameters: 'in',
            lineComments: ['///', '//'],
            lineDocComments: ['///'],
            // - Parameter name:, - Returns:
            docTags: 'swift',
        );
    }

    public static function c(): GrammarConfig
    {
        return self::cFamily(cpp: false);
    }

    public static function cpp(): GrammarConfig
    {
        return self::cFamily(cpp: true);
    }

    private static function cFamily(bool $cpp): GrammarConfig
    {
        $keywords = '
            auto break case const continue default do else enum extern for goto if inline
            register restrict return sizeof static struct switch typedef union volatile while
        ';
        $types = '
            void char short int long float double signed unsigned bool size_t ssize_t
            ptrdiff_t int8_t int16_t int32_t int64_t uint8_t uint16_t uint32_t uint64_t
            intptr_t uintptr_t FILE
        ';
        if ($cpp) {
            $keywords .= '
                alignas alignof catch class concept consteval constexpr constinit const_cast
                co_await co_return co_yield decltype delete dynamic_cast explicit export friend
                mutable namespace new noexcept operator override private protected public
                reinterpret_cast requires static_assert static_cast template this thread_local
                throw try typeid typename using virtual final
            ';
            $types .= ' wchar_t char8_t char16_t char32_t string string_view vector map set unique_ptr shared_ptr optional';
        }

        return new GrammarConfig(
            keywords: self::words($keywords),
            types: self::words($types),
            constants: self::words('true false NULL nullptr'),
            stringDelimiters: ['"', "'"],
            numberSuffixes: 'uUlLfF',
            // Classes are capitalized by convention in C++; in C only macros stand out.
            capitalizedTypes: $cpp,
            upperCaseConstants: true,
            // struct node *next
            typeDeclarators: $cpp ? ['struct', 'enum', 'union', 'class', 'namespace'] : ['struct', 'enum', 'union'],
            // std::string
            pathQualifiers: $cpp,
            // R"sql(SELECT "a")sql"
            delimitedRawStrings: $cpp,
            // #include, #define, #ifdef
            sigils: ['#' => 'keyword'],
            // typedef struct { … } point; using size_type = …; and the _t convention
            typedefs: true,
            typeSuffixes: ['_t'],
            lineComments: ['///', '//!', '//'],
            lineDocComments: ['///', '//!'],
            // \param[in] name, @return
            docTags: 'doxygen',
            parameterNames: 'last',
            // int add(int a, int b) { … }
            braceDefinitions: true,
        );
    }

    public static function csharp(): GrammarConfig
    {
        return new GrammarConfig(
            keywords: self::words('
                abstract as async await base break case catch checked class const continue
                default delegate do else enum event explicit extern finally fixed for foreach
                get goto if implicit in init interface internal is lock nameof namespace new
                operator out override params partial private protected public readonly record
                ref required return sealed set sizeof stackalloc static struct switch this
                throw try typeof unchecked unsafe using var virtual volatile when where while
                yield
            '),
            types: self::words('
                bool byte char decimal double float int long object sbyte short string uint
                ulong ushort void dynamic nint nuint
            '),
            constants: self::words('true false null'),
            lineComments: ['///', '//'],
            stringDelimiters: ['"', "'"],
            multilineStrings: ['"""'],
            // $"Total: {total:N2}", @"C:\\temp", $@"…"
            interpolation: ['{', '}'],
            stringPrefixes: '$@',
            numberSuffixes: 'fFdDmMlLuU',
            capitalizedTypes: true,
            // Methods are capitalized too: Console.WriteLine(…) is a call, new List<int>() a type.
            capitalizedCalls: true,
            // record Invoice(string Number), class Cart
            typeDeclarators: ['class', 'struct', 'record', 'interface', 'enum', 'namespace'],
            lineDocComments: ['///'],
            // /// <param name="x">
            docTags: 'xmldoc',
            parameterNames: 'last',
            // int Add(int a, int b) { … }
            braceDefinitions: true,
        );
    }

    public static function lua(): GrammarConfig
    {
        return new GrammarConfig(
            keywords: self::words('
                and break do else elseif end for function goto if in local not or repeat
                return then until while
            '),
            constants: self::words('true false nil'),
            builtins: self::words('
                assert collectgarbage error getmetatable ipairs load next pairs pcall print
                rawequal rawget rawset require select setmetatable tonumber tostring type
                unpack xpcall
            '),
            lineComments: ['---', '--'],
            lineDocComments: ['---'],
            docTags: 'luadoc',
            blockComments: [['--[[', ']]']],
            docComment: null,
            stringDelimiters: ['"', "'"],
            longStrings: [['[[', ']]']],
            operatorChars: '+-*/%=<>~#^&|:',
            numberSuffixes: '',
            // function M.load(path, ...), function obj:method(a)
            functionDeclarators: ['function'],
            parameterNames: 'last',
        );
    }

    public static function ruby(): GrammarConfig
    {
        return new GrammarConfig(
            keywords: self::words('
                alias and begin break case class def do else elsif end ensure for if in module
                next not or redo rescue retry return super then undef unless until when while
                yield require require_relative include extend attr_accessor attr_reader
                attr_writer private protected public raise
            '),
            constants: self::words('true false nil self __FILE__ __LINE__'),
            builtins: self::words('puts print p pp format sprintf lambda proc loop catch throw'),
            lineComments: ['#'],
            blockComments: [['=begin', '=end']],
            docComment: null,
            stringDelimiters: ["'"],
            // A double-quoted string may span lines and interpolates: "total: #{order.total}"
            multilineStrings: ['"'],
            interpolation: ['#{', '}'],
            numberSuffixes: 'r',
            capitalizedTypes: true,
            upperCaseConstants: true,
            regexLiterals: true,
            // @name, @@count, $stdout, :symbol
            sigils: ['@' => 'variable', '$' => 'variable', ':' => 'constant'],
            // name: value in a hash or a call
            colonNames: true,
            functionDeclarators: ['def'],
            // <<~SQL … SQL, %w[a b], %i[a b]
            heredocs: true,
            percentLiterals: true,
            // def f(a, b = 1, *rest, key:, **opts, &block), items.each { |item| … }
            parameterNames: 'last',
            pipeParameters: true,
            // # @param name [String]
            docTags: 'yard',
        );
    }

    public static function scala(): GrammarConfig
    {
        return new GrammarConfig(
            // `end`, `open` and `as` are left out: they are ordinary names in most code.
            keywords: self::words('
                abstract case catch class def do else enum export extends extension final finally
                for forSome given if implicit import inline lazy match new object opaque override
                package private protected return sealed super then this throw trait transparent
                try type using val var while with yield derives
            '),
            types: self::words('
                Int Long Short Byte Float Double Boolean Char String Unit Any AnyRef AnyVal Nothing
                Null Option Some None List Map Set Seq Vector Array Either Left Right Try Success
                Failure Future
            '),
            constants: self::words('true false null'),
            // `'a` is a symbol (Scala 2) and `'a'` a character, the way Rust tells a lifetime from one.
            stringDelimiters: ['"'],
            // No escapes in a plain `"""…"""`, so a regex stays a string; `s"""…"""` is handled as an interpolator.
            rawStrings: ['"""'],
            lifetimes: true,
            // Only a name glued to the quote (s, f, raw, sql) interpolates; a plain "…" never does.
            interpolation: ['${', '}'],
            interpolatorPrefixes: true,
            interpolatedNames: true,
            // A backtick name is one identifier up to the closing backtick, so `type` is not a keyword.
            extraIdentifierChars: '`',
            backtickNames: true,
            blockCalls: true,
            numberSuffixes: 'fFdDlL',
            // All-caps names such as IO, UUID and ZIO are types; Scala constants are UpperCamel.
            capitalizedTypes: true,
            // @tailrec, @main
            decorators: true,
            functionDeclarators: ['def'],
            // val name: String, def f(count: Int)
            colonNames: true,
            nestedComments: true,
            // def f(x: Int)(using ctx: Ctx), xs.map((a, b) => a + b)
            parameterNames: 'colon',
            arrowParameters: '=>',
            // Scaladoc: @param name, @tparam A
            docTags: 'javadoc',
            // doobie's sql"…" and fr"…", circe's json"""…"""
            templateTags: ['sql' => 'sql', 'fr' => 'sql', 'json' => 'json'],
        );
    }

    public static function zig(): GrammarConfig
    {
        return new GrammarConfig(
            keywords: self::words('
                addrspace align allowzero and anyframe asm async await break callconv catch comptime
                const continue defer else enum errdefer error export extern fn for if inline
                linksection noalias nosuspend opaque or orelse packed pub resume return struct
                suspend switch test threadlocal try union unreachable usingnamespace var volatile while
            '),
            types: [
                ...self::words('
                    bool void noreturn type anyerror anytype anyopaque comptime_int comptime_float
                    isize usize f16 f32 f64 f80 f128 c_char c_short c_ushort c_int c_uint c_long
                    c_ulong c_longlong c_ulonglong c_longdouble
                '),
                // u21, i7: every width up to 128 is listed; wider ones are not recognized.
                ...array_map(static fn (int $bits): string => 'u' . $bits, range(0, 128)),
                ...array_map(static fn (int $bits): string => 'i' . $bits, range(0, 128)),
            ],
            constants: self::words('true false null undefined'),
            // The doc forms are listed first so the longer match wins.
            lineComments: ['///', '//!', '//'],
            blockComments: [],
            docComment: null,
            stringDelimiters: ['"', "'"],
            multilineStrings: [],
            // \\multiline strings: every line starts with `\\` and runs to its line break, with no escapes.
            longStrings: [['\\\\', "\n"]],
            capitalizedTypes: true,
            memberProperties: true,
            // @import, @intCast
            sigils: ['@' => 'function'],
            functionDeclarators: ['fn'],
            colonNames: true,
            lineDocComments: ['///', '//!'],
            colonLabels: true,
            quotedIdentifiers: '@',
            // fn add(comptime T: type, a: T) T
            parameterNames: 'colon',
        );
    }

    public static function protobuf(): GrammarConfig
    {
        return new GrammarConfig(
            keywords: self::words('
                syntax edition package import option message enum service rpc returns stream
                oneof map repeated optional required reserved extend extensions to max public weak group
            '),
            types: self::words('
                double float int32 int64 uint32 uint64 sint32 sint64 fixed32 fixed64
                sfixed32 sfixed64 bool string bytes
            '),
            constants: self::words('true false inf nan'),
            docComment: null,
            stringDelimiters: ['"', "'"],
            operatorChars: '=<>-',
            capitalizedTypes: true,
            upperCaseConstants: true,
            typeDeclarators: ['message', 'enum', 'service'],
            functionDeclarators: ['rpc'],
            hoistedTypes: true,
            bareNamesAreProperties: true,
            functionCalls: false,
        );
    }

    public static function graphql(): GrammarConfig
    {
        return new GrammarConfig(
            keywords: self::words('
                query mutation subscription fragment on type interface union enum input scalar
                schema extend directive implements repeatable
            '),
            types: self::words('Int Float String Boolean ID'),
            constants: self::words('true false null'),
            lineComments: ['#'],
            blockComments: [],
            docComment: null,
            stringDelimiters: ['"'],
            multilineStrings: ['"""'],
            operatorChars: '=!|&:',
            numberSuffixes: '',
            capitalizedTypes: true,
            // $id, @include
            sigils: ['$' => 'variable', '@' => 'annotation'],
            // name: String, user(id: $id)
            colonNames: true,
        );
    }

    public static function hcl(): GrammarConfig
    {
        return new GrammarConfig(
            keywords: self::words('
                resource data variable output locals module provider terraform backend dynamic
                content for in if else moved import check
            '),
            types: self::words('string number bool list map set object tuple any'),
            constants: self::words('true false null'),
            lineComments: ['#', '//'],
            docComment: null,
            stringDelimiters: ['"'],
            numberSuffixes: '',
            // "${var.region}-bucket"
            interpolation: ['${', '}'],
            interpolatedStrings: ['"'],
            // <<-EOT … EOT
            heredocs: true,
            // bucket = "assets"
            equalsNames: true,
        );
    }
}
