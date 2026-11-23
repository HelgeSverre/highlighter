<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Fluid\ViewHelpers;

use HelgeSverre\Highlighter\Bridge\BlockOptions;
use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use HelgeSverre\Highlighter\Bridge\Snippet;
use Override;
use Stringable;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

/**
 * `<hl:highlight language="php" lineNumbers="1" highlight="2-3">…</hl:highlight>`
 *
 * With the namespace imported once per template, and no other registration:
 *
 *     {namespace hl=HelgeSverre\Highlighter\Bridge\Fluid\ViewHelpers}
 *     <hl:styles />
 *     <hl:highlight language="{snippet.language}" code="{snippet.code}" copyButton="1" />
 *
 * The code comes from `code`, or else from the body, which is dedented (see
 * {@see Snippet::dedent()}). Fluid still parses the body, so `{…}` in it is read as
 * Fluid; code with braces belongs in `code` or in a template with
 * `{parsing off}`. Values printed into the body are not escaped first, since the
 * highlighter escapes the whole block.
 *
 * Every {@see \HelgeSverre\Highlighter\Renderer\RenderOptions} option is an
 * argument of its own (see {@see BlockOptions}), and `options="{…}"` passes several
 * at once; the named arguments win. A language the highlighter does not know, or
 * none, renders as plain text (see {@see CodeBlocks}).
 *
 * There is no theme per block: every theme renders the same markup, and a theme's
 * stylesheet styles every block on the page. The theme is the one
 * {@see StylesViewHelper} or {@see CssViewHelper} prints, once per page.
 *
 * typo3fluid/fluid is not a dependency of this package: require it yourself.
 */
final class HighlightViewHelper extends AbstractViewHelper
{
    /** @var bool */
    protected $escapeOutput = false;

    /** @var bool */
    protected $escapeChildren = false;

    /** Built on first use when none was injected. */
    private ?CodeBlocks $default = null;

    /**
     * @param CodeBlocks|null $blocks the highlighter and default options; Fluid itself
     *                                creates view helpers without arguments, TYPO3's
     *                                container can inject a configured one
     */
    public function __construct(
        private readonly ?CodeBlocks $blocks = null,
    ) {}

    /**
     * The arguments that often come from content fields are `mixed`, so a value of an
     * unexpected type (a list, a number) is read by {@see CodeBlocks} rather than
     * rejected by Fluid's argument check.
     */
    #[Override]
    public function initializeArguments(): void
    {
        $this->registerArgument('language', 'mixed', 'The language of the code; plain text when empty or unknown', false, '');
        $this->registerArgument('code', 'mixed', 'The code; the body when not given');
        $this->registerArgument('options', 'mixed', 'Block options by name, as the named arguments take them', false, []);
        // Declared only to explain itself: Fluid's own error for an undeclared argument cannot say where the theme went.
        $this->registerArgument('theme', 'mixed', 'Not an argument of a block: the theme is set once per page by <hl:styles theme="…" />');
        foreach (BlockOptions::names() as $name) {
            $this->registerArgument($name, 'mixed', "The block option {$name}");
        }
    }

    /** @throws InvalidOptionException for the theme argument, or an option name that does not exist when strict */
    #[Override]
    public function render(): string
    {
        if (($this->arguments['theme'] ?? null) !== null) {
            throw InvalidOptionException::blockTheme('<hl:highlight>', '<hl:styles theme="…" /> (or <hl:css theme="…" />)');
        }

        $code = $this->arguments['code'] ?? null;
        if ($code === null) {
            $children = $this->renderChildren();
            $code = Snippet::dedent(is_scalar($children) || $children instanceof Stringable ? (string) $children : '');
        }

        // Anything but an array, such as a field that is empty, is no options.
        $options = $this->arguments['options'] ?? [];
        $options = is_array($options) ? $options : [];
        foreach (BlockOptions::names() as $name) {
            if (($this->arguments[$name] ?? null) === null) {
                continue;
            }
            $options[$name] = $this->arguments[$name];
        }

        return ($this->blocks ?? ($this->default ??= new CodeBlocks()))->block($code, $this->arguments['language'] ?? null, $options);
    }
}
