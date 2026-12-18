<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

use function array_key_exists;
use function array_shift;
use function count;
use function in_array;
use function is_array;
use function ltrim;
use function min;
use function preg_match;
use function preg_match_all;
use function restore_error_handler;
use function set_error_handler;
use function str_contains;
use function strcspn;
use function strlen;
use function strpos;
use function strrchr;
use function strrpos;
use function strspn;
use function strtolower;
use function substr;
use function token_get_all;
use function trim;

use const T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG;
use const T_ATTRIBUTE;
use const T_CLOSE_TAG;
use const T_COMMENT;
use const T_CONSTANT_ENCAPSED_STRING;
use const T_CURLY_OPEN;
use const T_DNUMBER;
use const T_DOC_COMMENT;
use const T_DOLLAR_OPEN_CURLY_BRACES;
use const T_DOUBLE_COLON;
use const T_ENCAPSED_AND_WHITESPACE;
use const T_END_HEREDOC;
use const T_EXTENDS;
use const T_FN;
use const T_FUNCTION;
use const T_IMPLEMENTS;
use const T_INLINE_HTML;
use const T_INSTANCEOF;
use const T_LNUMBER;
use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;
use const T_NAME_RELATIVE;
use const T_NEW;
use const T_NS_SEPARATOR;
use const T_NULLSAFE_OBJECT_OPERATOR;
use const T_NUM_STRING;
use const T_OBJECT_OPERATOR;
use const T_OPEN_TAG;
use const T_OPEN_TAG_WITH_ECHO;
use const T_START_HEREDOC;
use const T_STRING;
use const T_STRING_VARNAME;
use const T_USE;
use const T_VARIABLE;
use const T_WHITESPACE;

/**
 * Highlights PHP using PHP's own lexer ({@see token_get_all()}) — where a correct
 * tokenizer already ships with the runtime, the modern move is to use it rather
 * than re-implement the grammar. We map the engine's tokens onto our semantic
 * {@see TokenKind} vocabulary and stream them to the renderer; the renderer and
 * theme stay identical to every other language.
 *
 * Snippets without an open tag are tokenized as if prefixed with `<?php`, so you
 * can highlight a bare function body. Tokenizing is lenient (no parse step), so
 * partial/invalid code still highlights.
 *
 * Given the registry, a heredoc or nowdoc whose label names a language
 * (`<<<SQL`, `<<<'HTML'`) is read as that language, its interpolations as PHP,
 * and so is the pattern in the first argument of a `preg_*` call: see {@see EmbeddedCode}.
 */
final class PhpLexer implements Grammar
{
    /**
     * Ids the lexer gives no token: a read-ahead marks a function's name and its
     * parameters with them, so classifying them costs nothing extra.
     */
    private const int DEFINITION = -1;

    private const int PARAMETER = -2;

    /** The tokens the loop writes itself, or not at all. */
    private const array RARE = [T_COMMENT => true, T_DOC_COMMENT => true, T_CONSTANT_ENCAPSED_STRING => true, T_ENCAPSED_AND_WHITESPACE => true];

    /** With the registry, the strings may hold code too. */
    private const array RARE_EMBEDDING = self::RARE + [T_START_HEREDOC => true];

    /** The functions whose first argument is a pattern. `preg_quote` takes text, and `preg_replace_callback_array` an array. */
    private const array PATTERN_FUNCTIONS = [
        'preg_match' => true,
        'preg_match_all' => true,
        'preg_replace' => true,
        'preg_replace_callback' => true,
        'preg_filter' => true,
        'preg_split' => true,
        'preg_grep' => true,
    ];

    /** The closing delimiter of a pattern, by its opening one where the two differ. */
    private const array BRACKET_DELIMITERS = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'];

    /** What may delimit a pattern: any byte but a letter, a digit, a backslash and whitespace. */
    private const string DELIMITER_BYTES = '/#~!@%|+,;:=`-_^*&.?(){}[]<>\'"';

    /** @var array<int, true> */
    private readonly array $rare;

    /** A parameter list longer than this many tokens is not one: it was never closed. */
    private const int MAX_LIST = 512;

    /** How many tokens the reads of parameter lists have looked at in this input, against {@see budgetAt()}. */
    private int $spent = 0;

