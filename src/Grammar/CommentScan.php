<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

use function array_key_exists;
use function max;
use function min;
use function preg_match;
use function preg_match_all;
use function str_contains;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strspn;
use function strtolower;
use function substr;

/**
 * The structure inside a comment, shared by every grammar: task markers
 * (`TODO`, `FIXME(name):`) in any comment, and in a doc comment the tags of its
 * {@see DocDialect} with the type and name that follow them.
 *
 * A grammar hands over the whole comment once it has found its end. A comment with
 * no byte that can begin a marker or tag costs one `strcspn` and is written as one
 * run, as is one where no candidate turns out to begin anything. Candidates are
 * found with one simple pattern ({@see CANDIDATES}) and judged in code from the
 * bytes around them, looking back no further than their line's opening decoration
 * and ahead no further than {@see REACH}, so the scan stays linear in the comment.
 * Patterns that do more are slow where PCRE's JIT is off.
 */
final class CommentScan
{
    /** The markers, as a set. */
    private const array MARKERS = ['TODO' => true, 'FIXME' => true, 'HACK' => true, 'XXX' => true, 'NOTE' => true, 'BUG' => true];

    /** The bytes that can begin a marker or a tag, by dialect ('' for none); a comment without one holds nothing to mark. */
    private const array STOPS = [
        '' => 'TFHXNB',
        'phpdoc' => 'TFHXNB@',
        'jsdoc' => 'TFHXNB@',
        'javadoc' => 'TFHXNB@',
        'doxygen' => 'TFHXNB@\\',
        'yard' => 'TFHXNB@',
        'xmldoc' => 'TFHXNB<',
        'swift' => 'TFHXNB-*+',
        'luadoc' => 'TFHXNB@',
        'powershell' => 'TFHXNB.',
    ];

    /**
     * Where a marker or tag may begin, by dialect: two capitals, or a tag's first
     * byte. Simple enough that PCRE finds the first byte by table even without its
     * JIT, so skipping to the next candidate costs one call however far it is.
     */
    private const array CANDIDATES = [
        '' => '~[TFHXNB][A-Z]~',
        'phpdoc' => '~[TFHXNB][A-Z]|@~',
        'jsdoc' => '~[TFHXNB][A-Z]|@~',
        'javadoc' => '~[TFHXNB][A-Z]|@~',
        'doxygen' => '~[TFHXNB][A-Z]|[@\\\\]~',
        'yard' => '~[TFHXNB][A-Z]|@~',
        'xmldoc' => '~[TFHXNB][A-Z]|<[/a-z]~',
        'swift' => '~[TFHXNB][A-Z]|[-*+][ \t]~',
        'luadoc' => '~[TFHXNB][A-Z]|@~',
        'powershell' => '~[TFHXNB][A-Z]|\.[A-Za-z]~',
    ];

    /** What may stand between the start of a line and a block tag: indentation, the comment's opener, the stars that lead its lines. */
    private const string DECORATION = " \t/*!#'-";

    private const array POWERSHELL_TAGS = [
        'synopsis' => true,
        'description' => true,
        'parameter' => true,
        'example' => true,
        'inputs' => true,
        'outputs' => true,
        'notes' => true,
        'link' => true,
        'component' => true,
        'role' => true,
        'functionality' => true,
        'forwardhelptargetname' => true,
        'forwardhelpcategory' => true,
        'remotehelprunspace' => true,
        'externalhelp' => true,
    ];

    private const array YARD_TAGS = [
        'abstract' => true,
        'api' => true,
        'attr' => true,
        'attr_reader' => true,
        'attr_writer' => true,
        'author' => true,
        'deprecated' => true,
        'example' => true,
        'note' => true,
        'option' => true,
        'overload' => true,
        'param' => true,
        'private' => true,
        'raise' => true,
        'return' => true,
        'see' => true,
        'since' => true,
        'todo' => true,
        'version' => true,
        'yield' => true,
        'yieldparam' => true,
        'yieldreturn' => true,
        '!method' => true,
        '!attribute' => true,
        '!macro' => true,
        '!group' => true,
        '!endgroup' => true,
        '!scope' => true,
        '!visibility' => true,
        '!parse' => true,
    ];

