<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge;

use HelgeSverre\Highlighter\Grammar\PlainLexer;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Support\Source;
use HelgeSverre\Highlighter\Theme\Theme;
use HelgeSverre\Highlighter\Theme\Themes;
use NoDiscard;
use Stringable;

/**
 * What the framework bridges share: a {@see Highlighter}, default options from the
 * framework's configuration, and options given as an array (see {@see BlockOptions}).
 *
 * Code and language often come from content, so neither throws: null, a number or
 * a Stringable is read as text, and anything else as nothing. The language name is
 * read the way people write it ({@see language()}): `' PHP '`, `language-php` and
 * `.php` all mean php. Code in a language the highlighter does not know renders as
 * plain, escaped text in the same block markup (`data-lang="text"`), line numbers
 * and marked lines included, rather than failing the page.
 *
 * A block's option values never throw either (see {@see BlockOptions::resolve()}).
 * An option name that does not exist is a developer's mistake: with $strict on it
 * throws, as it should while developing; off, it is ignored, so a name an editor
 * typed into a template field cannot take a page down.
 */
final class CodeBlocks
{
    /** Renders unknown languages; built on first use. */
    private ?Highlighter $plain = null;

    /** @var array<array-key, mixed> */
    private readonly array $defaults;

    /**
     * @param array<array-key, mixed> $options defaults for every block, named as in
     *                                         every bridge; a block's own options win.
     *                                         They are configuration, so anything
     *                                         wrong with them throws here.
     * @param bool                    $strict  whether a block option name that does
     *                                         not exist throws rather than being ignored
     * @throws InvalidOptionException
     */
    public function __construct(
        public readonly Highlighter $highlighter = new Highlighter(),
        array $options = [],
        public readonly bool $strict = false,
    ) {
        BlockOptions::validate($options);
        $this->defaults = $options;
    }

    /** The same blocks, default options included, in another theme. */
    #[NoDiscard]
    public function withTheme(Theme $theme): self
    {
        return new self(new Highlighter($this->highlighter->languages(), $theme), $this->defaults, $this->strict);
    }

    /**
     * A built-in theme by the name configuration files use: one of {@see Themes::names()}.
     *
     * @throws InvalidOptionException
     */
    public static function theme(string $name): Theme
    {
        return Themes::byName(strtolower(trim($name))) ?? throw InvalidOptionException::theme($name);
    }

    /**
     * $code as a complete `<pre>` block, like {@see Highlighter::block()}.
     *
     * @param mixed                   $code     text, a number, a Stringable or null
     * @param mixed                   $language a language name as people write it (see {@see language()});
     *                                          none, or one the highlighter does not know, is plain text
     * @param array<array-key, mixed> $options  this block's options; they win over the defaults
     * @throws InvalidOptionException for an option name that does not exist, when strict
     */
    #[NoDiscard('this returns the highlighted block')]
    public function block(mixed $code, mixed $language = null, array $options = []): string
    {
        return $this->blockIfKnown($code, $language, $options) ?? $this->renderBlock($code, 'text', $options, $this->plain());
    }

    /**
     * $code as a highlighted `<pre>` block when the highlighter knows $language,
     * or null so the host parser can render it as plain code itself.
     *
     * @param mixed                   $code     text, a number, a Stringable or null
     * @param mixed                   $language a language name as people write it (see {@see language()})
     * @param array<array-key, mixed> $options  this block's options; they win over the defaults
     * @throws InvalidOptionException for an option name that does not exist, when strict
     */
    #[NoDiscard('this returns the highlighted block')]
    public function blockIfKnown(mixed $code, mixed $language = null, array $options = []): ?string
    {
        $language = self::language($language);
        if ($language === '' || ! $this->highlighter->languages()->has($language)) {
            return null;
        }

        return $this->renderBlock($code, $language, $options, $this->highlighter);
    }

    /** @param array<array-key, mixed> $options */
    private function renderBlock(mixed $code, string $language, array $options, Highlighter $highlighter): string
    {
        $code = Source::normalize(self::text($code));
        $lineCount = $code === '' ? 0 : substr_count($code, "\n") + 1;

        return $highlighter->block($code, $language, BlockOptions::resolve($options, $lineCount, $this->defaults, $this->strict));
    }

    /** Whether the highlighter knows $language, read as {@see language()} reads it. */
    public function knows(mixed $language): bool
    {
        $language = self::language($language);

        return $language !== '' && $this->highlighter->languages()->has($language);
    }

    /**
     * A default language set by a developer, as the name it is read as; null for
     * none. Unlike a block's language, which may come from content, one the
     * highlighter does not know is an error.
     *
     * @throws InvalidOptionException
     */
    public function defaultLanguage(?string $language): ?string
    {
        $name = self::language($language);
        if ($name === '') {
            return null;
        }

        return $this->knows($name) ? $name : throw InvalidOptionException::defaultLanguage($language ?? '');
    }

    /**
     * A language name as people write it, as the registry reads it: surrounding
     * whitespace (newlines too) is dropped, and so are a leading `language-` or
     * `lang-` (a CSS class) and a leading `.` (a file extension), in any case. So
     * `' PHP '`, `"php\n"`, `language-php` and `.php` are all `php`. Anything that
     * is not text or a number is no language: ''.
     */
    public static function language(mixed $language): string
    {
        $name = strtolower(trim(self::text($language)));
        foreach (['language-', 'lang-'] as $prefix) {
            if (! str_starts_with($name, $prefix)) {
                continue;
            }
            $name = substr($name, strlen($prefix));
            break;
        }

        return str_starts_with($name, '.') ? substr($name, 1) : $name;
    }

    /** Text, a number or a Stringable as a string; anything else (null, a bool, an array) as ''. */
    private static function text(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            $value instanceof Stringable, is_int($value), is_float($value) => (string) $value,
            default => '',
        };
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
            $languages->register('text', new PlainLexer());
            $this->plain = new Highlighter($languages, $this->highlighter->theme());
        }

        return $this->plain;
    }
}
