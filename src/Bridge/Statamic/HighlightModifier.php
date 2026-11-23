<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Statamic;

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use Statamic\Modifiers\Modifier;

/**
 * The `highlight` modifier:
 *
 *     {{ snippet | highlight:php }}
 *     {{ snippet | highlight:php:line_numbers:wrap }}
 *     {{ snippet | highlight('php', block_options) }}
 *     {{ code_field | highlight }}
 *
 * The first parameter is the language. Without one, a Code field's own mode is
 * used, and other values render as plain text, as does a language the highlighter
 * does not know (see {@see CodeBlocks}). Every further parameter is either the name
 * of a flag to switch on, written as for the tag (`line_numbers`, `copyButton`), or
 * an array of options (see {@see AntlersCode::options()}); later ones win.
 */
final class HighlightModifier extends Modifier
{
    /** @var string */
    protected static $handle = 'highlight';

    public function __construct(
        private readonly CodeBlocks $blocks,
    ) {}

    /**
     * @param array<array-key, mixed> $params
     * @throws InvalidOptionException for a flag name that is no option, when strict
     */
    public function index(mixed $value, array $params = []): string
    {
        [$code, $mode] = AntlersCode::code($value);
        $language = AntlersCode::language(array_shift($params));
        if (CodeBlocks::language($language) === '') {
            $language = $mode;
        }

        $options = [];
        foreach ($params as $param) {
            // Anything but a flag name or an array, such as a field that is empty, is no option.
            $param = match (true) {
                is_array($param) => $param,
                is_string($param) && trim($param) !== '' => [trim($param) => true],
                default => [],
            };
            $options = [...$options, ...AntlersCode::options($param)];
        }

        return $this->blocks->block($code, $language, $options);
    }
}
