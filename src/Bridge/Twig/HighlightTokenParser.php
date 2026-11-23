<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Twig;

use Override;
use Twig\Node\AutoEscapeNode;
use Twig\Node\Node;
use Twig\Token;
use Twig\TokenParser\AbstractTokenParser;

/**
 * Parses `{% highlight <language> [with <options>] %}…{% endhighlight %}`.
 */
final class HighlightTokenParser extends AbstractTokenParser
{
    #[Override]
    public function parse(Token $tag): Node
    {
        $line = $tag->getLine();
        $stream = $this->parser->getStream();

        $language = $this->parser->parseExpression();
        $options = $stream->nextIf(Token::NAME_TYPE, 'with') !== null ? $this->parser->parseExpression() : null;
        $stream->expect(Token::BLOCK_END_TYPE);

        $body = $this->parser->subparse(static fn (Token $next): bool => $next->test('endhighlight'), true);
        $stream->expect(Token::BLOCK_END_TYPE);

        // The body is code that the highlighter escapes as a whole; escaping what
        // it prints as well would show `&lt;` in the highlighted code.
        return new HighlightNode(new AutoEscapeNode(false, $body, $line), $language, $options, $line);
    }

    #[Override]
    public function getTag(): string
    {
        return 'highlight';
    }
}
