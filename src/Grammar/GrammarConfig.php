<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Exception\InvalidGrammarConfigException;
use HelgeSverre\Highlighter\TokenKind;
use JsonException;

/**
 * A declarative description of a language for {@see KeywordGrammar}. Adding a
 * language this way is pure data — no code, no subclass — just typed and
 * validated word lists, comment delimiters and string rules.
 *
 * Word lists are folded into a single {@see $lookup} hashmap in the constructor so
 * the scanner classifies an identifier with one O(1) lookup, never a regex pass
 * per keyword. Everything is validated here, so a malformed config fails with an
 * {@see InvalidGrammarConfigException} at construction rather than inside the scanner.
 */
final readonly class GrammarConfig
{
    private const array DEFAULTS = [
        'keywords' => [],
        'types' => [],
        'constants' => [],
        'builtins' => [],
        'properties' => [],
        'lineComments' => ['//'],
        'blockComments' => [['/*', '*/']],
        'docComment' => ['/**', '*/'],
        'stringDelimiters' => ['"', "'"],
        'multilineStrings' => [],
        'rawStrings' => [],
        'escape' => '\\',
        'operatorChars' => '+-*/%=<>!&|^~?:@',
        'punctuationChars' => '(){}[];,.',
        'extraIdentifierChars' => '',
        'numberSuffixes' => 'fFdDlLn',
        'caseSensitive' => true,
        'numbers' => true,
        'functionCalls' => true,
        'capitalizedTypes' => false,
        'regexLiterals' => false,
        'hexColors' => false,
        'rawArguments' => [],
        'jsx' => false,
        'lifetimes' => false,
        'rawStringPrefix' => '',
        'macroBang' => false,
        'softKeywords' => [],
        'upperCaseConstants' => false,
        'memberProperties' => true,
        'selectors' => false,
        'decorators' => false,
        'keywordArguments' => false,
        'typeDeclarators' => [],
        'memberKeywords' => [],
        'functionDeclarators' => [],
        'hoistedTypes' => false,
        'qualifierTypes' => false,
        'interpolation' => null,
        'stringPrefixes' => '',
        'attributeOpeners' => [],
        'bareNamesAreProperties' => false,
        'sigils' => [],
        'interpolatedStrings' => [],
        'capitalizedCalls' => false,
        'longStrings' => [],
        'equalsNames' => false,
        'pathQualifiers' => false,
        'interpolatedNames' => false,
        'heredocs' => false,
        'percentLiterals' => false,
        'typedefs' => false,
        'typeSuffixes' => [],
        'nestedComments' => false,
        'colonNames' => false,
        'interpolatorPrefixes' => false,
        'backtickNames' => false,
        'blockCalls' => false,
        'lineDocComments' => [],
        'colonLabels' => false,
        'quotedIdentifiers' => '',
        'parameterNames' => '',
        'arrowParameters' => '',
        'lambdaKeywords' => [],
        'pipeParameters' => false,
        'docTags' => '',
        'templateTags' => [],
        'templateComments' => false,
        'languageComments' => false,
        'regexCalls' => [],
        'closureParameters' => '',
        'delimitedRawStrings' => false,
        'dollarQuotes' => false,
        'braceDefinitions' => false,
    ];

    /** The shapes {@see $parameterNames} accepts. */
    private const array PARAMETER_SHAPES = ['', 'last', 'colon', 'first'];

    /**
     * word => kind, built once from the keyword/type/constant/builtin lists (a word
     * in several takes the kind of the last one, in that order), plus the property
     * names that are in none of them.
     *
     * @var array<string, TokenKind>
     */
    public array $lookup;

    /**
     * The property names. A word that is also a keyword, type, constant or builtin
     * (CSS `flex`, `left`) is a property only in name position — directly before a
     * colon — and keeps its other meaning elsewhere.
     *
     * @var array<string, true>
     */
    public array $propertyNames;

    /**
     * The soft keywords, folded like the lookup.
     *
     * @var array<string, true>
     */
    public array $softKeywordNames;

    /**
     * The last segments of the $regexCalls (`compile` of `re.compile`), as a set: a
     * called name not in it starts no regex call.
     *
     * @var array<string, true>
     */
    public array $regexMethods;

    /** The first bytes of the strings a template tag may stand before, or '' where nothing tags a string. */
    public string $templateOpeners;

    /** The dialect $docTags names, or null for none. */
    public ?DocDialect $docDialect;

    /**
     * The sigils with their kinds resolved.
     *
     * @var array<string, TokenKind>
     */
    public array $sigilKinds;

    /** The `$` and `@` among the string prefixes (C# `$"…"`, `@"…"`): unlike the letters, they are not identifier bytes. */
    public string $prefixSymbols;

    /**
     * The keywords that start a definition ({@see $functionDeclarators}, true) or a
     * lambda's parameters ({@see $lambdaKeywords}, false), for one lookup per keyword.
     *
     * @var array<string, bool>
     */
    public array $keywordRoles;

    /**
     * @param list<string>               $keywords
     * @param list<string>               $types
     * @param list<string>               $constants
     * @param list<string>               $builtins         highlighted as function names
     * @param list<string>               $properties       highlighted as property names (e.g. CSS props)
     * @param list<string>               $lineComments     e.g. ['//', '#']; list longer tokens first
     * @param list<array{string,string}> $blockComments    e.g. [['/*', '*&#47;']]
     * @param array{string,string}|null  $docComment       open/close emitted as DocComment, e.g. ['/**', '*&#47;']
     * @param list<string>               $stringDelimiters single-byte delimiters of strings that end at the line break, e.g. ['"', "'"]
     * @param list<string>               $multilineStrings delimiters of strings that may span lines, e.g. ['`'] or ['"""']
     * @param list<string>               $rawStrings       delimiters of strings that span lines and have no escapes, e.g. ['`'] (Go). A delimiter of three or more equal bytes closes at the last of a longer run: `"""a "b"""""` holds `a "b"` (Scala)
     * @param string                     $escape           the escape byte inside strings, or '' for none
     * @param string                     $numberSuffixes   bytes that may trail a number (`10n`, `1.5f`; for CSS, unit letters and `%`)
     * @param bool                       $regexLiterals    recognize `/…/flags` where a value is expected (JavaScript)
     * @param bool                       $hexColors        `#` plus 3, 4, 6 or 8 hex digits is one number (CSS colors)
     * @param list<string>               $rawArguments     functions whose unquoted argument is one string, e.g. ['url'] (CSS `url(a/*.png)`)
     * @param bool                       $jsx              recognize JSX elements where a value is expected: tags, attributes, text and `{…}` expressions
     * @param bool                       $lifetimes        `'a` is a label (Rust lifetime) unless it closes as a character literal `'a'`
     * @param bool                       $macroBang        a name directly followed by `!` and a bracket is a call (Rust `println!(…)`, `vec![…]`)
     * @param string                     $rawStringPrefix  the letter before a raw string: with 'r', `r"…"` and `r#"…"#` (any number of `#`) have no escapes
     * @param list<string>               $softKeywords     words that are keywords only when they open a block statement — first on a line that ends with `:` (Python `match`, `case`)
     * @param bool                       $upperCaseConstants with $capitalizedTypes: a name of two or more bytes without a lowercase letter is a constant (`TAX_RATE`), not a type
     * @param bool                       $memberProperties a name after a single dot that is not called is a property (`point.x`)
     * @param bool                       $selectors        CSS: `.name`, `#name`, `:name` and bare names before a rule's `{` are selectors, `--name` is a variable, and any name before a colon in a declaration is a property
     * @param bool                       $decorators       `@name` (and `@a.b`) where no value precedes it on the line is an annotation
     * @param bool                       $keywordArguments a name directly followed by a single `=`, after `(` or `,`, is an argument name (Python `key=value`)
     * @param list<string>               $memberKeywords   keywords that stay keywords after a dot (Rust `.await`); every other name there is a member
     * @param list<string>               $typeDeclarators  keywords after which the next name is a type (Go `type`, SQL `from`, `join`). Not when the keyword stands directly inside a call's parentheses (`extract(year from d)`)
     * @param bool                       $hoistedTypes     a declared type is a type wherever it appears, also above its declaration: declarations at the start of a line, and every name in a parenthesized group after a declarator, are collected before tokenizing (Go)
     * @param array{string,string}|null  $interpolation    delimiters of code inside a string, e.g. ['${', '}'] or ['{', '}'] or ['\\(', ')']: the inside is tokenized as code. Applies to $multilineStrings, or, when $stringPrefixes is set, to strings with an `f` in their prefix, or, with $interpolatorPrefixes, to strings behind a name. The opener ends with `{`, the closer is `}`; a doubled one-byte opener (`{{`) is text
     * @param string                     $stringPrefixes   letters that may stand directly before a quote and belong to the string (Python 'rRbBuUfF'): with an `r` the string has no escapes, with an `f` it is interpolated. `$` and `@` are allowed too and mean interpolated and no escapes (C# `$"…"`, `@"…"`)
     * @param list<string>               $attributeOpeners openers of a bracketed attribute that runs to its matching `]` as one annotation, longest first (Rust ['#![', '#['])
     * @param bool                       $bareNamesAreProperties a name that nothing else classifies is a property (SQL: what is left are columns)
     * @param array<string, string>      $sigils           a byte that, directly before a name, makes the two one token of the given kind: ['$' => 'variable', '@' => 'variable', ':' => 'constant'] (Ruby), ['#' => 'keyword'] (C `#include`). The byte may be doubled (`@@count`)
     * @param list<string>               $interpolatedStrings the $stringDelimiters whose strings interpolate, e.g. ['"'] (Kotlin, HCL)
     * @param bool                       $capitalizedCalls with $capitalizedTypes: a capitalized name that is called is a function unless it follows `new` (C# `Console.WriteLine(…)`)
     * @param list<array{string,string}> $longStrings      [open, close] pairs of strings that span lines and have no escapes, e.g. [['[[', ']]']] (Lua)
     * @param bool                       $equalsNames      a name directly before a single `=` is a property when it is first on its line or follows `{` or `,` (HCL `bucket = "…"`)
     * @param bool                       $pathQualifiers   a name directly before `::` is a type (C++ `std::`, Rust `fs::`)
     * @param bool                       $interpolatedNames inside an interpolating string, the first byte of the interpolation opener directly before a name makes the two a variable (Kotlin, Dart `"$name"`)
     * @param bool                       $heredocs         `<<ID`, `<<-ID`, `<<~ID` and quoted forms open a string that starts on the next line and ends at a line reading ID (Ruby, HCL). An unquoted ID without `-` or `~` must be upper case
     * @param bool                       $percentLiterals  `%w[…]`, `%i(…)`, `%q{…}`, `%r{…}` and `%(…)` are strings up to the matching delimiter (Ruby)
     * @param bool                       $typedefs         the names declared by `typedef …;` and `using name = …;` are types wherever they appear (C, C++)
     * @param list<string>               $typeSuffixes     a name that ends with one of these is a type, e.g. ['_t'] (C `size_t`, `pthread_t`)
     * @param bool                       $nestedComments   block comments nest, so a comment inside a comment does not end the outer one (Rust, Swift, Kotlin, Dart)
     * @param bool                       $qualifierTypes   a name directly before a dot is a type (SQL `o.total`: the table or its alias)
     * @param list<string>               $functionDeclarators keywords after which the next name is a function definition, even when no parenthesis follows it (`fn parse<T>(…)`, `func New[K any]()`); a receiver before a dot is passed for the member after it (`fun String.trim`, `def self.build`)
     * @param bool                       $colonNames       a lowercase name directly before a single colon is a property where a field, parameter or key can stand: after `(`, `,`, `{`, `;`, `[` or a keyword, or first on its line (`readonly x: number`, `{ x: 0 }`). Not between `case` and its colon, not before a loop (a label), and with $lifetimes not a capitalized name (a bound, `T: Display`)
     * @param list<string>               $lineDocComments  the $lineComments openers whose comments are doc comments, e.g. ['///', '//!'] (Rust, Zig). An opener that ends in a slash and is followed by another slash is a plain comment: `////` is not a doc comment
     * @param bool                       $colonLabels      with $colonNames: `name:` before `{` or before `while`, `for`, `switch` or `inline` defines a label, and the name directly after `break :` or `continue :` uses one; both are annotations (Zig `blk: { break :blk 1; }`)
     * @param string                     $quotedIdentifiers a byte that, directly before a double-quoted string closed on the same line, makes the two one identifier, a variable (Zig `@"weird name"`), or '' for none. Not a letter, digit, `_` or `"`
     * @param bool                       $interpolatorPrefixes a name directly before `"` or `"""` that nothing else classifies makes the string interpolating (Scala `s"…"`, `f"…"`, `sql"""…"""`), with escapes except after `raw`; `$$` is a dollar and `$"` a quote, and an interpolated `"""` closes at the last of a longer run of quotes. A string with no name before it never interpolates. Needs $interpolation
     * @param bool                       $backtickNames    a backticked name is one token up to the closing backtick on its line, spaces included, and is never a keyword (Scala `` `type` ``, `` `weird name` ``). Needs the backtick in $extraIdentifierChars
     * @param bool                       $blockCalls       with $functionCalls: a member name directly before `{` is a call (Scala `xs.map { x => … }`)
     * @param string                     $parameterNames   how a definition's parameter list names its parameters, so they are told from their types and defaults: 'last' (the name that ends a slot's pattern: `a`, `a = 1`, `a: T`, `T a`), 'colon' (the name before the slot's colon: `x: i32`, `to point: Point`), 'first' (the slot's first name, before its type: Go `a, b int`), or '' for none. The list is the `(` after the name a $functionDeclarators keyword introduces, or directly after the keyword (`function (a)`, Go's receiver `func (s *S) Name(`)
     * @param string                     $arrowParameters  the arrow of an arrow function, '=>' or '->', whose parameters are parameters: `a => …`, `(a, b) => …`, `(a: T): R => …`; '' for none
     * @param list<string>               $lambdaKeywords   keywords followed by parameters without brackets, up to a colon (Python `lambda a, b=1: …`)
     * @param string                     $docTags          the tag convention of the doc comments, a {@see DocDialect} value ('phpdoc', 'jsdoc', 'javadoc', 'doxygen', 'yard', 'xmldoc', 'swift', 'luadoc', 'powershell'), or '' for none: its tags are doc tags, and the types and names after them types and parameters (`@param {string} name`)
     * @param array<string, string>      $templateTags     tag => language id: a template string directly after the tag holds code in that language (JS `` sql`…` ``, `` html`…` ``; Scala `sql"""…"""` with $interpolatorPrefixes). A tag is a name, which may also stand as a member (`Prisma.sql`); `name.` is any member of the name (`styled.div`) and `name(` any call of it (`styled(Button)`). A template string is one of the $multilineStrings, or with $interpolatorPrefixes a string behind a name. Its interpolations stay code of this language. Needs the registry
     * @param bool                       $templateComments a block comment that holds only a language id or alias, directly before a template string, tags it: `` /* html *&#47; `…` ``
     * @param bool                       $languageComments a comment reading `language=ID` (IntelliJ's `// language=SQL`) makes the first string that opens after it, on its line or the next, code in that language
     * @param list<string>               $regexCalls       calls whose first argument, a string that is the first thing after the parenthesis, is a regular expression: ['re.compile', 're.match'] (Python), ['regexp.MustCompile'] (Go). Best with a raw string, whose bytes are the pattern's
     * @param bool                       $pipeParameters   `|a, b|` opens a block's or closure's parameters where a value can start: after `{`, `(`, `,`, `=`, `;`, `:`, `=>`, `do`, `move` or `return` (Ruby `do |x|`, Rust `|a, b| a + b`)
     * @param string                     $closureParameters what ends a closure's parameters at the head of its braces, on the line they start: 'in' (Swift `{ a, b in …}`, `{ [weak self] (a: Int) -> Int in …}`) or '->' (Kotlin `{ x: Int, y -> …}`), or '' for none. Not the braces of a `when` (`when (x) { a -> … }`)
     * @param bool                       $delimitedRawStrings `R"tag(…)tag"` is one string without escapes that may span lines, also behind an encoding prefix (`u8R`, `uR`, `UR`, `LR`); the tag is at most 16 bytes (C++)
     * @param bool                       $braceDefinitions with $parameterNames: a called name whose parameter list is followed by `{`, past a return type or qualifiers, is a definition without a declarator keyword: C-family functions (`int add(int a, int b) {`) and class methods (`greet(name) {`). Not for a language whose calls take a trailing block (`run(a) { … }`)
     * @param bool                       $dollarQuotes     `$$…$$` and `$tag$…$tag$` are strings that span lines and have no escapes, and `$1` is a variable, a statement's parameter (PostgreSQL)
     */
    public function __construct(
        array $keywords = self::DEFAULTS['keywords'],
        array $types = self::DEFAULTS['types'],
        array $constants = self::DEFAULTS['constants'],
        array $builtins = self::DEFAULTS['builtins'],
        array $properties = self::DEFAULTS['properties'],
        public array $lineComments = self::DEFAULTS['lineComments'],
        public array $blockComments = self::DEFAULTS['blockComments'],
        public ?array $docComment = self::DEFAULTS['docComment'],
        public array $stringDelimiters = self::DEFAULTS['stringDelimiters'],
        public array $multilineStrings = self::DEFAULTS['multilineStrings'],
        public array $rawStrings = self::DEFAULTS['rawStrings'],
        public string $escape = self::DEFAULTS['escape'],
        public string $operatorChars = self::DEFAULTS['operatorChars'],
        public string $punctuationChars = self::DEFAULTS['punctuationChars'],
        public string $extraIdentifierChars = self::DEFAULTS['extraIdentifierChars'],
        public string $numberSuffixes = self::DEFAULTS['numberSuffixes'],
        public bool $caseSensitive = self::DEFAULTS['caseSensitive'],
        public bool $numbers = self::DEFAULTS['numbers'],
        public bool $functionCalls = self::DEFAULTS['functionCalls'],
        public bool $capitalizedTypes = self::DEFAULTS['capitalizedTypes'],
        public bool $regexLiterals = self::DEFAULTS['regexLiterals'],
        public bool $hexColors = self::DEFAULTS['hexColors'],
        public array $rawArguments = self::DEFAULTS['rawArguments'],
        public bool $jsx = self::DEFAULTS['jsx'],
        public bool $lifetimes = self::DEFAULTS['lifetimes'],
        public string $rawStringPrefix = self::DEFAULTS['rawStringPrefix'],
        public bool $macroBang = self::DEFAULTS['macroBang'],
        array $softKeywords = self::DEFAULTS['softKeywords'],
        public bool $upperCaseConstants = self::DEFAULTS['upperCaseConstants'],
        public bool $memberProperties = self::DEFAULTS['memberProperties'],
        public bool $selectors = self::DEFAULTS['selectors'],
        public bool $decorators = self::DEFAULTS['decorators'],
        public bool $keywordArguments = self::DEFAULTS['keywordArguments'],
        public array $typeDeclarators = self::DEFAULTS['typeDeclarators'],
        public array $memberKeywords = self::DEFAULTS['memberKeywords'],
        public array $functionDeclarators = self::DEFAULTS['functionDeclarators'],
        public bool $hoistedTypes = self::DEFAULTS['hoistedTypes'],
        public bool $qualifierTypes = self::DEFAULTS['qualifierTypes'],
        public ?array $interpolation = self::DEFAULTS['interpolation'],
        public string $stringPrefixes = self::DEFAULTS['stringPrefixes'],
        public array $attributeOpeners = self::DEFAULTS['attributeOpeners'],
        public bool $bareNamesAreProperties = self::DEFAULTS['bareNamesAreProperties'],
        array $sigils = self::DEFAULTS['sigils'],
        public array $interpolatedStrings = self::DEFAULTS['interpolatedStrings'],
        public bool $capitalizedCalls = self::DEFAULTS['capitalizedCalls'],
        public array $longStrings = self::DEFAULTS['longStrings'],
        public bool $equalsNames = self::DEFAULTS['equalsNames'],
        public bool $pathQualifiers = self::DEFAULTS['pathQualifiers'],
        public bool $interpolatedNames = self::DEFAULTS['interpolatedNames'],
        public bool $heredocs = self::DEFAULTS['heredocs'],
        public bool $percentLiterals = self::DEFAULTS['percentLiterals'],
        public bool $typedefs = self::DEFAULTS['typedefs'],
        public array $typeSuffixes = self::DEFAULTS['typeSuffixes'],
        public bool $nestedComments = self::DEFAULTS['nestedComments'],
        public bool $colonNames = self::DEFAULTS['colonNames'],
        public bool $interpolatorPrefixes = self::DEFAULTS['interpolatorPrefixes'],
        public bool $backtickNames = self::DEFAULTS['backtickNames'],
        public bool $blockCalls = self::DEFAULTS['blockCalls'],
        public array $lineDocComments = self::DEFAULTS['lineDocComments'],
        public bool $colonLabels = self::DEFAULTS['colonLabels'],
        public string $quotedIdentifiers = self::DEFAULTS['quotedIdentifiers'],
        public string $parameterNames = self::DEFAULTS['parameterNames'],
        public string $arrowParameters = self::DEFAULTS['arrowParameters'],
        public array $lambdaKeywords = self::DEFAULTS['lambdaKeywords'],
        public bool $pipeParameters = self::DEFAULTS['pipeParameters'],
        public string $docTags = self::DEFAULTS['docTags'],
        public array $templateTags = self::DEFAULTS['templateTags'],
        public bool $templateComments = self::DEFAULTS['templateComments'],
        public bool $languageComments = self::DEFAULTS['languageComments'],
        public array $regexCalls = self::DEFAULTS['regexCalls'],
        public string $closureParameters = self::DEFAULTS['closureParameters'],
        public bool $delimitedRawStrings = self::DEFAULTS['delimitedRawStrings'],
        public bool $dollarQuotes = self::DEFAULTS['dollarQuotes'],
        public bool $braceDefinitions = self::DEFAULTS['braceDefinitions'],
    ) {
        self::assertTokens('rawArguments', $rawArguments);
        self::assertTokens('lineComments', $lineComments);
        self::assertTokens('lineDocComments', $lineDocComments);
        foreach ($lineComments as $token) {
            if (str_contains($token, "\n")) {
                throw InvalidGrammarConfigException::wrongType('lineComments', 'a list of non-empty strings without line breaks');
            }
        }
        foreach ($blockComments as $pair) {
            self::assertPair('blockComments', $pair, 'a list of [open, close] pairs of non-empty strings');
        }
        if (! array_is_list($blockComments)) {
            throw InvalidGrammarConfigException::wrongType('blockComments', 'a list of [open, close] pairs of non-empty strings');
        }
        if ($docComment !== null) {
            self::assertPair('docComment', $docComment, 'null or an [open, close] pair of non-empty strings');
        }
        if ($interpolation !== null) {
            $expected = 'null or an [open, close] pair where open ends with "{" or "(" and close is the matching "}" or ")"';
            self::assertPair('interpolation', $interpolation, $expected);
            $bracket = substr($interpolation[0], -1);
            if ($bracket !== '{' && $bracket !== '(' || $interpolation[1] !== ($bracket === '{' ? '}' : ')')) {
                throw InvalidGrammarConfigException::wrongType('interpolation', $expected);
            }
        }
        if (strspn($stringPrefixes, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz$@') !== strlen($stringPrefixes)) {
            throw InvalidGrammarConfigException::wrongType('stringPrefixes', 'a string of letters, "$" or "@"');
        }
        $this->prefixSymbols = (str_contains($stringPrefixes, '$') ? '$' : '') . (str_contains($stringPrefixes, '@') ? '@' : '');
        self::assertTokens('stringDelimiters', $stringDelimiters, singleByte: true);
        self::assertTokens('multilineStrings', $multilineStrings);
        self::assertTokens('rawStrings', $rawStrings);
        self::assertTokens('softKeywords', $softKeywords);
        self::assertTokens('typeDeclarators', $typeDeclarators);
        self::assertTokens('memberKeywords', $memberKeywords);
        self::assertTokens('functionDeclarators', $functionDeclarators);
        self::assertTokens('lambdaKeywords', $lambdaKeywords);
        if (! in_array($parameterNames, self::PARAMETER_SHAPES, true)) {
            throw InvalidGrammarConfigException::wrongType('parameterNames', "'last', 'colon', 'first' or ''");
        }
        $this->docDialect = $docTags === '' ? null : DocDialect::tryFrom($docTags);
        if ($docTags !== '' && $this->docDialect === null) {
            throw InvalidGrammarConfigException::wrongType(
                'docTags',
                implode(', ', array_map(static fn (DocDialect $d): string => "'{$d->value}'", DocDialect::cases())) . " or ''",
            );
        }
        if (! in_array($arrowParameters, ['', '=>', '->'], true)) {
            throw InvalidGrammarConfigException::wrongType('arrowParameters', "'=>', '->' or ''");
        }
        if (! in_array($closureParameters, ['', 'in', '->'], true)) {
            throw InvalidGrammarConfigException::wrongType('closureParameters', "'in', '->' or ''");
        }
        self::assertTokens('attributeOpeners', $attributeOpeners);
        self::assertTokens('typeSuffixes', $typeSuffixes);
        self::assertTokens('interpolatedStrings', $interpolatedStrings, singleByte: true);
        foreach ($longStrings as $pair) {
            self::assertPair('longStrings', $pair, 'a list of [open, close] pairs of non-empty strings');
        }
        if (! array_is_list($longStrings)) {
            throw InvalidGrammarConfigException::wrongType('longStrings', 'a list of [open, close] pairs of non-empty strings');
        }
        $sigilKinds = [];
        foreach ($sigils as $byte => $kind) {
            $resolved = is_string($kind) ? TokenKind::tryFrom($kind) : null;
            if (! is_string($byte) || strlen($byte) !== 1 || $resolved === null) {
                throw InvalidGrammarConfigException::wrongType('sigils', 'a map of a single byte to a token kind such as "variable"');
            }
            $sigilKinds[$byte] = $resolved;
        }
        $this->sigilKinds = $sigilKinds;
        $this->keywordRoles = [...array_fill_keys($lambdaKeywords, false), ...array_fill_keys($functionDeclarators, true)];
        if (strlen($escape) > 1) {
            throw InvalidGrammarConfigException::wrongType('escape', "a single byte or ''");
        }
        if ($rawStringPrefix !== '' && (strlen($rawStringPrefix) !== 1 || strspn($rawStringPrefix, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz') !== 1)) {
            throw InvalidGrammarConfigException::wrongType('rawStringPrefix', "a single letter or ''");
        }
        if (array_diff($lineDocComments, $lineComments) !== []) {
            throw InvalidGrammarConfigException::wrongType('lineDocComments', 'a list of openers that are also in lineComments');
        }
        if (
            $quotedIdentifiers !== ''
            && (strlen($quotedIdentifiers) !== 1 || strspn($quotedIdentifiers, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_"') !== 0)
        ) {
            throw InvalidGrammarConfigException::wrongType('quotedIdentifiers', "a single byte that is not a letter, digit, '_' or '\"', or ''");
        }
        if ($interpolatorPrefixes && $interpolation === null) {
            throw InvalidGrammarConfigException::wrongType('interpolatorPrefixes', 'false, or true together with an interpolation pair');
        }
        if ($colonLabels && ! $colonNames) {
            throw InvalidGrammarConfigException::wrongType('colonLabels', 'false, or true together with colonNames');
        }
        foreach ($templateTags as $tag => $language) {
            if (! is_string($tag) || preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*[.(]?$/D', $tag) !== 1 || ! is_string($language) || $language === '') {
                throw InvalidGrammarConfigException::wrongType('templateTags', 'a map of a name (optionally ending in "." or "(") to a language id');
            }
        }
        self::assertTokens('regexCalls', $regexCalls);
        $methods = [];
        foreach ($regexCalls as $call) {
            $methods[(string) preg_replace('/^.*[.:]/', '', $call)] = true;
        }
        $this->regexMethods = $methods;
        $openers = '';
        if ($templateTags !== [] || $templateComments) {
            foreach ($multilineStrings as $delimiter) {
                $openers .= $delimiter[0];
            }
            $openers .= $interpolatorPrefixes ? '"' : '';
        }
        $this->templateOpeners = $openers;
        if ($backtickNames && ! str_contains($extraIdentifierChars, '`')) {
            throw InvalidGrammarConfigException::wrongType('backtickNames', 'false, or true together with "`" in extraIdentifierChars');
        }

        $fold = fn (string $word): string => $this->caseSensitive ? $word : strtolower($word);

        $lookup = [];
        $groups = [
            'keywords' => [$keywords, TokenKind::Keyword],
            'types' => [$types, TokenKind::Type],
            'constants' => [$constants, TokenKind::Constant],
            'builtins' => [$builtins, TokenKind::Function],
        ];
        foreach ($groups as $key => [$words, $kind]) {
            self::assertTokens($key, $words);
            foreach ($words as $word) {
                $lookup[$fold($word)] = $kind;
            }
        }

        self::assertTokens('properties', $properties);
        $propertyNames = [];
        foreach ($properties as $word) {
            $propertyNames[$fold($word)] = true;
            $lookup[$fold($word)] ??= TokenKind::Property;
        }
        $this->propertyNames = $propertyNames;
        $this->softKeywordNames = array_fill_keys(array_map($fold, $softKeywords), true);
        $this->lookup = $lookup;
    }

    /**
     * Build a config from a loosely-typed array — the "drop in a language without
     * touching PHP" entry point (e.g. decoded from JSON). Unknown keys and values of
     * the wrong type are rejected.
     *
     * @param array<array-key, mixed> $spec
     * @throws InvalidGrammarConfigException
     */
    public static function fromArray(array $spec): self
    {
        $unknown = array_diff(array_keys($spec), array_keys(self::DEFAULTS));
        if ($unknown !== []) {
            throw InvalidGrammarConfigException::unknownKeys(array_values($unknown));
        }

        foreach ($spec as $key => $value) {
            $default = self::DEFAULTS[$key];
            $ok = match (true) {
                $key === 'docComment', $key === 'interpolation' => $value === null || is_array($value),
                is_array($default) => is_array($value),
                is_string($default) => is_string($value),
                default => is_bool($value),
            };
            if (! $ok) {
                throw InvalidGrammarConfigException::wrongType((string) $key, match (true) {
                    $key === 'docComment', $key === 'interpolation' => 'null or an [open, close] pair of non-empty strings',
                    is_array($default) => 'a list',
                    is_string($default) => 'a string',
                    default => 'a boolean',
                });
            }
        }

        return new self(...$spec);
    }

    /** @throws InvalidGrammarConfigException */
    public static function fromJson(string $json): self
    {
        try {
            $spec = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidGrammarConfigException('GrammarConfig JSON is malformed: ' . $e->getMessage(), previous: $e);
        }
        if (! is_array($spec) || $spec !== [] && array_is_list($spec)) {
            throw new InvalidGrammarConfigException('GrammarConfig JSON must be an object.');
        }

        return self::fromArray($spec);
    }

    /** @param array<array-key, mixed> $tokens */
    private static function assertTokens(string $key, array $tokens, bool $singleByte = false): void
    {
        $expected = $singleByte ? 'a list of single-byte strings' : 'a list of non-empty strings';
        if (! array_is_list($tokens)) {
            throw InvalidGrammarConfigException::wrongType($key, $expected);
        }
        foreach ($tokens as $token) {
            if (! is_string($token) || $token === '' || $singleByte && strlen($token) !== 1) {
                throw InvalidGrammarConfigException::wrongType($key, $expected);
            }
        }
    }

    private static function assertPair(string $key, mixed $pair, string $expected): void
    {
        if (! is_array($pair) || ! array_is_list($pair) || count($pair) !== 2 || ! is_string($pair[0]) || ! is_string($pair[1]) || $pair[0] === '' || $pair[1] === '') {
            throw InvalidGrammarConfigException::wrongType($key, $expected);
        }
    }
}
