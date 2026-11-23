<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Latte;

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use HelgeSverre\Highlighter\Bridge\Snippet;
use HelgeSverre\Highlighter\Highlighter;
use Latte\Extension;
use Latte\Runtime\Html;
use Override;
use Stringable;

/**
 * Highlighting for Latte 3 templates (Nette and standalone):
 *
 *     {highlightStyles()}
 *     {$snippet->code|highlight: $snippet->language, lineNumbers: true}
 *     {highlight php, highlight: '2-3'}
 *         <?php
 *         echo "{$not_a_variable}";
 *     {/highlight}
 *
 * The filter's first argument is the language and the rest are options, named
 * (`lineNumbers: true`) or as arrays (`[wrap: true]`). The tag takes the same, the
 * language unquoted if it is a plain word. A language the highlighter does not
 * know, an empty one or none renders as plain text (see {@see CodeBlocks}).
 *
 * The tag's body is code, not template (see {@see HighlightNode}) and is dedented
 * (see {@see Snippet::dedent()}). The filter's output is HTML that Latte prints as
 * is; the code in it is escaped by the highlighter.
 *
 * Register it with `$latte->addExtension(new HighlighterExtension())`; in Nette, list
 * it under `latte: extensions:` in the configuration. latte/latte is not a
 * dependency of this package: require it yourself.
 */
final class HighlighterExtension extends Extension
{
    private readonly CodeBlocks $blocks;

    /**
     * @param array<array-key, mixed> $options defaults for every block
     * @throws InvalidOptionException
     */
    public function __construct(?Highlighter $highlighter = null, array $options = [])
    {
        $this->blocks = new CodeBlocks($highlighter ?? new Highlighter(), $options);
    }

    /** @return array<string, callable> */
    #[Override]
    public function getTags(): array
    {
        return ['highlight' => HighlightNode::create(...)];
    }

    /** @return array<string, callable> */
    #[Override]
    public function getFilters(): array
    {
        return ['highlight' => $this->filter(...)];
    }

    /** @return array<string, callable> */
    #[Override]
    public function getFunctions(): array
    {
        return ['highlightStyles' => fn (): Html => new Html($this->blocks->styleTag())];
    }

    /** @return array<string, mixed> */
    #[Override]
    public function getProviders(): array
    {
        return ['highlighter' => $this];
    }

    /**
     * The `{highlight}` tag's output; the compiled template calls it.
     *
     * @param array<array-key, mixed>|null $options
     * @throws InvalidOptionException
     */
    public function tag(string $body, mixed $language, ?array $options): Html
    {
        return new Html($this->blocks->block(Snippet::dedent($body), self::language($language), self::options($options ?? [])));
    }

    /**
     * @param array<array-key, mixed> $options named options, or arrays of them
     * @throws InvalidOptionException
     */
    private function filter(mixed $code, mixed $language = null, mixed ...$options): Html
    {
        if ($code instanceof Stringable) {
            $code = (string) $code;
        }
        if ($code !== null && ! is_scalar($code)) {
            throw new InvalidOptionException('The highlighter code must be a string, got ' . get_debug_type($code) . '.');
        }

        return new Html($this->blocks->block((string) $code, self::language($language), self::options($options)));
    }

    /**
     * Named options as given, and the options in each array given by position.
     *
     * @param array<array-key, mixed> $options
     * @return array<array-key, mixed>
     * @throws InvalidOptionException
     */
    private static function options(array $options): array
    {
        $merged = [];
        foreach ($options as $name => $value) {
            if (is_string($name)) {
                $merged[$name] = $value;
                continue;
            }
            if (! is_array($value)) {
                throw InvalidOptionException::value('options', $value, 'named options, or an array of them');
            }
            $merged = [...$merged, ...$value];
        }

        return $merged;
    }

    /** @throws InvalidOptionException */
    private static function language(mixed $language): string
    {
        if ($language instanceof Stringable) {
            $language = (string) $language;
        }
        if ($language === null) {
            return '';
        }
        if (! is_string($language)) {
            throw InvalidOptionException::language($language);
        }

        return $language;
    }
}
