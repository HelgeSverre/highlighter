<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

/**
 * The markup dialects {@see MarkupLexer} reads. They share tags, attributes,
 * comments and entities, and differ in where script expressions may appear.
 */
enum MarkupFlavor: string
{
    /** HTML, or XML when the lexer has no languages to delegate to. */
    case Html = 'html';

    /** Vue single-file components: `{{ }}` in text, script in directive attribute values. */
    case Vue = 'vue';

    /** Svelte components: `{expression}` and `{#block}` tags in text and attributes. */
    case Svelte = 'svelte';

    /** Astro components: TypeScript front matter, then `{expression}` in text and attributes. */
    case Astro = 'astro';
}
