<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * A hand-written lexer for HTTP messages as they appear in documentation and in
 * `.http` / `.rest` files.
 *
 * Messages are read a line at a time and every message goes through three stages:
 *
 *   - the start: comments (`#`, `//`), `@name = value` definitions, then a request line
 *     (`GET /path HTTP/1.1`, or just a URL) or a status line (`HTTP/1.1 200 OK`);
 *   - the headers, up to the first blank line, with `#` and `//` comment lines between
 *     them as the `.http` format allows;
 *   - the body, up to a line starting with `###`, which is a comment and begins the
 *     next message, or up to a status line after a blank line: documentation shows a
 *     response right below its request, and a body line that reads `HTTP/1.1 200`
 *     after a blank line is far more likely that than part of the body.
 *
 * The body is handed to the grammar the Content-Type names (JSON, XML, HTML) through
 * the registry; any other type, or no registry, leaves it plain. `{{name}}` placeholders
 * are variables everywhere, bodies included.
 */
final class HttpLexer implements Grammar
{
    private const string DIGITS = '0123456789';

    private const string UPPER = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    /** Where a body ends: the line break before a `###` line, or before the blank line ahead of a status line. */
    private const string BODY_END = '/\n(?=###)|\n(?=[ \t]*\r?\nHTTP\/[0-9.]+ +[0-9]{3}(?:[ \t\r\n]|$))/';

    /** Bytes of a header name (RFC 9110 token). */
    private const string TOKEN = self::UPPER . 'abcdefghijklmnopqrstuvwxyz' . self::DIGITS . "!#\$%&'*+.^_`|~-";

    /** Longest placeholder name looked for, so an unclosed `{{` costs a bounded look-ahead. */
    private const int VARIABLE_MAX = 256;

    private const int START = 0;

    private const int HEADERS = 1;

    private const int BODY = 2;

    public function __construct(
        private readonly ?LanguageRegistry $languages = null,
    ) {}

    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;
        $stage = self::START;
        $type = '';

