<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

use function array_column;
use function array_key_exists;
use function array_map;
use function array_slice;
use function count_chars;
use function implode;
use function in_array;
use function max;
use function min;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function preg_split;
use function rtrim;
use function sort;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function str_split;
use function strcspn;
use function stripos;
use function strlen;
use function strpos;
use function strrpos;
use function strspn;
use function strtolower;
use function strtoupper;
use function substr;
use function substr_compare;
use function substr_count;

use const PHP_INT_MAX;

/**
 * The generic, config-driven scanner. One instance highlights any language a
 * {@see GrammarConfig} can describe.
 *
 * Single pass, allocation-light: `strcspn` skips runs of in-between text in one
 * call; `strspn`/`strpos`/`substr_compare` consume identifiers, numbers, operators,
 * strings and comments as whole runs; each run is streamed straight to the renderer.
 * No intermediate token objects, no per-keyword regex. Every input byte is emitted
 * exactly once.
 *
 * Given the registry, strings that say what language they hold are read as that
 * language: tagged templates, heredocs with a language for a label, regex literals,
 * and the strings the config's comments and calls mark ({@see EmbeddedCode}).
 */
final class KeywordGrammar implements Grammar
{
    private const string LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_';

    /** UTF-8 lead bytes for Latin/Greek/Cyrillic/Arabic/Hebrew/CJK letters (excluding 0xE2 punctuation/arrows). */
    private const string UTF8_LEAD = "\xc2\xc3\xc4\xc5\xc6\xc7\xc8\xc9\xca\xcb\xcc\xcd\xce\xcf\xd0\xd1\xd2\xd3\xd4\xd5\xd6\xd7\xd8\xd9\xda\xdb\xdc\xdd\xde\xdf\xe3\xe4\xe5\xe6\xe7\xe8\xe9\xea\xeb\xec\xed\xee\xef";

    private const string DIGITS = '0123456789';

    /** UTF-8 continuation bytes. */
    private const string CONTINUATION = "\x80\x81\x82\x83\x84\x85\x86\x87\x88\x89\x8a\x8b\x8c\x8d\x8e\x8f\x90\x91\x92\x93\x94\x95\x96\x97\x98\x99\x9a\x9b\x9c\x9d\x9e\x9f\xa0\xa1\xa2\xa3\xa4\xa5\xa6\xa7\xa8\xa9\xaa\xab\xac\xad\xae\xaf\xb0\xb1\xb2\xb3\xb4\xb5\xb6\xb7\xb8\xb9\xba\xbb\xbc\xbd\xbe\xbf";

    /** A `/` after one of these bytes (or a keyword, or nothing) starts a regex literal, not a division. */
    private const string REGEX_PRECEDERS = '(,=:[!&|?{;+-*~^';

    /** Keywords that are followed by a value, so a slash after one starts a regex (`return /re/`). */
    private const array REGEX_KEYWORDS = ['return', 'typeof', 'instanceof', 'new', 'delete', 'void', 'throw', 'case', 'do', 'else', 'yield', 'await'];

    /** Code nested deeper than this (JSX in expressions in JSX, interpolations in strings in interpolations) is left as text. */
    private const int MAX_JSX_DEPTH = 40;

    /** Keywords after which a parenthesis holds a value, so it may be an arrow function's parameters: `return (a) => a`. */
    private const array ARROW_KEYWORDS = ['return' => true, 'async' => true, 'await' => true, 'yield' => true, 'default' => true];

    /** Keywords after which `|` opens a block's or closure's parameters: Ruby `do |x|`, Rust `move |x|`. */
    private const array PIPE_KEYWORDS = ['do' => true, 'move' => true, 'return' => true];

    /** Keywords whose braces hold branches, not a closure: Kotlin `when (x) { a -> … }`. */
    private const array BRANCH_KEYWORDS = ['when' => true];

    /** Keywords whose `:name` operand is a label. */
    private const array LABEL_JUMPS = ['break', 'continue'];

    /** What a label may stand in front of, besides a block. */
    private const array LABEL_TARGETS = ['while', 'for', 'switch', 'inline'];

    private int $jsxDepth = 0;

    /** A heredoc opener: group 1 the `-` or `~`, group 2 the quote, group 3 the identifier. */
    private const string HEREDOC = '/<<([~-]?)(["\'`]?)([A-Za-z_][A-Za-z0-9_]*)\2/';

    /** The closing delimiter of a percent literal, by its opening one. */
    private const array PERCENT_CLOSERS = ['(' => ')', '[' => ']', '{' => '}', '<' => '>', '|' => '|', '!' => '!', '/' => '/'];

    /** The prefixes of a raw string with a delimiter of its own: plain, and with an encoding (C++). */
    private const array RAW_STRING_PREFIXES = ['R', 'u8R', 'uR', 'UR', 'LR'];

    /** Words a `$$` stands after as MySQL's statement delimiter, not as a PostgreSQL quote. */
    private const array STATEMENT_DELIMITER_WORDS = ['delimiter', 'end'];

    /** The longest delimiter such a raw string may have. */
    private const int MAX_RAW_DELIMITER = 16;

    /** Longest operator run emitted as one token; bounds the work per token on pathological input. */
    private const int MAX_OPERATOR_RUN = 32;

    /** Every byte an identifier may contain. */
    private readonly string $identChars;

    /** Bytes that may begin an identifier. */
    private readonly string $identStart;

    /**
     * Every byte that may begin a token, as [for ASCII input, for any input]; `strcspn`
     * skips everything else as plain text. It compares each byte with every byte of its
     * set, so input without a byte above 0x7f skips the UTF-8 lead bytes.
     *
     * @var array{string, string}
     */
    private readonly array $stopChars;

    /** Bytes that may begin a comment, string or regex — checked before the cheap branches. */
    private readonly string $special;

    /** Bytes that can only begin a word: identifier starts that open no comment, string, number or raw string. */
    private readonly string $wordOnly;

    /** Punctuation bytes that can begin nothing else: one byte, one token. */
    private readonly string $punctuationOnly;

    /** Finds a type declarator at the start of a line (group 1: the `(` of a group, group 2: the declared name), or '' where types are not hoisted. */
    private readonly string $declarationPattern;

    /** Splits a string at its escape sequences, or '' where strings have none. */
    private readonly string $escapePattern;

    /** @var list<string> comment openers, to cut an operator run short (`=// note`) */
    private readonly array $commentOpeners;

    public function __construct(
        private readonly GrammarConfig $config,
        private readonly ?LanguageRegistry $languages = null,
    ) {
        $this->identChars = self::LETTERS . self::DIGITS . $config->extraIdentifierChars . self::UTF8_LEAD . self::CONTINUATION;
        $this->identStart = self::LETTERS . self::UTF8_LEAD . $config->extraIdentifierChars;

        $openers = $config->lineComments;
        foreach ($config->blockComments as [$open]) {
            $openers[] = $open;
        }
        if ($config->docComment !== null) {
            $openers[] = $config->docComment[0];
        }
        $this->commentOpeners = $openers;

        $special =
            ($config->regexLiterals ? '/' : '')
            . ($config->lifetimes ? "'" : '')
            . ($config->heredocs ? '<' : '')
            . ($config->percentLiterals ? '%' : '')
            . ($config->dollarQuotes ? '$' : '')
            . $config->quotedIdentifiers;
        foreach ([
            ...$openers,
            ...$config->stringDelimiters,
            ...$config->multilineStrings,
            ...$config->rawStrings,
            ...$config->attributeOpeners,
            ...array_column($config->longStrings, 0),
        ] as $token) {
            $special .= $token[0];
        }
        $this->special = $special;

        // `\n`, `\x41`, `\u00e9`, `\u{1F600}`, `\101`, or the escape byte and one character.
        $this->escapePattern = $config->escape === ''
            ? ''
            : '/(' . preg_quote($config->escape, '/') . '(?:u\{[0-9a-fA-F]{1,6}\}|u[0-9a-fA-F]{4}|x[0-9a-fA-F]{1,2}|[0-7]{1,3}|[^\n\x80-\xFF]|[\xC0-\xFF][\x80-\xBF]*))/';

        $this->declarationPattern = $config->hoistedTypes && $config->typeDeclarators !== []
            ? '~^[ \t]*(?:'
            . implode('|', array_map(static fn (string $word): string => preg_quote($word, '~'), $config->typeDeclarators))
            . ')(?:[ \t]*(\()|[ \t]+([A-Za-z_][A-Za-z0-9_]*))~m'
            : '';

        // The two commonest token starts skip every other test in the loop. A byte is left out of
        // these sets when anything else could claim it: `.5`, `#fed`, `-8px`, `r"…"`, `<Tag`, `@name`.
        $sigils = implode('', array_keys($config->sigilKinds));
        $claimed = $special . $config->operatorChars . $config->rawStringPrefix . $sigils . $config->prefixSymbols . '.#-<@';
        $wordOnly = '';
        foreach (str_split($this->identStart) as $byte) {
            $wordOnly .= str_contains($claimed, $byte) ? '' : $byte;
        }
        $this->wordOnly = $wordOnly;
        $punctuationOnly = '';
        foreach (str_split($config->punctuationChars) as $byte) {
            $punctuationOnly .= str_contains($claimed . $this->identChars, $byte) ? '' : $byte;
        }
        $this->punctuationOnly = $punctuationOnly;

        // Unique bytes only; order is irrelevant to strcspn. Continuation bytes never start a token.
        $ascii = self::LETTERS . self::DIGITS . $config->extraIdentifierChars . $config->operatorChars . $config->punctuationChars . $special . $sigils . $config->prefixSymbols;
        $this->stopChars = [count_chars($ascii, 3), count_chars($ascii . self::UTF8_LEAD, 3)];
    }

    public function tokenize(string $code, Renderer $out): void
    {
        $cfg = $this->config;
        $ident = $this->identChars;
        // `strspn` and `strcspn` compare each byte with every byte of their set, so names
        // are read with the ASCII bytes and reach for UTF-8 letters only when they meet one.
        $asciiIdent = self::LETTERS . self::DIGITS . $cfg->extraIdentifierChars;
        $identStart = $this->identStart;
        $special = $this->special;
        $stop = $this->stopChars[preg_match('/[\x80-\xff]/', $code)];
        $operators = $cfg->operatorChars;
        $len = strlen($code);
        $pos = 0;

        // Where the most recent value-taking keyword ended: `return /re/` is a regex, `x /re/` is not.
        $keywordEnd = -1;
        // A failed regex attempt found no closing slash before this offset; don't rescan.
        $noRegexBefore = 0;
        // A failed attribute attempt found no closing bracket before this offset; don't rescan.
        $noAttributeBefore = 0;
        // Names declared as types throughout the input (Go `type`), and where the next declared name is expected.
        $hoisted = $cfg->hoistedTypes;
        $declared = $hoisted ? $this->declaredTypes($code) : [];
        // C: the names `typedef` declares, and the suffixes that mark a type (`_t`).
        $typedefs = $cfg->typedefs ? $this->typedefNames($code) : [];
        $typeSuffixes = $cfg->typeSuffixes;
        $prefixSymbols = $cfg->prefixSymbols;
        $declareAt = -1;
        $declares = $cfg->typeDeclarators !== [];
        $fold = ! $cfg->caseSensitive;
        // Where the previous word began: a declarator directly inside a call's parentheses declares nothing.
        $lastWordAt = 0;
        // SQL: where the alias of the table just named may stand (`orders o`, `orders as o`).
        $aliases = $declares && ! $hoisted && $cfg->qualifierTypes;
        $aliasAt = -1;
        // Between `case` and its colon, or the end of its line, no name is a field: `case a, b:`.
        $caseUntil = -1;
        // The end of the line the last `case` stood on.
        $lineEnd = -1;
        // A heredoc opener found no line break at or after this offset; don't search again.
        $noLineBreakFrom = $len + 1;
        // The line breaks the last language comment looked for ({@see lineBreak()}).
        $lineBreaks = [];
        $sigilKinds = $cfg->sigilKinds;
        // Where a declared function's name is expected, and where the last keyword other than `case` ended.
        $functionAt = -1;
        $modifierEnd = -1;
        $tracksKeywords = $cfg->typeDeclarators !== [] || $cfg->colonNames;
        $keywordRoles = $cfg->keywordRoles;
        // Read once: these are tested for every token.
        $numbers = $cfg->numbers;
        $rawPrefix = $cfg->rawStringPrefix;
        $regexLiterals = $cfg->regexLiterals;
        $rawArguments = $cfg->rawArguments !== [];
        $decorators = $cfg->decorators;
        $jsx = $cfg->jsx;
        $hexColors = $cfg->hexColors;
        $punctuation = $cfg->punctuationChars;
        $minusStartsNumber = $numbers && str_contains($identStart, '-');
        $wordOnly = $this->wordOnly;
        $prefixes = $cfg->stringPrefixes;
        $interpolatorPrefixes = $cfg->interpolatorPrefixes;
        $backtickNames = $cfg->backtickNames;
        $delimitedRaw = $cfg->delimitedRawStrings;
        $wordHooks = $prefixes !== '' || $backtickNames || $delimitedRaw;
        $regexMethods = $cfg->regexMethods;
        $regexCalls = $regexMethods !== [] && $this->languages !== null;
        // The string a comment or a call marks as code: [grammar, from, until], the offsets where it may open.
        $tag = null;
        $afterWord = $rawArguments || $interpolatorPrefixes;
        $colonLabels = $cfg->colonLabels;
        $punctuationOnly = $this->punctuationOnly;
        // Parameter lists are read ahead when they open ({@see ParameterScan}); what remains is
        // a sorted queue of where parameters start, and its head, which one test per name checks.
        // $listAt is where a definition's `(` is expected, $receiverAt where one comes before
        // the name (`func (s *S) Name(`). An arrow function's parameters come before the next
        // arrow, with no `;` between but in a type's braces (`({ a }: { a: T; }) =>`), so a
        // parenthesis is read only then.
        $arrow = $cfg->arrowParameters;
        $arrows = $arrow !== '';
        $arrowParen = $arrows ? '(' : '';
        // An arrow function's list starts with a name, a pattern, a spread or its end.
        $listStarts = $arrows ? $identStart . '{[).' : '';
        $nextArrow = $arrows ? -1 : PHP_INT_MAX;
        $nextSemicolon = -1;
        $pipes = $cfg->pipeParameters;
        // A closure's parameters stand at the head of its braces: `{ a, b in`, `{ x: Int ->`.
        $closureEnd = $cfg->closureParameters;
        $closureBrace = $closureEnd !== '' ? '{' : '';
        $listAt = -1;
        $receiverAt = -1;
        $reader = null;
        $parameters = [];
        $parameterIndex = 0;
        $parameterAt = PHP_INT_MAX;
        $maxOpener = 0;
        foreach ($this->commentOpeners as $opener) {
            $maxOpener = max($maxOpener, strlen($opener));
        }

        while ($pos < $len) {
            // Skip the boring stretch up to the next byte that could start a token.
            $plain = strcspn($code, $stop, $pos);
            if ($plain !== 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $plain));
                $pos += $plain;
                if ($pos >= $len) {
                    break;
                }
            }

