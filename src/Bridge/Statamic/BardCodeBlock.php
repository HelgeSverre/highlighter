<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Statamic;

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use Override;
use Tiptap\Core\Node;
use Tiptap\Nodes\CodeBlock;

/**
 * Bard's code block, rendered through the highlighter when it has a language the
 * highlighter knows. Bard stores the language as the node's `language` attribute,
 * which the editor sets from pasted `<pre><code class="language-…">` markup or from
 * a paste out of VS Code.
 *
 * A block without a language, or with one the highlighter does not know, renders
 * as the code block it replaces would ($fallback, by default Tiptap's own
 * `<pre><code class="language-…">`), as Markdown code does in the CommonMark bridge.
 */
final class BardCodeBlock extends CodeBlock
{
    public function __construct(
        private readonly CodeBlocks $blocks,
        private readonly ?Node $fallback = null,
    ) {
        parent::__construct();
    }

    /**
     * @param object               $node
     * @param array<string, mixed> $HTMLAttributes
     * @return array<array-key, mixed>|null
     */
    #[Override]
    public function renderHTML($node, $HTMLAttributes = []): ?array
    {
        $language = $node->attrs->language ?? null;
        if (! is_string($language) || $language === '' || ! $this->blocks->highlighter->languages()->has($language)) {
            return $this->fallback !== null ? $this->fallback->renderHTML($node, $HTMLAttributes) : parent::renderHTML($node, $HTMLAttributes);
        }

        $code = '';
        foreach ($node->content ?? [] as $child) {
            $code .= $child->text ?? '';
        }

        // The configured options were checked when CodeBlocks was built, and none are
        // added here, so this cannot throw.
        return ['content' => $this->blocks->block($code, $language)];
    }
}