    private const array XML_TAGS = [
        'summary' => true,
        'remarks' => true,
        'param' => true,
        'typeparam' => true,
        'returns' => true,
        'value' => true,
        'exception' => true,
        'example' => true,
        'code' => true,
        'c' => true,
        'see' => true,
        'seealso' => true,
        'paramref' => true,
        'typeparamref' => true,
        'inheritdoc' => true,
        'include' => true,
        'list' => true,
        'listheader' => true,
        'item' => true,
        'term' => true,
        'description' => true,
        'para' => true,
        'permission' => true,
        'br' => true,
        'b' => true,
        'i' => true,
    ];

    /** Swift Markup's callouts, lower-cased: Swift reads them in any case. */
    private const array SWIFT_CALLOUTS = [
        'attention' => true,
        'author' => true,
        'authors' => true,
        'bug' => true,
        'complexity' => true,
        'copyright' => true,
        'date' => true,
        'experiment' => true,
        'important' => true,
        'invariant' => true,
        'localizationkey' => true,
        'mutatingvariant' => true,
        'nonmutatingvariant' => true,
        'note' => true,
        'parameter' => true,
        'parameters' => true,
        'postcondition' => true,
        'precondition' => true,
        'remark' => true,
        'remarks' => true,
        'requires' => true,
        'returns' => true,
        'seealso' => true,
        'since' => true,
        'tag' => true,
        'todo' => true,
        'throws' => true,
        'version' => true,
        'warning' => true,
    ];

    /** What follows a tag: a type and a name (`@param int $a`), a type (`@return int`), a name that is a type (`@template T`), a reference (`@see Foo::bar()`). */
    private const int NAMED = 1;

    private const int TYPED = 2;

    private const int TYPE_NAME = 3;

    private const int LINK = 4;

    /** How far past a tag its type and name are looked for; they stand on its line, close to it. */
    private const int REACH = 256;

    private const string LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    private const string IDENT = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_';

    private const string IDENT_START = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_';

    /** Bytes a bare type may hold besides brackets and identifier bytes: `int|null`, `?Foo`, `\App\User`, `non-empty-string`, `'a'|'b'`. */
    private const string TYPE_BYTES = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_\\|&?:,.\'"=-';

    /**
     * Write a comment: as one run of $kind, or split at its markers and tags. The
     * dialect applies to a doc comment, and to any comment where the dialect says so
     * ({@see DocDialect::inPlainComments()}); markers apply everywhere.
     */
    public static function write(Renderer $out, string $text, TokenKind $kind = TokenKind::Comment, ?DocDialect $dialect = null): void
    {
        if ($dialect !== null && $kind !== TokenKind::DocComment && ! $dialect->inPlainComments()) {
            $dialect = null;
        }
        $key = $dialect->value ?? '';
        $i = strcspn($text, self::STOPS[$key]);
        $len = strlen($text);
        if ($i === $len) {
            $out->write($kind, $text);

            return;
        }

        $from = 0; // where the text not yet written begins
        $candidates = self::CANDIDATES[$key];
        while ($i < $len && preg_match($candidates, $text, $match, PREG_OFFSET_CAPTURE, $i) === 1) {
            $i = $match[0][1];
            $byte = $text[$i];
            if ($byte >= 'A' && $byte <= 'Z') {
                $i = self::marker($out, $text, $from, $i, $kind);
            } elseif ($dialect === DocDialect::XmlDoc) {
                $i = self::xmlTag($out, $text, $from, $i, $kind);
            } elseif ($dialect === DocDialect::SwiftMarkup) {
                $i = self::callout($out, $text, $from, $i, $kind);
            } elseif ($dialect === DocDialect::PowerShell) {
                $i = self::psTag($out, $text, $from, $i, $kind);
            } elseif ($dialect !== null) {
                $i = self::tag($out, $text, $from, $i, $dialect, $kind);
            } else {
                $i++;
            }
        }

        if ($from === 0) {
            $out->write($kind, $text);
        } elseif ($from < $len) {
            $out->write($kind, substr($text, $from));
        }
    }

