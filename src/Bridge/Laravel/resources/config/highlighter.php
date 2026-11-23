<?php

declare(strict_types=1);

return [
    /*
     * The theme for every block and for @highlightStyles: github-dark, github-light,
     * classic, or auto (GitHub light, switching to dark with the OS setting).
     */
    'theme' => 'github-dark',

    /*
     * Options for every block; a block's own options win. The names are those of
     * HelgeSverre\Highlighter\Renderer\RenderOptions, for example:
     *
     *     'lineNumbers' => true,
     *     'copyButton' => true,
     *     'wrap' => true,
     */
    'options' => [],

    /*
     * Whether a block option name that does not exist (a component attribute, a
     * key in @highlight's options, an Antlers parameter) throws. Option values
     * never throw: one that cannot be read is dropped. null follows app.debug, so
     * a typo fails while developing and is ignored in production, where an editor
     * may have typed it into content.
     */
    'strict' => null,

    /*
     * Statamic only. The {{ highlight }} tag and modifier are always there; these
     * switch the highlighter on for fenced code in Statamic's default Markdown
     * parser (Markdown fields, the markdown modifier and tag) and for code
     * blocks in Bard fields.
     */
    'statamic' => [
        'markdown' => true,
        'bard' => true,
    ],
];