            $char = $code[$pos];
            $numberAt = $pos;

            if (! str_contains($wordOnly, $char)) {
                if (str_contains($punctuationOnly, $char)) {
                    if ($char === $closureBrace) {
                        $reader ??= $this->parameterScan();
                        $head = $this->closureHead($code, $pos, $reader);
                        $found = $head < 0 ? null : $reader->read($code, $head, 'C', 'last', $closureEnd);
                        if ($found !== null && $found !== []) {
                            $parameterAt = self::enqueue($parameters, $parameterIndex, $found);
                        }
                    } elseif ($pos === $listAt || $char === $arrowParen) {
                        $reader ??= $this->parameterScan();
                        $found = null;
                        if ($pos === $listAt) {
                            $found = $reader->read($code, $pos, '(', $cfg->parameterNames);
                            if ($found !== null && ($pos === $receiverAt || ($code[$reader->closedAt + 1] ?? '') === '(')) {
                                $this->afterList($code, $reader->closedAt, $pos === $receiverAt, $functionAt, $listAt);
                            }
                        } elseif ($pos === 0 || ! str_contains($ident, $code[$pos - 1])) {
                            if ($nextArrow < $pos) {
                                $nextArrow = self::offsetOf($code, $arrow, $pos);
                            }
                            if ($nextSemicolon < $pos) {
                                $nextSemicolon = self::offsetOf($code, ';', $pos);
                            }
                            // A list starts with a name, a pattern, a spread or its end: not `(<div>`, `("a")`, `(-1)`, `((`.
                            if (
                                ($nextArrow < $nextSemicolon || self::braceBefore($code, $pos, $nextSemicolon, $nextArrow))
                                && str_contains($listStarts, $code[$pos + 1 + strspn($code, " \t\n", $pos + 1)] ?? ' ')
                                && ($this->valueMayStart($code, $pos, $lastWordAt, self::ARROW_KEYWORDS) || $this->genericArrow($code, $pos))
                            ) {
                                $found = $reader->read($code, $pos, '(', 'last', $arrow);
                            }
                        }
                        if ($found !== null && $found !== []) {
                            $parameterAt = self::enqueue($parameters, $parameterIndex, $found);
                        }
                    }
                    $out->write(TokenKind::Punctuation, $char);
                    $pos++;
                    continue;
                }

                if ($special !== '' && str_contains($special, $char)) {
                    $end = $this->consumeSpecial($code, $pos, $len, $keywordEnd, $noRegexBefore, $noAttributeBefore, $noLineBreakFrom, $out, $tag, $lineBreaks);
                    if ($end !== $pos) {
                        $pos = $end;
                        continue;
                    }
                }

                // `$"…"`, `@"…"`, `$@"…"`: prefix symbols directly before a quote belong to the string.
                if ($prefixSymbols !== '' && str_contains($prefixSymbols, $char)) {
                    $run = strspn($code, $prefixSymbols, $pos, 2);
                    if (($code[$pos + $run] ?? '') === '"') {
                        $pos = $this->consumePrefixed($code, $pos, $len, substr($code, $pos, $run), $out, $tag === null ? null : self::tagged($tag, $pos));
                        continue;
                    }
                }

                // A leading minus on a number, where '-' is otherwise an identifier byte (CSS `-8px`).
                if ($minusStartsNumber && $char === '-') {
                    $next = $code[$pos + 1] ?? '';
                    if ($next >= '0' && $next <= '9' || $next === '.') {
                        $numberAt = $pos + 1;
                    }
                }

                // A raw string: the prefix letter, any number of `#`, a quote — `r"…"`, `r#"…"#`.
                if ($char === $rawPrefix && ($pos === 0 || strspn($code, $ident, $pos - 1, 1) === 0)) {
                    $hashes = strspn($code, '#', $pos + 1);
                    if (($code[$pos + 1 + $hashes] ?? '') === '"') {
                        $close = '"' . str_repeat('#', $hashes);
                        $grammar = $tag === null ? null : self::tagged($tag, $pos);
                        $pos = $grammar === null
                            ? $this->consumeDelimited($code, $pos, $len, $hashes + 2, $close, '', TokenKind::String, $out)
                            : $this->embedQuoted($grammar, $code, $pos, $len, $hashes + 2, $close, '', false, false, $out);
                        continue;
                    }
                }
            }

            // Identifiers / keywords.
            if ($numberAt === $pos && str_contains($identStart, $char)) {
                // One test for the rare word starts, so the common word pays for none of them.
                if ($wordHooks) {
                    // `` `type` ``, `` `weird name` ``: up to the closing backtick on this line; unclosed, the usual word.
                    // Never a run of identifier bytes first: the backtick is one, and a run of backticks would be read to its end each time.
                    if ($backtickNames && $char === '`') {
                        $inside = strcspn($code, "`\n", $pos + 1);
                        $wordLen = ($code[$pos + 1 + $inside] ?? '') === '`' ? $inside + 2 : strspn($code, $ident, $pos);
                    } else {
                        $wordLen = strspn($code, $asciiIdent, $pos);
                        $wordLen = ($code[$pos + $wordLen] ?? '') < "\x80" ? $wordLen : self::nameEnd($code, $pos + $wordLen, $asciiIdent) - $pos;
                    }
                    $word = substr($code, $pos, $wordLen);
                    // `f"…"`, `rb'…'`: letters directly before a quote belong to the string (with no prefixes, strspn is 0).
                    if ($wordLen < 4 && strspn($word, $prefixes) === $wordLen && str_contains('"\'', $code[$pos + $wordLen] ?? ' ')) {
                        $pos = $this->consumePrefixed($code, $pos, $len, $word, $out, $tag === null ? null : self::tagged($tag, $pos));
                        continue;
                    }
                    // `R"tag(…)tag"`, `u8R"(…)"`: a raw string closed by its own delimiter.
                    if ($delimitedRaw && ($code[$pos + $wordLen] ?? '') === '"' && in_array($word, self::RAW_STRING_PREFIXES, true)) {
                        $end = self::delimitedRawEnd($code, $pos + $wordLen + 1, $len);
                        if ($end > 0) {
                            $out->write(TokenKind::String, substr($code, $pos, $end - $pos));
                            $pos = $end;
                            continue;
                        }
                    }
                } else {
                    $wordLen = strspn($code, $asciiIdent, $pos);
                    $wordLen = ($code[$pos + $wordLen] ?? '') < "\x80" ? $wordLen : self::nameEnd($code, $pos + $wordLen, $asciiIdent) - $pos;
                    $word = substr($code, $pos, $wordLen);
                }
                // `map.get(k)`, `node->next`: a name directly after a single dot or an arrow is a member (`...rest` is not).
                $previous = $pos > 0 ? $code[$pos - 1] : '';
                $isMember = $previous === '.' && ($code[$pos - 2] ?? '') !== '.' || $previous === '>' && ($code[$pos - 2] ?? '') === '-';
                if ($declares) {
                    $key = $fold ? strtolower($word) : $word;
                    // The declared name, unless a listed word stands there (`join lateral (…)`).
                    $isDeclared = ($pos === $declareAt || $pos === $aliasAt) && ! array_key_exists($key, $cfg->lookup);
                    if ($hoisted) {
                        if ($isDeclared) {
                            $declared[$key] = true;
                        }
                        $isDeclared = ! $isMember && array_key_exists($key, $declared);
                    }
                } else {
                    $isDeclared = false;
                }
                if ($pos === $functionAt) {
                    $kind = $this->definition($code, $pos, $pos + $wordLen, $isMember, $functionAt, $listAt);
                } else {
                    $kind = match (true) {
                        $isDeclared,
                        ! $isMember && ($typedefs !== [] && array_key_exists($word, $typedefs) || $typeSuffixes !== [] && self::endsWithAny($word, $typeSuffixes)),
                            => TokenKind::Type,
                        default => $this->classify($word, $code, $pos, $pos + $wordLen, $isMember, $pos === $modifierEnd, $pos < $caseUntil),
                    };
                    // Class methods (`greet(name) {}`, `load(path: string) {}`) and C-family
                    // definitions (`int add(int a, int b) {}`) have no keyword declarator.
                    if ($kind === TokenKind::Function && ! $isMember && $cfg->braceDefinitions && $cfg->parameterNames !== '') {
                        $found = $this->braceDefinition($code, $pos + $wordLen, $reader);
                        if ($found !== null) {
                            $kind = TokenKind::FunctionDefinition;
                            $parameterAt = $found !== [] ? self::enqueue($parameters, $parameterIndex, $found) : $parameterAt;
                        }
                    }
                }
                if ($pos === $functionAt && $listAt < 0 && $cfg->functionDeclarators === ['def'] && ($cfg->lookup['end'] ?? null) === TokenKind::Keyword) {
                    $found = $this->bareRubyParameters($code, $pos + $wordLen);
                    if ($found !== []) {
                        $parameterAt = self::enqueue($parameters, $parameterIndex, $found);
                    }
                }
                if ($pos >= $parameterAt) {
                    if ($pos === $parameterAt) {
                        $kind = TokenKind::Parameter;
                    }
                    // The queue's head moves past this name; a name inside a skipped string moves it too.
                    do {
                        $parameterAt = $parameters[++$parameterIndex] ?? PHP_INT_MAX;
                    } while ($parameterAt <= $pos);
                }
                // `x => …`: the name ends where the next arrow starts, or one space before it.
                // One test for most names: the next arrow is known to start further on.
                if (($nextArrow - $wordLen) <= ($pos + 1)) {
                    $after = $pos + $wordLen;
                    if ($nextArrow < $after) {
                        $nextArrow = self::offsetOf($code, $arrow, $after);
                    }
                    if (
                        ($nextArrow - $after) <= 1
                        && ($nextArrow === $after || $code[$after] === ' ')
                        && ! $isMember
                        && ($kind === TokenKind::Plain || $kind === TokenKind::Property)
                        && $this->arrowParameter($code, $pos, $after, $lastWordAt)
                    ) {
                        $kind = TokenKind::Parameter;
                    }
                }
                $out->write($kind, $word);
                $wordAt = $pos;
                $pos += $wordLen;
                if ($aliases) {
                    // An alias follows the table itself, or the `as` after it.
                    $aliasAt =
                        $isDeclared && $wordAt === $declareAt || $wordAt === $aliasAt && strtolower($word) === 'as'
                            ? $pos + strspn($code, " \t", $pos)
                            : -1;
                }
                if ($kind === TokenKind::Keyword) {
                    if ($tracksKeywords) {
                        $next = $pos + strspn($code, " \t", $pos);
                        $declarator = $declares && in_array($fold ? strtolower($word) : $word, $cfg->typeDeclarators, true);
                        if ($declarator && $lastWordAt > 0) {
                            $before = $this->previousSignificant($code, $lastWordAt);
                            $declarator = $before < 0 || $code[$before] !== '(';
                        }
                        $declareAt = $declarator ? $next : -1;
                        $modifierEnd = $word === 'case' ? -1 : $next;
                        if ($word === 'case') {
                            // The list ends at its colon, or with the line (`case north, south` in an enum).
                            // The line end is found once per line, so `case case case …` stays linear.
                            if ($pos > $lineEnd) {
                                $lineEnd = $pos + strcspn($code, "\n", $pos);
                            }
                            $caseUntil = $lineEnd;
                        }
                    }
                    if ($regexLiterals && in_array($word, self::REGEX_KEYWORDS, true)) {
                        $keywordEnd = $pos;
                    }
                    // A stale position matches no later word, so only a declarator sets it.
                    $role = $keywordRoles === [] ? null : $keywordRoles[$fold ? strtolower($word) : $word] ?? null;
                    if ($role === true) {
                        $functionAt = $this->definitionName($code, $pos + strspn($code, " \t", $pos));
                        if ($cfg->parameterNames !== '' && ($code[$functionAt] ?? '') === '(') {
                            // `function (a) {…}`, `func (s *Server) Handle(…)`: the list comes first.
                            $listAt = $functionAt;
                            $receiverAt = $functionAt;
                        }
                    }
                    // `lambda a, b=1: …`: the parameters run to the colon.
                    if ($role === false) {
                        $reader ??= $this->parameterScan();
                        $found = $reader->read($code, $pos, 'L', 'last');
                        if ($found !== null && $found !== []) {
                            $parameterAt = self::enqueue($parameters, $parameterIndex, $found);
                        }
                    }
                }
                $lastWordAt = $wordAt;
                // `re.compile(r"…")`: the argument is a pattern.
                if ($regexCalls && $kind === TokenKind::Function && array_key_exists($word, $regexMethods) && ($code[$pos] ?? '') === '(') {
                    $tag = $this->regexCall($code, $pos) ?? $tag;
                }
                if ($afterWord) {
                    // `s"…"`, `sql"""…"""`: a plain name glued to a quote interpolates; `raw` has no escapes; a tag makes it code.
                    if ($interpolatorPrefixes && $kind === TokenKind::Plain && ($code[$pos] ?? '') === '"') {
                        $close = substr_compare($code, '"""', $pos, 3) === 0 ? '"""' : '"';
                        $single = $close === '"';
                        $grammar = $this->tagGrammar($cfg->templateTags[$word] ?? null);
                        $pos = $grammar === null
                            ? $this->consumeQuoted($code, $pos, $len, strlen($close), $close, $word === 'raw' ? '' : $cfg->escape, $single, true, $out, ! $single, true)
                            : $this->embedQuoted($grammar, $code, $pos, $len, strlen($close), $close, $cfg->escape, $single, true, $out, ! $single, true);
                    } elseif ($rawArguments && ($code[$pos] ?? '') === '(' && in_array(strtolower($word), $cfg->rawArguments, true)) {
                        $pos = $this->consumeRawArgument($code, $pos, $out);
                    }
                }
                continue;
            }

            // Numbers.
            if ($numbers) {
                $first = $code[$numberAt];
                if ($first >= '0' && $first <= '9' || $first === '.' && self::isDigit($code[$numberAt + 1] ?? '') && ($code[$numberAt - 1] ?? '') !== '.') {
                    $numLen = $numberAt - $pos + $this->scanNumber($code, $numberAt, $len);
                    $out->write(TokenKind::Number, substr($code, $pos, $numLen));
                    $pos += $numLen;
                    continue;
                }
            }

