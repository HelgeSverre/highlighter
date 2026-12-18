<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Fluid\ViewHelpers;

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use HelgeSverre\Highlighter\Theme\Theme;
use HelgeSverre\Highlighter\Theme\Themes;
use Override;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

/**
 * `<hl:styles />`, or `<hl:styles theme="auto" />`: the `<style>` element the
 * blocks of {@see HighlightViewHelper} need, once per page. The theme styles every
 * block on the page; {@see CssViewHelper} gives the same stylesheet without the
 * element.
 */
final class StylesViewHelper extends AbstractViewHelper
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
        return self::theme($this->blocks, $this->arguments['theme'] ?? null)->styleTag();
    }

    /**
     * A built-in theme by name, or else the theme of $blocks, or else the default.
     *
     * @internal shared with {@see CssViewHelper}
     * @throws InvalidOptionException
     */
    public static function theme(?CodeBlocks $blocks, mixed $name): Theme
    {
        if ($name === null || $name === '') {
            return $blocks !== null ? $blocks->highlighter->theme() : Themes::default();
        }

        return CodeBlocks::theme((string) $name);
    }
}
