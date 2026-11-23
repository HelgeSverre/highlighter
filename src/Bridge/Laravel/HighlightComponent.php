<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Laravel;

use HelgeSverre\Highlighter\Bridge\BlockOptions;
use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\View\Component;
use Override;

/**
 * `<x-highlight language="php" :line-numbers="true" highlight="2-3">…</x-highlight>`
 *
 * The body is literal code (see {@see BladeTemplate}); `:code="$snippet"` passes
 * code from a variable instead, and wins over a body (in strict mode, both are an
 * error). Every other attribute is a
 * {@see \HelgeSverre\Highlighter\Renderer\RenderOptions} option, written in kebab
 * case as Blade attributes usually are (`line-numbers`, `first-line`,
 * `copy-button`) or as the option name itself; `:options="[…]"` passes an array.
 * An attribute that is not an option, such as `class`, is ignored, or an error in
 * strict mode ({@see CodeBlocks::$strict}): the block's markup is fixed.
 *
 * Every option is a constructor parameter, so Blade hands its value over as it is.
 * Attributes that are not parameters go into Blade's attribute bag, which escapes
 * every bound string for printing in HTML; the highlighter escapes the block
 * itself, and a value escaped twice would show `&amp;` as text.
 */
final class HighlightComponent extends Component implements Htmlable
{
    /** @var array<string, mixed> option name => value, as given */
    private readonly array $given;

    /**
     * @param mixed       $language      a language name; none, or one the highlighter does not know, is plain text
     * @param mixed       $code          the code; wins over the body
     * @param mixed       $options       an array of options; the attributes win over it
     * @param string|null $highlightBody the body between the tags, put here by {@see BladeTemplate}
     */
    public function __construct(
        private readonly CodeBlocks $blocks,
        private readonly mixed $language = null,
        private readonly mixed $code = null,
        private readonly mixed $options = [],
        private readonly ?string $highlightBody = null,
        mixed $lineNumbers = null,
        mixed $firstLine = null,
        mixed $highlight = null,
        mixed $add = null,
        mixed $remove = null,
        mixed $focus = null,
        mixed $collapse = null,
        mixed $lineAnchors = null,
        mixed $wrap = null,
        mixed $title = null,
        mixed $fileName = null,
        mixed $languageBadge = null,
        mixed $copyButton = null,
        mixed $copyLabel = null,
        mixed $bracketPairs = null,
        mixed $bracketLevels = null,
        mixed $indentGuides = null,
        mixed $tabSize = null,
        mixed $diffStats = null,
    ) {
        $this->given = array_filter(compact(BlockOptions::names()), static fn (mixed $value): bool => $value !== null);
    }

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

    /** @throws InvalidOptionException for an attribute that is no option, or for code given twice, when strict */
    #[Override]
    public function toHtml(): string
    {
        $options = is_array($this->options) ? $this->options : [];
        // What is left in the bag is no option: CodeBlocks ignores it, or rejects it when strict.
        foreach ($this->attributes?->getAttributes() ?? [] as $attribute => $value) {
            $options[(string) $attribute] = $value;
        }
        $options = [...$options, ...$this->given];

        $code = $this->code;
        if ($code === null) {
            $code = $this->highlightBody;
        } elseif ($this->highlightBody !== null && $this->blocks->strict) {
            throw new InvalidOptionException('<x-highlight> takes its code from :code or from its body, not both.');
        }

        return $this->blocks->block($code, $this->language, $options);
    }
}