            // A sigil and its name: `@name`, `$name`, `:name`, `#include`; the byte may be doubled (`@@count`).
            if ($sigilKinds !== [] && array_key_exists($char, $sigilKinds)) {
                $run = strspn($code, $char, $pos, 2);
                if (str_contains($identStart, $code[$pos + $run] ?? ' ') && ($pos === 0 || ! str_contains($ident . ')]' . $char, $code[$pos - 1]))) {
                    $end = $pos + $run + strspn($code, $ident, $pos + $run);
                    $out->write($sigilKinds[$char], substr($code, $pos, $end - $pos));
                    // `#include <stdio.h>`: the header in angle brackets is one string.
                    $header = $end + strspn($code, " \t", $end);
                    if ($char === '#' && ($code[$header] ?? '') === '<' && in_array(substr($code, $pos + $run, $end - $pos - $run), ['include', 'import'], true)) {
                        $close = $header + strcspn($code, ">\n", $header);
                        if (($code[$close] ?? '') === '>') {
                            if ($header > $end) {
                                $out->write(TokenKind::Plain, substr($code, $end, $header - $end));
                            }
                            $out->write(TokenKind::String, substr($code, $header, $close + 1 - $header));
                            $end = $close + 1;
                        }
                    }
                    $pos = $end;
                    continue;
                }
            }

            // A decorator: `@name` or `@module.name` where no value precedes it on the line.
            if ($decorators && $char === '@' && str_contains($identStart, $code[$pos + 1] ?? ' ') && $this->decoratorMayStart($code, $pos)) {
                $end = $pos + 1;
                do {
                    $end += strspn($code, $ident, $end);
                    $dotted = ($code[$end] ?? '') === '.' && str_contains($identStart, $code[$end + 1] ?? ' ');
                    $end += $dotted ? 1 : 0;
                } while ($dotted);
                $out->write(TokenKind::Annotation, substr($code, $pos, $end - $pos));
                $pos = $end;
                continue;
            }

            // A JSX element: `<Name`, `<>` or `<name-with-dash` where a value is expected.
            if ($jsx && $char === '<' && $this->jsxMayStart($code, $pos, $keywordEnd)) {
                $pos = $this->consumeJsx($code, $pos, $len, $out);
                continue;
            }

            // Operator runs, cut short where a comment begins — and, where regex literals
            // exist, before a slash, so `!/re/` is an operator followed by a regex.
            if ($operators !== '' && str_contains($operators, $char)) {
                $opLen = strspn($code, $operators, $pos, self::MAX_OPERATOR_RUN);
                if ($opLen > 1) {
                    $window = substr($code, $pos, $opLen + $maxOpener - 1);
                    foreach ($this->commentOpeners as $opener) {
                        $at = strpos($window, $opener, 1);
                        if ($at !== false && $at < $opLen) {
                            $opLen = $at;
                        }
                    }
                    if ($regexLiterals) {
                        $at = strpos($window, '/', 1);
                        if ($at !== false && $at < $opLen) {
                            $opLen = $at;
                        }
                    }
                }
                // `{ |a, b| … }`, `.map(|x| x + 1)`: a block's parameters, where a value can start.
                if ($pipes && $char === '|' && $opLen === 1 && $this->valueMayStart($code, $pos, $lastWordAt, self::PIPE_KEYWORDS, '({,=;:')) {
                    $reader ??= $this->parameterScan();
                    $found = $reader->read($code, $pos, '|', 'last');
                    if ($found !== null && $found !== []) {
                        $parameterAt = self::enqueue($parameters, $parameterIndex, $found);
                    }
                }
                $out->write(TokenKind::Operator, substr($code, $pos, $opLen));
                $pos += $opLen;
                if ($char === ':') {
                    $caseUntil = -1;
                    // `break :blk`: the name a jump goes to is a label.
                    if ($colonLabels && $opLen === 1 && str_contains($identStart, $code[$pos] ?? ' ') && $this->followsJump($code, $pos - 1)) {
                        $name = strspn($code, $ident, $pos);
                        $out->write(TokenKind::Annotation, substr($code, $pos, $name));
                        $pos += $name;
                    }
                }
                continue;
            }

            // A hex color: '#' and exactly 3, 4, 6 or 8 hex digits, in value position.
            if ($hexColors && $char === '#') {
                $digits = strspn($code, '0123456789abcdefABCDEF', $pos + 1);
                if (
                    ($digits === 3 || $digits === 4 || $digits === 6 || $digits === 8)
                    && strspn($code, $ident, $pos + 1 + $digits, 1) === 0
                    && ! $this->looksLikeSelector($code, $pos, $pos + 1 + $digits)
                ) {
                    $out->write(TokenKind::Number, substr($code, $pos, $digits + 1));
                    $pos += $digits + 1;
                    continue;
                }
            }

