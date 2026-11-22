<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * The generic, config-driven scanner. One instance highlights any language a
 * {@see GrammarConfig} can describe.
 *
 * Single pass, allocation-light: `strcspn` skips runs of in-between text in one
 * call; `strspn`/`strpos`/`substr_compare` consume identifiers, numbers, operators,
 * strings and comments as whole runs; each run is streamed straight to the renderer.
 * No intermediate token objects, no per-keyword regex. Every input byte is emitted
 * exactly once.
 */
final class KeywordGrammar implements Grammar
{
    private const string LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_';

    private const string DIGITS = '0123456789';

    /** UTF-8 continuation bytes. */
    private const string CONTINUATION = "\x80\x81\x82\x83\x84\x85\x86\x87\x88\x89\x8a\x8b\x8c\x8d\x8e\x8f\x90\x91\x92\x93\x94\x95\x96\x97\x98\x99\x9a\x9b\x9c\x9d\x9e\x9f\xa0\xa1\xa2\xa3\xa4\xa5\xa6\xa7\xa8\xa9\xaa\xab\xac\xad\xae\xaf\xb0\xb1\xb2\xb3\xb4\xb5\xb6\xb7\xb8\xb9\xba\xbb\xbc\xbd\xbe\xbf";

    /** A `/` after one of these bytes (or a keyword, or nothing) starts a regex literal, not a division. */
    private const string REGEX_PRECEDERS = '(,=:[!&|?{;+-*~^';

    /** Keywords that are followed by a value, so a slash after one starts a regex (`return /re/`). */
    private const array REGEX_KEYWORDS = ['return', 'typeof', 'instanceof', 'new', 'delete', 'void', 'throw', 'case', 'do', 'else', 'yield', 'await'];

    /** JSX nested deeper than this (element in expression in element …) is left as plain text. */
    private const int MAX_JSX_DEPTH = 40;

    private int $jsxDepth = 0;

    /** Longest operator run emitted as one token; bounds the work per token on pathological input. */
    private const int MAX_OPERATOR_RUN = 32;

    /** Every byte an identifier may contain. */
    private readonly string $identChars;

    /** Bytes that may begin an identifier. */
    private readonly string $identStart;

    /** Every byte that may begin a token; `strcspn` skips everything else as plain text. */
    private readonly string $stopChars;

    /** Bytes that may begin a comment, string or regex — checked before the cheap branches. */
    private readonly string $special;

    /** @var list<string> comment openers, to cut an operator run short (`=// note`) */
    private readonly array $commentOpeners;

    public function __construct(
        private readonly GrammarConfig $config,
    ) {
        $this->identChars = self::LETTERS . self::DIGITS . $config->extraIdentifierChars;
        $this->identStart = self::LETTERS . $config->extraIdentifierChars;

        $openers = $config->lineComments;
        foreach ($config->blockComments as [$open]) {
            $openers[] = $open;
        }
        if ($config->docComment !== null) {
            $openers[] = $config->docComment[0];
        }
        $this->commentOpeners = $openers;

        $special = ($config->regexLiterals ? '/' : '') . ($config->lifetimes ? "'" : '');
        foreach ([...$openers, ...$config->stringDelimiters, ...$config->multilineStrings, ...$config->rawStrings] as $token) {
            $special .= $token[0];
        }
        $this->special = $special;

        // Unique bytes only; order is irrelevant to strcspn.
        $this->stopChars = count_chars($this->identChars . $config->operatorChars . $config->punctuationChars . $special, 3);
    }

