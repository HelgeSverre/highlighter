<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\CommonMark;

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\SpanRenderer;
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
 * with the marker removed. The language is read as in a fence ({@see CodeBlocks::language()}),
 * so `{:language-php}` works too. Inline code without a marker, or with a language
 * the registry does not know, renders exactly as CommonMark renders it.
 *
 * Inline code is not a block: it has no `hl-block` around it and does not take
 * `hl-code`, whose padding and full width are the block's.
 */
final readonly class InlineCodeRenderer implements NodeRendererInterface
{
    private SpanRenderer $spans;

    public function __construct(
        private Highlighter $highlighter,
    ) {
        // The highlighter's default renderer may be ANSI or anything else; inline
        // HTML always needs the spans that match its stylesheet.
        $this->spans = new SpanRenderer($highlighter->theme());
    }

    /** @return Stringable|string */
    #[Override]
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): Stringable|string
    {
        Code::assertInstanceOf($node);

        $literal = $node->getLiteral();
        $marker = str_ends_with($literal, '}') ? strrpos($literal, '{:') : false;
        if ($marker === false || $marker === 0) {
            return new CodeRenderer()->render($node, $childRenderer);
        }

        $language = substr($literal, $marker + 2, -1);
        $languages = $this->highlighter->languages();
        if (strcspn($language, " \t") !== strlen($language)) {
            return new CodeRenderer()->render($node, $childRenderer);
        }
        $language = CodeBlocks::language($language);
        if ($language === '' || ! $languages->has($language)) {
            return new CodeRenderer()->render($node, $childRenderer);
        }

        $html = $this->highlighter->highlight(substr($literal, 0, $marker), $language, $this->spans);
        $id = $languages->idOf($language) ?? $language;

        return (
            '<code class="'
            . $this->highlighter->theme()->classPrefix
            . 'inline" data-lang="'
            . htmlspecialchars($id, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '">'
            . $html
            . '</code>'
        );
    }
}
