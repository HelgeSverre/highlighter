<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Parsedown;

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\FenceInfo;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;

/**
 * Highlights the code blocks of a Parsedown 1.8 parser (erusev/parsedown, and
 * subclasses such as ParsedownExtra) through {@see CodeBlocks}. Use it in your own
 * Parsedown subclass when {@see HighlightedParsedown} or
 * {@see HighlightedParsedownExtra} do not fit, and call {@see highlightCodeWith()}
 * from its constructor.
 *
 *  - fenced blocks: the info string picks the language and options, in the
 *    notation the CommonMark bridge reads ({@see FenceInfo});
 *  - indented blocks, and fences without a language: $defaultLanguage;
 *  - inline code ending in `{:php}`, when $inlineCode is on ({@see CodeBlocks::inline()}).
 *
 * A block with no language that applies, or with one the highlighter does not
 * know, renders as Parsedown renders it, `<pre><code class="language-…">`.
 *
 * The block is handed to Parsedown as raw HTML that is allowed in safe mode, which
 * is right because the highlighter escapes all of the code: safe mode is about
 * HTML the author wrote, and none passes through here.
 */
trait HighlightsCodeBlocks
{
    private ?CodeBlocks $highlighterBlocks = null;

    private ?string $highlighterDefaultLanguage = null;

    private bool $highlighterInlineCode = true;

    /**
     * Start highlighting with $blocks; until this is called, code renders as
     * Parsedown renders it.
     *
     * @throws InvalidOptionException for a default language the highlighter does not know
     */
    public function highlightCodeWith(CodeBlocks $blocks, ?string $defaultLanguage = null, bool $inlineCode = true): static
    {
        $this->highlighterDefaultLanguage = $blocks->defaultLanguage($defaultLanguage);
        $this->highlighterBlocks = $blocks;
        $this->highlighterInlineCode = $inlineCode;

        return $this;
    }

    /**
     * @param array<string, mixed> $Line
     * @return array<string, mixed>|null
     */
    protected function blockFencedCode($Line)
    {
        $block = parent::blockFencedCode($Line);
        if (is_array($block)) {
            // Parsedown keeps only the first word of the info string, as a class.
            $text = (string) ($Line['text'] ?? '');
            $block['highlighterInfo'] = trim(substr($text, strspn($text, $text[0] ?? '')), "\t ");
        }

        return $block;
    }

    /**
     * @param array<string, mixed> $Block
     * @return array<string, mixed>
     */
    protected function blockFencedCodeComplete($Block)
    {
        $Block = parent::blockFencedCodeComplete($Block);
        // Parsedown takes off the line break that starts the code when the closing
        // fence is read; a fence left open at the end of the document keeps it.
        $code = $Block['element']['element']['text'] ?? null;
        if (($Block['complete'] ?? false) !== true && is_string($code) && str_starts_with($code, "\n")) {
            $Block['element']['element']['text'] = substr($code, 1);
        }

        return $this->highlighterBlock($Block, FenceInfo::parse((string) ($Block['highlighterInfo'] ?? '')));
    }

    /**
     * @param array<string, mixed> $Excerpt
     * @return array<string, mixed>|null
     */
    protected function inlineCode($Excerpt)
    {
        $inline = parent::inlineCode($Excerpt);
        if (! is_array($inline) || $this->highlighterBlocks === null || ! $this->highlighterInlineCode) {
            return $inline;
        }
        $literal = $inline['element']['text'] ?? null;
        $html = is_string($literal) ? CodeBlocks::inline($this->highlighterBlocks->highlighter, $literal) : null;
        if ($html === null) {
            return $inline;
        }

        $inline['element'] = ['rawHtml' => $html, 'allowRawHtmlInSafeMode' => true];

        return $inline;
    }

    /**
     * @param array<string, mixed> $Block
     * @return array<string, mixed>
     */
    protected function blockCodeComplete($Block)
    {
        $Block = parent::blockCodeComplete($Block);

        return $this->highlighterBlock($Block, new FenceInfo());
    }

    /**
     * $Block as a highlighted block, or unchanged when no known language applies.
     *
     * @param array<string, mixed> $Block
     * @return array<string, mixed>
     */
    private function highlighterBlock(array $Block, FenceInfo $info): array
    {
        $code = $Block['element']['element']['text'] ?? null;
        if ($this->highlighterBlocks === null || ! is_string($code)) {
            return $Block;
        }

        $html = $this->highlighterBlocks->blockIfKnown($code, $info->language ?? $this->highlighterDefaultLanguage, $info->options);
        if ($html === null) {
            return $Block;
        }

        $Block['element'] = [
            'rawHtml' => $html,
            'allowRawHtmlInSafeMode' => true,
            'autobreak' => true,
        ];

        return $Block;
    }
}
