<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter;

/**
 * The semantic vocabulary every grammar emits and every renderer/theme understands.
 *
 * The backing string doubles as a CSS-class suffix (`hl-<value>`) and as the
 * lookup key in a {@see \HelgeSverre\Highlighter\Theme\Theme}. Keep this list small
 * and *semantic* (what a token means), never visual (what color it is) — the Theme
 * owns the mapping from meaning to appearance.
 */
enum TokenKind: string
{
    case Plain = 'plain';
    case Keyword = 'keyword';
    case Type = 'type';
    case Function = 'function';
    case Variable = 'variable';
    case String = 'string';
    case StringEscape = 'string-escape';
    case Number = 'number';
    case Comment = 'comment';
    case DocComment = 'doc-comment';
    case Operator = 'operator';
    case Punctuation = 'punctuation';
    case Tag = 'tag';
    case AttributeName = 'attr-name';
    case AttributeValue = 'attr-value';
    case Property = 'property';
    case Constant = 'constant';
    case Annotation = 'annotation';

    /** The CSS class a {@see \HelgeSverre\Highlighter\Renderer\SpanRenderer} emits for this kind. */
    public function cssClass(string $prefix = 'hl-'): string
    {
        return $prefix . $this->value;
    }

    /** A human label, handy for the web demo legend and CLI `--list`. */
    public function label(): string
    {
        return match ($this) {
            self::StringEscape => 'String escape',
            self::DocComment => 'Doc comment',
            self::AttributeName => 'Attribute name',
            self::AttributeValue => 'Attribute value',
            default => ucfirst($this->value),
        };
    }
}
