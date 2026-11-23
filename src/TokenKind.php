<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter;

/**
 * The semantic vocabulary every grammar emits and every renderer/theme understands.
 *
 * The backing string doubles as the CSS-class suffix (`hl-<value>`), the JSON
 * `kind`, and the lookup key in a {@see \HelgeSverre\Highlighter\Theme\Theme}. Keep this list small
 * and *semantic* (what a token means), never visual (what color it is) — the Theme
 * owns the mapping from meaning to appearance.
 */
enum TokenKind: string
{
    case Plain = 'plain';
    case Keyword = 'keyword';
    case Type = 'type';
    case Function = 'function';

    /** The name a function or method is given where it is defined: `function name(`, `def name`, `fn name`. A call is {@see self::Function}. */
    case FunctionDefinition = 'function-definition';

    /** A name a function definition's parameter list introduces: `$a` in `function f(int $a = 1)`, `x` in `fn f(x: i32)`. Not its type or default. */
    case Parameter = 'parameter';
    case Variable = 'variable';
    case String = 'string';
    case StringEscape = 'string-escape';
    case Number = 'number';
    case Comment = 'comment';
    case DocComment = 'doc-comment';

    /** A tag in a doc comment: `@param`, `@return`, `{@link`, Doxygen `\brief`, C# `<summary>`. The type and name after it are {@see self::Type} and {@see self::Parameter}. */
    case DocTag = 'doc-tag';

    /** A task marker in a comment: `TODO`, `FIXME(alice):`, `HACK`, `XXX`, `NOTE`, `BUG`. */
    case CommentMarker = 'comment-marker';
    case Operator = 'operator';
    case Punctuation = 'punctuation';
    case Tag = 'tag';
    case AttributeName = 'attr-name';
    case AttributeValue = 'attr-value';
    case Property = 'property';
    case Constant = 'constant';
    case Annotation = 'annotation';
    case Inserted = 'inserted';
    case Deleted = 'deleted';

    /** The parts of a diff's file header line other than the path: the `diff`, `---` or `+++` line and its timestamp. */
    case DiffHeader = 'diff-header';

    /** The path a diff's `---` or `+++` file header names. */
    case DiffPath = 'diff-path';

    /** The line ranges of a diff's hunk header, `@@ -1,5 +1,7 @@`. */
    case DiffRange = 'diff-range';

    /**
     * The kind whose style a theme without a style for this one uses: a definition
     * looks like a call, a parameter like a variable, a doc tag like the doc comment
     * around it and a marker like a comment. Null for the kinds that fall back to
     * plain text.
     */
    public function fallback(): ?self
    {
        return match ($this) {
            self::FunctionDefinition => self::Function,
            self::Parameter => self::Variable,
            self::DocTag => self::DocComment,
            self::CommentMarker => self::Comment,
            default => null,
        };
    }
}
