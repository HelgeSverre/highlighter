<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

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
 */
final class PhpLexer implements Grammar
{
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

    public function tokenize(string $code, Renderer $out): void
    {
        $prepended = ! str_contains($code, '<?');
        $source = $prepended ? '<?php ' . $code : $code;

        // token_get_all can warn on malformed input; swallow it without the @ operator.
        set_error_handler(static fn (): bool => true);
        try {
            $tokens = token_get_all($source);
        } finally {
            restore_error_handler();
        }

        // Drop the synthetic open tag we added for bare snippets.
        if ($prepended && array_key_exists(0, $tokens) && is_array($tokens[0]) && $tokens[0][0] === T_OPEN_TAG) {
            array_shift($tokens);
        }

        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (is_array($token)) {
                $out->write($this->classifyToken($token[0], $token[1], $tokens, $i), $token[1]);
            } else {
                $out->write($this->classifyLiteral($token), $token);
            }
        }
    }

    /**
     * @param array<int, array{int, string, int}|string> $tokens
     */
    private function classifyToken(int $id, string $text, array $tokens, int $index): TokenKind
    {
        return match ($id) {
            T_WHITESPACE, T_INLINE_HTML => TokenKind::Plain,
            T_COMMENT => TokenKind::Comment,
            T_DOC_COMMENT => TokenKind::DocComment,
            T_VARIABLE => TokenKind::Variable,
            T_LNUMBER, T_DNUMBER => TokenKind::Number,
            T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE => TokenKind::String,
            T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG, T_ATTRIBUTE => TokenKind::Annotation,
            T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE => $this->classifyName($text, $tokens, $index),
            // Every other named token is either a reserved word or a symbolic operator;
            // the first byte tells them apart (`function`/`instanceof` vs `->`/`=>`/`&&`).
            default => ctype_alpha($text[0] ?? '') || ($text[0] ?? '') === '_'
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

        if (array_key_exists($lower, self::TYPE_NAMES)) {
            return in_array($lower, ['true', 'false', 'null'], true) ? TokenKind::Constant : TokenKind::Type;
        }
        if ($this->nextSignificantChar($tokens, $index) === '(') {
            return TokenKind::Function;
        }
        if ($last !== '' && $last[0] >= 'A' && $last[0] <= 'Z') {
            return TokenKind::Type;
        }

        return TokenKind::Plain;
    }

    private function classifyLiteral(string $text): TokenKind
    {
        return match (true) {
            $text === '"', $text === "'", $text === '`' => TokenKind::String, // string boundaries
            $text === '\\' => TokenKind::Punctuation, // namespace separator
            str_contains('(){}[];,', $text) => TokenKind::Punctuation,
            default => TokenKind::Operator, // + - * / = . ! < > etc.
        };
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
}
