<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Statamic;

use HelgeSverre\Highlighter\Bridge\BlockOptions;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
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
     * there is none).
     *
     * A Code field's value carries its mode, and Statamic writes `<?php` in it as
     * `&lt;?php` so the code can be printed into a template unescaped. The block
     * escapes everything itself, so that one replacement is undone.
     *
     * @return array{string, string}
     * @throws InvalidOptionException
     */
    public static function code(mixed $value): array
    {
        if ($value instanceof Value) {
            $value = $value->value();
        }
        if ($value instanceof ArrayableString) {
            $mode = $value->extra()['mode'] ?? null;
            $code = str_replace('&lt;?php', '<?php', (string) $value->value());

            return [$code, is_string($mode) ? self::MODES[$mode] ?? $mode : ''];
        }

        return match (true) {
            $value === null => ['', ''],
            is_string($value) || is_int($value) || is_float($value) || $value instanceof Stringable => [(string) $value, ''],
            default => throw new InvalidOptionException('The highlighter code must be a string, got ' . get_debug_type($value) . '.'),
        };
    }

    /**
     * A language given in a template, '' for none.
     *
     * @throws InvalidOptionException
     */
    public static function language(mixed $language): string
    {
        if ($language instanceof Value) {
            $language = $language->value();
        }

        return match (true) {
            $language === null || $language === false => '',
            is_string($language) => $language,
            $language instanceof Stringable => (string) $language,
            default => throw InvalidOptionException::language($language),
        };
    }

    /**
     * Block options from Antlers parameters. A name is an option name as written
     * (`lineNumbers`) or in the snake or kebab case Antlers parameters usually take
     * (`line_numbers`, `line-numbers`); anything else is an error.
     *
     * @param iterable<array-key, mixed> $parameters
     * @return array<string, mixed>
     * @throws InvalidOptionException
     */
    public static function options(iterable $parameters): array
    {
        $names = BlockOptions::names();
        $options = [];
        foreach ($parameters as $parameter => $value) {
            $parameter = (string) $parameter;
            $name = in_array($parameter, $names, true) ? $parameter : Str::camel($parameter);
            if (! in_array($name, $names, true)) {
                throw InvalidOptionException::unknown($parameter);
            }
            $options[$name] = $value instanceof Value ? $value->value() : $value;
        }

        return $options;
    }
}
