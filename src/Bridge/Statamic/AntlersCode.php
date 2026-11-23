<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Statamic;

use HelgeSverre\Highlighter\Bridge\BlockOptions;
use HelgeSverre\Highlighter\Bridge\Snippet;
use Illuminate\Support\Str;
use Statamic\Fields\ArrayableString;
use Statamic\Fields\Value;
use Stringable;

/**
 * What the Antlers tag and modifier share: reading the code, its language and the
 * block options from the values Antlers passes.
 */
final class AntlersCode
{
    /**
     * Modes of Statamic's Code fieldtype (CodeMirror names) that are not ids or
     * aliases in the language registry.
     */
    private const array MODES = [
        'htmlmixed' => 'html',
        'gfm' => 'markdown',
        'yaml-frontmatter' => 'yaml',
        'application/json' => 'json',
        'application/ld+json' => 'json',
        'text/x-java' => 'java',
    ];

    /**
     * The body of a `{{ highlight }}…{{ /highlight }}` pair as the code it holds.
     *
     * Antlers hands a tag its body as written, so the body is literal code. Only
     * `<?`, which Antlers writes as `&lt;?` in templates that may not run PHP, is
     * turned back; a sample that means the text `&lt;?` itself cannot say so.
     */
    public static function body(string $content): string
    {
        return Snippet::dedent(str_replace('&lt;?', '<?', $content));
    }

    /**
     * The code in $value, and the language a Code field picked for it ('' when
     * there is none). A value that is not text, such as the list a Code field
     * holds when it is misconfigured, is no code.
     *
     * A Code field's value carries its mode, and Statamic writes `<?php` in it as
     * `&lt;?php` so the code can be printed into a template unescaped. The block
     * escapes everything itself, so that one replacement is undone.
     *
     * @return array{string, string}
     */
    public static function code(mixed $value): array
    {
        if ($value instanceof Value) {
            $value = $value->value();
        }
        if ($value instanceof ArrayableString) {
            $mode = $value->extra()['mode'] ?? null;
            $code = $value->value();
            $code = is_string($code) ? str_replace('&lt;?php', '<?php', $code) : '';

            return [$code, is_string($mode) ? self::MODES[$mode] ?? $mode : ''];
        }

        return [is_string($value) || is_int($value) || is_float($value) || $value instanceof Stringable ? (string) $value : '', ''];
    }

    /** A language given in a template, unwrapped from a field's value; anything that is not text is none. */
    public static function language(mixed $language): mixed
    {
        return $language instanceof Value ? $language->value() : $language;
    }

    /**
     * Block options from Antlers parameters. A name is an option name as written
     * (`lineNumbers`) or in the snake or kebab case Antlers parameters usually take
     * (`line_numbers`, `line-numbers`). Other names are passed on as written, for
     * {@see \HelgeSverre\Highlighter\Bridge\CodeBlocks} to ignore, or to reject
     * when strict.
     *
     * @param iterable<array-key, mixed> $parameters
     * @return array<string, mixed>
     */
    public static function options(iterable $parameters): array
    {
        $names = BlockOptions::names();
        $options = [];
        foreach ($parameters as $parameter => $value) {
            $parameter = (string) $parameter;
            $name = in_array($parameter, $names, true) ? $parameter : Str::camel($parameter);
            $options[in_array($name, $names, true) ? $name : $parameter] = $value instanceof Value ? $value->value() : $value;
        }

        return $options;
    }
}
