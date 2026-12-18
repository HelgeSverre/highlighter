<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

/**
 * The tag conventions of a language's documentation comments, which
 * {@see CommentScan} marks inside them: the tag as a doc tag, and where the
 * convention is regular enough, the type and the name that follow it.
 */
enum DocDialect: string
{
    /** PHPDoc: `@param int|null $id`, `@return static`, `@throws Exception`, inline `{@see Foo}`; types bare, names with `$`. */
    case PhpDoc = 'phpdoc';

    /** JSDoc and TSDoc: `@param {string} name`, `@returns {Promise<void>}`, inline `{@link Foo}`; types in braces. */
    case JsDoc = 'jsdoc';

    /** Javadoc, KDoc, Scaladoc and roxygen2: `@param name`, `@throws IOException`, inline `{@link Foo}`; no types but exceptions. */
    case Javadoc = 'javadoc';

    /** Doxygen: `@param` or `\param`, with a direction (`\param[in] name`), `\tparam T`, `\throws Type`. */
    case Doxygen = 'doxygen';

    /** YARD: `@param name [Type]`, `@return [Type]`; a known tag in any comment, since Ruby has no doc comment syntax. */
    case Yard = 'yard';

    /** XML documentation comments: `<summary>`, `<param name="x">`, `<see cref="Foo"/>` (C#, F#). */
    case XmlDoc = 'xmldoc';

    /** Swift Markup callouts: `- Parameter name:`, `- Returns:`, `- Throws:`. */
    case SwiftMarkup = 'swift';

    /** LuaLS / EmmyLua annotations: `---@param name string`, `---@return number`, `---@field id int`. */
    case LuaDoc = 'luadoc';

    /** PowerShell comment-based help: `.SYNOPSIS`, `.PARAMETER name`, `.EXAMPLE` inside `<# ... #>`. */
    case PowerShell = 'powershell';

    /** Whether the convention marks tags in comments that are not doc comments too. */
    public function inPlainComments(): bool
    {
        return $this === self::Yard || $this === self::PowerShell;
    }
}
