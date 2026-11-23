<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Latte;

use Generator;
use Latte\CompileException;
use Latte\Compiler\Escaper;
use Latte\Compiler\Nodes\FragmentNode;
use Latte\Compiler\Nodes\Php\Expression\ArrayNode;
use Latte\Compiler\Nodes\Php\ExpressionNode;
use Latte\Compiler\Nodes\StatementNode;
use Latte\Compiler\Nodes\TextNode;
use Latte\Compiler\PrintContext;
use Latte\Compiler\Tag;
use Latte\Compiler\TemplateLexer;
use Latte\Compiler\TemplateParser;
use Override;

/**
 * `{highlight php, lineNumbers: true}…{/highlight}`
 *
 * The body is literal text: while it is read, Latte tags are switched off (as with
 * `{syntax off}`) and so is HTML parsing, so `{$var}`, `{if}` and markup inside it
 * are code, not template. It is captured when the template compiles and passed to
 * {@see HighlighterExtension::tag()} at render time with the language and options,
 * which are ordinary Latte expressions. The tag may only stand in HTML text: its
 * output is a block of HTML.
 */
final class HighlightNode extends StatementNode
{
    public string $code = '';

    public ?ExpressionNode $language = null;

    public ?ArrayNode $options = null;

    /**
     * @return Generator<int, list<string>|null, array{FragmentNode, Tag|null}, self>
     * @throws CompileException
     */
    public static function create(Tag $tag, TemplateParser $parser): Generator
    {
        if ($tag->isNAttribute()) {
            throw new CompileException('Attribute n:highlight is not supported, use {highlight}…{/highlight}.', $tag->position);
        }

        $node = new self();
        $node->position = $tag->position;
        if (! $tag->parser->isEnd()) {
            $node->language = $tag->parser->parseUnquotedStringOrExpression();
            $tag->parser->stream->tryConsume(',');
        }
        if (! $tag->parser->isEnd()) {
            $node->options = $tag->parser->parseArguments();
        }

        // The block takes the place of the tag in the markup, indentation included.
        $tag->outputMode = $tag::OutputKeepIndentation;

        $lexer = $parser->getLexer();
        $lexer->setSyntax('off', $tag->name);
        $lexer->pushState(TemplateLexer::StatePlain);
        try {
            [$content] = yield;
        } finally {
            $lexer->popState();
            $lexer->popSyntax();
        }

        foreach ($content->children as $child) {
            if (! $child instanceof TextNode) {
                // With tags and HTML switched off, the lexer produces only text.
                throw new CompileException('Unexpected content in {highlight}.', $child->position);
            }
            $node->code .= $child->content;
        }

        return $node;
    }

    /** @throws CompileException */
    #[Override]
    public function print(PrintContext $context): string
    {
        if ($context->getEscaper()->getState() !== Escaper::HtmlText) {
            throw new CompileException('{highlight} is allowed only in HTML text.', $this->position);
        }

        return $context->format(
            'echo $this->global->highlighter->tag(%dump, %raw, %raw) %line;',
            $this->code,
            $this->language?->print($context) ?? 'null',
            $this->options?->print($context) ?? 'null',
            $this->position,
        );
    }

    #[Override]
    public function &getIterator(): Generator
    {
        if ($this->language !== null) {
            yield $this->language;
        }
        if ($this->options !== null) {
            yield $this->options;
        }
    }
}
