<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\CommonMark;

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Renderer\Block\FencedCodeRenderer;
use League\CommonMark\Extension\CommonMark\Renderer\Block\IndentedCodeRenderer;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use Override;
use Stringable;

/**
 * Renders fenced and indented code blocks through {@see CodeBlocks::block()}.
 *
 * The fence's info string picks the language and the presentation (see
 * {@see FenceInfo}); its options win over the extension's default options. A block
 * without a language uses $defaultLanguage; a block whose language is unknown, or
 * that has none and no default applies, is handed to CommonMark's own renderer, so
 * it comes out exactly as it would without this extension:
 * `<pre><code class="language-…">` with escaped text, ready for a client-side
 * highlighter or plain styling.
 */
final readonly class CodeBlockRenderer implements NodeRendererInterface
{
    private ?string $defaultLanguage;

    /**
     * @param string|null $defaultLanguage for indented blocks and fences without a language; read as
     *                                     {@see CodeBlocks::language()} reads it, and one the
     *                                     highlighter does not know is an error here
     * @throws InvalidOptionException for a default language the highlighter does not know
     */
    public function __construct(
        private CodeBlocks $blocks,
        ?string $defaultLanguage = null,
    ) {
        $this->defaultLanguage = $blocks->defaultLanguage($defaultLanguage);
    }

    /** @return Stringable|string */
    #[Override]
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): Stringable|string
    {
        if ($node instanceof FencedCode) {
            $info = FenceInfo::parse($node->getInfo());

            return $this->highlight($node->getLiteral(), $info) ?? new FencedCodeRenderer()->render($node, $childRenderer);
        }

        IndentedCode::assertInstanceOf($node);

        return $this->highlight($node->getLiteral(), new FenceInfo()) ?? new IndentedCodeRenderer()->render($node, $childRenderer);
    }

    /** The highlighted block, or null when no known language applies. */
    private function highlight(string $code, FenceInfo $info): ?string
    {
        $language = $info->language ?? $this->defaultLanguage;
        if (! $this->blocks->knows($language)) {
            return null;
        }

        // FenceInfo only produces options BlockOptions accepts, and the defaults were
        // checked when the extension was built, so this cannot throw.
        return $this->blocks->block($code, $language, $info->options);
    }
}
