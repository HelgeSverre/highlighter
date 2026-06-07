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
 * call; `strspn`/`strpos`/`substr_compare` consume identifiers, numbers, operators
 * and comments as whole runs; each run is streamed straight to the renderer. No
 * intermediate token objects, no per-keyword regex.
 */
final class KeywordGrammar implements Grammar
{
    private const string IDENT_BASE = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_';

    private readonly string $identChars;

    private readonly string $stopChars;

    public function __construct(
        private readonly GrammarConfig $config,
    ) {
        $this->identChars = self::IDENT_BASE . $config->extraIdentifierChars;
        $this->stopChars = $config->stopChars; // read the computed property hook once.
    }

    public function tokenize(string $code, Renderer $out): void
    {
        $cfg = $this->config;
        $ident = $this->identChars;
        $stop = $this->stopChars;
        $extra = $cfg->extraIdentifierChars;
        $len = strlen($code);
        $pos = 0;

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

            // Line comments (checked before operators, since '/' is an operator byte).
            foreach ($cfg->lineComments as $token) {
                if (! ($char === $token[0] && substr_compare($code, $token, $pos, strlen($token)) === 0)) {
                    continue;
                }

                $end = $pos + strcspn($code, "\r\n", $pos);
                $out->write(TokenKind::Comment, substr($code, $pos, $end - $pos));
                $pos = $end;
                continue 2;
            }

            // Doc comment (a more specific block comment) before the generic block comment.
            if ($cfg->docComment !== null) {
                [$open, $close] = $cfg->docComment;
                $openLen = strlen($open);
                if (
                    $char === $open[0]
                    && substr_compare($code, $open, $pos, $openLen) === 0
                    && ($code[$pos + $openLen] ?? '') !== '/' // '/**/' is an empty block comment, not a doc comment.
                ) {
                    $pos = $this->consumeBlock($code, $pos, $len, $open, $close, TokenKind::DocComment, $out);
                    continue;
                }
            }

            foreach ($cfg->blockComments as [$open, $close]) {
                if (! ($char === $open[0] && substr_compare($code, $open, $pos, strlen($open)) === 0)) {
                    continue;
                }

                $pos = $this->consumeBlock($code, $pos, $len, $open, $close, TokenKind::Comment, $out);
                continue 2;
            }

            // Strings.
            if (in_array($char, $cfg->stringDelimiters, true)) {
                $pos = $this->consumeString($code, $pos, $len, $char, $cfg->escape, $out);
                continue;
            }

            // Identifiers / keywords.
            if (ctype_alpha($char) || $char === '_' || $extra !== '' && str_contains($extra, $char)) {
                $wordLen = strspn($code, $ident, $pos);
                $word = substr($code, $pos, $wordLen);
                $out->write($this->classify($word, $code, $pos + $wordLen, $len), $word);
                $pos += $wordLen;
                continue;
            }

            // Numbers.
            if ($cfg->numbers && (ctype_digit($char) || $char === '.' && ctype_digit($code[$pos + 1] ?? ''))) {
                $numLen = $this->scanNumber($code, $pos, $len);
                if ($numLen > 0) {
                    $out->write(TokenKind::Number, substr($code, $pos, $numLen));
                    $pos += $numLen;
                    continue;
                }
            }

            // Operator runs.
            if (str_contains($cfg->operatorChars, $char)) {
                $opLen = strspn($code, $cfg->operatorChars, $pos);
                $out->write(TokenKind::Operator, substr($code, $pos, $opLen));
                $pos += $opLen;
                continue;
            }

            // Single punctuation byte.
            if (str_contains($cfg->punctuationChars, $char)) {
                $out->write(TokenKind::Punctuation, $char);
                $pos++;
                continue;
            }

            // Anything else (a stray stop byte): emit one byte so we always advance.
            $out->write(TokenKind::Plain, $char);
            $pos++;
        }
    }

    private function classify(string $word, string $code, int $after, int $len): TokenKind
    {
        $cfg = $this->config;
        $key = $cfg->caseSensitive ? $word : strtolower($word);
        if (array_key_exists($key, $cfg->lookup)) {
            return $cfg->lookup[$key];
        }

        // A capitalized name is a type/constructor even when called (`new Widget()`),
        // so this wins over the function-call heuristic below.
        if ($cfg->capitalizedTypes && $word[0] >= 'A' && $word[0] <= 'Z') {
            return TokenKind::Type;
        }

        if ($cfg->functionCalls) {
            $next = $after + strspn($code, " \t", $after);
            if (($code[$next] ?? '') === '(') {
                return TokenKind::Function;
            }
        }

        return TokenKind::Plain;
    }

    private function consumeBlock(string $code, int $pos, int $len, string $open, string $close, TokenKind $kind, Renderer $out): int
    {
        $closeAt = strpos($code, $close, $pos + strlen($open));
        $end = $closeAt === false ? $len : $closeAt + strlen($close);
        $out->write($kind, substr($code, $pos, $end - $pos));

        return $end;
    }

    private function consumeString(string $code, int $pos, int $len, string $delimiter, string $escape, Renderer $out): int
    {
        $escByte = $escape !== '' ? $escape[0] : null;
        $i = $pos + 1;
        while ($i < $len) {
            $char = $code[$i];
            if ($escByte !== null && $char === $escByte) {
                $i += 2; // skip the escaped byte
                continue;
            }
            if ($char === $delimiter) {
                $i++;
                break;
            }
            if ($char === "\n") {
                break; // single-line string left open; stop here so we never run away.
            }
            $i++;
        }
        $out->write(TokenKind::String, substr($code, $pos, min($i, $len) - $pos));

        return min($i, $len);
    }

    private function scanNumber(string $code, int $pos, int $len): int
    {
        $i = $pos;
        $first = $code[$i];

        if ($first === '0' && ($i + 1) < $len) {
            $radix = match ($code[$i + 1]) {
                'x', 'X' => '0123456789abcdefABCDEF_',
                'b', 'B' => '01_',
                'o', 'O' => '01234567_',
                default => null,
            };
            if ($radix !== null) {
                $i += 2;
                $i += strspn($code, $radix, $i);

                return $i - $pos;
            }
        }

        $i += strspn($code, '0123456789_', $i);
        if ($i < $len && $code[$i] === '.' && ctype_digit($code[$i + 1] ?? '')) {
            $i++;
            $i += strspn($code, '0123456789_', $i);
        }
        if ($i < $len && ($code[$i] === 'e' || $code[$i] === 'E')) {
            $j = $i + 1;
            if ($j < $len && ($code[$j] === '+' || $code[$j] === '-')) {
                $j++;
            }
            if (ctype_digit($code[$j] ?? '')) {
                $i = $j + strspn($code, '0123456789_', $j);
            }
        }
        $i += strspn($code, 'fFdDlLn', $i); // numeric suffixes (float/double/long/bigint)

        return $i - $pos;
    }
}
