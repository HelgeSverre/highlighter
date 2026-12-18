<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Parsedown;

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use HelgeSverre\Highlighter\Highlighter;
use Parsedown;

/**
 * Parsedown with highlighted code blocks (see {@see HighlightsCodeBlocks}):
 *
 *     echo $highlighter->styleTag(), new HighlightedParsedown($highlighter)->text($markdown);
 *
 * $options apply to every block, named as in the other bridges (see
 * {@see \HelgeSverre\Highlighter\Bridge\BlockOptions}); an option the info string
 * sets wins. They come from the developer, so an unknown name or a bad value fails
 * here.
 *
 * erusev/parsedown (^1.8) is not a dependency of this package: require it yourself.
 */
final class HighlightedParsedown extends Parsedown
{
    use HighlightsCodeBlocks;

    /**
     * @param array<array-key, mixed> $options defaults for every block
     * @throws InvalidOptionException
     */
    public function __construct(?Highlighter $highlighter = null, array $options = [], ?string $defaultLanguage = null, bool $inlineCode = true)
    {
        $this->highlightCodeWith(new CodeBlocks($highlighter ?? new Highlighter(), $options), $defaultLanguage, $inlineCode);
    }
}
