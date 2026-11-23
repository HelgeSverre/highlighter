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
    case Inserted = 'inserted';
    case Deleted = 'deleted';

    /** The parts of a diff's file header line other than the path: the `diff`, `---` or `+++` line and its timestamp. */
    case DiffHeader = 'diff-header';

    /** The path a diff's `---` or `+++` file header names. */
    case DiffPath = 'diff-path';

    /** The line ranges of a diff's hunk header, `@@ -1,5 +1,7 @@`. */
    case DiffRange = 'diff-range';
}
