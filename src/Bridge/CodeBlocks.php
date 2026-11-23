<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge;

use HelgeSverre\Highlighter\Grammar\Grammar;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\Support\Source;
use HelgeSverre\Highlighter\Theme\Theme;
use HelgeSverre\Highlighter\Theme\Themes;
use HelgeSverre\Highlighter\TokenKind;
use NoDiscard;
use Override;

/**
 * What the framework bridges share: a {@see Highlighter}, default options from the
 * framework's configuration, and options given as an array (see {@see BlockOptions}).
 *
 * Code in a language the highlighter does not know renders as plain, escaped text
 * in the same block markup (`data-lang="text"`), line numbers and marked lines
 * included, rather than failing the page: in a template the language often comes
 * from content.
 */
final class CodeBlocks
{
    /** Renders unknown languages; built on first use. */
    private ?Highlighter $plain = null;

    /** @var array<array-key, mixed> */
    private readonly array $defaults;

    /**
     * @param array<array-key, mixed> $options defaults for every block, named as in
     *                                         every bridge; a block's own options win
     * @throws InvalidOptionException
     */
    public function __construct(
        public readonly Highlighter $highlighter = new Highlighter(),
        array $options = [],
    ) {
        BlockOptions::validate($options);
        $this->defaults = $options;
    }

    /** The same blocks, default options included, in another theme. */
    #[NoDiscard]
    public function withTheme(Theme $theme): self
    {
        return new self(new Highlighter($this->highlighter->languages(), $theme), $this->defaults);
    }

    /**
     * A built-in theme by the name configuration files use: one of {@see Themes::names()}.
     *
     * @throws InvalidOptionException
     */
    public static function theme(string $name): Theme
    {
        return Themes::byName($name) ?? throw InvalidOptionException::theme($name);
    }

    /**
     * $code as a complete `<pre>` block, like {@see Highlighter::block()}.
     *
     * @param array<array-key, mixed> $options
     * @throws InvalidOptionException
     */
    #[NoDiscard('this returns the highlighted block')]
    public function block(string $code, string $language, array $options = []): string
    {
        $code = Source::normalize($code);
        $lineCount = $code === '' ? 0 : substr_count($code, "\n") + 1;
        $merged = $this->defaults;
        foreach ($options as $name => $value) {
            // A null is "not set" here too, so it leaves the default in place.
            if ($value === null && array_key_exists($name, $merged)) {
                continue;
            }
            $merged[$name] = $value;
        }
        $renderOptions = BlockOptions::resolve($merged, $lineCount);

        if ($language !== '' && $this->highlighter->languages()->has($language)) {
            return $this->highlighter->block($code, $language, $renderOptions);
        }

        return $this->plain()->block($code, 'text', $renderOptions);
    }

    /** The stylesheet the blocks need. */
    public function css(): string
    {
        return $this->highlighter->css();
    }

    /** {@see css()} in a `<style>` element. */
    public function styleTag(): string
    {
        return $this->highlighter->styleTag();
    }

    private function plain(): Highlighter
    {
        if ($this->plain === null) {
            $languages = new LanguageRegistry();
            $languages->register('text', new class implements Grammar {
                #[Override]
                public function tokenize(string $code, Renderer $out): void
                {
                    if ($code !== '') {
                        $out->write(TokenKind::Plain, $code);
                    }
                }
            });
            $this->plain = new Highlighter($languages, $this->highlighter->theme());
        }

        return $this->plain;
    }
}
