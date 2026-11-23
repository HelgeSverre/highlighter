<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Laravel;

use HelgeSverre\Highlighter\Bridge\BlockOptions;
use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use Illuminate\View\Component;
use Override;

/**
 * `<x-highlight language="php" :line-numbers="true" highlight="2-3">…</x-highlight>`
 *
 * The body is literal code (see {@see BladeTemplate}); `:code="$snippet"` passes
 * code from a variable instead. Every other attribute is a
 * {@see \HelgeSverre\Highlighter\Renderer\RenderOptions} option, written in kebab
 * case as Blade attributes usually are (`line-numbers`, `first-line`,
 * `copy-button`) or as the option name itself; `:options="[…]"` passes an array.
 * An attribute that is not an option is an error rather than silently dropped, so
 * HTML attributes such as `class` are rejected: the block's markup is fixed.
 */
final class HighlightComponent extends Component implements Htmlable
{
    /**
     * @param array<array-key, mixed> $options
     */
    public function __construct(
        private readonly CodeBlocks $blocks,
        public string $language = 'text',
        public ?string $code = null,
        public array $options = [],
    ) {}

    /**
     * The component is its own output. Blade sets the attributes after it asks for
     * the view and before it turns the view into HTML, so the block is built in
     * {@see toHtml()}, once they are known.
     */
    #[Override]
    public function render(): self
    {
        return $this;
    }

    /** @throws InvalidOptionException */
    #[Override]
    public function toHtml(): string
    {
        $options = $this->options;
        $names = BlockOptions::names();
        foreach ($this->attributes?->getAttributes() ?? [] as $attribute => $value) {
            $name = in_array($attribute, $names, true) ? $attribute : Str::camel((string) $attribute);
            if (! in_array($name, $names, true)) {
                throw InvalidOptionException::unknown((string) $attribute);
            }
            $options[$name] = $value;
        }

        return $this->blocks->block($this->code ?? '', $this->language, $options);
    }
}