    public function tokenize(string $code, Renderer $out): void
    {
        $cfg = $this->config;
        $ident = $this->identChars;
        $identStart = $this->identStart;
        $special = $this->special;
        $stop = $this->stopChars;
        $operators = $cfg->operatorChars;
        $len = strlen($code);
        $pos = 0;

        // Where the most recent value-taking keyword ended: `return /re/` is a regex, `x /re/` is not.
        $keywordEnd = -1;
        // A failed regex attempt found no closing slash before this offset; don't rescan.
        $noRegexBefore = 0;
        // Names declared as types throughout the input (Go `type`), and where the next declared name is expected.
        $hoisted = $cfg->hoistedTypes;
        $declared = $hoisted ? $this->declaredTypes($code) : [];
        $declareAt = -1;
        $declares = $cfg->typeDeclarators !== [];
        $fold = ! $cfg->caseSensitive;
        // Where the previous word began: a declarator directly inside a call's parentheses declares nothing.
        $lastWordAt = 0;
        // Where a declared function's name is expected, and where the last keyword other than `case` ended.
        $functionAt = -1;
        $modifierEnd = -1;
        $tracksKeywords = $cfg->typeDeclarators !== [] || $cfg->functionDeclarators !== [] || $cfg->colonNames;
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

            if ($special !== '' && str_contains($special, $char)) {
                $end = $this->consumeSpecial($code, $pos, $len, $keywordEnd, $noRegexBefore, $out);
                if ($end !== $pos) {
                    $pos = $end;
                    continue;
                }
            }

            // A leading minus on a number, where '-' is otherwise an identifier byte (CSS `-8px`).
            $numberAt = $pos;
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
                    $pos = $this->consumeDelimited($code, $pos, $len, $hashes + 2, $close, '', TokenKind::String, $out);
                    continue;
                }
            }

            // Identifiers / keywords.
            if ($numberAt === $pos && str_contains($identStart, $char)) {
                $wordLen = strspn($code, $ident, $pos);
                $word = substr($code, $pos, $wordLen);
                // `map.get(k)`: a name directly after a single dot is a member (`...rest` is not).
                $isMember = $pos > 0 && $code[$pos - 1] === '.' && ($code[$pos - 2] ?? '') !== '.';
                if ($declares) {
                    $key = $fold ? strtolower($word) : $word;
                    // The declared name, unless a listed word stands there (`join lateral (…)`).
                    $isDeclared = $pos === $declareAt && ! array_key_exists($key, $cfg->lookup);
                    if ($hoisted) {
                        if ($isDeclared) {
                            $declared[$key] = true;
                        }
                        $isDeclared = ! $isMember && array_key_exists($key, $declared);
                    }
                } else {
                    $isDeclared = false;
                }
                $kind = match (true) {
                    $pos === $functionAt => TokenKind::Function,
                    $isDeclared => TokenKind::Type,
                    default => $this->classify($word, $code, $pos, $pos + $wordLen, $isMember, $pos === $modifierEnd),
                };
                $out->write($kind, $word);
                $wordAt = $pos;
                $pos += $wordLen;
                if ($kind === TokenKind::Keyword) {
                    if ($tracksKeywords) {
                        $next = $pos + strspn($code, " \t", $pos);
                        $declarator = $declares && in_array($fold ? strtolower($word) : $word, $cfg->typeDeclarators, true);
                        if ($declarator && $lastWordAt > 0) {
                            $before = $this->previousSignificant($code, $lastWordAt);
                            $declarator = $before < 0 || $code[$before] !== '(';
                        }
                        $declareAt = $declarator ? $next : -1;
                        $functionAt = in_array($word, $cfg->functionDeclarators, true) ? $next : -1;
                        $modifierEnd = $word === 'case' ? -1 : $next;
                    }
                    if ($regexLiterals && in_array($word, self::REGEX_KEYWORDS, true)) {
                        $keywordEnd = $pos;
                    }
                }
                $lastWordAt = $wordAt;
                if ($rawArguments && ($code[$pos] ?? '') === '(' && in_array(strtolower($word), $cfg->rawArguments, true)) {
                    $pos = $this->consumeRawArgument($code, $pos, $out);
                }
                continue;
            }

            // Numbers.
            if ($numbers) {
                $first = $code[$numberAt];
                if ($first >= '0' && $first <= '9' || $first === '.' && self::isDigit($code[$numberAt + 1] ?? '')) {
                    $numLen = $numberAt - $pos + $this->scanNumber($code, $numberAt, $len);
                    $out->write(TokenKind::Number, substr($code, $pos, $numLen));
                    $pos += $numLen;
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
                $out->write(TokenKind::Operator, substr($code, $pos, $opLen));
                $pos += $opLen;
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
     * Try the constructs that share a first byte with operators and punctuation:
     * comments, strings and regex literals. Returns the new position, or $pos
     * unchanged when nothing matched.
     */
    private function consumeSpecial(string $code, int $pos, int $len, int $keywordEnd, int &$noRegexBefore, Renderer $out): int
    {
        $cfg = $this->config;

        // Line comments (before operators, since '/' is an operator byte).
        foreach ($cfg->lineComments as $token) {
            if (substr_compare($code, $token, $pos, strlen($token)) !== 0) {
                continue;
            }

            $end = $pos + strcspn($code, "\n", $pos);
            $out->write(TokenKind::Comment, substr($code, $pos, $end - $pos));

            return $end;
        }

        // Doc comment (a more specific block comment) before the generic block comment.
        if ($cfg->docComment !== null) {
            [$open, $close] = $cfg->docComment;
            $openLen = strlen($open);
            // '/**/' is an empty block comment, not a doc comment.
            if (substr_compare($code, $open, $pos, $openLen) === 0 && ($code[$pos + $openLen] ?? '') !== '/') {
                return $this->consumeDelimited($code, $pos, $len, $openLen, $close, '', TokenKind::DocComment, $out);
            }
        }

        foreach ($cfg->blockComments as [$open, $close]) {
            if (substr_compare($code, $open, $pos, strlen($open)) === 0) {
                return $this->consumeDelimited($code, $pos, $len, strlen($open), $close, '', TokenKind::Comment, $out);
            }
        }

        foreach ($cfg->rawStrings as $delimiter) {
            if (substr_compare($code, $delimiter, $pos, strlen($delimiter)) === 0) {
                return $this->consumeDelimited($code, $pos, $len, strlen($delimiter), $delimiter, '', TokenKind::String, $out);
            }
        }

        // Multi-line strings first, so `'''` wins over `'`.
        foreach ($cfg->multilineStrings as $delimiter) {
            if (substr_compare($code, $delimiter, $pos, strlen($delimiter)) === 0) {
                return $this->consumeDelimited($code, $pos, $len, strlen($delimiter), $delimiter, $cfg->escape, TokenKind::String, $out);
            }
        }

        $char = $code[$pos];
        if ($char === "'" && $cfg->lifetimes) {
            return $this->consumeQuoteOrLabel($code, $pos, $len, $out);
        }
        if (in_array($char, $cfg->stringDelimiters, true)) {
            return $this->consumeString($code, $pos, $len, $char, $out);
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
                $pos = $this->consumeJsxExpression($code, $pos, $len, $out);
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
                    $pos = $this->consumeJsxExpression($code, $pos, $len, $out);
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

    /** A `{…}` inside JSX: the braces as punctuation, the inside as code. */
    private function consumeJsxExpression(string $code, int $pos, int $len, Renderer $out): int
    {
        // Find the matching brace, skipping strings so a brace inside one does not count.
        $depth = 0;
        $i = $pos;
        while ($i < $len) {
            $i += strcspn($code, '{}"\'`', $i);
            if ($i >= $len) {
                break;
            }
            $char = $code[$i];
            if ($char === '{') {
                $depth++;
            } elseif ($char === '}') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            } else {
                // A string: jump to its closing quote, honoring backslash escapes.
                $i++;
                while ($i < $len && $code[$i] !== $char) {
                    $i += $code[$i] === '\\' ? 2 : 1 + strcspn($code, $char . '\\', $i + 1);
                }
            }
            $i++;
        }
        $end = min($i, $len);

        $out->write(TokenKind::Punctuation, '{');
        $inner = substr($code, $pos + 1, $end - $pos - 1);
        if ($inner !== '') {
            $this->jsxDepth++;
            try {
                $this->tokenize($inner, $out);
            } finally {
                $this->jsxDepth--;
            }
        }
        if ($end < $len) {
            $out->write(TokenKind::Punctuation, '}');
            $end++;
        }

        return $end;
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

    private function classify(string $word, string $code, int $start, int $after, bool $isMember, bool $afterKeyword = false): TokenKind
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
            if ($cfg->colonNames && ($follows === ':' || $follows === '?') && $this->namesField($word, $code, $start, $after, $afterKeyword)) {
                return TokenKind::Property;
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
        if ($cfg->capitalizedTypes && $word[0] >= 'A' && $word[0] <= 'Z') {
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

            return TokenKind::Type;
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
            if (($code[$next] ?? '') === '(') {
                return TokenKind::Function;
            }
        }

        return $isMember && $cfg->memberProperties ? TokenKind::Property : TokenKind::Plain;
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
        if (($code[$colon] ?? '') !== ':' || ($code[$colon + 1] ?? '') === ':') {
            return false;
        }
        // A capitalized name before a colon is a bounded type (`T: Display`); `default:` is the switch label.
        if ($word[0] >= 'A' && $word[0] <= 'Z' || $word === 'default') {
            return false;
        }
        if ($afterKeyword) {
            return true;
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
        $lineBreak = strpos($code, "\n", $before);

        return $code[$before] !== '?' && $lineBreak !== false && $lineBreak < $start;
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
        $len = strlen($code);
        foreach ($this->config->typeDeclarators as $keyword) {
            $pattern = '/^[ \t]*' . preg_quote($keyword, '/') . '(?:[ \t]*(\()|[ \t]+([A-Za-z_][A-Za-z0-9_]*))/m';
            if (! preg_match_all($pattern, $code, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                continue;
            }

            $groupEnd = 0;
            [$open, $close] = $this->config->blockComments[0] ?? ["\0", "\0"];
            $comment = strpos($code, $open);
            $commentEnd = -1; // where the comment at $comment ends, once looked up
            foreach ($matches as $match) {
                if ($match[0][1] < $groupEnd) {
                    continue; // inside a group that was already read
                }
                // Not a line of a block comment: walk the comments up to this match, once overall.
                $commented = false;
                while ($comment !== false && $comment < $match[0][1]) {
                    if ($commentEnd < 0) {
                        $closeAt = strpos($code, $close, $comment + strlen($open));
                        $commentEnd = $closeAt === false ? $len : $closeAt + strlen($close);
                    }
                    if ($match[0][1] < $commentEnd) {
                        $commented = true;
                        break;
                    }
                    $comment = strpos($code, $open, $commentEnd);
                    $commentEnd = -1;
                }
                if ($commented) {
                    continue;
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
        }

        return $declared;
    }

    /**
     * CSS names that the word lists cannot place: custom properties, selectors, and
     * property names the config does not list. Null leaves the word to the lists.
     */
    private function classifyCss(string $word, string $code, int $start, int $after, bool $isMember): ?TokenKind
    {
        // `--accent: …` and `var(--accent)`.
        if ($word[0] === '-' && ($word[1] ?? '') === '-') {
            return TokenKind::Variable;
        }
        if ($word[0] === '@' || $word[0] === '!') {
            return null;
        }
        // `.card`: nothing else in a stylesheet follows a dot.
        if ($isMember) {
            return TokenKind::Tag;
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

    /**
     * A construct that runs from an opener to its closer and may span lines: a
     * block comment or a multi-line string. Left open, it runs to the end of input.
     */
    private function consumeDelimited(string $code, int $pos, int $len, int $openLen, string $close, string $escape, TokenKind $kind, Renderer $out): int
    {
        $i = min($pos + $openLen, $len);
        if ($escape === '') {
            $closeAt = strpos($code, $close, $i);
            $end = $closeAt === false ? $len : $closeAt + strlen($close);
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
        $out->write(TokenKind::String, substr($code, $pos, $end - $pos));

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
                $out->write(TokenKind::String, substr($code, $pos, $end - $pos));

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
                $i += 2;
                $i += strspn($code, $radix, $i);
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
