<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Parsedown;

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use HelgeSverre\Highlighter\Highlighter;
use ParsedownExtra;

/**
 * ParsedownExtra with highlighted code blocks (see {@see HighlightsCodeBlocks}):
 *
 *     echo $highlighter->styleTag(), new HighlightedParsedownExtra($highlighter)->text($markdown);
 *
 * $options apply to every block, named as in the other bridges (see
 * {@see \HelgeSverre\Highlighter\Bridge\BlockOptions}); an option the info string
 * sets wins. They come from the developer, so an unknown name or a bad value fails
 * here.
 *
 * erusev/parsedown-extra (^0.9) is not a dependency of this package: require it yourself.
 */
final class HighlightedParsedownExtra extends ParsedownExtra
{
    use HighlightsCodeBlocks;

    /**
     * @param array<array-key, mixed> $options defaults for every block
     * @throws InvalidOptionException
     */
    public function __construct(?Highlighter $highlighter = null, array $options = [], ?string $defaultLanguage = null, bool $inlineCode = true)
    {
        parent::__construct();
        $this->highlightCodeWith(new CodeBlocks($highlighter ?? new Highlighter(), $options), $defaultLanguage, $inlineCode);
    }
}
