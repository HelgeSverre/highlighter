<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Fluid\ViewHelpers;

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use HelgeSverre\Highlighter\Highlighter;
use Override;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

/**
 * `<hl:styles />`, or `<hl:styles theme="auto" />`: the `<style>` element the
 * blocks of {@see HighlightViewHelper} need, once per page. The theme must be the
 * one the blocks use.
 */
final class StylesViewHelper extends AbstractViewHelper
{
    /** @var bool */
    protected $escapeOutput = false;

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
        $theme = $this->arguments['theme'] ?? null;
        if ($theme === null || $theme === '') {
            return ($this->blocks ?? new CodeBlocks())->styleTag();
        }

        return new Highlighter(theme: CodeBlocks::theme((string) $theme))->styleTag();
    }
}