    /** Names that read as types rather than plain identifiers. */
    private const array TYPE_NAMES = [
        'int' => true,
        'float' => true,
        'bool' => true,
        'string' => true,
        'array' => true,
        'object' => true,
        'callable' => true,
        'iterable' => true,
        'void' => true,
        'mixed' => true,
        'never' => true,
        'self' => true,
        'parent' => true,
        'false' => true,
        'true' => true,
        'null' => true,
    ];

    public function __construct(
        private readonly ?LanguageRegistry $languages = null,
    ) {
        $this->rare = $languages === null ? self::RARE : self::RARE_EMBEDDING;
    }

    public function tokenize(string $code, Renderer $out): void
    {
        // A heredoc of PHP inside PHP comes back to this instance.
        $outer = $this->spent;
        $this->spent = 0;
        try {
            $this->tokenizeCode($code, $out);
        } finally {
            $this->spent = $outer;
        }
    }

    private function tokenizeCode(string $code, Renderer $out): void
    {
        $prepended = ! $this->hasOpenTag($code);
        $tokens = $this->lexTemplate($prepended ? '<?php ' . $code : $code);

        // Drop the synthetic open tag we added for bare snippets.
        if ($prepended && array_key_exists(0, $tokens) && is_array($tokens[0]) && $tokens[0][0] === T_OPEN_TAG) {
            array_shift($tokens);
        }

        $count = count($tokens);
        if (! $prepended && $this->languages !== null && $this->hasInlineHtml($tokens)) {
            $html = $this->languages->tryGet('html');
            if ($html !== null) {
                $this->tokenizeTemplate($code, $tokens, $count, $html, $out);

                return;
            }
        }

        $this->emitTokens($tokens, 0, $count, $out);
    }

    /**
     * Splice PHP regions into HTML so inline HTML in `.phtml` / mixed PHP templates
     * is highlighted with {@see MarkupLexer} while preserving HTML tag/attribute state
     * across `<?php ... ?>` and `<?= ... ?>` tags.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     */
    private function tokenizeTemplate(string $code, array &$tokens, int $count, Grammar $html, Renderer $out): void
    {
        $regions = [];
        $offset = 0;
        $i = 0;
        while ($i < $count) {
            $token = $tokens[$i];
            if (is_array($token) && $token[0] === T_INLINE_HTML) {
                $offset += strlen($token[1]);
                $i++;
                continue;
            }
            $start = $offset;
            $first = $i;
            while ($i < $count) {
                $current = $tokens[$i];
                if (is_array($current) && $current[0] === T_INLINE_HTML) {
                    break;
                }
                $offset += strlen(is_array($current) ? $current[1] : $current);
                $i++;
            }
            if ($offset > $start) {
                $regions[] = [$start, $offset, $first, $i];
            }
        }

        RegionSplicer::tokenize(
            $html,
            $code,
            $regions,
            function (array $region, Renderer $to) use (&$tokens): void {
                $this->emitTokens($tokens, $region[2], $region[3], $to);
            },
            $out,
        );
    }

    /** @param array<int, array{int, string, int}|string> $tokens */
    private function hasInlineHtml(array $tokens): bool
    {
        foreach ($tokens as $token) {
            if (is_array($token) && $token[0] === T_INLINE_HTML) {
                return true;
            }
        }

        return false;
    }