    /**
     * A marker at $i, a capital letter: the word it begins, if it is one of the
     * markers and stands alone, with a `(name)` and a colon after it. Returns where
     * the scan goes on: past the marker, or past the word.
     */
    private static function marker(Renderer $out, string $text, int &$from, int $i, TokenKind $kind): int
    {
        $word = strspn($text, self::IDENT, $i);
        if ($word < 3 || $word > 5 || $i > 0 && (strspn($text, self::IDENT, $i - 1, 1) === 1 || $text[$i - 1] >= "\x80") || ($text[$i + $word] ?? '') >= "\x80") {
            return $i + max(1, $word);
        }
        if (! array_key_exists(substr($text, $i, $word), self::MARKERS)) {
            return $i + $word;
        }
        $end = $i + $word;
        // A segment of a path or URL (`https://x.com/TODO/page`) is none; after the slashes of an opener (`//TODO`) it is one.
        if (($text[$end] ?? '') === '/' || $i > 0 && $text[$i - 1] === '/' && ! self::afterOpener($text, $i)) {
            return $end;
        }
        // `TODO(alice)`: a name in parentheses, on the line.
        if (($text[$end] ?? '') === '(') {
            $name = strcspn($text, "()\n", $end + 1, 64);
            if ($name > 0 && ($text[$end + 1 + $name] ?? '') === ')') {
                $end += $name + 2;
            }
        }
        if (($text[$end] ?? '') === ':') {
            $end++;
        }
        self::mark($out, $text, $from, $i, $end, TokenKind::CommentMarker, $kind);

        return $end;
    }

    /**
     * A tag at $i, an `@` (or a Doxygen `\`): inline after `{`, or a block tag first
     * on its line. Returns where the scan goes on.
     */
    private static function tag(Renderer $out, string $text, int &$from, int $i, DocDialect $dialect, TokenKind $kind): int
    {
        $inline = $i > 0 && $text[$i - 1] === '{' && $text[$i] === '@';
        if (! $inline && ! self::firstOnLine($text, $i)) {
            return $i + 1;
        }
        $start = $i + 1;
        if ($dialect === DocDialect::Yard && ($text[$start] ?? '') === '!') {
            $start++;
        }
        if (strspn($text, self::LETTERS, $start, 1) === 0) {
            return $i + 1;
        }
        $chars = match ($dialect) {
            // `@ORM\Column`, `@psalm-param`.
            DocDialect::PhpDoc => self::IDENT . '\\-',
            DocDialect::Doxygen, DocDialect::Yard => self::IDENT,
            default => self::IDENT . '-',
        };
        $end = $start + strspn($text, $chars, $start);
        $name = strtolower(substr($text, $i + 1, $end - $i - 1));
        if ($dialect === DocDialect::Yard && ! array_key_exists($name, self::YARD_TAGS)) {
            return $end;
        }
        self::mark($out, $text, $from, $i, $end, TokenKind::DocTag, $kind);
        self::arguments($out, $text, $from, $name, $dialect, $kind);

        return $from;
    }

    /** Whether the slash before $i ends a comment opener: one first on its line, or a `//` that does not follow a scheme's colon. */
    private static function afterOpener(string $text, int $i): bool
    {
        return self::firstOnLine($text, $i) || $i > 1 && $text[$i - 2] === '/' && ($i === 2 || $text[$i - 3] !== ':');
    }

    /** Whether only the decoration of a comment line stands between the start of its line and $i. */
    private static function firstOnLine(string $text, int $i): bool
    {
        $j = $i - 1;
        while ($j >= 0 && str_contains(self::DECORATION, $text[$j])) {
            $j--;
        }

        return $j < 0 || $text[$j] === "\n";
    }

