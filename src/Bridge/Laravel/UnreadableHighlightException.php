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

    public static function tag(int $line, int $limit): self
    {
        return new self(
            "The <x-highlight> tag on line {$line} of the template does not end within {$limit} bytes, or holds another <x-highlight or </x-highlight before its '>'. Close the tag, and pass such text in an attribute from a variable.",
        );
    }

    public static function nested(int $line): self
    {
        return new self(
            "An attribute of the <x-highlight> tag on line {$line} of the template contains <x-highlight or </x-highlight, which Blade's component compiler reads as a tag. Pass that text from a variable instead.",
        );
    }
}
