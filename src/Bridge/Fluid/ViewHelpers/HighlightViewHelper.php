<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Fluid\ViewHelpers;

use HelgeSverre\Highlighter\Bridge\BlockOptions;
use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use HelgeSverre\Highlighter\Bridge\Snippet;
use HelgeSverre\Highlighter\Highlighter;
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
 * at once; the named arguments win. `theme` picks a built-in theme. A language the
 * highlighter does not know, or none, renders as plain text (see {@see CodeBlocks}).
 *
 * typo3fluid/fluid is not a dependency of this package: require it yourself.
 */
final class HighlightViewHelper extends AbstractViewHelper
{
    /** @var bool */
    protected $escapeOutput = false;

    /** @var bool */
    protected $escapeChildren = false;

    /** @var array<string, CodeBlocks> by theme name */
    private array $themed = [];

    /**
     * @param CodeBlocks|null $blocks the highlighter and default options; Fluid itself
     *                                creates view helpers without arguments, TYPO3's
     *                                container can inject a configured one
     */
    public function __construct(
        private readonly ?CodeBlocks $blocks = null,
    ) {}

    #[Override]
    public function initializeArguments(): void
    {
        $this->registerArgument('language', 'string', 'The language of the code; plain text when empty or unknown', false, '');
        $this->registerArgument('code', 'string', 'The code; the body when not given');
        $this->registerArgument('options', 'array', 'Block options by name, as the named arguments take them', false, []);
        $this->registerArgument('theme', 'string', 'A built-in theme: github-dark, github-light, classic or auto');
        foreach (BlockOptions::names() as $name) {
            $this->registerArgument($name, 'mixed', "The block option {$name}");
        }
    }

    /** @throws InvalidOptionException */
    #[Override]
    public function render(): string
    {
        $code = $this->arguments['code'] ?? null;
        if ($code === null) {
            $children = $this->renderChildren();
            $code = Snippet::dedent(is_scalar($children) || $children instanceof Stringable ? (string) $children : '');
        }

        $options = $this->arguments['options'] ?? [];
        foreach (BlockOptions::names() as $name) {
            if (($this->arguments[$name] ?? null) === null) {
                continue;
            }
            $options[$name] = $this->arguments[$name];
        }

        return $this->blocks($this->arguments['theme'] ?? null)->block((string) $code, (string) ($this->arguments['language'] ?? ''), $options);
    }

    /** @throws InvalidOptionException */
    private function blocks(?string $theme): CodeBlocks
    {
        if ($theme === null || $theme === '') {
            return $this->blocks ?? ($this->themed[''] ??= new CodeBlocks());
        }

        return $this->themed[$theme] ??= new CodeBlocks(new Highlighter(theme: CodeBlocks::theme($theme)));
    }
}