    /**
     * A Swift Markup callout at $i, a list bullet first on its line: `- Returns:`,
     * `- Parameter name:`. Returns where the scan goes on.
     */
    private static function callout(Renderer $out, string $text, int &$from, int $i, TokenKind $kind): int
    {
        $space = strspn($text, " \t", $i + 1);
        $start = $i + 1 + $space;
        $word = strspn($text, self::LETTERS, $start);
        if ($space === 0 || $word === 0 || ! self::firstOnLine($text, $i)) {
            return $i + 1;
        }
        $end = $start + $word;
        $name = strtolower(substr($text, $start, $word));
        $after = $end + strspn($text, " \t", $end);
        $parameter = -1;
        if ($name === 'parameter' && $after > $end) {
            $parameter = $after;
            $after = self::identifier($text, $after, $after + self::REACH);
            $after += strspn($text, " \t", $after);
        }
        if (! array_key_exists($name, self::SWIFT_CALLOUTS) || ($text[$after] ?? '') !== ':' || $parameter === $after) {
            return $end;
        }
        self::mark($out, $text, $from, $start, $end, TokenKind::DocTag, $kind);
        if ($parameter >= 0) {
            self::mark($out, $text, $from, $parameter, self::identifier($text, $parameter, $after), TokenKind::Parameter, $kind);
        }

        return $from;
    }

    /**
     * Write the text from $from to $start as the comment, from $start to $end as $as,
     * and move $from to $end.
     */
    private static function mark(Renderer $out, string $text, int &$from, int $start, int $end, TokenKind $as, TokenKind $kind): void
    {
        if ($start > $from) {
            $out->write($kind, substr($text, $from, $start - $from));
            $from = $start;
        }
        if ($end > $start) {
            $out->write($as, substr($text, $start, $end - $start));
            $from = $end;
        }
    }

    /** The type and name after the tag $name (lower-cased, without its `@`) that ends at $from, where its dialect gives it any. */
    private static function arguments(Renderer $out, string $text, int &$from, string $name, DocDialect $dialect, TokenKind $kind): void
    {
        $shape = self::shape($dialect, $name);
        if ($shape === null) {
            return;
        }
        [$role, $nameKind] = $shape;
        $p = $from;
        // `\param[in,out] name`: the direction is part of the comment.
        if ($dialect === DocDialect::Doxygen && ($text[$p] ?? '') === '[') {
            $inside = strspn($text, 'inout, ', $p + 1, 16);
            if (($text[$p + 1 + $inside] ?? '') !== ']') {
                return;
            }
            $p += $inside + 2;
        }
        $limit = $p + strcspn($text, "\n", $p, self::REACH);
        $space = strspn($text, " \t", $p, $limit - $p);
        if ($space === 0) {
            return;
        }
        $p += $space;

        if ($role === self::LINK) {
            $end = self::reference($text, $p, $limit);
            self::mark($out, $text, $from, $p, $end, TokenKind::Type, $kind);

            return;
        }
        if ($role === self::TYPE_NAME) {
            $end = self::identifier($text, $p, $limit);
            self::mark($out, $text, $from, $p, $end, TokenKind::Type, $kind);

            return;
        }

        $type = self::type($text, $p, $limit, $dialect, $role === self::TYPED);
        if ($type !== null) {
            self::mark($out, $text, $from, $type[0], $type[1], TokenKind::Type, $kind);
            $p = $type[2];
            if ($role === self::TYPED) {
                return;
            }
            $p += strspn($text, " \t", $p, max(0, $limit - $p));
        } elseif ($role === self::TYPED) {
            return;
        }

        $name = self::name($text, $p, $limit, $dialect);
        if ($name === null) {
            return;
        }
        self::mark($out, $text, $from, $name[0], $name[1], $name[2] ? TokenKind::Type : $nameKind, $kind);
        // YARD and LuaDoc put the type after the name: `@param name [String]`, `---@param name string`.
        if ($type === null && ($dialect === DocDialect::Yard || $dialect === DocDialect::LuaDoc)) {
            $p = $name[1] + strspn($text, " \t", $name[1], max(0, $limit - $name[1]));
            $type = self::type($text, $p, $limit, $dialect, $dialect === DocDialect::LuaDoc);
            if ($type !== null) {
                self::mark($out, $text, $from, $type[0], $type[1], TokenKind::Type, $kind);
            }
        }
    }

