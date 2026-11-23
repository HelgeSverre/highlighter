<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Laravel;

use HelgeSverre\Highlighter\Exception\HighlighterException;
use InvalidArgumentException;

/**
 * Thrown while a Blade template is compiled, when a `@highlight` directive or an
 * `<x-highlight>` tag that has a body cannot be read. Left to Blade, that body
 * would be compiled as a template, so its `<?php` would run and its `{{ }}` would
 * be evaluated; failing the compile is the only safe answer.
 */
final class UnreadableHighlightException extends InvalidArgumentException implements HighlighterException
{
    public static function arguments(int $line, int $limit): self
    {
        return new self(
            "The arguments of @highlight on line {$line} of the template are not closed before @endhighlight or within {$limit} bytes. Close the argument list, or write @@highlight for the literal text.",
        );
    }

    /** An opener with closers after it, none of which balances it. */
    public static function unbalanced(int $line, string $opener, string $closer): self
    {
        $escape = $opener === '@highlight'
            ? 'In a body, write @@highlight and @@endhighlight for the literal text.'
            : 'Pass code that holds an unbalanced <x-highlight or </x-highlight> with :code from a variable, or use @highlight.';

        return new self(
            "The {$opener} on line {$line} of the template has no {$closer} that closes it: blocks nest, and the closers after it belong to other blocks or are missing. {$escape}",
        );
    }

    /** A closer no opener claims, which is also how a body that ends too early shows itself. */
    public static function strayCloser(int $line, string $closer): self
    {
        $escape = $closer === '@endhighlight'
            ? 'If it is part of a body, that body ended at an earlier @endhighlight: write @@endhighlight for the literal text.'
            : 'If it is part of a body, that body ended at an earlier </x-highlight>: pass such code with :code from a variable, or use @highlight with @@endhighlight.';

        return new self("The {$closer} on line {$line} of the template closes no block. {$escape}");
    }

    /** A block inside a quoted HTML attribute value, where its markup cannot go. */
    public static function inAttribute(int $line, string $opener): self
    {
        return new self(
            "The {$opener} on line {$line} of the template stands inside an HTML attribute value, where a block of HTML cannot go. Write @@highlight for the literal text.",
        );
    }

    public static function tag(int $line, int $limit): self
    {
        return new self(
            "The <x-highlight> tag on line {$line} of the template does not end within {$limit} bytes, or holds a '<' outside a quoted value before its '>'. Close the tag, and pass such text in an attribute from a variable.",
        );
    }

    public static function nested(int $line): self
    {
        return new self(
            "An attribute of the <x-highlight> tag on line {$line} of the template contains <x-highlight or </x-highlight, which Blade's component compiler reads as a tag. Pass that text from a variable instead.",
        );
    }
}
