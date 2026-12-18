<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\CommonMark;

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Highlighter;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Renderer\Inline\CodeRenderer;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use Override;
use Stringable;

/**
 * Highlights inline code that ends in a `{:language}` marker, the rehype-pretty-code
 * notation: `` `$user->name{:php}` `` becomes `<code class="hl-inline" data-lang="php">…</code>`
 * with the marker removed ({@see CodeBlocks::inline()}). The language is read as in a fence,
 * so `{:language-php}` works too. Inline code without a marker, or with a language
 * the registry does not know, renders exactly as CommonMark renders it.
 *
 * Inline code is not a block: it has no `hl-block` around it and does not take
 * `hl-code`, whose padding and full width are the block's.
 */
final readonly class InlineCodeRenderer implements NodeRendererInterface
{
    public function __construct(
        private Highlighter $highlighter,
    ) {}

    /** @return Stringable|string */
    #[Override]
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): Stringable|string
    {
        Code::assertInstanceOf($node);

        return CodeBlocks::inline($this->highlighter, $node->getLiteral()) ?? new CodeRenderer()->render($node, $childRenderer);
    }
}