    /**
     * What a tag is followed by in a dialect, and the kind of the name it introduces.
     *
     * @return array{int, TokenKind}|null
     */
    private static function shape(DocDialect $dialect, string $tag): ?array
    {
        if ($dialect === DocDialect::PhpDoc) {
            // `@psalm-param` and `@phpstan-return` read as `@param` and `@return`.
            foreach (['psalm-', 'phpstan-', 'phan-'] as $tool) {
                if (! str_starts_with($tag, $tool)) {
                    continue;
                }
                $tag = substr($tag, strlen($tool));
                break;
            }
        }

        return match ($dialect) {
            DocDialect::PhpDoc => match ($tag) {
                'param', 'param-out' => [self::NAMED, TokenKind::Parameter],
                'var' => [self::NAMED, TokenKind::Variable],
                'property', 'property-read', 'property-write' => [self::NAMED, TokenKind::Property],
                'return', 'throws', 'mixin', 'extends', 'implements', 'use' => [self::TYPED, TokenKind::Type],
                'template', 'template-covariant', 'template-contravariant' => [self::TYPE_NAME, TokenKind::Type],
                'see', 'link' => [self::LINK, TokenKind::Type],
                default => null,
            },
            DocDialect::JsDoc => match ($tag) {
                'param', 'arg', 'argument' => [self::NAMED, TokenKind::Parameter],
                'property', 'prop' => [self::NAMED, TokenKind::Property],
                'typedef', 'callback' => [self::NAMED, TokenKind::Type],
                'returns', 'return', 'throws', 'exception', 'type', 'yields', 'yield', 'this', 'enum', 'satisfies' => [self::TYPED, TokenKind::Type],
                'template' => [self::TYPE_NAME, TokenKind::Type],
                'link', 'linkcode', 'linkplain', 'see' => [self::LINK, TokenKind::Type],
                default => null,
            },
            DocDialect::Javadoc => match ($tag) {
                'param' => [self::NAMED, TokenKind::Parameter],
                'property' => [self::NAMED, TokenKind::Property],
                'tparam' => [self::TYPE_NAME, TokenKind::Type],
                'throws', 'exception' => [self::TYPED, TokenKind::Type],
                'link', 'linkplain', 'see' => [self::LINK, TokenKind::Type],
                default => null,
            },
            DocDialect::Doxygen => match ($tag) {
                'param' => [self::NAMED, TokenKind::Parameter],
                'tparam' => [self::TYPE_NAME, TokenKind::Type],
                'throw', 'throws', 'exception' => [self::TYPED, TokenKind::Type],
                default => null,
            },
            DocDialect::Yard => match ($tag) {
                'param', 'yieldparam' => [self::NAMED, TokenKind::Parameter],
                'attr', 'attr_reader', 'attr_writer' => [self::NAMED, TokenKind::Property],
                'return', 'raise', 'yieldreturn' => [self::TYPED, TokenKind::Type],
                default => null,
            },
            DocDialect::SwiftMarkup => $tag === 'parameter' ? [self::NAMED, TokenKind::Parameter] : null,
            DocDialect::LuaDoc => match ($tag) {
                'param' => [self::NAMED, TokenKind::Parameter],
                'field' => [self::NAMED, TokenKind::Property],
                'return', 'type', 'class', 'alias', 'generic', 'overload' => [self::TYPED, TokenKind::Type],
                default => null,
            },
            DocDialect::PowerShell => $tag === 'parameter' ? [self::NAMED, TokenKind::Parameter] : null,
            DocDialect::XmlDoc => null,
        };
    }