    /** @param array<int, array{int, string, int}|string> $tokens */
    private function emitTokens(array &$tokens, int $from, int $to, Renderer $out): void
    {
        $rare = $this->rare;
        for ($i = $from; $i < $to; $i++) {
            $token = $tokens[$i];
            if (is_array($token)) {
                // One test for the rare tokens: comments, strings that may hold code, and the empty string the engine emits inside "$a[ 1]".
                if (array_key_exists($token[0], $rare)) {
                    $id = $token[0];
                    if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
                        CommentScan::write($out, $token[1], $id === T_DOC_COMMENT ? TokenKind::DocComment : TokenKind::Comment, DocDialect::PhpDoc);
                        continue;
                    }
                    if ($id === T_START_HEREDOC) {
                        $i = $this->heredoc($tokens, $i, $to, $out);
                        continue;
                    }
                    if ($id === T_CONSTANT_ENCAPSED_STRING) {
                        if ($this->languages !== null && $this->pattern($tokens, $i, $out)) {
                            continue;
                        }
                        // `'…'` and `b'…'` take only `\\` and `\'`; `"…"` and `b"…"` every escape.
                        $this->writeString($token[1], ltrim($token[1], 'bB')[0] === "'", $out);
                        continue;
                    }
                    if ($id === T_ENCAPSED_AND_WHITESPACE) {
                        // A nowdoc body (`<<<'TXT'`) is the one such token with no escapes at all.
                        $opener = $tokens[$i - 1] ?? null;
                        if (is_array($opener) && $opener[0] === T_START_HEREDOC && str_contains($opener[1], "'")) {
                            $out->write(TokenKind::String, $token[1]);
                        } elseif ($token[1] !== '') {
                            $this->writeString($token[1], false, $out);
                        }
                        continue;
                    }
                }
                // At `function`, the tokens of its name and list are marked ahead, in place.
                $out->write($this->classifyToken($token[0], $token[1], $tokens, $i), $token[1]);
            } else {
                $out->write($this->classifyLiteral($token), $token);
            }
        }
    }

    /**
     * A heredoc from its opener at $index: as a string, or, when its label names a
     * language, with its body read as that language and its interpolations as PHP.
     * Returns the index of its last body token, so the closing label is the loop's.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     */
    private function heredoc(array &$tokens, int $index, int $count, Renderer $out): int
    {
        $opener = $tokens[$index];
        $out->write(TokenKind::String, $opener[1]);
        // `<<<SQL`, `<<<"SQL"`, `<<<'SQL'`, `b<<<SQL`, each with the line break after it.
        $label = substr($opener[1], (int) strpos($opener[1], '<<<') + 3);
        $grammar = EmbeddedCode::grammar($this->languages, trim($label, "\"' \t\r\n"));
        if ($grammar === null) {
            return $index;
        }

        // The body: its text is the language's, every other token a hole of PHP.
        $content = '';
        $holes = [];
        $last = $index;
        for ($i = $index + 1; $i < $count; $i++) {
            $token = $tokens[$i];
            if (is_array($token) && $token[0] === T_END_HEREDOC) {
                break;
            }
            $last = $i;
            if (is_array($token) && $token[0] === T_ENCAPSED_AND_WHITESPACE) {
                $content .= $token[1];
                continue;
            }
            $text = is_array($token) ? $token[1] : $token;
            if ($text === '') {
                continue;
            }
            $kind = is_array($token) ? $this->classifyToken($token[0], $text, $tokens, $i) : $this->classifyLiteral($text);
            $at = strlen($content);
            $content .= $text;
            $hole = count($holes) - 1;
            // A hole is every token from one piece of text to the next: `{$a['b']}` is one.
            if ($hole >= 0 && $holes[$hole][1] === $at) {
                $holes[$hole][1] = strlen($content);
                $holes[$hole][2][] = [$kind, $text];
            } else {
                $holes[] = [$at, strlen($content), [[$kind, $text]]];
            }
        }
        EmbeddedCode::write($grammar, $content, 0, strlen($content), $out, $holes);

        return $last;
    }

    /**
     * The string at $index, directly after the `(` of a `preg_*` call, when it holds
     * a delimited pattern (`'/\d+/i'`, `'#^a#'`, `'{x}'`): its quote, delimiters and
     * modifiers as a string, the pattern between them as a regex. False when it is
     * not one, and the loop writes it.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     */
    private function pattern(array $tokens, int $index, Renderer $out): bool
    {
        if (! $this->isPatternArgument($tokens, $index)) {
            return false;
        }
        $text = $tokens[$index][1];
        $quote = $text[0];
        $length = strlen($text);
        $open = $text[1] ?? $quote;
        if ($quote !== "'" && $quote !== '"' || $length < 4 || $open === $quote || strspn($open, self::DELIMITER_BYTES) === 0) {
            return false;
        }
        $close = strrpos($text, self::BRACKET_DELIMITERS[$open] ?? $open, -2);
        // The modifiers after the closing delimiter are letters, and nothing else stands there.
        if ($close === false || $close < 2 || strspn($text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz', $close + 1) !== ($length - $close - 2)) {
            return false;
        }
        $grammar = EmbeddedCode::grammar($this->languages, 'regex');
        if ($grammar === null) {
            return false;
        }
        $out->write(TokenKind::String, substr($text, 0, 2));
        EmbeddedCode::write($grammar, $text, 2, $close, $out);
        $out->write(TokenKind::String, substr($text, $close));

        return true;
    }

    /**
     * At `function` or `fn`: read its name and parameter list ahead, so the tokens
     * there are classified as a definition and as parameters when they come. A
     * variable directly in the list, before any `=` in its slot, is a parameter:
     * `function f(int $a = 1, Foo ...$rest)`. `use function App\helper;` imports a
     * function and defines none.
     *
     * The parameters are marked once the list closes, or where the body's `{` stands
     * in it (`function f($a {`). A list that reaches a `;` or a closing tag in itself,
     * or {@see MAX_LIST} tokens, was cut off and marks none. The reads before a token
     * together look at a few times as many tokens as lie before it ({@see budgetAt()}),
     * so unclosed lists stay linear and cannot use up the reads of the lists after them.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     */
    private function readDefinition(array &$tokens, int $index): TokenKind
    {
        if ($this->previousSignificantId($tokens, $index) === T_USE) {
            return TokenKind::Keyword;
        }
        $count = count($tokens);
        $i = $this->skipTrivia($tokens, $index + 1, $count);
        // Only `&` may come before the name: `function &getReference()`.
        if (($tokens[$i] ?? null) === '&' || is_array($tokens[$i] ?? null) && $tokens[$i][0] === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG) {
            $i = $this->skipTrivia($tokens, $i + 1, $count);
        }
        $name = $tokens[$i] ?? null;
        // Any word names a method, a reserved one too: `function list()`.
        if (is_array($name) && $name[0] !== T_VARIABLE && strspn($name[1], 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_', 0, 1) === 1) {
            $tokens[$i][0] = self::DEFINITION;
            $i = $this->skipTrivia($tokens, $i + 1, $count);
        }
        if (($tokens[$i] ?? null) !== '(' || $this->spent > self::budgetAt($index)) {
            return TokenKind::Keyword;
        }
        $open = $i;
        $limit = min($count, $open + 1 + self::MAX_LIST);
        $depth = 1;
        $inDefault = false;
        $found = [];
        $closed = false;
        for ($i++; $i < $limit; $i++) {
            $token = $tokens[$i];
            if (is_array($token)) {
                $id = $token[0];
                if ($id === T_VARIABLE && $depth === 1 && ! $inDefault) {
                    $found[] = $i;
                } elseif ($id === T_ATTRIBUTE || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                    $depth++;
                } elseif ($id === T_CLOSE_TAG) {
                    break;
                }
                continue;
            }
            // In the list itself, a `;` means it was cut off, and a `{` that the body has begun.
            $stop = false;
            switch ($token) {
                case ';':
                    $stop = $depth === 1;
                    break;
                case '{':
                    $stop = $depth === 1;
                    $closed = $stop;
                    $depth++;
                    break;
                case '(':
                case '[':
                    $depth++;
                    break;
                case ')':
                case ']':
                case '}':
                    $depth--;
                    break;
                case ',':
                    $inDefault = $depth === 1 ? false : $inDefault;
                    break;
                case '=':
                    $inDefault = $inDefault || $depth === 1;
                    break;
            }
            if ($stop || $depth === 0) {
                $closed = $closed || $depth === 0;
                break;
            }
        }
        $this->spent += $i - $open;
        if ($closed) {
            foreach ($found as $at) {
                $tokens[$at][0] = self::PARAMETER;
            }
        }

        return TokenKind::Keyword;
    }

    /** How many tokens the reads of lists that open before token $index may look at together. */
    private static function budgetAt(int $index): int
    {
        return (4 * $index) + 4096;
    }

    /**
     * The index of the first token at or after $i that is not whitespace or a comment.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     */
    private function skipTrivia(array $tokens, int $i, int $count): int
    {
        while ($i < $count && is_array($tokens[$i]) && ($tokens[$i][0] === T_WHITESPACE || $tokens[$i][0] === T_COMMENT || $tokens[$i][0] === T_DOC_COMMENT)) {
            $i++;
        }

        return $i;
    }

    /**
     * Whether $code is a PHP file or template (it has a real open tag) rather than
     * a bare snippet. `<?php` inside a string or comment of a snippet does not count:
     * `echo "<?php";` is a snippet. A bare `<?` never counts (`array<?int>`, '<?xml'),
     * and is never a tag: see {@see lexTemplate()}.
     */
    private function hasOpenTag(string $code): bool
    {
        if (preg_match('/<\?(?:php\b|=)/i', $code, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return false;
        }
        if (trim(substr($code, 0, $match[0][1])) === '') {
            return true; // the common case: the file starts with its open tag
        }

        // Valid bare PHP snippets never begin with an HTML tag (`<a`, `<div`, `<!`, `<!--`).
        $trimmed = ltrim($code);
        if (str_starts_with($trimmed, '<') && ! str_starts_with($trimmed, '<<<')) {
            return true;
        }

        // Read it as a snippet: if the tag text survives outside strings and comments,
        // it was a real tag in a template; otherwise it was only quoted or commented.
        $outside = '';
        foreach ($this->lex('<?php ' . $code) as $token) {
            if (! is_array($token)) {
                $outside .= $token;
            } elseif (! in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $outside .= $token[1];
            }
        }

        return preg_match('/<\?(?:php\b|=)/i', substr($outside, 6)) === 1;
    }

    /**
     * Lex a file or template so that only full tags (`<?php`, `<?=`) open PHP. The
     * engine also honors a bare `<?` when short_open_tag is on — an ini setting that
     * differs between machines and cannot be changed at runtime. To give the same
     * result everywhere, every bare `<?` is masked before lexing and restored in the
     * tokens: in markup it then stays markup, and in code it is still two operators.
     *
     * @return array<int, array{int, string, int}|string>
     */
    private function lexTemplate(string $code): array
    {
        if (preg_match_all('/<\?(?!php\b|=)/i', $code, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return $this->lex($code);
        }

        $masked = [];
        foreach ($matches[0] as [, $at]) {
            $code[$at + 1] = "\x01";
            $masked[] = $at + 1;
        }
        $tokens = $this->lex($code);

        // Put the question marks back.
        $offset = 0;
        $next = 0;
        foreach ($tokens as $index => $token) {
            $text = is_array($token) ? $token[1] : $token;
            $end = $offset + strlen($text);
            if (array_key_exists($next, $masked) && $masked[$next] < $end) {
                while (array_key_exists($next, $masked) && $masked[$next] < $end) {
                    $text[$masked[$next] - $offset] = '?';
                    $next++;
                }
                if (is_array($token)) {
                    $tokens[$index][1] = $text;
                } else {
                    $tokens[$index] = $text;
                }
            }
            $offset = $end;
        }

        return $tokens;
    }

    /** @return array<int, array{int, string, int}|string> */
    private function lex(string $source): array
    {
        // token_get_all can warn on malformed input; swallow it without the @ operator.
        set_error_handler(static fn (): bool => true);
        try {
            return token_get_all($source);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param array<int, array{int, string, int}|string> $tokens
     */
    private function classifyToken(int $id, string $text, array &$tokens, int $index): TokenKind
    {
        // Imported, the token constants are resolved when this file is compiled,
        // so the match is one table lookup rather than a comparison per arm.
        return match ($id) {
            T_WHITESPACE, T_INLINE_HTML => TokenKind::Plain,
            T_VARIABLE, T_STRING_VARNAME => TokenKind::Variable, // incl. the name in "${name}"
            self::PARAMETER => TokenKind::Parameter,
            self::DEFINITION => TokenKind::FunctionDefinition,
            T_LNUMBER, T_DNUMBER, T_NUM_STRING => TokenKind::Number, // incl. the 0 in "$a[0]"
            T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_START_HEREDOC, T_END_HEREDOC => TokenKind::String,
            T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_NS_SEPARATOR => TokenKind::Punctuation,
            T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG, T_ATTRIBUTE => TokenKind::Annotation,
            T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE => $this->classifyName($text, $tokens, $index),
            T_FUNCTION, T_FN => $this->readDefinition($tokens, $index),
            // Every other named token is either a reserved word or a symbolic operator;
            // the first byte tells them apart (`function`/`instanceof` vs `->`/`=>`/`&&`).
            default => strspn($text, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_', 0, 1) === 1
                ? TokenKind::Keyword
                : TokenKind::Operator,
        };
    }

    /**
     * @param array<int, array{int, string, int}|string> $tokens
     */
    private function classifyName(string $text, array $tokens, int $index): TokenKind
    {
        $last = str_contains($text, '\\') ? substr(strrchr($text, '\\') ?: $text, 1) : $text;
        $lower = strtolower($last);

        // A named argument: `new Circle(radius: 2.5)`.
        if ($this->isNamedArgument($tokens, $index)) {
            return TokenKind::Variable;
        }

        $called = $this->nextSignificantChar($tokens, $index) === '(';

        // What the name follows decides more than how it is spelled: `->string()` is a
        // method, `new Foo()` and `#[Route()]` name a class even though a paren follows.
        $before = $this->previousSignificantId($tokens, $index);
        if ($before === T_OBJECT_OPERATOR || $before === T_NULLSAFE_OBJECT_OPERATOR || $before === T_DOUBLE_COLON || $before === T_FUNCTION) {
            if ($called) {
                return TokenKind::Function;
            }

            // $order->amount, $user?->name.
            if ($before === T_OBJECT_OPERATOR || $before === T_NULLSAFE_OBJECT_OPERATOR) {
                return TokenKind::Property;
            }

            // Foo::BAR is a constant; Suit::Hearts, an enum case, reads as a type-level name.
            if ($before !== T_DOUBLE_COLON || $last === '' || $last[0] < 'A' || $last[0] > 'Z') {
                return TokenKind::Plain;
            }

            return strlen($last) > 1 && strcspn($last, 'abcdefghijklmnopqrstuvwxyz') === strlen($last) ? TokenKind::Constant : TokenKind::Type;
        }
        if ($before === T_NEW || $before === T_ATTRIBUTE || $before === T_INSTANCEOF || $before === T_EXTENDS || $before === T_IMPLEMENTS) {
            return TokenKind::Type;
        }
        // Subsequent attribute in a group: `#[Route("/x"), Cache(3600)]`.
        if ($before === 0 && $this->inAttributeGroup($tokens, $index)) {
            return TokenKind::Type;
        }
        // PHP 8.4+ property hooks: `get => ...`, `get { ... }`, `set { ... }`, `set(string $v) { ... }`.
        if (($lower === 'get' || $lower === 'set') && $this->isPropertyHook($tokens, $index, $lower)) {
            return TokenKind::Keyword;
        }

        if (array_key_exists($lower, self::TYPE_NAMES)) {
            return in_array($lower, ['true', 'false', 'null'], true) ? TokenKind::Constant : TokenKind::Type;
        }
        if ($called) {
            return TokenKind::Function;
        }
        if ($last !== '' && $last[0] >= 'A' && $last[0] <= 'Z') {
            // PHP_EOL, E_ALL, JSON_THROW_ON_ERROR: capitals with an underscore name a constant, never a class.
            return str_contains($last, '_') && strcspn($last, 'abcdefghijklmnopqrstuvwxyz') === strlen($last) ? TokenKind::Constant : TokenKind::Type;
        }

        return TokenKind::Plain;
    }

    /**
     * Whether the name at $index is followed by a single colon and follows `(` or `,`.
     * A ternary branch follows `?`, a case label follows `case`, a goto label follows `;`.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     */
    private function isNamedArgument(array $tokens, int $index): bool
    {
        $trivia = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];

        $next = $index + 1;
        while (is_array($tokens[$next] ?? null) && in_array($tokens[$next][0], $trivia, true)) {
            $next++;
        }
        if (($tokens[$next] ?? null) !== ':') {
            return false;
        }

        $before = $index - 1;
        while (is_array($tokens[$before] ?? null) && in_array($tokens[$before][0], $trivia, true)) {
            $before--;
        }

        return ($tokens[$before] ?? null) === '(' || ($tokens[$before] ?? null) === ',';
    }

    private function classifyLiteral(string $text): TokenKind
    {
        return match (true) {
            $text === '"', $text === '`' => TokenKind::String, // string boundaries
            str_contains('(){}[];,', $text) => TokenKind::Punctuation,
            default => TokenKind::Operator, // + - * / = . ! < > etc.
        };
    }

    /**
     * The id of the previous non-trivia token (0 for a single-character token or none).
     *
     * @param array<int, array{int, string, int}|string> $tokens
     */
    private function previousSignificantId(array $tokens, int $index): int
    {
        for ($j = $index - 1; $j >= 0; $j--) {
            $token = $tokens[$j];
            if (! is_array($token)) {
                return 0;
            }
            if ($token[0] !== T_WHITESPACE && $token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT) {
                return $token[0];
            }
        }

        return 0;
    }

    /**
     * First byte of the next non-trivia token, for the "identifier followed by (" rule.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     */
    private function nextSignificantChar(array $tokens, int $index): string
    {
        $count = count($tokens);
        for ($j = $index + 1; $j < $count; $j++) {
            $token = $tokens[$j];
            if (is_array($token)) {
                if ($token[0] === T_WHITESPACE || $token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }

                return $token[1][0] ?? '';
            }

            return $token[0] ?? '';
        }

        return '';
    }

    /** Emit a PHP string token, splitting out valid escape sequences as {@see TokenKind::StringEscape}. */
    private function writeString(string $text, bool $singleQuoted, Renderer $out): void
    {
        if (! str_contains($text, '\\')) {
            $out->write(TokenKind::String, $text);

            return;
        }
        $len = strlen($text);
        $pos = 0;
        $runStart = 0;
        while ($pos < $len) {
            $slash = strpos($text, '\\', $pos);
            if ($slash === false || ($slash + 1) >= $len) {
                break;
            }
            $next = $text[$slash + 1];
            $escapeLen = 0;
            if ($singleQuoted) {
                if ($next === '\\' || $next === "'") {
                    $escapeLen = 2;
                }
            } elseif (str_contains('nrtvef\\$"', $next)) {
                $escapeLen = 2;
            } elseif ($next === 'x') {
                $hex = strspn($text, '0123456789abcdefABCDEF', $slash + 2, 2);
                if ($hex > 0) {
                    $escapeLen = 2 + $hex;
                }
            } elseif ($next === 'u' && ($text[$slash + 2] ?? '') === '{') {
                $hex = strspn($text, '0123456789abcdefABCDEF', $slash + 3);
                if ($hex > 0 && ($text[$slash + 3 + $hex] ?? '') === '}') {
                    $escapeLen = 4 + $hex;
                }
            } elseif ($next >= '0' && $next <= '7') {
                $escapeLen = 1 + strspn($text, '01234567', $slash + 1, 3);
            }

            if ($escapeLen === 0) {
                $pos = $slash + 1;
                continue;
            }
            if ($slash > $runStart) {
                $out->write(TokenKind::String, substr($text, $runStart, $slash - $runStart));
            }
            $out->write(TokenKind::StringEscape, substr($text, $slash, $escapeLen));
            $pos = $slash + $escapeLen;
            $runStart = $pos;
        }
        if ($runStart < $len) {
            $out->write(TokenKind::String, substr($text, $runStart));
        }
    }

    /**
     * Whether the string at $index is the pattern argument of a `preg_*` call —
     * either the first positional argument (allowing whitespace/comments after `(`)
     * or a named `pattern:` argument.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     */
    private function isPatternArgument(array $tokens, int $index): bool
    {
        $prev = $this->prevSignificantIndex($tokens, $index);
        if ($prev < 0) {
            return false;
        }
        if ($tokens[$prev] === '(') {
            $fn = $this->prevSignificantIndex($tokens, $prev);

            return $fn >= 0 && is_array($tokens[$fn]) && array_key_exists(strtolower(ltrim($tokens[$fn][1], '\\')), self::PATTERN_FUNCTIONS);
        }
        if ($tokens[$prev] !== ':') {
            return false;
        }
        $arg = $this->prevSignificantIndex($tokens, $prev);
        if ($arg < 0 || ! is_array($tokens[$arg]) || $tokens[$arg][0] !== T_STRING || strcasecmp($tokens[$arg][1], 'pattern') !== 0) {
            return false;
        }
        // Walk back to the enclosing '(' of the call, bounded to stay linear.
        $depth = 0;
        $limit = max(0, $arg - 64);
        for ($j = $arg - 1; $j >= $limit; $j--) {
            $entry = $tokens[$j];
            if ($entry === ')') {
                $depth++;
            } elseif ($entry === '(') {
                if ($depth === 0) {
                    $fn = $this->prevSignificantIndex($tokens, $j);

                    return $fn >= 0 && is_array($tokens[$fn]) && array_key_exists(strtolower(ltrim($tokens[$fn][1], '\\')), self::PATTERN_FUNCTIONS);
                }
                $depth--;
            } elseif ($entry === ';' || $entry === '{' || $entry === '}') {
                return false;
            }
        }

        return false;
    }

    /**
     * Whether the name at $index follows `,` at top level of a `#[...]` attribute group.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     */
    private function inAttributeGroup(array $tokens, int $index): bool
    {
        $prev = $this->prevSignificantIndex($tokens, $index);
        if ($prev < 0 || $tokens[$prev] !== ',') {
            return false;
        }
        $depth = 0;
        $limit = max(0, $prev - 128);
        for ($j = $prev - 1; $j >= $limit; $j--) {
            $entry = $tokens[$j];
            if ($entry === ')' || $entry === ']') {
                $depth++;
            } elseif ($entry === '(' || $entry === '[') {
                if ($depth === 0) {
                    return false;
                }
                $depth--;
            } elseif (is_array($entry) && $entry[0] === T_ATTRIBUTE) {
                return $depth === 0;
            } elseif ($entry === ';' || $entry === '{' || $entry === '}') {
                return false;
            }
        }

        return false;
    }

    /**
     * Whether `get` or `set` at $index is a PHP 8.4+ property hook keyword:
     * `get => ...`, `get { ... }`, `set { ... }`, or `set(...) { ... }` / `set(...) => ...`.
     *
     * @param array<int, array{int, string, int}|string> $tokens
     */
    private function isPropertyHook(array $tokens, int $index, string $lower): bool
    {
        // A hook opens the hook list or follows another hook, an attribute, `final` or `&`;
        // `[get => 1]` and `f(get: 1)` are not hooks.
        $prev = $this->prevSignificantIndex($tokens, $index);
        $before = $prev < 0 ? null : $tokens[$prev];
        $follows = is_array($before) ? $before[0] === T_FINAL || $before[0] === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG : in_array($before, ['{', ';', '}', ']'], true);
        if (! $follows) {
            return false;
        }
        $count = count($tokens);
        $next = $this->nextSignificantIndex($tokens, $index, $count);
        if ($next < 0) {
            return false;
        }
        $tok = $tokens[$next];
        if ($tok === '{' || is_array($tok) && $tok[1] === '=>') {
            return true;
        }
        if ($lower !== 'set' || $tok !== '(') {
            return false;
        }
        $depth = 1;
        $limit = min($count, $next + 64);
        for ($j = $next + 1; $j < $limit; $j++) {
            $t = $tokens[$j];
            if ($t === '(') {
                $depth++;
            } elseif ($t === ')') {
                $depth--;
                if ($depth === 0) {
                    $after = $this->nextSignificantIndex($tokens, $j, $count);
                    if ($after < 0) {
                        return false;
                    }
                    $afterTok = $tokens[$after];

                    return $afterTok === '{' || is_array($afterTok) && $afterTok[1] === '=>';
                }
            }
        }

        return false;
    }

    /** @param array<int, array{int, string, int}|string> $tokens */
    private function prevSignificantIndex(array $tokens, int $index): int
    {
        for ($j = $index - 1; $j >= 0; $j--) {
            $token = $tokens[$j];
            if (! is_array($token) || $token[0] !== T_WHITESPACE && $token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT) {
                return $j;
            }
        }

        return -1;
    }

    /** @param array<int, array{int, string, int}|string> $tokens */
    private function nextSignificantIndex(array $tokens, int $index, int $count): int
    {
        for ($j = $index + 1; $j < $count; $j++) {
            $token = $tokens[$j];
            if (! is_array($token) || $token[0] !== T_WHITESPACE && $token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT) {
                return $j;
            }
        }

        return -1;
    }
}
