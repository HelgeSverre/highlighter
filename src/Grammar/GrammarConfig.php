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
        'colonNames' => false,
    ];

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
     * @param list<string>               $rawStrings       delimiters of strings that span lines and have no escapes, e.g. ['`'] (Go)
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
     * @param array{string,string}|null  $interpolation    delimiters of code inside a string, e.g. ['${', '}'] or ['{', '}']: the inside is tokenized as code. Applies to $multilineStrings, or, when $stringPrefixes is set, to strings with an `f` in their prefix. The opener ends with `{`, the closer is `}`; a doubled one-byte opener (`{{`) is text
     * @param string                     $stringPrefixes   letters that may stand directly before a quote and belong to the string (Python 'rRbBuUfF'): with an `r` the string has no escapes, with an `f` it is interpolated
     * @param list<string>               $attributeOpeners openers of a bracketed attribute that runs to its matching `]` as one annotation, longest first (Rust ['#![', '#['])
     * @param bool                       $bareNamesAreProperties a name that nothing else classifies is a property (SQL: what is left are columns)
     * @param bool                       $qualifierTypes   a name directly before a dot is a type (SQL `o.total`: the table or its alias)
     * @param list<string>               $functionDeclarators keywords after which the next name is a function even when no parenthesis follows it (`fn parse<T>(…)`, `func New[K any]()`)
     * @param bool                       $colonNames       a lowercase name directly before a single colon is a property where a field, parameter or key can stand: after `(`, `,`, `{`, `;`, `[` or a keyword, or first on its line (`readonly x: number`, `{ x: 0 }`). Not between `case` and its colon, not before a loop (a label), and with $lifetimes not a capitalized name (a bound, `T: Display`)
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
        public bool $colonNames = self::DEFAULTS['colonNames'],
    ) {
        self::assertTokens('rawArguments', $rawArguments);
        self::assertTokens('lineComments', $lineComments);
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
            self::assertPair('interpolation', $interpolation, 'null or an [open, close] pair where open ends with "{" and close is "}"');
            if (! str_ends_with($interpolation[0], '{') || $interpolation[1] !== '}') {
                throw InvalidGrammarConfigException::wrongType('interpolation', 'null or an [open, close] pair where open ends with "{" and close is "}"');
            }
        }
        if (strspn($stringPrefixes, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz') !== strlen($stringPrefixes)) {
            throw InvalidGrammarConfigException::wrongType('stringPrefixes', 'a string of letters');
        }
        self::assertTokens('stringDelimiters', $stringDelimiters, singleByte: true);
        self::assertTokens('multilineStrings', $multilineStrings);
        self::assertTokens('rawStrings', $rawStrings);
        self::assertTokens('softKeywords', $softKeywords);
        self::assertTokens('typeDeclarators', $typeDeclarators);
        self::assertTokens('memberKeywords', $memberKeywords);
        self::assertTokens('functionDeclarators', $functionDeclarators);
        self::assertTokens('attributeOpeners', $attributeOpeners);
        if (strlen($escape) > 1) {
            throw InvalidGrammarConfigException::wrongType('escape', "a single byte or ''");
        }
        if ($rawStringPrefix !== '' && (strlen($rawStringPrefix) !== 1 || strspn($rawStringPrefix, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz') !== 1)) {
            throw InvalidGrammarConfigException::wrongType('rawStringPrefix', "a single letter or ''");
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
