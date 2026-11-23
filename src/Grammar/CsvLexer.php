<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for delimiter-separated values: CSV (RFC 4180) and, with a tab
 * as delimiter, TSV.
 *
 * The first record is the header, and its fields are properties. After that a field
 * is a string when quoted (`""` inside it is an escaped quote, and it may span lines),
 * a number or a constant (`true`, `null`, ...) when the whole field is one, and plain
 * otherwise. A field is only quoted when its quote comes first, after blanks that are
 * not the delimiter; a quote in the middle of a field is ordinary text.
 *
 * An unclosed quote runs to the end of the input, which is what every CSV reader does
 * and keeps the lexer single-pass: no byte is looked at twice.
 */
final class CsvLexer implements Grammar
{
    private const string NUMBER = '/^[+-]?(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?%?$/D';

    /** A field longer than this is not looked at: no number or constant is. */
    private const int MAX_LITERAL = 40;

    private const array CONSTANTS = [
        'true' => true,
        'false' => true,
        'null' => true,
        'nil' => true,
        'none' => true,
    ];

    private readonly string $delimiter;

    public function __construct(string $delimiter = ',')
    {
        $this->delimiter = $delimiter === '' ? ',' : $delimiter[0];
    }

    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;
        $header = true;
        $inRecord = false;
        $stops = $this->delimiter . "\r\n";
        $blanks = match ($this->delimiter) {
            "\t" => ' ',
            ' ' => "\t",
            default => " \t",
        };

        while ($pos < $len) {
            $breaks = strspn($code, "\r\n", $pos);
            if ($breaks !== 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $breaks));
                $pos += $breaks;
                if ($inRecord) {
                    $header = false;
                    $inRecord = false;
                }
                continue;
            }
            $inRecord = true;

            $lead = strspn($code, $blanks, $pos);
            $kind = $header ? TokenKind::Property : TokenKind::String;
            if (($code[$pos + $lead] ?? '') === '"') {
                if ($lead !== 0) {
                    $out->write(TokenKind::Plain, substr($code, $pos, $lead));
                }
                $pos = $this->quoted($code, $pos + $lead, $len, $kind, $out);
                $rest = strcspn($code, $stops, $pos);
                if ($rest !== 0) {
                    $out->write(TokenKind::Plain, substr($code, $pos, $rest));
                    $pos += $rest;
                }
            } else {
                $end = $pos + strcspn($code, $stops, $pos);
                $text = substr($code, $pos + $lead, $end - $pos - $lead);
                $value = rtrim($text, $blanks);
                if ($lead !== 0) {
                    $out->write(TokenKind::Plain, substr($code, $pos, $lead));
                }
                if ($value !== '') {
                    $out->write($header ? TokenKind::Property : $this->literalKind($value), $value);
                }
                if (strlen($value) < strlen($text)) {
                    $out->write(TokenKind::Plain, substr($text, strlen($value)));
                }
                $pos = $end;
            }

            if (($code[$pos] ?? '') === $this->delimiter) {
                $out->write(TokenKind::Punctuation, $this->delimiter);
                $pos++;
            }
        }
    }

    /** A quoted field from its opening quote; returns the offset just past its closing quote, or the end of the input. */
    private function quoted(string $code, int $pos, int $len, TokenKind $kind, Renderer $out): int
    {
        $start = $pos;
        $i = $pos + 1;
        while (true) {
            $i += strcspn($code, '"', $i);
            if ($i >= $len) {
                break;
            }
            if (($code[$i + 1] ?? '') !== '"') {
                $i++;
                break;
            }

            if ($i > $start) {
                $out->write($kind, substr($code, $start, $i - $start));
            }
            $out->write(TokenKind::StringEscape, '""');
            $i += 2;
            $start = $i;
        }

        if ($i > $start) {
            $out->write($kind, substr($code, $start, $i - $start));
        }

        return $i;
    }

    private function literalKind(string $value): TokenKind
    {
        if (strlen($value) > self::MAX_LITERAL) {
            return TokenKind::Plain;
        }
        if (array_key_exists(strtolower($value), self::CONSTANTS)) {
            return TokenKind::Constant;
        }

        return preg_match(self::NUMBER, $value) === 1 ? TokenKind::Number : TokenKind::Plain;
    }
}