        while ($pos < $len) {
            if ($stage === self::BODY) {
                // A request body never starts with a status line, so one there is the response.
                $lead = $pos + strspn($code, " \t\r\n", $pos);
                if (preg_match('/\GHTTP\/[0-9.]+ +[0-9]{3}(?=[ \t\r\n]|$)/', $code, $m, 0, $lead) === 1) {
                    $this->put($out, TokenKind::Plain, substr($code, $pos, $lead - $pos));
                    $pos = $lead;
                    $stage = self::START;
                    $type = '';
                    continue;
                }
                $end = str_starts_with(substr($code, $pos, 3), '###') ? $pos : $this->bodyEnd($code, $pos, $len);
                if ($end > $pos) {
                    $this->body(substr($code, $pos, $end - $pos), $type, $out);
                }
                $pos = $end;
                $stage = self::START;
                if ($pos >= $len) {
                    break;
                }
            }

            $eol = strcspn($code, "\n", $pos);
            $next = min($len, $pos + $eol + 1);
            $text = substr($code, $pos, $eol);
            $tail = ($eol + $pos) < $len ? "\n" : '';
            if ($text !== '' && $text[-1] === "\r") {
                $text = substr($text, 0, -1);
                $tail = "\r" . $tail;
            }
            $pos = $next;

            if (str_starts_with($text, '###')) {
                $this->put($out, TokenKind::Comment, $text);
                $this->put($out, TokenKind::Plain, $tail);
                $stage = self::START;
                $type = '';
                continue;
            }

            if ($stage === self::START) {
                if (trim($text, " \t") === '') {
                    $this->put($out, TokenKind::Plain, $text);
                } elseif ($this->startLine($text, $out)) {
                    $stage = self::HEADERS;
                    $type = '';
                } else {
                    // A comment, a definition or prose: still waiting for the message.
                }
                $this->put($out, TokenKind::Plain, $tail);
                continue;
            }

            // Headers.
            if (trim($text, " \t") === '') {
                $this->put($out, TokenKind::Plain, $text . $tail);
                $stage = self::BODY;
                continue;
            }
            if ($text[0] === '#' || str_starts_with($text, '//')) {
                $this->put($out, TokenKind::Comment, $text);
                $this->put($out, TokenKind::Plain, $tail);
                continue;
            }
            $name = $this->headerLine($text, $out);
            if ($name !== null && strcasecmp($name[0], 'content-type') === 0) {
                $type = $name[1];
            }
            $this->put($out, TokenKind::Plain, $tail);
        }
    }

    /**
     * Write a line of the start stage. Returns true when it is a request or status line,
     * which begins the headers; comments and definitions are written and return false.
     */
    private function startLine(string $line, Renderer $out): bool
    {
        if ($line[0] === '#' || str_starts_with($line, '//')) {
            $this->put($out, TokenKind::Comment, $line);

            return false;
        }

        if ($line[0] === '@') {
            $name = strspn($line, self::TOKEN, 1);
            if ($name > 0) {
                $this->put($out, TokenKind::Variable, substr($line, 0, $name + 1));
                $rest = substr($line, $name + 1);
                $blank = strspn($rest, " \t");
                $this->put($out, TokenKind::Plain, substr($rest, 0, $blank));
                if (($rest[$blank] ?? '') === '=') {
                    $this->put($out, TokenKind::Operator, '=');
                    $blank += 1;
                    $space = strspn($rest, " \t", $blank);
                    $this->put($out, TokenKind::Plain, substr($rest, $blank, $space));
                    $this->text($out, TokenKind::String, substr($rest, $blank + $space));
                } else {
                    $this->put($out, TokenKind::Plain, substr($rest, $blank));
                }

                return false;
            }
        }

        if (preg_match('/^HTTP\/[0-9.]+(?= |$)/', $line, $m) === 1) {
            $this->put($out, TokenKind::Constant, $m[0]);
            $rest = substr($line, strlen($m[0]));
            $gap = strspn($rest, ' ');
            $code = strspn($rest, self::DIGITS, $gap);
            $after = $rest[$gap + $code] ?? ' ';
            $this->put($out, TokenKind::Plain, substr($rest, 0, $gap));
            if ($code === 3 && ($after === ' ' || $after === "\t")) {
                $this->put($out, TokenKind::Number, substr($rest, $gap, 3));
                $this->text($out, TokenKind::Plain, substr($rest, $gap + 3));
            } else {
                $this->text($out, TokenKind::Plain, substr($rest, $gap));
            }

            return true;
        }

        // Letters, and dashes between them as in `M-SEARCH`.
        $method = strspn($line, self::UPPER . '-');
        if ($method > 0 && $method <= 20 && $line[0] !== '-' && $line[$method - 1] !== '-' && ($line[$method] ?? '') === ' ') {
            $gap = strspn($line, ' ', $method);
            $target = substr($line, $method + $gap);
            if (trim($target) !== '') {
                $this->put($out, TokenKind::Keyword, substr($line, 0, $method));
                $this->put($out, TokenKind::Plain, substr($line, $method, $gap));
                $this->target($out, $target);

                return true;
            }
        }

        if (str_starts_with($line, 'http://') || str_starts_with($line, 'https://') || str_starts_with($line, '{{')) {
            $this->target($out, $line);

            return true;
        }

        $this->put($out, TokenKind::Plain, $line);

        return false;
    }

    /** The target of a request line, with its protocol version when there is one. */
    private function target(Renderer $out, string $target): void
    {
        $version = '';
        $end = strlen($target);
        if (preg_match('/[ \t]+(HTTP\/[0-9.]+)[ \t]*$/', $target, $m, PREG_OFFSET_CAPTURE) === 1) {
            $end = $m[0][1];
            $version = $m[1][0];
        }

        $this->text($out, TokenKind::String, substr($target, 0, $end));
        if ($version !== '') {
            $this->put($out, TokenKind::Plain, substr($target, $end, $m[1][1] - $end));
            $this->put($out, TokenKind::Constant, $version);
            $this->put($out, TokenKind::Plain, substr($target, $m[1][1] + strlen($version)));
        }
    }

    /**
     * Write a header line, or a continuation of the request line or of a value.
     *
     * @return array{string, string}|null the header name and the media type of its value
     */
    private function headerLine(string $line, Renderer $out): ?array
    {
        $indent = strspn($line, " \t");
        $name = strspn($line, self::TOKEN, $indent);
        if ($name > 0 && ($line[$indent + $name] ?? '') === ':') {
            $this->put($out, TokenKind::Plain, substr($line, 0, $indent));
            $header = substr($line, $indent, $name);
            $this->put($out, TokenKind::Property, $header);
            $this->put($out, TokenKind::Punctuation, ':');
            $rest = substr($line, $indent + $name + 1);
            $gap = strspn($rest, " \t");
            $this->put($out, TokenKind::Plain, substr($rest, 0, $gap));
            $value = substr($rest, $gap);
            $kind = preg_match('/^-?[0-9]+(?:\.[0-9]+)?[ \t]*$/', $value) === 1 ? TokenKind::Number : TokenKind::String;
            $this->text($out, $kind, $value);

            $media = strtolower(trim(explode(';', $value, 2)[0]));

            return [$header, $media];
        }

        if ($indent > 0) {
            $this->put($out, TokenKind::Plain, substr($line, 0, $indent));
            $this->text($out, TokenKind::String, substr($line, $indent));
        } else {
            $this->put($out, TokenKind::Plain, $line);
        }

        return null;
    }

    /** Offset of the line that ends the body, or the end of the input. One search per body. */
    private function bodyEnd(string $code, int $pos, int $len): int
    {
        if (preg_match(self::BODY_END, $code, $m, PREG_OFFSET_CAPTURE, $pos) !== 1) {
            return $len;
        }

        return $m[0][1] + 1;
    }

    private function body(string $body, string $type, Renderer $out): void
    {
        $id = match (true) {
            $type === 'text/html' => 'html',
            $type === 'application/xml', $type === 'text/xml', str_ends_with($type, '+xml') => 'xml',
            $type === 'application/json', str_ends_with($type, '+json') => 'json',
            default => null,
        };
        $grammar = $id === null ? null : $this->languages?->tryGet($id);
        if ($grammar === null) {
            $this->text($out, TokenKind::Plain, $body);

            return;
        }

        $regions = [];
        $at = 0;
        while (($open = strpos($body, '{{', $at)) !== false) {
            $end = $this->variableEnd($body, $open);
            if ($end < 0) {
                $at = $open + 1;
                continue;
            }
            $regions[] = [$open, $end];
            $at = $end;
        }

        RegionSplicer::tokenize(
            $grammar,
            $body,
            $regions,
            static fn (array $region, Renderer $to) => $to->write(
                TokenKind::Variable,
                substr($body, $region[0], $region[1] - $region[0]),
            ),
            $out,
        );
    }

    /** Write $text as $kind with its `{{placeholders}}` as variables. */
    private function text(Renderer $out, TokenKind $kind, string $text): void
    {
        $done = 0;
        $at = 0;
        while (($open = strpos($text, '{{', $at)) !== false) {
            $end = $this->variableEnd($text, $open);
            if ($end < 0) {
                $at = $open + 1;
                continue;
            }
            $this->put($out, $kind, substr($text, $done, $open - $done));
            $this->put($out, TokenKind::Variable, substr($text, $open, $end - $open));
            $done = $end;
            $at = $end;
        }
        $this->put($out, $kind, substr($text, $done));
    }

    /** Offset just past the `}}` of the placeholder opened at $open, or -1 if there is none on that line. */
    private function variableEnd(string $text, int $open): int
    {
        $name = strcspn($text, "\n}", $open + 2, self::VARIABLE_MAX);
        $close = $open + 2 + $name;

        return $name > 0 && substr_compare($text, '}}', $close, 2) === 0 ? $close + 2 : -1;
    }

    private function put(Renderer $out, TokenKind $kind, string $text): void
    {
        if ($text === '') {
            return;
        }
        if ($kind === TokenKind::Comment) {
            CommentScan::write($out, $text);
        } else {
            $out->write($kind, $text);
        }
    }
}