    /** A PowerShell comment-based help tag at $i (`.SYNOPSIS`, `.PARAMETER name`). */
    private static function psTag(Renderer $out, string $text, int &$from, int $i, TokenKind $kind): int
    {
        if (! self::firstOnLine($text, $i)) {
            return $i + 1;
        }
        $word = strspn($text, self::LETTERS, $i + 1);
        if ($word === 0) {
            return $i + 1;
        }
        $end = $i + 1 + $word;
        $name = strtolower(substr($text, $i + 1, $word));
        if (! array_key_exists($name, self::POWERSHELL_TAGS)) {
            return $end;
        }
        self::mark($out, $text, $from, $i, $end, TokenKind::DocTag, $kind);
        if ($name === 'parameter') {
            self::arguments($out, $text, $from, $name, DocDialect::PowerShell, $kind);
        }

        return $from;
    }

    /**
     * The type at $p, as [start, end, after]: in braces for JSDoc (`{string}`), in
     * brackets for YARD (`[String, nil]`), bare for PHPDoc (`array<int, string>`) and
     * for an exception elsewhere (`IOException`); null when none stands there.
     *
     * @return array{int, int, int}|null
     */
    private static function type(string $text, int $p, int $limit, DocDialect $dialect, bool $typed): ?array
    {
        $byte = $text[$p] ?? '';
        if ($dialect === DocDialect::JsDoc || $dialect === DocDialect::Yard) {
            $open = $dialect === DocDialect::JsDoc ? '{' : '[';
            // `@see {@link Foo}` is an inline tag, not a type.
            if ($byte !== $open || ($text[$p + 1] ?? '') === '@') {
                return null;
            }
            $close = self::closing($text, $p, $limit);

            return $close > ($p + 1) ? [$p + 1, $close, $close + 1] : null;
        }
        // Only PHPDoc writes a type before a name; elsewhere a bare type follows `@throws`.
        if ($dialect === DocDialect::SwiftMarkup || $dialect !== DocDialect::PhpDoc && ! $typed) {
            return null;
        }
        if ($byte === '' || ! str_contains(self::IDENT_START . '\\?(', $byte)) {
            return null;
        }

        $depth = 0;
        $end = $p;
        for ($i = $p; $i < $limit; $i++) {
            $byte = $text[$i];
            if ($byte === '<' || $byte === '(' || $byte === '{' || $byte === '[') {
                $depth++;
            } elseif ($byte === '>' || $byte === ')' || $byte === '}' || $byte === ']') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($byte === ' ' || $byte === "\t") {
                if ($depth === 0) {
                    // PHPDoc callable return type: `callable(int): void $cb`.
                    if ($dialect === DocDialect::PhpDoc && $i >= ($p + 2) && $text[$i - 1] === ':' && $text[$i - 2] === ')') {
                        $i += strspn($text, " \t", $i, $limit - $i) - 1;
                        continue;
                    }
                    break;
                }
            } elseif (! str_contains(self::TYPE_BYTES, $byte)) {
                break;
            }
            if ($depth === 0) {
                $end = $i + 1;
            }
        }
        // The full stop or comma of the sentence is not part of the type.
        while ($end > $p && str_contains('.,:', $text[$end - 1])) {
            $end--;
        }

        return $end > $p ? [$p, $end, $end] : null;
    }

    /** The offset of the bracket that closes the one at $p, on its line and within reach, or $p when there is none. */
    private static function closing(string $text, int $p, int $limit): int
    {
        $open = $text[$p];
        $close = $open === '{' ? '}' : ']';
        $depth = 0;
        for ($i = $p; $i < $limit; $i++) {
            $i += strcspn($text, $open . $close, $i, $limit - $i);
            if ($i >= $limit) {
                break;
            }
            $depth += $text[$i] === $open ? 1 : -1;
            if ($depth === 0) {
                return $i;
            }
        }

        return $p;
    }

