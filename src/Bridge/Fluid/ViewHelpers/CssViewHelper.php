<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Fluid\ViewHelpers;

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use Override;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

/**
 * `<hl:css />`, or `<hl:css theme="auto" />`: the stylesheet of
 * {@see StylesViewHelper} without the `<style>` element, for a page that adds its
 * styles another way. In TYPO3 that is the asset collector, which can hash inline
 * styles for its Content-Security-Policy:
 *
 *     <f:asset.css identifier="highlighter" csp="1"><hl:css /></f:asset.css>
 */
final class CssViewHelper extends AbstractViewHelper
{
    /** @var bool */
    protected $escapeOutput = false;

    /**
     * @param CodeBlocks|null $blocks whose theme is printed when no `theme` is given;
     *                                TYPO3's container can inject the configured one
     */
    public function __construct(
        private readonly ?CodeBlocks $blocks = null,
    ) {}

    #[Override]
    public function initializeArguments(): void
    {
        $this->registerArgument('theme', 'string', 'A built-in theme: github-dark, github-light, classic or auto');
    }

    /** @throws InvalidOptionException */
    #[Override]
    public function render(): string
    {
        return StylesViewHelper::theme($this->blocks, $this->arguments['theme'] ?? null)->css;
    }
}
