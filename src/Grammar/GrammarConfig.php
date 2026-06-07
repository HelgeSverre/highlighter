<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Exception\InvalidGrammarConfigException;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A declarative description of a language for {@see KeywordGrammar}. Adding a
 * language this way is pure data — no code, no subclass — just typed and
 * validated word lists, comment delimiters and string rules.
 *
 * Word lists are folded into a single {@see $lookup} hashmap in the constructor so
 * the scanner classifies an identifier with one O(1) `isset`, never a regex pass
 * per keyword.
 */
final class GrammarConfig
{
    /**
     * word => kind, built once from the keyword/type/constant/builtin lists.
     *
     * @var array<string, TokenKind>
     */
    public readonly array $lookup;

    /**
     * The set of bytes that may *begin* a token. The scanner uses it with
     * `strcspn` to skip whole runs of in-between text (whitespace, prose) in one
     * C-level call. Computed lazily via a property hook; the scanner reads it once.
     */
    public string $stopChars {
        get {
            $bytes =
                'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_'
                . $this->operatorChars
                . $this->punctuationChars
                . implode('', $this->stringDelimiters)
                . $this->extraIdentifierChars;

            foreach ($this->lineComments as $token) {
                $bytes .= $token[0];
            }
            foreach ($this->blockComments as [$open]) {
                $bytes .= $open[0];
            }
            if ($this->docComment !== null) {
                $bytes .= $this->docComment[0][0];
            }

            return count_chars($bytes, 3); // unique bytes only; order is irrelevant to strcspn.
        }
    }

    /**
     * @param list<string>               $keywords
     * @param list<string>               $types
     * @param list<string>               $constants
     * @param list<string>               $builtins         highlighted as function names
     * @param list<string>               $properties       highlighted as property names (e.g. CSS props)
     * @param list<string>               $lineComments     e.g. ['//', '#']
     * @param list<array{string,string}> $blockComments    e.g. [['/*', '*&#47;']]
     * @param array{string,string}|null  $docComment       open/close emitted as DocComment, e.g. ['/**', '*&#47;']
     * @param list<string>               $stringDelimiters single-char delimiters, e.g. ['"', "'", '`']
     */
    public function __construct(
        array $keywords = [],
        array $types = [],
        array $constants = [],
        array $builtins = [],
        array $properties = [],
        public readonly array $lineComments = ['//'],
        public readonly array $blockComments = [['/*', '*/']],
        public readonly ?array $docComment = ['/**', '*/'],
        public readonly array $stringDelimiters = ['"', "'"],
        public readonly string $escape = '\\',
        public readonly string $operatorChars = '+-*/%=<>!&|^~?:@',
        public readonly string $punctuationChars = '(){}[];,.',
        public readonly string $extraIdentifierChars = '',
        public readonly bool $caseSensitive = true,
        public readonly bool $numbers = true,
        public readonly bool $functionCalls = true,
        public readonly bool $capitalizedTypes = false,
    ) {
        $lookup = [];
        /** @var list<array{list<string>, TokenKind}> $groups */
        $groups = [
            [$keywords,   TokenKind::Keyword],
            [$types,      TokenKind::Type],
            [$constants,  TokenKind::Constant],
            [$builtins,   TokenKind::Function],
            [$properties, TokenKind::Property],
        ];
        foreach ($groups as [$words, $kind]) {
            foreach ($words as $word) {
                $lookup[$this->caseSensitive ? $word : strtolower($word)] = $kind;
            }
        }
        $this->lookup = $lookup;
    }

    /**
     * Build a config from a loosely-typed array — the "drop in a language without
     * touching PHP" entry point (e.g. decoded from JSON).
     *
     * @param array<string, mixed> $spec
     */
    public static function fromArray(array $spec): self
    {
        $allowed = [
            'keywords',
            'types',
            'constants',
            'builtins',
            'properties',
            'lineComments',
            'blockComments',
            'docComment',
            'stringDelimiters',
            'escape',
            'operatorChars',
            'punctuationChars',
            'extraIdentifierChars',
            'caseSensitive',
            'numbers',
            'functionCalls',
            'capitalizedTypes',
        ];
        $unknown = array_diff(array_keys($spec), $allowed);
        if ($unknown !== []) {
            throw InvalidGrammarConfigException::unknownKeys(array_values($unknown));
        }
        foreach ($spec['blockComments'] ?? [] as $pair) {
            if (! is_array($pair) || count($pair) !== 2) {
                throw InvalidGrammarConfigException::wrongType('blockComments', 'a list of [open, close] pairs');
            }
        }
        if (array_key_exists('docComment', $spec) && $spec['docComment'] !== null && (! is_array($spec['docComment']) || count($spec['docComment']) !== 2)) {
            throw InvalidGrammarConfigException::wrongType('docComment', 'null or an [open, close] pair');
        }

        return new self(
            keywords: $spec['keywords'] ?? [],
            types: $spec['types'] ?? [],
            constants: $spec['constants'] ?? [],
            builtins: $spec['builtins'] ?? [],
            properties: $spec['properties'] ?? [],
            lineComments: $spec['lineComments'] ?? ['//'],
            blockComments: $spec['blockComments'] ?? [['/*', '*/']],
            docComment: $spec['docComment'] ?? ['/**', '*/'],
            stringDelimiters: $spec['stringDelimiters'] ?? ['"', "'"],
            escape: $spec['escape'] ?? '\\',
            operatorChars: $spec['operatorChars'] ?? '+-*/%=<>!&|^~?:@',
            punctuationChars: $spec['punctuationChars'] ?? '(){}[];,.',
            extraIdentifierChars: $spec['extraIdentifierChars'] ?? '',
            caseSensitive: $spec['caseSensitive'] ?? true,
            numbers: $spec['numbers'] ?? true,
            functionCalls: $spec['functionCalls'] ?? true,
            capitalizedTypes: $spec['capitalizedTypes'] ?? false,
        );
    }

    public static function fromJson(string $json): self
    {
        /** @var array<string, mixed> $spec */
        $spec = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return self::fromArray($spec);
    }
}
