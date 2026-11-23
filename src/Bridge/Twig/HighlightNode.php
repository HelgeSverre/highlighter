<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge\Twig;

use Override;
use Twig\Attribute\YieldReady;
use Twig\Compiler;
use Twig\Node\Expression\AbstractExpression;
use Twig\Node\Node;

/**
 * The compiled `{% highlight %}` tag: capture the body's output, then yield it
 * highlighted through {@see HighlighterExtension::tag()}.
 */
#[YieldReady]
final class HighlightNode extends Node
{
    public function __construct(Node $body, AbstractExpression $language, ?AbstractExpression $options, int $line)
    {
        $nodes = ['body' => $body, 'language' => $language];
        if ($options !== null) {
            $nodes['options'] = $options;
        }

        parent::__construct($nodes, [], $line);
    }

    #[Override]
    public function compile(Compiler $compiler): void
    {
        $useYield = $compiler->getEnvironment()->useYield();

        // The capture mirrors Twig's own CaptureNode, which cannot be used here
        // because it ends its output with a statement terminator.
        $compiler
            ->addDebugInfo($this)
            ->write('yield $this->env->getExtension(')
            ->string(HighlighterExtension::class)
            ->raw(')->tag(')
            ->raw($useYield ? "implode('', iterator_to_array(" : '\\Twig\\Extension\\CoreExtension::captureOutput(')
            ->raw("(function () use (&\$context, \$macros, \$blocks) {\n")
            ->indent()
            ->subcompile($this->getNode('body'))
            ->write("return; yield;\n")
            ->outdent()
            ->write('})()')
            ->raw($useYield ? ', false)), ' : '), ')
            ->subcompile($this->getNode('language'));

        if ($this->hasNode('options')) {
            $compiler->raw(', ')->subcompile($this->getNode('options'));
        }

        $compiler->raw(");\n");
    }
}
