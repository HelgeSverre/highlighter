<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Statamic;

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use Statamic\Tags\Tags;

/**
 * The `{{ highlight }}` tag:
 *
 *     {{ highlight:styles }}
 *
 *     {{ highlight lang="php" line_numbers="true" highlight="2-3" }}
 *         <?php
 *         echo 'hi';
 *     {{ /highlight }}
 *
 *     {{ highlight:php }}…{{ /highlight:php }}
 *     {{ highlight :code="snippet" lang="js" wrap="true" }}
 *
 * The body of a pair is code, not a template: Antlers inside it is not run, and
 * it is dedented (see {@see AntlersCode::body()}). The language
 * comes from the tag (`highlight:php`), from `lang` or `language`, or from a Code
 * field passed as `code`; without one the code renders as plain text, as does a
 * language the highlighter does not know (see {@see CodeBlocks}).
 *
 * Every other parameter is a block option (see {@see AntlersCode::options()}), and
 * `:options="an_array"` passes several at once; the parameters win over it.
 */
final class HighlightTags extends Tags
{
    /** @var string */
    protected static $handle = 'highlight';

    /** The parameters that are not block options. */
    private const array OWN = ['lang', 'language', 'code', 'options'];

    public function __construct(
        private readonly CodeBlocks $blocks,
    ) {}

    /** @throws InvalidOptionException for a parameter that is no option, when strict */
    public function index(): string
    {
        return $this->block(null);
    }

    /**
     * `{{ highlight:<language> }}`: the part after the colon is the language.
     *
     * @throws InvalidOptionException
     */
    public function wildcard(string $language): string
    {
        return $this->block($language);
    }

    /** `{{ highlight:styles }}`: the theme's `<style>` element, once per page. */
    public function styles(): string
    {
        return $this->blocks->styleTag();
    }

    /** @throws InvalidOptionException for a parameter that is no option, when strict */
    private function block(?string $tagLanguage): string
    {
        $parameters = $this->params->all();

        [$code, $mode] = $this->isPair ? [AntlersCode::body((string) $this->content), ''] : AntlersCode::code($parameters['code'] ?? null);
        $language = $tagLanguage ?? AntlersCode::language($parameters['lang'] ?? $parameters['language'] ?? null);
        if (CodeBlocks::language($language) === '') {
            $language = $mode;
        }

        // Anything but an array, such as a field that is empty, is no options.
        $options = $parameters['options'] ?? [];
        $options = [...(is_array($options) ? $options : []), ...AntlersCode::options(array_diff_key($parameters, array_flip(self::OWN)))];

        return $this->blocks->block($code, $language, $options);
    }
}
