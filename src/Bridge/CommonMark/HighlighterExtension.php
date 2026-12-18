<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\CommonMark;

use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use HelgeSverre\Highlighter\Highlighter;
use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\ExtensionInterface;
use Override;

/**
 * A league/commonmark extension that renders code through this highlighter:
 *
 *     $environment = new Environment();
 *     $environment->addExtension(new CommonMarkCoreExtension());
 *     $environment->addExtension(new HighlighterExtension(options: ['copyButton' => true]));
 *     echo $highlighter->styleTag(), new MarkdownConverter($environment)->convert($markdown);
 *
 *  - fenced blocks: the info string picks the language and options, in the common
 *    notation ```` ```php {3-5} title="app.php" showLineNumbers ```` (see {@see \HelgeSverre\Highlighter\Bridge\FenceInfo});
 *  - indented blocks: highlighted as $defaultLanguage, which also applies to
 *    fences without a language;
 *  - inline code ending in `{:php}`, when $inlineCode is on (see {@see InlineCodeRenderer}).
 *
 * $options apply to every block, named as in the other bridges (see
 * {@see \HelgeSverre\Highlighter\Bridge\BlockOptions}); an option the info string
 * sets wins. Unlike the info string, they come from the developer, so an unknown
 * name or a bad value fails when the extension is built, as does a
 * $defaultLanguage the highlighter does not know. An info string only ever names
 * options that exist, so there is no strict mode to switch on here.
 *
 * Code in a language the highlighter does not know renders as CommonMark renders
 * it, escaped and unhighlighted. The renderers register above CommonMark's own,
 * so the order of `addExtension()` calls does not matter.
 *
 * league/commonmark is not a dependency of this package: require it yourself.
 */
final readonly class HighlighterExtension implements ExtensionInterface
{
    private const int PRIORITY = 10;

    private CodeBlocks $blocks;

    private CodeBlockRenderer $renderer;

    /**
     * @param array<array-key, mixed> $options         defaults for every block
     * @param string|null             $defaultLanguage for indented blocks and fences without a language
     * @throws InvalidOptionException for a bad default option, or a default language the highlighter does not know
     */
    public function __construct(
        ?Highlighter $highlighter = null,
        array $options = [],
        ?string $defaultLanguage = null,
        private bool $inlineCode = true,
    ) {
        $this->blocks = new CodeBlocks($highlighter ?? new Highlighter(), $options);
        $this->renderer = new CodeBlockRenderer($this->blocks, $defaultLanguage);
    }

    #[Override]
    public function register(EnvironmentBuilderInterface $environment): void
    {
        $blocks = $this->renderer;
        $environment->addRenderer(FencedCode::class, $blocks, self::PRIORITY);
        $environment->addRenderer(IndentedCode::class, $blocks, self::PRIORITY);

        if ($this->inlineCode) {
            $environment->addRenderer(Code::class, new InlineCodeRenderer($this->blocks->highlighter), self::PRIORITY);
        }
    }
}