    /**
     * The name at $p, as [start, end, isType]: `$name` in PHPDoc (after `&` or `...`),
     * `name`, `[name]` or `options.timeout` in JSDoc, a type parameter `<T>` in
     * Javadoc, an identifier elsewhere.
     *
     * @return array{int, int, bool}|null
     */
    private static function name(string $text, int $p, int $limit, DocDialect $dialect): ?array
    {
        if ($dialect === DocDialect::PhpDoc) {
            $p += strspn($text, '&.', $p, min(4, max(0, $limit - $p)));
            if (($text[$p] ?? '') !== '$') {
                return null;
            }
            $end = self::identifier($text, $p + 1, $limit);

            return $end > ($p + 1) ? [$p, $end, false] : null;
        }
        if ($dialect === DocDialect::JsDoc) {
            // `[name]`, `[name=default]`: an optional parameter.
            $p += ($text[$p] ?? '') === '[' ? 1 : 0;
            if ($p >= $limit || ! str_contains(self::IDENT_START . '$', $text[$p])) {
                return null;
            }

            return [$p, $p + strspn($text, self::IDENT . '$.', $p, $limit - $p), false];
        }
        if ($dialect === DocDialect::Javadoc && ($text[$p] ?? '') === '<') {
            $end = self::identifier($text, $p + 1, $limit);

            return $end > ($p + 1) && ($text[$end] ?? '') === '>' ? [$p + 1, $end, true] : null;
        }
        $end = self::identifier($text, $p, $limit);

        return $end > $p ? [$p, $end, false] : null;
    }

    /** The end of the identifier at $p, or $p when none starts there. */
    private static function identifier(string $text, int $p, int $limit): int
    {
        if ($p >= $limit || strspn($text, self::IDENT_START, $p, 1) === 0) {
            return $p;
        }

        return $p + strspn($text, self::IDENT, $p, $limit - $p);
    }

    /**
     * The end of the type a reference names at $p, before its member: `Foo` in
     * `Foo#bar`, `\App\User` in `\App\User::find()`; $p for a URL or anything else.
     */
    private static function reference(string $text, int $p, int $limit): int
    {
        if ($p >= $limit || ! str_contains(self::IDENT_START . '\\', $text[$p])) {
            return $p;
        }
        $end = $p + strspn($text, self::IDENT . '\\.', $p, $limit - $p);
        if (($text[$end] ?? '') === ':' && ($text[$end + 1] ?? '') === '/') {
            return $p;
        }
        while ($end > $p && $text[$end - 1] === '.') {
            $end--;
        }

        return $end;
    }

    /**
     * An XML documentation tag at $i, a `<`, closed on its line: the tag as a doc
     * tag, the value of its `name` as a parameter (a type in `<typeparam>`) and of
     * its `cref` as a type. Returns where the scan goes on.
     */
    private static function xmlTag(Renderer $out, string $text, int &$from, int $i, TokenKind $kind): int
    {
        $start = $i + 1 + (($text[$i + 1] ?? '') === '/' ? 1 : 0);
        $word = strspn($text, self::LETTERS, $start);
        $after = $start + $word;
        if ($word === 0 || ! array_key_exists(substr($text, $start, $word), self::XML_TAGS) || strspn($text, " \t/>", $after, 1) === 0) {
            return $after > ($i + 1) ? $after : $i + 1;
        }
        $close = $after + strcspn($text, "<>\n", $after, 200);
        if (($text[$close] ?? '') !== '>') {
            return $after;
        }
        $end = $close + 1;
        self::mark($out, $text, $from, $i, $i, TokenKind::DocTag, $kind);
        $tag = substr($text, $i, $end - $i);
        $named = substr($text, $start, $word) === 'typeparam' ? TokenKind::Type : TokenKind::Parameter;
        if (str_contains($tag, '=') && preg_match_all('~\b(name|cref)[ \t]*=[ \t]*(["\'])([^"\'<>]*)\2~', $tag, $attributes, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($attributes as $attribute) {
                [$value, $offset] = $attribute[3];
                $at = $i + $offset;
                self::mark($out, $text, $from, $at, $at + strlen($value), $attribute[1][0] === 'cref' ? TokenKind::Type : $named, TokenKind::DocTag);
            }
        }
        self::mark($out, $text, $from, $end, $end, TokenKind::DocTag, TokenKind::DocTag);

        return $end;
    }
}