            // A single punctuation byte — or a stray stop byte, emitted so we always advance.
            $out->write(str_contains($punctuation, $char) ? TokenKind::Punctuation : TokenKind::Plain, $char);
            $pos++;
        }
    }

    /**
     * Where the name a declarator keyword introduces stands, from the first byte
     * after the keyword's spaces: past a generator's `*` (`function* gen`) and a
     * generic list in front of the name (`fun <T> first`).
     */
    private function definitionName(string $code, int $at): int
    {
        if (($code[$at] ?? '') === '*') {
            $at++;
            $at += strspn($code, " \t", $at);
        }
        if (($code[$at] ?? '') === '<') {
            $end = self::genericsEnd($code, $at);
            if ($end > 0) {
                $at = $end + strspn($code, " \t", $end);
            }
        }

        return $at;
    }

    /**
     * The kind of the name after a declarator keyword: a definition, or its usual
     * kind when it is not one: a keyword (`fun interface`) or the
     * receiver of a member (`fun String.trimmed`, `fun <T> List<T>.chunk`, `def self.build`,
     * `function M.load`, `function obj:method`), whose name follows it. A definition with parameter
     * names sets where its list opens.
     */
    private function definition(string $code, int $start, int $after, bool $isMember, int &$functionAt, int &$listAt): TokenKind
    {
        $cfg = $this->config;
        $word = substr($code, $start, $after - $start);
        if (($cfg->lookup[$cfg->caseSensitive ? $word : strtolower($word)] ?? null) === TokenKind::Keyword) {
            return $this->classify($word, $code, $start, $after, $isMember);
        }
        $separator = $code[$after] ?? '';
        // A colon joins a method to its table only where a colon does not start a type (Lua).
        if (($separator === '.' || $separator === ':' && ! $cfg->colonNames && ($code[$after + 1] ?? '') !== ':') && str_contains($this->identStart, $code[$after + 1] ?? ' ')) {
            $functionAt = $after + 1;

            return $this->classify($word, $code, $start, $after, $isMember);
        }
        // `fun <T> List<T>.chunk(…)`: a generic receiver.
        if ($separator === '<') {
            $end = self::genericsEnd($code, $after);
            if ($end > 0 && ($code[$end] ?? '') === '.' && str_contains($this->identStart, $code[$end + 1] ?? ' ')) {
                $functionAt = $end + 1;

                return $this->classify($word, $code, $start, $after, $isMember);
            }
        }
        if ($cfg->parameterNames !== '') {
            $listAt = $this->listAfter($code, $after);
        }

        return TokenKind::FunctionDefinition;
    }

    /**
     * Where the parameter list of a definition whose name ends at $after opens: the
     * `(` after its spaces and generics (`fn parse<T>(`, `func Map[K any](`), or
     * directly after a `?`, `!` or `=` that ends a Ruby name (`valid?(x)`, `name=(v)`). -1 when none follows.
     */
    private function listAfter(string $code, int $after): int
    {
        if (str_contains('?!=', $code[$after] ?? ' ') && ($code[$after + 1] ?? '') === '(') {
            return $after + 1;
        }
        $at = $after + strspn($code, " \t", $after);
        $byte = $code[$at] ?? '';
        if ($byte === '<' || $byte === '[') {
            $end = self::genericsEnd($code, $at);
            if ($end < 0) {
                return -1;
            }
            $at = $end + strspn($code, " \t", $end);
        }

        return ($code[$at] ?? '') === '(' ? $at : -1;
    }

    /**
     * The offset after the `>` or `]` that closes the generic list opening at $at,
     * looked for on the same line and within a few hundred bytes; -1 when it does
     * not close there. The `>` of an arrow (`->`, `=>`) closes nothing.
     */
    private static function genericsEnd(string $code, int $at): int
    {
        $open = $code[$at];
        $close = $open === '<' ? '>' : ']';
        $limit = min(strlen($code), $at + 256);
        $depth = 0;
        $i = $at;
        while ($i < $limit) {
            $i += strcspn($code, $open . $close . ";\n", $i, $limit - $i);
            if ($i >= $limit) {
                break;
            }
            $byte = $code[$i];
            if ($byte === $open) {
                $depth++;
            } elseif ($byte === $close) {
                if ($close !== '>' || $code[$i - 1] !== '-' && $code[$i - 1] !== '=') {
                    $depth--;
                    if ($depth === 0) {
                        return $i + 1;
                    }
                }
            } else {
                break;
            }
            $i++;
        }

        return -1;
    }

    private function parameterScan(): ParameterScan
    {
        return new ParameterScan($this->config, $this->identChars, $this->identStart);
    }

    /** Where the name that has reached a byte of 0x80 or above at $at ends: UTF-8 letters and ASCII name bytes, in any order. */
    private static function nameEnd(string $code, int $at, string $ascii): int
    {
        while (($code[$at] ?? '') >= "\x80") {
            $letters = strspn($code, self::UTF8_LEAD . self::CONTINUATION, $at);
            if ($letters === 0) {
                break;
            }
            $at += $letters;
            $at += strspn($code, $ascii, $at);
        }

        return $at;
    }

    /**
     * Whether `(` at $open opens a method or C-family function definition: the list
     * balances and is followed (after optional return type / qualifiers) by `{`.
     * Returns the parameter offsets when it is a definition, or null otherwise.
     *
     * @return list<int>|null
     */
    private function braceDefinition(string $code, int $afterName, ?ParameterScan &$reader): ?array
    {
        $open = $afterName + strspn($code, " \t", $afterName);
        if (($code[$open] ?? '') !== '(') {
            return null;
        }
        $reader ??= $this->parameterScan();
        $found = $reader->read($code, $open, '(', $this->config->parameterNames);
        if ($found === null || $reader->closedAt < 0) {
            return null;
        }
        $len = strlen($code);
        $at = $reader->closedAt + 1;
        $limit = min($len, $at + 128);
        $depth = 0;
        while ($at < $limit) {
            $at += strspn($code, " \t\r\n", $at, $limit - $at);
            if ($at >= $limit) {
                return null;
            }
            $ch = $code[$at];
            if ($ch === '{' && $depth === 0) {
                return $found;
            }
            if ($depth === 0 && ($ch === ';' || $ch === ')' || $ch === '=' && ($code[$at + 1] ?? '') !== '>')) {
                return null;
            }
            if ($ch === '<' || $ch === '(' || $ch === '[') {
                $depth++;
                $at++;
                continue;
            }
            if ($ch === '>' || $ch === ')' || $ch === ']') {
                if ($depth > 0) {
                    $depth--;
                }
                $at++;
                continue;
            }
            if (str_contains($this->identChars . ':|&?*.->,', $ch)) {
                $at++;
                continue;
            }

            return null;
        }

        return null;
    }

    /**
     * Where the parameters of a closure whose `{` is at $brace may start, as the
     * offset before them, or -1 when its head is no list: past line breaks and a
     * capture list (Swift `{ [weak self] a in`), a `(` or a name that is not a listed
     * word, followed by a comma, a colon or the end of the list (`{ a, b in`,
     * `{ x: Int ->`). A `when`'s braces hold branches (`when (x) { a -> 1 }`).
     */
    private function closureHead(string $code, int $brace, ParameterScan $reader): int
    {
        $cfg = $this->config;
        $at = $brace + 1 + strspn($code, " \t\r\n", $brace + 1);
        if (($code[$at] ?? '') === '[') {
            $close = $at + strcspn($code, "]\n", $at, 256);
            if (($code[$close] ?? '') !== ']') {
                return -1;
            }
            $at = $close + 1 + strspn($code, " \t", $close + 1);
        }
        $byte = $code[$at] ?? ' ';
        if ($byte !== '(') {
            if (! str_contains($this->identStart, $byte)) {
                return -1;
            }
            $end = $at + strspn($code, $this->identChars, $at);
            $word = substr($code, $at, $end - $at);
            $listed = $cfg->lookup[$cfg->caseSensitive ? $word : strtolower($word)] ?? null;
            $next = $end + strspn($code, " \t", $end);
            $after = $code[$next] ?? '';
            if (
                $listed !== null && $listed !== TokenKind::Function
                || ! ($after === ',' || $after === ':' && ($code[$next + 1] ?? '') !== ':' || $reader->endsClosure($code, $next, $cfg->closureParameters))
            ) {
                return -1;
            }
        }
        $subject = $brace;
        $before = $this->previousSignificant($code, $brace);
        if ($before >= 0 && $code[$before] === ')') {
            $subject = $this->callOpener($code, $before);
        }
        if ($subject >= 0) {
            $begin = $this->wordBefore($code, $subject);
            $end = $this->previousSignificant($code, $subject) + 1;
            if ($begin < $subject && array_key_exists(substr($code, $begin, $end - $begin), self::BRANCH_KEYWORDS)) {
                return -1;
            }
        }

        return $at - 1;
    }

    /**
     * Ruby parentheseless method parameters on the same line after `def name `:
     * `def greet name`, `def add a, b = 1`.
     *
     * @return list<int>
     */
    private function bareRubyParameters(string $code, int $after): array
    {
        $at = $after + strspn($code, " \t", $after);
        if ($at === $after) {
            return [];
        }
        $lineEnd = $at + strcspn($code, "\n;#", $at);
        $params = [];
        while ($at < $lineEnd) {
            $at += strspn($code, " \t*&", $at, $lineEnd - $at);
            if ($at >= $lineEnd || ! str_contains($this->identStart, $code[$at])) {
                break;
            }
            $nameLen = strspn($code, $this->identChars, $at, $lineEnd - $at);
            $params[] = $at;
            $at += $nameLen;
            // Skip optional `: default` or `= default` until the next comma at top level.
            $comma = strpos($code, ',', $at);
            if ($comma === false || $comma >= $lineEnd) {
                break;
            }
            $at = $comma + 1;
        }

        return $params;
    }

    /**
     * After a definition's list closed at $close: the receiver of a Go method is
     * followed by the method's name (`func (s *Server) Handle(`), and a list directly
     * followed by another continues the definition (Scala `def f(a: A)(b: B)`).
     */
    private function afterList(string $code, int $close, bool $receiver, int &$functionAt, int &$listAt): void
    {
        if (! $receiver) {
            if (($code[$close + 1] ?? '') === '(') {
                $listAt = $close + 1;
            }

            return;
        }
        $name = $close + 1 + strspn($code, " \t", $close + 1);
        $length = strspn($code, $this->identChars, $name);
        if ($length > 0 && str_contains($this->identStart, $code[$name]) && str_contains('([', $code[$name + $length] ?? ' ')) {
            $functionAt = $name;
        }
    }

    /**
     * Add the parameter offsets a list was read for to the queue of those not yet
     * reached, from $index on, which stays sorted (a list read inside another's
     * default lies among the outer one's names), and return the queue's head.
     *
     * @param list<int> $queue
     * @param list<int> $found
     */
    private static function enqueue(array &$queue, int &$index, array $found): int
    {
        $waiting = array_slice($queue, $index);
        if ($waiting !== []) {
            $found = [...$waiting, ...$found];
            sort($found);
        }
        $queue = $found;
        $index = 0;

        return $found[0];
    }

    /**
     * Whether a `{` or `[` opens between the `(` at $open and the `;` at $semicolon,
     * near the `(`, with the arrow at $arrow close enough for one list to reach it:
     * the `;` may then stand in a type (`({ a }: { a: string; b: number }) => a`).
     */
    private static function braceBefore(string $code, int $open, int $semicolon, int $arrow): bool
    {
        if (($arrow - $open) > ParameterScan::MAX_LIST) {
            return false;
        }
        $reach = min($semicolon - $open, 256);

        return strcspn($code, '{[', $open, $reach) < $reach;
    }

    /** The offset of $needle at or after $from, or PHP_INT_MAX when there is none. */
    private static function offsetOf(string $code, string $needle, int $from): int
    {
        $at = strpos($code, $needle, $from);

        return $at === false ? PHP_INT_MAX : $at;
    }

    /**
     * Whether a value can start at $pos: at the start, after one of the $after bytes
     * or `=>`, or after one of $keywords (`return (a) => …`). $lastWordAt is where the
     * word before $pos began.
     *
     * @param array<string, true> $keywords
     */
    private function valueMayStart(string $code, int $pos, int $lastWordAt, array $keywords, string $after = '(,=:[!&|?{;'): bool
    {
        $before = $this->previousSignificant($code, $pos);
        if ($before < 0) {
            return true;
        }
        $byte = $code[$before];
        if (str_contains($this->identChars, $byte)) {
            $wordLen = strspn($code, $this->identChars, $lastWordAt);

            return ($lastWordAt + $wordLen) === ($before + 1) && array_key_exists(substr($code, $lastWordAt, $wordLen), $keywords);
        }

        return str_contains($after, $byte) || $byte === '>' && ($code[$before - 1] ?? '') === '=';
    }

    /**
     * Whether the `(` at $open follows the type parameters of a generic arrow function
     * where a value may start: `<T,>(x: T) => x`, `<T extends object>(…)`, `async <T>(…)`.
     * The `<` is looked for on the line and within a few hundred bytes back, and a
     * comparison has a value before its `<`: `a < b > (c) => d` is none.
     */
    private function genericArrow(string $code, int $open): bool
    {
        $close = $this->previousSignificant($code, $open);
        if ($close < 1 || $code[$close] !== '>' || str_contains('=-', $code[$close - 1])) {
            return false;
        }
        $depth = 0;
        $limit = max(0, $close - 256);
        for ($i = $close; $i >= $limit; $i--) {
            $byte = $code[$i];
            if ($byte === '>') {
                $depth += $i > 0 && str_contains('=-', $code[$i - 1]) ? 0 : 1;
            } elseif ($byte === '<') {
                $depth--;
                if ($depth === 0) {
                    return (
                        str_contains($this->identStart, $code[$i + 1 + strspn($code, " \t", $i + 1)] ?? ' ')
                        && $this->valueMayStart($code, $i, $this->wordBefore($code, $i), self::ARROW_KEYWORDS)
                    );
                }
            } elseif ($byte === "\n" || $byte === ';') {
                return false;
            }
        }

        return false;
    }

    /** Where the word that ends before $pos, past spaces, begins (64 bytes of it at most); $pos when none ends there. */
    private function wordBefore(string $code, int $pos): int
    {
        $end = $this->previousSignificant($code, $pos) + 1;
        $begin = $end;
        $limit = max(0, $end - 64);
        while ($begin > $limit && str_contains($this->identChars, $code[$begin - 1])) {
            $begin--;
        }

        return $begin < $end ? $begin : $pos;
    }

    /**
     * Whether the name at $start is the one parameter of an arrow function: `x => x * 2`,
     * `async x => …`, `a => b => …`. Not after another name: C#'s `int Total => …` and Scala's `case x =>`.
     */
    private function arrowParameter(string $code, int $start, int $after, int $lastWordAt): bool
    {
        $arrow = $this->config->arrowParameters;
        $next = $after + strspn($code, " \t", $after);
        if (substr_compare($code, $arrow, $next, 2) !== 0 || ($code[$next + 2] ?? '') === '>') {
            return false;
        }
        $before = $this->previousSignificant($code, $start);
        if ($before < 0 || ! str_contains($this->identChars, $code[$before])) {
            return $before < 0 || ! str_contains(')]', $code[$before]);
        }

        return $this->valueMayStart($code, $start, $lastWordAt, self::ARROW_KEYWORDS);
    }

    /**
     * Try the constructs that share a first byte with operators and punctuation:
     * comments, strings and regex literals. Returns the new position, or $pos
     * unchanged when nothing matched. $tag is the string a comment or a call has
     * marked as code ({@see tagged()}); a comment here may mark the next one.
     *
     * @param array{Grammar, int, int}|null $tag
     * @param array<int, array{int, int}>   $lineBreaks
     */
    private function consumeSpecial(
        string $code,
        int $pos,
        int $len,
        int $keywordEnd,
        int &$noRegexBefore,
        int &$noAttributeBefore,
        int &$noLineBreakFrom,
        Renderer $out,
        ?array &$tag,
        array &$lineBreaks,
    ): int {
        $cfg = $this->config;

        if ($cfg->heredocs && $code[$pos] === '<') {
            $end = $this->consumeHeredoc($code, $pos, $len, $noLineBreakFrom, $out);
            if ($end !== $pos) {
                return $end;
            }
        }
        if ($cfg->percentLiterals && $code[$pos] === '%') {
            $end = $this->consumePercent($code, $pos, $len, $keywordEnd, $out);
            if ($end !== $pos) {
                return $end;
            }
        }

        if ($cfg->dollarQuotes && $code[$pos] === '$') {
            $end = $this->consumeDollar($code, $pos, $len, $out);
            if ($end !== $pos) {
                return $end;
            }
        }

        // `#[derive(Debug)]`: one annotation up to the matching bracket, when it closes nearby.
        foreach ($cfg->attributeOpeners as $opener) {
            if ($pos < $noAttributeBefore || substr_compare($code, $opener, $pos, strlen($opener)) !== 0) {
                continue;
            }
            $depth = 1;
            $i = $pos + strlen($opener);
            $limit = min($len, $i + 2048);
            while ($i < $limit) {
                $i += strcspn($code, '[]', $i, $limit - $i);
                if ($i >= $limit) {
                    break;
                }
                $depth += $code[$i] === '[' ? 1 : -1;
                $i++;
                if ($depth === 0) {
                    $out->write(TokenKind::Annotation, substr($code, $pos, $i - $pos));

                    return $i;
                }
            }
            $noAttributeBefore = $i;
            break;
        }

        // Line comments (before operators, since '/' is an operator byte).
        foreach ($cfg->lineComments as $token) {
            if (substr_compare($code, $token, $pos, strlen($token)) !== 0) {
                continue;
            }
            // A block comment whose opener begins like this one is the longer match: Lua `--[[ … ]]`.
            foreach ($cfg->blockComments as [$open, $close]) {
                if (strlen($open) > strlen($token) && substr_compare($code, $open, $pos, strlen($open)) === 0) {
                    return $this->consumeComment($code, $pos, $len, $open, $close, TokenKind::Comment, $out);
                }
            }

            $end = $pos + strcspn($code, "\n", $pos);
            // `////` is a plain comment, though it starts with the doc opener `///`.
            $isDoc =
                $cfg->lineDocComments !== [] && in_array($token, $cfg->lineDocComments, true) && ! (str_ends_with($token, '/') && ($code[$pos + strlen($token)] ?? '') === '/');
            CommentScan::write($out, substr($code, $pos, $end - $pos), $isDoc ? TokenKind::DocComment : TokenKind::Comment, $cfg->docDialect);
            if ($cfg->languageComments && $this->languages !== null) {
                $tag = $this->commentTag($code, $pos + strlen($token), $end, $end, $lineBreaks) ?? $tag;
            }

            return $end;
        }

        // Doc comment (a more specific block comment) before the generic block comment.
        if ($cfg->docComment !== null) {
            [$open, $close] = $cfg->docComment;
            $openLen = strlen($open);
            // '/**/' is an empty block comment, not a doc comment.
            if (substr_compare($code, $open, $pos, $openLen) === 0 && ($code[$pos + $openLen] ?? '') !== '/') {
                return $this->consumeComment($code, $pos, $len, $open, $close, TokenKind::DocComment, $out);
            }
        }

        foreach ($cfg->blockComments as [$open, $close]) {
            if (substr_compare($code, $open, $pos, strlen($open)) !== 0) {
                continue;
            }
            $end = $this->consumeComment($code, $pos, $len, $open, $close, TokenKind::Comment, $out);
            // `/* language=SQL */` before a string.
            if ($cfg->languageComments && $this->languages !== null && substr_compare($code, $close, $end - strlen($close), strlen($close)) === 0) {
                $tag = $this->commentTag($code, $pos + strlen($open), $end - strlen($close), $end, $lineBreaks) ?? $tag;
            }

            return $end;
        }

        foreach ($cfg->longStrings as [$open, $close]) {
            if (substr_compare($code, $open, $pos, strlen($open)) === 0) {
                return $this->consumeDelimited($code, $pos, $len, strlen($open), $close, '', TokenKind::String, $out);
            }
        }

        foreach ($cfg->rawStrings as $delimiter) {
            if (substr_compare($code, $delimiter, $pos, strlen($delimiter)) !== 0) {
                continue;
            }
            // `"""a "b""""`: a closer of three or more equal bytes ends at the last of a longer run.
            $atRunEnd = strlen($delimiter) >= 3 && strspn($delimiter, $delimiter[0]) === strlen($delimiter);
            $grammar = $tag === null ? null : self::tagged($tag, $pos);
            if ($grammar !== null) {
                return $this->embedQuoted($grammar, $code, $pos, $len, strlen($delimiter), $delimiter, '', false, false, $out, $atRunEnd);
            }

            return $this->consumeDelimited($code, $pos, $len, strlen($delimiter), $delimiter, '', TokenKind::String, $out, $atRunEnd);
        }

        // Multi-line strings first, so `'''` wins over `'`.
        foreach ($cfg->multilineStrings as $delimiter) {
            if (substr_compare($code, $delimiter, $pos, strlen($delimiter)) !== 0) {
                continue;
            }
            $interpolate = $cfg->interpolation !== null && $cfg->stringPrefixes === '';
            $grammar = $tag === null ? null : self::tagged($tag, $pos);
            // `` sql`…` ``, `` styled.div`…` ``, `` /* html */ `…` ``: what stands before it says what it holds.
            if ($grammar === null && $cfg->templateOpeners !== '' && $pos > 0 && $this->languages !== null) {
                $grammar = $this->templateTag($code, $pos);
            }
            if ($grammar !== null) {
                return $this->embedQuoted($grammar, $code, $pos, $len, strlen($delimiter), $delimiter, $cfg->escape, false, $interpolate, $out);
            }

            return $this->consumeQuoted($code, $pos, $len, strlen($delimiter), $delimiter, $cfg->escape, false, $interpolate, $out);
        }

        $char = $code[$pos];
        if ($char === "'" && $cfg->lifetimes) {
            return $this->consumeQuoteOrLabel($code, $pos, $len, $out);
        }
        if (in_array($char, $cfg->stringDelimiters, true)) {
            $interpolated = $cfg->interpolation !== null && in_array($char, $cfg->interpolatedStrings, true);
            $grammar = $tag === null ? null : self::tagged($tag, $pos);
            if ($grammar !== null) {
                return $this->embedQuoted($grammar, $code, $pos, $len, 1, $char, $cfg->escape, true, $interpolated, $out);
            }
            if ($interpolated) {
                return $this->consumeQuoted($code, $pos, $len, 1, $char, $cfg->escape, true, true, $out);
            }

            return $this->consumeString($code, $pos, $len, $char, $out);
        }

        // `@"weird name"`: a quoted identifier, one token.
        if ($char === $cfg->quotedIdentifiers && ($code[$pos + 1] ?? '') === '"') {
            $end = $this->quotedIdentifierEnd($code, $pos + 2, $len);
            if ($end > 0) {
                $out->write(TokenKind::Variable, substr($code, $pos, $end - $pos));

                return $end;
            }
        }

        if ($cfg->regexLiterals && $char === '/' && $pos >= $noRegexBefore && $this->regexMayStart($code, $pos, $keywordEnd)) {
            $end = $this->consumeRegex($code, $pos, $len, $out);
            if ($end < 0) {
                $noRegexBefore = -$end;

                return $pos;
            }

            return $end;
        }

        return $pos;
    }

    /**
     * The grammar of the string that opens at $pos, when $tag marks it; a tag is
     * spent once a string opens where or after it may, so it marks one string only.
     *
     * @param array{Grammar, int, int}|null $tag
     */
    private static function tagged(?array &$tag, int $pos): ?Grammar
    {
        if ($tag === null || $pos < $tag[1]) {
            return null;
        }
        $grammar = $pos <= $tag[2] ? $tag[0] : null;
        $tag = null;

        return $grammar;
    }

    /**
     * A string read as {@see consumeQuoted()} reads it, with its content written as
     * code in $grammar: the opener and the closer as strings, the interpolations as
     * this language's code.
     */
    private function embedQuoted(
        Grammar $grammar,
        string $code,
        int $pos,
        int $len,
        int $openLen,
        string $close,
        string $escape,
        bool $singleLine,
        bool $interpolate,
        Renderer $out,
        bool $closeAtRunEnd = false,
        bool $doubledEscapes = false,
    ): int {
        if (! RunRecorder::canNest()) {
            return $this->consumeQuoted($code, $pos, $len, $openLen, $close, $escape, $singleLine, $interpolate, $out, $closeAtRunEnd, $doubledEscapes);
        }
        $recorder = new RunRecorder();
        $spans = [];
        $end = RunRecorder::nest(function () use (
            $code,
            $pos,
            $len,
            $openLen,
            $close,
            $escape,
            $singleLine,
            $interpolate,
            $recorder,
            $closeAtRunEnd,
            $doubledEscapes,
            &$spans,
        ): int {
            return $this->consumeQuoted($code, $pos, $len, $openLen, $close, $escape, $singleLine, $interpolate, $recorder, $closeAtRunEnd, $doubledEscapes, $spans);
        });
        $from = min($pos + $openLen, $end);
        $to = $end;
        $closeLen = strlen($close);
        // Closed, unless what looks like the closer is the end of an unclosed interpolation.
        $last = $spans === [] ? $from : $spans[count($spans) - 1][1];
        if ($closeLen > 0 && ($to - $closeLen) >= max($from, $last) && substr_compare($code, $close, $to - $closeLen, $closeLen) === 0) {
            $to -= $closeLen;
        }
        if ($from > $pos) {
            $out->write(TokenKind::String, substr($code, $pos, $from - $pos));
        }
        EmbeddedCode::write($grammar, $code, $from, $to, $out, $recorder->holes($pos, $spans));
        if ($end > $to) {
            $out->write(TokenKind::String, substr($code, $to, $end - $to));
        }

        return $end;
    }

    /**
     * The grammar of the template string that opens at $pos, from its tag: the name
     * directly before it (`sql`, `Prisma.sql`), the name a member belongs to
     * (`styled.div`), the name of a call (`styled(Button)`), or a comment that names
     * a language (`/* html *&#47;`). Each is looked for on the line, a few dozen bytes
     * back at most.
     */
    private function templateTag(string $code, int $pos): ?Grammar
    {
        $tags = $this->config->templateTags;
        $byte = $code[$pos - 1];
        if ($byte === ')') {
            $open = $this->callOpener($code, $pos - 1);
            $name = $open < 0 ? '' : $this->nameBefore($code, $open);

            return $name === '' ? null : $this->tagGrammar($tags[$name . '('] ?? null);
        }
        if (str_contains($this->identChars, $byte)) {
            $name = $this->nameBefore($code, $pos);
            $language = $tags[$name] ?? null;
            $dot = $pos - strlen($name) - 1;
            if ($language === null && $dot > 0 && $code[$dot] === '.') {
                $language = $tags[$this->nameBefore($code, $dot) . '.'] ?? null;
            }

            return $this->tagGrammar($language);
        }
        if (! $this->config->templateComments) {
            return null;
        }
        $end = $pos;
        while ($end > 0 && ($code[$end - 1] === ' ' || $code[$end - 1] === "\t")) {
            $end--;
        }
        if ($end < 4 || $code[$end - 1] !== '/' || $code[$end - 2] !== '*') {
            return null;
        }
        $from = max(0, $end - 48);
        $open = strrpos(substr($code, $from, $end - 2 - $from), '/*');
        if ($open === false) {
            return null;
        }
        $name = trim(substr($code, $from + $open + 2, $end - 2 - $from - $open - 2), " \t");
        if ($name === '' || strspn($name, self::LETTERS . self::DIGITS . '+#-') !== strlen($name)) {
            return null;
        }

        return EmbeddedCode::grammar($this->languages, $name);
    }

    private function tagGrammar(?string $language): ?Grammar
    {
        return $language === null ? null : EmbeddedCode::grammar($this->languages, $language);
    }

    /** The identifier that ends at $end, at most 64 bytes of it, or ''. */
    private function nameBefore(string $code, int $end): string
    {
        $begin = $end;
        $limit = max(0, $end - 64);
        while ($begin > $limit && str_contains($this->identChars, $code[$begin - 1])) {
            $begin--;
        }

        return substr($code, $begin, $end - $begin);
    }

    /** The offset of the `(` that the `)` at $close closes, on its line and within a few hundred bytes, or -1. */
    private function callOpener(string $code, int $close): int
    {
        $depth = 0;
        $limit = max(0, $close - 256);
        for ($i = $close; $i >= $limit; $i--) {
            $byte = $code[$i];
            if ($byte === ')') {
                $depth++;
            } elseif ($byte === '(') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            } elseif ($byte === "\n") {
                return -1;
            }
        }

        return -1;
    }

    /**
     * Where the `(` at $open opens a call of one of the regex calls, also through a
     * path in front of it (`regex::Regex::new`): a tag for a string that is the first
     * thing after the `(`, past spaces and line breaks (`re.compile(⏎    r"…")`).
     *
     * @return array{Grammar, int, int}|null
     */
    private function regexCall(string $code, int $open): ?array
    {
        $begin = $open;
        $limit = max(0, $open - 64);
        while ($begin > $limit && str_contains($this->identChars . '.:', $code[$begin - 1])) {
            $begin--;
        }
        if ($begin === $open || ! $this->isRegexCall(substr($code, $begin, $open - $begin))) {
            return null;
        }
        $grammar = EmbeddedCode::grammar($this->languages, 'regex');
        $at = $open + 1 + strspn($code, " \t\r\n", $open + 1);

        return $grammar === null ? null : [$grammar, $at, $at];
    }

    /** Whether $name is one of the regex calls, or ends in one after a `.` or `::` of its path. */
    private function isRegexCall(string $name): bool
    {
        foreach ($this->config->regexCalls as $call) {
            if ($name === $call) {
                return true;
            }
            $before = strlen($name) - strlen($call) - 1;
            if ($before > 0 && str_ends_with($name, $call) && ($name[$before] === '.' || $name[$before] === ':' && $name[$before - 1] === ':')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The tag a comment reading `language=ID`, whose text is `$code[$from, $to)` and
     * which ends at $end, puts on the first string that opens on its line or the next.
     *
     * @param array<int, array{int, int}> $lineBreaks
     * @return array{Grammar, int, int}|null
     */
    private function commentTag(string $code, int $from, int $to, int $end, array &$lineBreaks): ?array
    {
        $from += strspn($code, " \t*", $from, max(0, $to - $from));
        $length = $to - $from;
        if ($length <= 9 || $length > 64 || substr_compare($code, 'language=', $from, 9) !== 0) {
            return null;
        }
        $name = strspn($code, self::LETTERS . self::DIGITS . '+#-', $from + 9, $length - 9);
        $grammar = EmbeddedCode::grammar($this->languages, substr($code, $from + 9, $name));
        if ($grammar === null) {
            return null;
        }
        $length = strlen($code);
        $line = self::lineBreak($code, $end, $lineBreaks, 0);

        return [$grammar, $end, $line < $length ? self::lineBreak($code, $line + 1, $lineBreaks, 1) : $length];
    }

    /**
     * The offset of the first line break at or after $from, or the input's length
     * when there is none. $memo keeps each caller's last answer as [from, at]: a
     * query between the two has the same answer, so many queries on one long line
     * search it once, not each to its end.
     *
     * @param array<int, array{int, int}> $memo
     */
    private static function lineBreak(string $code, int $from, array &$memo, int $caller): int
    {
        [$known, $at] = $memo[$caller] ?? [PHP_INT_MAX, -1];
        if ($from >= $known && $from <= $at) {
            return $at;
        }
        $found = strpos($code, "\n", $from);
        $at = $found === false ? strlen($code) : $found;
        $memo[$caller] = [$from, $at];

        return $at;
    }

    /**
     * Whether a `<` at $pos opens a JSX element: it is followed by a tag name or `>`,
     * and sits where a value is expected (so `a < b` and `x<T>` stay operators).
     */
    private function jsxMayStart(string $code, int $pos, int $keywordEnd): bool
    {
        $next = $code[$pos + 1] ?? '';
        if ($next !== '>' && strspn($next, self::LETTERS) === 0) {
            return false;
        }
        if ($this->jsxDepth >= self::MAX_JSX_DEPTH) {
            return false;
        }

        // A generic arrow function, not an element: `<T,>(x) => …`, `<T = unknown>(…)`, `<T extends U>(…)`.
        // No attribute can start with a comma or an equals sign, and `extends` as an attribute would need a value.
        $after = $pos + 1 + strspn($code, self::LETTERS . self::DIGITS, $pos + 1);
        $after += strspn($code, " \t\n", $after);
        $follows = $code[$after] ?? '';
        if ($follows === ',' || $follows === '=') {
            return false;
        }
        if (substr_compare($code, 'extends', $after, 7) === 0 && strspn($code, " \t\n", $after + 7, 1) === 1) {
            $value = $after + 7 + strspn($code, " \t\n", $after + 7);
            if (! str_contains('=/>', $code[$value] ?? '=')) {
                return false;
            }
        }

        // `() => <div/>`: after an arrow.
        $before = $this->previousSignificant($code, $pos);
        if ($before >= 1 && $code[$before] === '>' && $code[$before - 1] === '=') {
            return true;
        }

        return $this->regexMayStart($code, $pos, $keywordEnd);
    }

    /** The offset of the last byte before $pos that is not a space, tab or newline, or -1. */
    private function previousSignificant(string $code, int $pos): int
    {
        $before = $pos - 1;
        while ($before >= 0 && ($code[$before] === ' ' || $code[$before] === "\t" || $code[$before] === "\n")) {
            $before--;
        }

        return $before;
    }

    /**
     * A whole JSX element from its opening `<` through its matching closing tag (or
     * its own `/>`): tags and attributes as markup, text as plain, `{…}` expressions
     * handed back to this grammar.
     */
    private function consumeJsx(string $code, int $pos, int $len, Renderer $out): int
    {
        $names = self::LETTERS . self::DIGITS . '.-:';
        $open = 0; // elements opened and not yet closed

        while ($pos < $len) {
            $char = $code[$pos];

            if ($char === '{') {
                $pos = $this->consumeBraced($code, $pos, $len, '{', $out);
                continue;
            }

            if ($char !== '<') {
                // Element text, up to the next tag or expression.
                $text = strcspn($code, '<{', $pos);
                $out->write(TokenKind::Plain, substr($code, $pos, $text));
                $pos += $text;
                continue;
            }

            $closing = ($code[$pos + 1] ?? '') === '/';
            $out->write(TokenKind::Punctuation, $closing ? '</' : '<');
            $pos += $closing ? 2 : 1;

            $name = strspn($code, $names, $pos);
            if ($name > 0) {
                $out->write(TokenKind::Tag, substr($code, $pos, $name));
                $pos += $name;
            }

            // Attributes, up to the end of the tag.
            $selfClosed = false;
            while ($pos < $len) {
                $ws = strspn($code, " \t\n", $pos);
                if ($ws > 0) {
                    $out->write(TokenKind::Plain, substr($code, $pos, $ws));
                    $pos += $ws;
                    continue;
                }
                $char = $code[$pos];
                if ($char === '>') {
                    $out->write(TokenKind::Punctuation, '>');
                    $pos++;
                    break;
                }
                if ($char === '/' && ($code[$pos + 1] ?? '') === '>') {
                    $out->write(TokenKind::Punctuation, '/>');
                    $pos += 2;
                    $selfClosed = true;
                    break;
                }
                if ($char === '{') {
                    $pos = $this->consumeBraced($code, $pos, $len, '{', $out);
                    continue;
                }
                if ($char === '=') {
                    $out->write(TokenKind::Operator, '=');
                    $pos++;
                    continue;
                }
                if ($char === '"' || $char === "'") {
                    $closeAt = strpos($code, $char, $pos + 1);
                    $end = $closeAt === false ? $len : $closeAt + 1;
                    $out->write(TokenKind::AttributeValue, substr($code, $pos, $end - $pos));
                    $pos = $end;
                    continue;
                }
                $attribute = strspn($code, $names . '_$', $pos);
                $out->write($attribute > 0 ? TokenKind::AttributeName : TokenKind::Plain, substr($code, $pos, max(1, $attribute)));
                $pos += max(1, $attribute);
            }

            if ($closing) {
                $open--;
            } elseif (! $selfClosed) {
                $open++;
            }
            if ($open <= 0) {
                break;
            }
        }

        return $pos;
    }

    /**
     * Code in braces inside something else — a JSX expression, a string interpolation:
     * the opener (which ends with the `{` or `(` at $brace) and the closing bracket as
     * punctuation, the inside handed back to this grammar. Returns the position after
     * the closing bracket, or $limit when there is none. With $toLineEnd the first
     * line break is a limit too.
     */
    private function consumeBraced(string $code, int $brace, int $limit, string $opener, Renderer $out, bool $toLineEnd = false): int
    {
        // Find the matching bracket, skipping strings so a bracket inside one does not count.
        $bracket = $code[$brace];
        $closer = $bracket === '(' ? ')' : '}';
        // The line break is met on the way rather than searched for up front: many
        // interpolations on one long line would each search to its end.
        $lineBreak = $toLineEnd ? "\n" : '';
        $mask = $bracket . $closer . '"\'`' . $lineBreak;
        $depth = 0;
        $i = $brace;
        while ($i < $limit) {
            $i += strcspn($code, $mask, $i, $limit - $i);
            if ($i >= $limit) {
                break;
            }
            $char = $code[$i];
            if ($char === "\n") {
                $limit = $i;
                break;
            }
            if ($char === $bracket) {
                $depth++;
            } elseif ($char === $closer) {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            } else {
                // A string: jump to its closing quote, honoring backslash escapes.
                $i++;
                $stops = $char . '\\' . $lineBreak;
                while ($i < $limit && $code[$i] !== $char) {
                    if ($toLineEnd && ($code[$i] === "\n" || $code[$i] === '\\' && ($code[$i + 1] ?? '') === "\n")) {
                        $limit = $code[$i] === "\n" ? $i : $i + 1;
                        break;
                    }
                    $i += $code[$i] === '\\' ? 2 : 1 + strcspn($code, $stops, $i + 1, max(0, $limit - $i - 1));
                }
            }
            $i++;
        }
        $end = min($i, $limit);

        $out->write(TokenKind::Punctuation, $opener);
        $inner = substr($code, $brace + 1, $end - $brace - 1);
        if ($inner !== '') {
            $this->jsxDepth++;
            try {
                $this->tokenize($inner, $out);
            } finally {
                $this->jsxDepth--;
            }
        }
        if ($end < $limit) {
            $out->write(TokenKind::Punctuation, $closer);
            $end++;
        }

        return $end;
    }

    /** A string behind a prefix: `r` or `@` in it means no escapes, `f` or `$` means interpolation. With a grammar, its content is that language. */
    private function consumePrefixed(string $code, int $pos, int $len, string $prefix, Renderer $out, ?Grammar $grammar = null): int
    {
        $cfg = $this->config;
        $quote = $pos + strlen($prefix);
        $close = $code[$quote];
        $singleLine = true;
        foreach ($cfg->multilineStrings as $delimiter) {
            if (substr_compare($code, $delimiter, $quote, strlen($delimiter)) !== 0) {
                continue;
            }
            $close = $delimiter;
            $singleLine = false;
            break;
        }
        // `r` and `@` switch escapes off, `f` and `$` switch interpolation on; a C# `@"…"` string may span lines.
        $verbatim = str_contains($prefix, '@');
        $singleLine = $singleLine && ! $verbatim;
        $escape = stripos($prefix, 'r') === false && ! $verbatim ? $cfg->escape : '';
        $interpolate = $cfg->interpolation !== null && (stripos($prefix, 'f') !== false || str_contains($prefix, '$'));

        if ($grammar !== null) {
            return $this->embedQuoted($grammar, $code, $pos, $len, strlen($prefix) + strlen($close), $close, $escape, $singleLine, $interpolate, $out);
        }

        return $this->consumeQuoted($code, $pos, $len, strlen($prefix) + strlen($close), $close, $escape, $singleLine, $interpolate, $out);
    }

    /**
     * A string from its opener (prefix and quote, $openLen bytes at $pos) to $close:
     * text as string runs, escape sequences as escapes and, when it interpolates,
     * each interpolation as code. A single-line string stops at the line break;
     * left open, a multi-line one runs to the end of the input. With no $close
     * (a heredoc body) the whole of $code is the string. With $closeAtRunEnd the
     * closer ends at the last of a longer run of its byte (`s"""say "hi""""`); with
     * $doubledEscapes the interpolation byte escapes itself and the quote (`$$`, `$"`).
     * Where $holes is given, the [start, end] of each interpolation is added to it.
     *
     * @param list<array{int, int}>|null $holes
     */
    private function consumeQuoted(
        string $code,
        int $pos,
        int $len,
        int $openLen,
        string $close,
        string $escape,
        bool $singleLine,
        bool $interpolate,
        Renderer $out,
        bool $closeAtRunEnd = false,
        bool $doubledEscapes = false,
        ?array &$holes = null,
    ): int {
        $open = $interpolate ? $this->config->interpolation[0] ?? '{' : '';
        $names = $interpolate && $this->config->interpolatedNames;
        $mask = ($close[0] ?? '') . $escape . ($singleLine ? "\n" : '') . ($interpolate ? $open[0] : '');
        $from = $pos; // where the pending run of text begins
        $i = min($pos + $openLen, $len);
        $end = $len;
        while ($i < $len) {
            $i += strcspn($code, $mask, $i);
            if ($i >= $len) {
                break;
            }
            $char = $code[$i];
            // Before the escape test: Swift's opener `\(` begins with the escape byte.
            if ($interpolate && $char === $open[0]) {
                // `$$` is a dollar and `$"` a quote, in Scala's interpolators.
                if ($doubledEscapes && (($code[$i + 1] ?? '') === $char || ($code[$i + 1] ?? '') === '"')) {
                    $this->writeString(substr($code, $from, $i - $from), $escape, $out);
                    $out->write(TokenKind::StringEscape, substr($code, $i, 2));
                    $i += 2;
                    $from = $i;
                    continue;
                }
                if (substr_compare($code, $open, $i, strlen($open)) === 0) {
                    // `{{` is a brace, not an interpolation; so is one nested too deep to follow.
                    if (strlen($open) === 1 && ($code[$i + 1] ?? '') === $open) {
                        $i += 2;
                        continue;
                    }
                    if ($this->jsxDepth < self::MAX_JSX_DEPTH) {
                        $this->writeString(substr($code, $from, $i - $from), $escape, $out);
                        $from = $i;
                        $i = $this->consumeBraced($code, $i + strlen($open) - 1, $len, $open, $out, $singleLine);
                        if ($holes !== null) {
                            $holes[] = [$from, $i];
                        }
                        $from = $i;
                        continue;
                    }
                } elseif ($names && str_contains($this->identStart, $code[$i + 1] ?? ' ')) {
                    // `$name`: the name alone, so `$user.name` reads `.name` as text.
                    $this->writeString(substr($code, $from, $i - $from), $escape, $out);
                    $from = $i;
                    $i += 1 + strspn($code, $this->identChars, $i + 1);
                    $out->write(TokenKind::Variable, substr($code, $from, $i - $from));
                    if ($holes !== null) {
                        $holes[] = [$from, $i];
                    }
                    $from = $i;
                    continue;
                }
            }
            if ($char === $escape) {
                $i += 2; // skip the escaped byte (a backslash before a line break continues the string)
                continue;
            }
            if ($singleLine && $char === "\n") {
                $end = $i;
                break;
            }
            if ($close !== '' && substr_compare($code, $close, $i, strlen($close)) === 0) {
                $end = $i + strlen($close);
                if ($closeAtRunEnd) {
                    $end += strspn($code, $close[0], $end);
                }
                break;
            }
            $i++;
        }
        $end = min($end, $len);
        if ($end > $from) {
            $this->writeString(substr($code, $from, $end - $from), $escape, $out);
        }

        return max($end, $from);
    }

    /** String text: one run, or runs of text and escape sequences where it has any. */
    private function writeString(string $text, string $escape, Renderer $out): void
    {
        if ($text === '') {
            return;
        }
        $parts = $escape === '' || ! str_contains($text, $escape)
            ? false
            : preg_split($this->escapePattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            $out->write(TokenKind::String, $text);

            return;
        }
        // Text and delimiters alternate, text first.
        foreach ($parts as $index => $part) {
            if ($part === '') {
                continue;
            }
            $out->write(($index % 2) === 1 ? TokenKind::StringEscape : TokenKind::String, $part);
        }
    }

    /**
     * Whether a slash at $pos is in value position: at the start, after a keyword
     * (`return /re/`), or after an operator or opening bracket — but not after `++`/`--` or a postfix `!`.
     */
    private function regexMayStart(string $code, int $pos, int $keywordEnd): bool
    {
        $before = $this->previousSignificant($code, $pos);
        if ($before < 0 || ($before + 1) === $keywordEnd) {
            return true;
        }

        $char = $code[$before];
        if (! str_contains(self::REGEX_PRECEDERS, $char)) {
            return false;
        }

        $previous = $code[$before - 1] ?? '';
        if ($char === '+' || $char === '-') {
            return $previous !== $char; // i++ / 2
        }
        if ($char === '!') {
            // A postfix `!` (TypeScript `width! / 2`) follows a value; a prefix one does not.
            return $previous === '' || ! str_contains($this->identChars . ')]', $previous);
        }

        return true;
    }

    /**
     * The argument of a raw function such as CSS `url(img/*.png)`: when it is not
     * quoted, everything up to the closing paren on this line is one string, so
     * nothing inside can open a comment. Returns the position after the argument.
     */
    private function consumeRawArgument(string $code, int $pos, Renderer $out): int
    {
        $out->write(TokenKind::Punctuation, '(');
        $pos++;
        $next = $code[$pos] ?? '';
        if ($next === '' || in_array($next, $this->config->stringDelimiters, true)) {
            return $pos;
        }

        $length = strcspn($code, ")\n", $pos);
        if ($length > 0) {
            $out->write(TokenKind::String, substr($code, $pos, $length));
        }

        return $pos + $length;
    }

    /**
     * `#fed` is a color in a declaration and an id in a selector. It is a selector
     * when it starts a statement, or when the next structural byte after it is the
     * rule's `{` rather than the `;` or `}` that ends a declaration.
     */
    private function looksLikeSelector(string $code, int $start, int $end): bool
    {
        $next = $end + strcspn($code, '{};', $end, 200);
        if (($code[$next] ?? '') === '{') {
            return true;
        }

        $before = $this->previousSignificant($code, $start);

        return $before < 0 || str_contains('{};', $code[$before]);
    }

    /** The offset after the closing quote of a quoted identifier whose body starts at $i, or 0 when the line ends first. */
    private function quotedIdentifierEnd(string $code, int $i, int $len): int
    {
        while ($i < $len) {
            $i += strcspn($code, "\"\\\n", $i);
            $byte = $code[$i] ?? "\n";
            if ($byte === '"') {
                return $i + 1;
            }
            if ($byte === "\n") {
                return 0;
            }
            $i += 2;
        }

        return 0;
    }

    /** Whether the colon at $colon follows a jump keyword: `break :blk`, `continue :outer`. */
    private function followsJump(string $code, int $colon): bool
    {
        $end = $colon;
        while ($end > 0 && ($code[$end - 1] === ' ' || $code[$end - 1] === "\t")) {
            $end--;
        }
        foreach (self::LABEL_JUMPS as $jump) {
            $begin = $end - strlen($jump);
            if ($begin >= 0 && substr_compare($code, $jump, $begin, strlen($jump)) === 0 && ($begin === 0 || ! str_contains($this->identChars, $code[$begin - 1]))) {
                return true;
            }
        }

        return false;
    }

    /** Whether the name that ends at $after defines a label: `blk: {`, `outer: while`. */
    private function definesLabel(string $code, int $after): bool
    {
        if (($code[$after] ?? '') !== ':' || ($code[$after + 1] ?? '') === ':') {
            return false;
        }
        $next = $after + 1 + strspn($code, " \t\r\n", $after + 1);
        if (($code[$next] ?? '') === '{') {
            return true;
        }
        $word = substr($code, $next, strspn($code, $this->identChars, $next));

        return in_array($word, self::LABEL_TARGETS, true);
    }

    private function classify(string $word, string $code, int $start, int $after, bool $isMember, bool $afterKeyword = false, bool $inCase = false): TokenKind
    {
        $cfg = $this->config;

        if ($cfg->selectors) {
            $kind = $this->classifyCss($word, $code, $start, $after, $isMember);
            if ($kind !== null) {
                return $kind;
            }
        }

        // `map.get(k)`, `p.catch(e)`: a member is never a keyword.
        if (! $isMember) {
            // Only a name with a colon or a question mark behind it can be a field; the rest skip the call.
            $follows = $code[$after] ?? '';
            // In a case list only a name directly inside parentheses can be one: `case circle(center: Point)`.
            if ($cfg->colonNames && (! $inCase || $code[$start - 1] === '(') && ($follows === ':' || $follows === '?')) {
                if ($cfg->colonLabels && $this->definesLabel($code, $after)) {
                    return TokenKind::Annotation;
                }
                if ($this->namesField($word, $code, $start, $after, $afterKeyword)) {
                    return TokenKind::Property;
                }
            }
            $key = $cfg->caseSensitive ? $word : strtolower($word);
            // `flex: 1` names the property; `display: flex` uses the word as a value.
            if ($cfg->propertyNames !== [] && array_key_exists($key, $cfg->propertyNames) && ($code[$after + strspn($code, " \t", $after)] ?? '') === ':') {
                return TokenKind::Property;
            }
            $kind = $cfg->lookup[$key] ?? null;
            if ($kind !== null) {
                return $kind;
            }
            if ($cfg->softKeywordNames !== [] && array_key_exists($key, $cfg->softKeywordNames) && $this->opensBlock($code, $start, $after)) {
                return TokenKind::Keyword;
            }
            // `sorted(xs, key=len)`: an argument name, never `a == b` and never an assignment.
            if ($cfg->keywordArguments && ($code[$after] ?? '') === '=' && ($code[$after + 1] ?? '') !== '=') {
                $before = $this->previousSignificant($code, $start);
                if ($before >= 0 && ($code[$before] === '(' || $code[$before] === ',')) {
                    return TokenKind::Variable;
                }
            }
        } elseif ($cfg->memberKeywords !== [] && in_array($word, $cfg->memberKeywords, true)) {
            return TokenKind::Keyword;
        }

        // A capitalized name is a type/constructor even when called (`new Widget()`),
        // so this wins over the function-call heuristic below.
        if ($word[0] >= 'A' && $word[0] <= 'Z' && ($cfg->capitalizedTypes || $cfg->upperCaseConstants)) {
            // `MAX_SIZE`, `PI`: no lowercase letter in two or more bytes.
            // Not when it is called or opens a path: `URL(…)` and `HTTP::get()` name a type.
            if (
                $cfg->upperCaseConstants
                && ($after - $start) > 1
                && strcspn($word, 'abcdefghijklmnopqrstuvwxyz') === ($after - $start)
                && ($code[$after] ?? '') !== '('
                && substr_compare($code, '::', $after, 2) !== 0
            ) {
                return TokenKind::Constant;
            }
            // Where members are capitalized (C#), `invoice.Total` is a property like any other member.
            if ($cfg->capitalizedCalls && $isMember && ($code[$after] ?? '') !== '(') {
                return TokenKind::Property;
            }
            // `Console.WriteLine(…)` is a call where methods are capitalized; `new Widget(…)` still names a type.
            if ($cfg->capitalizedCalls && ($code[$after] ?? '') === '(') {
                $before = $this->previousSignificant($code, $start);
                if ($before < 2 || substr_compare($code, 'new', $before - 2, 3) !== 0) {
                    return TokenKind::Function;
                }
            }
            if ($cfg->capitalizedTypes) {
                return TokenKind::Type;
            }
        }

        // `std::string`, `fs::read`: what a path goes through is a namespace or a type.
        if ($cfg->pathQualifiers && substr_compare($code, '::', $after, 2) === 0) {
            return TokenKind::Type;
        }

        // `bucket = "assets"`: an attribute, when the name opens the line or follows `{` or `,`.
        if ($cfg->equalsNames && ! $isMember) {
            $equals = $after + strspn($code, " \t", $after);
            if (($code[$equals] ?? '') === '=' && ! str_contains('=>~', $code[$equals + 1] ?? ' ')) {
                $before = $this->previousSignificant($code, $start);
                if ($before < 0 || str_contains('{,', $code[$before]) || strcspn($code, "\n", $before, $start - $before) < ($start - $before)) {
                    return TokenKind::Property;
                }
            }
        }

        // `o.total`: the table, or its alias.
        if ($cfg->qualifierTypes && ! $isMember && ($code[$after] ?? '') === '.' && str_contains($this->identStart, $code[$after + 1] ?? ' ')) {
            return TokenKind::Type;
        }

        // `println!(…)`, `vec![…]`: a name with a bang directly before a bracket is a macro call.
        if ($cfg->macroBang && ($code[$after] ?? '') === '!' && str_contains('([{', $code[$after + 1] ?? ' ')) {
            return TokenKind::Function;
        }

        if ($cfg->functionCalls) {
            $next = $after + strspn($code, " \t", $after);
            if (($code[$next] ?? '') === '(' || $isMember && $cfg->blockCalls && ($code[$next] ?? '') === '{') {
                return TokenKind::Function;
            }
        }

        return $isMember && $cfg->memberProperties || $cfg->bareNamesAreProperties ? TokenKind::Property : TokenKind::Plain;
    }

    /**
     * Whether a name directly before a single colon stands where a field, a parameter
     * or a key can: `readonly x: number`, `(other: Point)`, `{ x: 0 }`, `name?: string`,
     * `[key: string]`.
     * A ternary branch is written with a space before its colon, and follows `?`.
     */
    private function namesField(string $word, string $code, int $start, int $after, bool $afterKeyword): bool
    {
        $colon = ($code[$after] ?? '') === '?' ? $after + 1 : $after;
        // Not a path (`a::b`) and not a short assignment (`x:=1`).
        if (($code[$colon] ?? '') !== ':' || str_contains(':=', $code[$colon + 1] ?? ' ')) {
            return false;
        }
        // `default:` is the switch label; where lifetimes exist (Rust) a capitalized name is a bounded type (`T: Display`).
        if ($word === 'default' || $this->config->lifetimes && $word[0] >= 'A' && $word[0] <= 'Z') {
            return false;
        }
        if ($afterKeyword) {
            // `struct Point: Equatable`, `where T: Display`: a capitalized name after a keyword is a type.
            return $word[0] < 'A' || $word[0] > 'Z';
        }
        // `outer: for (…)` is a label: no value starts with a loop or a switch.
        $value = $colon + 1 + strspn($code, " \t\n", $colon + 1, 64);
        foreach (['for', 'while', 'do', 'switch'] as $statement) {
            if (substr_compare($code, $statement, $value, strlen($statement)) === 0 && strspn($code, $this->identChars, $value + strlen($statement), 1) === 0) {
                return false;
            }
        }

        $before = $this->previousSignificant($code, $start);
        if ($before < 0 || str_contains('(,{;[', $code[$before])) {
            return true;
        }

        // First on its line, as a member of a class or interface written without semicolons.
        // Only the gap before the name is searched: a search to the end would make `a: a: a: …` quadratic.
        return $code[$before] !== '?' && strcspn($code, "\n", $before, $start - $before) < ($start - $before);
    }

    /**
     * Every name the input declares as a type: `type Name …` at the start of a line,
     * and each name that starts a line of a `type ( … )` group. Found before
     * tokenizing so that a use above its declaration is a type as well.
     *
     * @return array<string, true>
     */
    private function declaredTypes(string $code): array
    {
        $declared = [];
        if ($this->declarationPattern === '') {
            return $declared;
        }
        if (! preg_match_all($this->declarationPattern, $code, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return $declared;
        }
        // Only a comment or string that spans lines can hide a line that looks like a declaration.
        $cfg = $this->config;
        $openers = [...$cfg->rawStrings, ...$cfg->multilineStrings, ...array_column($cfg->blockComments, 0), ...($cfg->docComment === null ? [] : [$cfg->docComment[0]])];
        $hidden = [];
        foreach ($openers as $opener) {
            if (! str_contains($code, $opener)) {
                continue;
            }
            $hidden = $this->hiddenOffsets($code, array_map(static fn (array $match): int => $match[0][1], $matches));
            break;
        }

        $len = strlen($code);
        $groupEnd = 0;
        foreach ($matches as $match) {
            if ($match[0][1] < $groupEnd || array_key_exists($match[0][1], $hidden)) {
                continue; // inside a group that was already read, or inside a comment or string
            }
            if (array_key_exists(2, $match)) {
                $declared[$match[2][0]] = true;
                continue;
            }

            // A group: one declaration per line until the closing parenthesis; lines inside a body are skipped.
            $depth = 0;
            $line = strpos($code, "\n", $match[1][1]);
            while ($line !== false) {
                $at = $line + 1 + strspn($code, " \t", $line + 1);
                if ($depth === 0 && ($code[$at] ?? ')') === ')') {
                    break;
                }
                $name = strspn($code, $this->identChars, $at);
                if ($depth === 0 && $name > 0 && str_contains(" \t[", $code[$at + $name] ?? "\n")) {
                    $declared[substr($code, $at, $name)] = true;
                }
                $line = strpos($code, "\n", $at);
                $text = substr($code, $at, ($line === false ? $len : $line) - $at);
                $depth = max(0, $depth + substr_count($text, '{') - substr_count($text, '}'));
            }
            $groupEnd = $line === false ? $len : $line;
        }

        return $declared;
    }

    /**
     * Whether each declaration found at $offsets (ascending) really is one: not a line
     * inside a comment or a string that spans lines. The input is walked once, from
     * one comment or string opener to the next, with the scanner's own rules.
     *
     * @param list<int> $offsets
     * @return array<int, true> the offsets that are hidden
     */
    private function hiddenOffsets(string $code, array $offsets): array
    {
        $hidden = [];
        $sink = new class implements Renderer {
            public function open(): void {}

            public function write(TokenKind $kind, string $text): void {}

            public function flush(): string
            {
                return '';
            }
        };

        $len = strlen($code);
        $last = $offsets[count($offsets) - 1];
        $next = 0;
        $noRegexBefore = 0;
        $noAttributeBefore = 0;
        $noLineBreakFrom = $len + 1;
        $lineBreaks = [];
        $i = 0;
        while ($i < $last) {
            $i += strcspn($code, $this->special, $i);
            if ($i >= $last) {
                break;
            }
            $tag = null;
            $end = $this->consumeSpecial($code, $i, $len, -1, $noRegexBefore, $noAttributeBefore, $noLineBreakFrom, $sink, $tag, $lineBreaks);
            while (array_key_exists($next, $offsets) && $offsets[$next] <= $i) {
                $next++;
            }
            while (array_key_exists($next, $offsets) && $offsets[$next] < $end) {
                $hidden[$offsets[$next]] = true;
                $next++;
            }
            $i = max($end, $i + 1);
        }

        return $hidden;
    }

    /**
     * CSS names that the word lists cannot place: custom properties, selectors, and
     * property names the config does not list. Null leaves the word to the lists.
     */
    private function classifyCss(string $word, string $code, int $start, int $after, bool $isMember): ?TokenKind
    {
        // `--accent: …` and `var(--accent)`.
        // Not the modifier of a nested selector: `&--ghost`.
        if ($word[0] === '-' && ($word[1] ?? '') === '-' && ($code[$start - 1] ?? '') !== '&') {
            return TokenKind::Variable;
        }
        // `@media`, `@include`, `@tailwind`, `!important`, `!default`: listed or not.
        if ($word[0] === '@' || $word[0] === '!') {
            return strlen($word) > 1 ? TokenKind::Keyword : null;
        }
        // `.card`: nothing else in a stylesheet follows a dot, but a module function: `color.adjust(…)`.
        if ($isMember) {
            return ($code[$after] ?? '') === '(' ? TokenKind::Function : TokenKind::Tag;
        }
        // `input[type=text]`.
        if ($start > 0 && $code[$start - 1] === '[') {
            return TokenKind::AttributeName;
        }

        // A listed word keeps its meaning unless it is marked as a selector part: `a:hover`, `#main`.
        $listed = array_key_exists(strtolower($word), $this->config->lookup);
        if ($listed && ! str_contains('#:', $code[$start - 1] ?? ' ')) {
            return null;
        }
        // `body`, `li`, and the marked parts above, when a rule's `{` follows.
        if ($this->opensRule($code, $start, $after)) {
            return TokenKind::Tag;
        }

        // `scroll-behavior: smooth`: an unlisted name before the colon of a declaration.
        return ! $listed && ($code[$after + strspn($code, " \t", $after)] ?? '') === ':' ? TokenKind::Property : null;
    }

    /**
     * Whether the name at $start…$end is part of a selector: the next structural byte
     * is the `{` of a rule, and the statement is not an at-rule (`@media (…) {`).
     */
    private function opensRule(string $code, int $start, int $end): bool
    {
        $next = $end + strcspn($code, '{};', $end, 200);
        if (($code[$next] ?? '') !== '{') {
            return false;
        }

        $from = max(0, $start - 200);
        $before = substr($code, $from, $start - $from);
        $cut = max(strrpos($before, '{'), strrpos($before, '}'), strrpos($before, ';'));
        $first = $cut === false ? 0 : $cut + 1;
        $first += strspn($before, " \t\n\r", $first);

        return ($before[$first] ?? '') !== '@';
    }

    /**
     * Whether a soft keyword at $start opens a block statement: it is the first word
     * on its line, a subject follows it, and the line ends with a colon
     * (`match command:`), so `match = pattern.match(line)` stays a name.
     */
    private function opensBlock(string $code, int $start, int $after): bool
    {
        $lineStart = $start;
        while ($lineStart > 0 && ($code[$lineStart - 1] === ' ' || $code[$lineStart - 1] === "\t")) {
            $lineStart--;
        }
        if ($lineStart > 0 && $code[$lineStart - 1] !== "\n") {
            return false;
        }

        $next = $code[$after + strspn($code, " \t", $after)] ?? "\n";
        if (str_contains("=.,:)]\n", $next)) {
            return false;
        }

        $line = substr($code, $after, strcspn($code, "\n", $after));
        $comment = strrpos($line, '#');
        if ($comment !== false && str_ends_with(rtrim(substr($line, 0, $comment)), ':')) {
            return true;
        }

        return str_ends_with(rtrim($line), ':');
    }

    /** Whether an `@` at $pos can open a decorator: nothing that ends a value precedes it on its line. */
    private function decoratorMayStart(string $code, int $pos): bool
    {
        $before = $pos - 1;
        while ($before >= 0 && ($code[$before] === ' ' || $code[$before] === "\t")) {
            $before--;
        }

        return $before < 0 || ! str_contains($this->identChars . ')]}"\'`', $code[$before]);
    }

    /** A block comment; where comments nest, up to the closer that matches its opener. */
    private function consumeComment(string $code, int $pos, int $len, string $open, string $close, TokenKind $kind, Renderer $out): int
    {
        if (! $this->config->nestedComments) {
            $closeAt = strpos($code, $close, $pos + strlen($open));
            $end = $closeAt === false ? $len : $closeAt + strlen($close);
            CommentScan::write($out, substr($code, $pos, $end - $pos), $kind, $this->config->docDialect);

            return $end;
        }

        $nested = substr($open, 0, 2); // `/**` nests as `/*`
        $depth = 1;
        $i = $pos + strlen($open);
        $end = $len;
        $opensAt = -1;
        while ($depth > 0) {
            $closesAt = strpos($code, $close, $i);
            if ($closesAt === false) {
                break;
            }
            // The next opener is looked up again only once the scan has passed the last one found.
            if ($opensAt !== false && $opensAt < $i) {
                $opensAt = strpos($code, $nested, $i);
            }
            if ($opensAt !== false && $opensAt < $closesAt) {
                $depth++;
                $i = $opensAt + strlen($nested);
                continue;
            }
            $depth--;
            $i = $closesAt + strlen($close);
            $end = $depth === 0 ? $i : $len;
        }
        CommentScan::write($out, substr($code, $pos, $end - $pos), $kind, $this->config->docDialect);

        return $end;
    }

    /**
     * A heredoc: the opener (`<<~SQL`) as a string, the rest of its line as code, then
     * the body up to the line that reads the identifier — interpolated unless the
     * identifier is in single quotes. Left open, the body runs to the end of the input.
     * Returns $pos when no heredoc opens here (`a << B`, `x <<y`).
     */
    private function consumeHeredoc(string $code, int $pos, int $len, int &$noLineBreakFrom, Renderer $out): int
    {
        if (! preg_match(self::HEREDOC . 'A', $code, $match, 0, $pos) || ! self::opensHeredoc($match)) {
            return $pos;
        }
        if ($pos > 0 && str_contains($this->identChars . ')]', $code[$pos - 1])) {
            return $pos;
        }
        $out->write(TokenKind::String, $match[0]);
        $after = $pos + strlen($match[0]);
        // Many openers on a last line without a break would each search to the end; one search is enough.
        $lineEnd = $after >= $noLineBreakFrom ? false : strpos($code, "\n", $after);
        if ($lineEnd === false) {
            $noLineBreakFrom = min($noLineBreakFrom, $after);

            return $after;
        }

        // Further openers on the line queue their bodies behind this one: `call(<<~A, <<~B)`.
        $openers = [$match];
        $rest = substr($code, $after, $lineEnd - $after);
        if ($rest !== '') {
            preg_match_all(self::HEREDOC, $rest, $more, PREG_SET_ORDER);
            $openers = [...$openers, ...array_filter($more, self::opensHeredoc(...))];
            // An opener in there finds no next line, so it starts no body of its own.
            $this->tokenize($rest, $out);
        }

        $from = $lineEnd;
        foreach ($openers as [, , $quote, $id]) {
            $closed = preg_match('/^[ \t]*' . $id . '[ \t]*\r?$/m', $code, $terminator, PREG_OFFSET_CAPTURE, $from + 1) === 1;
            $end = $closed ? $terminator[0][1] + strlen(rtrim($terminator[0][0], "\r")) : $len;
            // `<<~SQL`: the body is SQL, the terminator line a string.
            $grammar = RunRecorder::canNest() ? EmbeddedCode::grammar($this->languages, $id) : null;
            if ($grammar !== null) {
                $this->embedHeredoc($grammar, $code, $from, $closed ? $terminator[0][1] : $len, $end, $quote !== "'", $out);
                $from = $end;
                if ($end >= $len) {
                    break;
                }
                continue;
            }
            $body = substr($code, $from, $end - $from);
            if ($quote === "'") {
                $out->write(TokenKind::String, $body);
            } else {
                $this->consumeQuoted($body, 0, strlen($body), 0, '', $this->config->escape, false, $this->config->interpolation !== null, $out);
            }
            $from = $end;
            if ($end >= $len) {
                break;
            }
        }

        return $from;
    }

    /**
     * A heredoc body whose label names a language, from the line break at $from to
     * its terminator line at $terminator, which ends at $end: the line break and the
     * terminator as strings, the lines between as code, with their interpolations
     * as this language's code when $interpolate.
     */
    private function embedHeredoc(Grammar $grammar, string $code, int $from, int $terminator, int $end, bool $interpolate, Renderer $out): void
    {
        $start = min($from + strcspn($code, "\n", $from) + 1, $terminator);
        if ($start > $from) {
            $out->write(TokenKind::String, substr($code, $from, $start - $from));
        }
        $content = substr($code, $start, $terminator - $start);
        $holes = [];
        if ($interpolate && $this->config->interpolation !== null && $content !== '') {
            $recorder = new RunRecorder();
            $spans = [];
            RunRecorder::nest(function () use ($content, $recorder, &$spans): int {
                return $this->consumeQuoted($content, 0, strlen($content), 0, '', $this->config->escape, false, true, $recorder, holes: $spans);
            });
            $holes = $recorder->holes(0, $spans);
        }
        EmbeddedCode::write($grammar, $content, 0, strlen($content), $out, $holes);
        if ($end > $terminator) {
            $out->write(TokenKind::String, substr($code, $terminator, $end - $terminator));
        }
    }

    /**
     * Whether a match of {@see HEREDOC} is an opener rather than a shift: it has a
     * `-` or `~`, a quoted identifier, or an identifier in upper case.
     *
     * @param array<int, string> $match
     */
    private static function opensHeredoc(array $match): bool
    {
        return $match[1] !== '' || $match[2] !== '' || strtoupper($match[3]) === $match[3];
    }

    /**
     * A percent literal: `%w[a b]`, `%i(a b)`, `%q{…}`, `%r{…}i`, `%(…)`. Bracket
     * delimiters nest. Returns $pos when the `%` is an operator.
     */
    private function consumePercent(string $code, int $pos, int $len, int $keywordEnd, Renderer $out): int
    {
        $type = $code[$pos + 1] ?? '';
        $at = $pos + 1;
        if ($type !== '' && str_contains('wWiIqQrsx', $type)) {
            $at++;
            // Directly after a value it is a modulo: `count%width`.
            if ($pos > 0 && str_contains($this->identChars . ')]', $code[$pos - 1])) {
                return $pos;
            }
        } elseif (! str_contains('([{<', $type === '' ? ' ' : $type) || ! $this->regexMayStart($code, $pos, $keywordEnd)) {
            return $pos;
        }
        $open = $code[$at] ?? '';
        $close = self::PERCENT_CLOSERS[$open] ?? null;
        if ($close === null) {
            return $pos;
        }

        $mask = $open . $close . '\\';
        $depth = 1;
        $i = $at + 1;
        while ($i < $len && $depth > 0) {
            $i += strcspn($code, $mask, $i);
            if ($i >= $len) {
                break;
            }
            $char = $code[$i];
            if ($char === '\\') {
                $i += 2;
                continue;
            }
            $depth += $char === $close ? -1 : 1;
            $i++;
        }
        $end = min($i, $len);
        if ($type === 'r') {
            $end += strspn($code, 'imxounse', $end);
            // `%r{\d+}i`: the pattern between the delimiters.
            $grammar = $depth === 0 && ($i - $at) > 2 ? EmbeddedCode::grammar($this->languages, 'regex') : null;
            if ($grammar !== null) {
                $out->write(TokenKind::String, substr($code, $pos, $at + 1 - $pos));
                EmbeddedCode::write($grammar, $code, $at + 1, $i - 1, $out);
                $out->write(TokenKind::String, substr($code, $i - 1, $end - $i + 1));

                return $end;
            }
        }
        $out->write(TokenKind::String, substr($code, $pos, $end - $pos));

        return $end;
    }

    /**
     * The names the input declares with `typedef …;` (the last name of each
     * declarator, or the one in `(*name)(…)`) and with `using name = …;`.
     *
     * @return array<string, true>
     */
    private function typedefNames(string $code): array
    {
        if (! preg_match_all('/\b(?:typedef\b|using\s+([A-Za-z_][A-Za-z0-9_]*)\s*=)/', $code, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return [];
        }
        $hidden = $this->hiddenOffsets($code, array_map(static fn (array $match): int => $match[0][1], $matches));

        $names = [];
        $len = strlen($code);
        $readUntil = 0;
        foreach ($matches as $match) {
            $at = $match[0][1];
            if ($at < $readUntil || array_key_exists($at, $hidden)) {
                continue;
            }
            if (array_key_exists(1, $match)) {
                $names[$match[1][0]] = true;
                continue;
            }

            // The declaration ends at the first `;` outside braces: a struct body has its own.
            $depth = 0;
            $i = $at + 7;
            while ($i < $len) {
                $i += strcspn($code, '{};', $i);
                $char = $code[$i] ?? ';';
                if ($char === ';' && $depth === 0) {
                    break;
                }
                $depth += match ($char) {
                    '{' => 1,
                    '}' => -1,
                    default => 0,
                };
                $i++;
            }
            $readUntil = $i;
            if ($i >= $len) {
                break; // never closed: nothing after it is a declaration either
            }

            $text = substr($code, $at + 7, $i - $at - 7);
            $brace = strrpos($text, '}');
            $text = $brace === false ? $text : substr($text, $brace + 1);
            if (preg_match('/\(\s*\*\s*([A-Za-z_][A-Za-z0-9_]*)\s*\)\s*\(/', $text, $pointer)) {
                $names[$pointer[1]] = true;
                continue;
            }
            foreach (explode(',', $text) as $declarator) {
                if (! preg_match('/([A-Za-z_][A-Za-z0-9_]*)\s*(?:\[[^\]]*\]\s*)*$/', $declarator, $name) || array_key_exists($name[1], $this->config->lookup)) {
                    continue;
                }
                $names[$name[1]] = true;
            }
        }

        return $names;
    }

    /** @param list<string> $suffixes */
    private static function endsWithAny(string $word, array $suffixes): bool
    {
        foreach ($suffixes as $suffix) {
            if (str_ends_with($word, $suffix) && strlen($word) > strlen($suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A construct that runs from an opener to its closer and may span lines: a
     * block comment or a multi-line string. Left open, it runs to the end of input.
     * With $closeAtRunEnd, more copies of the closer's byte directly after it belong to
     * the text: `"""a "b""""` closes after the fourth quote.
     */
    private function consumeDelimited(
        string $code,
        int $pos,
        int $len,
        int $openLen,
        string $close,
        string $escape,
        TokenKind $kind,
        Renderer $out,
        bool $closeAtRunEnd = false,
    ): int {
        $i = min($pos + $openLen, $len);
        if ($escape === '') {
            $closeAt = strpos($code, $close, $i);
            $end = $closeAt === false ? $len : $closeAt + strlen($close);
            if ($closeAtRunEnd && $closeAt !== false) {
                $end += strspn($code, $close[0], $end);
            }
        } else {
            $end = $len;
            $mask = $close[0] . $escape;
            while ($i < $len) {
                $i += strcspn($code, $mask, $i);
                if ($i >= $len) {
                    break;
                }
                if ($code[$i] === $escape) {
                    $i += 2; // skip the escaped byte
                    continue;
                }
                if (substr_compare($code, $close, $i, strlen($close)) === 0) {
                    $end = $i + strlen($close);
                    break;
                }
                $i++;
            }
        }
        $out->write($kind, substr($code, $pos, $end - $pos));

        return $end;
    }

    /**
     * PostgreSQL's dollar forms, where no name runs into the `$`: `$$…$$` and
     * `$tag$…$tag$` are strings without escapes, left open to the end of the input,
     * and `$1` is a parameter of the statement. Returns $pos when neither starts here.
     */
    private function consumeDollar(string $code, int $pos, int $len, Renderer $out): int
    {
        // `a$b` is one name in PostgreSQL, and a `$` inside one starts nothing.
        if ($pos > 0 && (str_contains($this->identChars, $code[$pos - 1]) || $code[$pos - 1] === '$')) {
            return $pos;
        }
        $digits = strspn($code, self::DIGITS, $pos + 1);
        if ($digits > 0) {
            $out->write(TokenKind::Variable, substr($code, $pos, $digits + 1));

            return $pos + 1 + $digits;
        }
        $tag = strspn($code, $this->identChars, $pos + 1);
        if (($code[$pos + 1 + $tag] ?? '') !== '$' || $tag > 0 && ! str_contains($this->identStart, $code[$pos + 1])) {
            return $pos;
        }
        // MySQL's `DELIMITER $$ … END $$` ends statements with it.
        $word = $this->wordBefore($code, $pos);
        if ($word < $pos && in_array(strtolower(substr($code, $word, $this->previousSignificant($code, $pos) + 1 - $word)), self::STATEMENT_DELIMITER_WORDS, true)) {
            return $pos;
        }

        return $this->consumeDelimited($code, $pos, $len, $tag + 2, substr($code, $pos, $tag + 2), '', TokenKind::String, $out);
    }

    /**
     * The end of a raw string whose delimiter starts at $at, after the quote:
     * `R"tag(a "b" )" c)tag"` closes at `)tag"`, and left open runs to the end of
     * the input. -1 when no `(` ends a delimiter of the bytes one may hold within
     * {@see MAX_RAW_DELIMITER} of the quote.
     */
    private static function delimitedRawEnd(string $code, int $at, int $len): int
    {
        $delimiter = strcspn($code, " ()\\\t\v\f\r\n", $at, self::MAX_RAW_DELIMITER + 1);
        if ($delimiter > self::MAX_RAW_DELIMITER || ($code[$at + $delimiter] ?? '') !== '(') {
            return -1;
        }
        $close = ')' . substr($code, $at, $delimiter) . '"';
        $closeAt = strpos($code, $close, $at + $delimiter + 1);

        return $closeAt === false ? $len : $closeAt + strlen($close);
    }

    /** A single-line string. Left open, it stops at the newline so it never runs away. */
    private function consumeString(string $code, int $pos, int $len, string $delimiter, Renderer $out): int
    {
        $mask = $delimiter . "\n" . $this->config->escape;
        $escape = $this->config->escape;
        $i = $pos + 1;
        while ($i < $len) {
            $i += strcspn($code, $mask, $i);
            if ($i >= $len) {
                break;
            }
            $char = $code[$i];
            if ($char === $delimiter) {
                $i++;
                break;
            }
            if ($char === "\n") {
                break;
            }
            $i += 2; // skip the escaped byte (a backslash before the newline continues the string)
        }
        $end = min($i, $len);
        $this->writeString(substr($code, $pos, $end - $pos), $escape, $out);

        return $end;
    }

    /**
     * A single quote where labels exist (Rust): `'a'`, `'\n'`, `'\u{1F600}'` and `'é'`
     * are character literals; `'a` and `'static` with no closing quote are labels.
     */
    private function consumeQuoteOrLabel(string $code, int $pos, int $len, Renderer $out): int
    {
        $next = $code[$pos + 1] ?? '';
        if ($next === '\\') {
            // An escape: closes at the next quote on this line, a few bytes away at most.
            $close = min($pos + 3, $len);
            $close += strcspn($code, "'\n", $close, 12);
            $end = ($code[$close] ?? '') === "'" ? $close + 1 : $pos + 1;
        } else {
            // One character — up to four bytes of UTF-8 — and the closing quote.
            $width = $next >= "\x80" ? max(1, strspn($code, self::CONTINUATION, $pos + 2, 3) + 1) : 1;
            $end = $next !== '' && $next !== "\n" && $next !== "'" && ($code[$pos + 1 + $width] ?? '') === "'" ? $pos + 2 + $width : $pos + 1;
        }
        if ($end > ($pos + 1)) {
            $out->write(TokenKind::String, substr($code, $pos, $end - $pos));

            return $end;
        }

        $name = strspn($code, $this->identChars, $pos + 1);
        $out->write($name > 0 ? TokenKind::Annotation : TokenKind::Plain, substr($code, $pos, $name + 1));

        return $pos + $name + 1;
    }

    /**
     * A regex literal `/…/flags` on one line, honoring `\/` and `[/]`. Returns the new
     * position, or minus the offset where the line ended without a closing slash.
     */
    private function consumeRegex(string $code, int $pos, int $len, Renderer $out): int
    {
        $i = $pos + 1;
        $inClass = false;
        while ($i < $len) {
            $i += strcspn($code, "/\\[]\n", $i);
            if ($i >= $len || $code[$i] === "\n") {
                break;
            }
            $char = $code[$i];
            if ($char === '\\') {
                if (($code[$i + 1] ?? "\n") === "\n") {
                    $i++;
                    break;
                }
                $i += 2;
                continue;
            }
            if ($char === '[') {
                $inClass = true;
            } elseif ($char === ']') {
                $inClass = false;
            } elseif (! $inClass) {
                $end = $i + 1;
                $end += strspn($code, 'abcdefghijklmnopqrstuvwxyz', $end);
                $grammar = $i > ($pos + 1) ? EmbeddedCode::grammar($this->languages, 'regex') : null;
                if ($grammar === null) {
                    $out->write(TokenKind::String, substr($code, $pos, $end - $pos));

                    return $end;
                }
                $out->write(TokenKind::String, '/');
                EmbeddedCode::write($grammar, $code, $pos + 1, $i, $out);
                $out->write(TokenKind::String, substr($code, $i, $end - $i));

                return $end;
            }
            $i++;
        }

        return -max(1, min($i, $len));
    }

    private static function isDigit(string $char): bool
    {
        return $char !== '' && $char >= '0' && $char <= '9';
    }

    private function scanNumber(string $code, int $pos, int $len): int
    {
        $i = $pos;

        if ($code[$i] === '0' && ($i + 1) < $len) {
            $radix = match ($code[$i + 1]) {
                'x', 'X' => '0123456789abcdefABCDEF_',
                'b', 'B' => '01_',
                'o', 'O' => '01234567_',
                default => null,
            };
            if ($radix !== null && strspn($code, $radix, $i + 2) !== 0) {
                $hex = $code[$i + 1] === 'x' || $code[$i + 1] === 'X';
                $i += 2;
                $i += strspn($code, $radix, $i);
                // Hexadecimal floating-point literals: `0x1.fp3`, `0x1.8p-2` (C, C++, Go, Zig, Java, Swift).
                if ($hex && $i < $len && $code[$i] === '.' && strspn($code, $radix, $i + 1) > 0) {
                    $i += 1 + strspn($code, $radix, $i + 1);
                }
                if ($hex && $i < $len && ($code[$i] === 'p' || $code[$i] === 'P')) {
                    $j = $i + 1;
                    if ($j < $len && ($code[$j] === '+' || $code[$j] === '-')) {
                        $j++;
                    }
                    if ($j < $len && self::isDigit($code[$j])) {
                        $i = $j + strspn($code, '0123456789_', $j);
                    }
                }
                $i += strspn($code, $this->config->numberSuffixes, $i); // 0xFFn, 0xFF_u32

                return $i - $pos;
            }
        }

        $i += strspn($code, '0123456789_', $i);
        if ($i < $len && $code[$i] === '.' && self::isDigit($code[$i + 1] ?? '')) {
            $i++;
            $i += strspn($code, '0123456789_', $i);
        }
        if ($i < $len && ($code[$i] === 'e' || $code[$i] === 'E')) {
            $j = $i + 1;
            if ($j < $len && ($code[$j] === '+' || $code[$j] === '-')) {
                $j++;
            }
            if (self::isDigit($code[$j] ?? '')) {
                $i = $j + strspn($code, '0123456789_', $j);
            }
        }
        $i += strspn($code, $this->config->numberSuffixes, $i); // 10n, 1.5f, 8px, 50%

        return $i - $pos;
    }
}
