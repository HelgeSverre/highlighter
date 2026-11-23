# Framework bridges

The bridges in `src/Bridge/` put the highlighter into Markdown, templates and frameworks. None of their packages is a dependency of this one: require the one you use.

| Bridge     | Package                          | Entry point                                                    |
| ---------- | -------------------------------- | -------------------------------------------------------------- |
| CommonMark | `league/commonmark` ^2.7         | `Bridge\CommonMark\HighlighterExtension`                       |
| Laravel    | `illuminate/view` ^12 or ^13     | `Bridge\Laravel\HighlighterServiceProvider` (auto-discovered)  |
| Twig       | `twig/twig` ^3.21                | `Bridge\Twig\HighlighterExtension`                             |
| Symfony    | `symfony/http-kernel` ^7.3 or ^8 | `Bridge\Symfony\HighlighterBundle`                             |
| Craft CMS  | `twig/twig`                      | the Twig extension, registered from a module or plugin         |
| Statamic   | `statamic/cms` ^6                | `Bridge\Statamic\HighlighterServiceProvider` (auto-discovered) |
| Latte      | `latte/latte` ^3.1               | `Bridge\Latte\HighlighterExtension`                            |
| Parsedown  | `erusev/parsedown` ^1.8          | `Bridge\Parsedown\HighlightedParsedown`, `…Extra`              |
| Fluid      | `typo3fluid/fluid` ^5            | `Bridge\Fluid\ViewHelpers\HighlightViewHelper`                 |

Every bridge prints the same block markup as `Highlighter::block()` ([Block anatomy](block-anatomy.md)), and the page needs the theme stylesheet once: `$highlighter->styleTag()`, `@highlightStyles` in Blade, `highlight_css()` in Twig, `{{ highlight:styles }}` in Antlers, `{highlightStyles()}` in Latte, `<hl:styles />` in Fluid.

## Install

Every bridge takes the same three steps:

1. Install the library: `composer require helgesverre/highlighter` (PHP 8.5 or later).
2. Have the framework's package installed. In a Laravel, Symfony, Statamic, Craft or Nette project it already is; elsewhere require it, with the command each section gives.
3. Register the bridge (Laravel and Statamic do this on their own) and print the theme stylesheet once per page.

Each section below starts with these steps for its framework.

[Other systems](#other-systems) lists recipes for systems the bridges already cover (Kirby, Drupal, Hyde, Jigsaw, spatie/laravel-markdown and more) and the ones left out.

## Options

The bridges take block options as an array whose keys are the `RenderOptions` constructor parameters: `lineNumbers`, `firstLine`, `highlight`, `add`, `remove`, `focus`, `collapse`, `lineAnchors`, `wrap`, `title`, `fileName`, `languageBadge`, `copyButton`, `copyLabel`, `bracketPairs`, `bracketLevels`, `indentGuides`, `tabSize` and `diffStats`. The list is read from `RenderOptions` itself, so a new option reaches every bridge.

Values are accepted in the forms templates produce:

- flags as a bool, `1`/`0`, or `'true'`/`'false'`/`'1'`/`'0'`;
- numbers as an int or a digit string;
- `highlight`, `add`, `remove` and `focus` as an int, a list, or a string such as `'1,3-5'`;
- `collapse` as a list of `'from-to'` strings or `[from, to]` pairs, or a string such as `'3-5,9-12'`;
- `null` as "not set", so a block's `null` leaves the default in place.

Line numbers in ranges are the numbers in the gutter: with `firstLine: 10`, `highlight: '10-11'` marks the first two lines. A range written backwards is read forwards, and ranges are clamped to the lines the block has.

Options set once (in a constructor or a config file) apply to every block, and a block's own options win. An unknown option name or a value an option cannot take throws `HelgeSverre\Highlighter\Bridge\InvalidOptionException`, which implements `HighlighterException`.

A language the highlighter does not know renders as plain, escaped text in the same block markup, with `data-lang="text"`, rather than failing the page, since in a template the language often comes from content. The exception is CommonMark, which hands such a block back to CommonMark's own renderer.

`Bridge\CodeBlocks` is what the bridges share and can be used directly: `new CodeBlocks($highlighter, options: ['lineNumbers' => true])`, then `->block($code, 'php', ['highlight' => '2'])`, `->css()` and `->styleTag()`.

## CommonMark

```sh
composer require helgesverre/highlighter league/commonmark
```

Add the extension to the environment and print the stylesheet once:

```php
use HelgeSverre\Highlighter\Bridge\CommonMark\HighlighterExtension;
use HelgeSverre\Highlighter\Highlighter;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\MarkdownConverter;

$highlighter = new Highlighter();
$environment = new Environment();
$environment->addExtension(new CommonMarkCoreExtension());
$environment->addExtension(new HighlighterExtension($highlighter, options: ['copyButton' => true]));

echo $highlighter->styleTag(), new MarkdownConverter($environment)->convert($markdown);
```

`new HighlighterExtension(?Highlighter $highlighter = null, array $options = [], ?string $defaultLanguage = null, bool $inlineCode = true)`:

- Fenced blocks take their language and options from the info string (below). Indented blocks, and fences without a language, use `$defaultLanguage`; without one they render as CommonMark renders them.
- An unknown language falls back to CommonMark's own output (`<pre><code class="language-x">`).
- With `$inlineCode`, inline code that ends in a `{:language}` marker is highlighted: `` `composer install{:bash}` `` renders `<code class="hl-inline" data-lang="bash">…</code>`. Without a marker, with an unknown language, or with only the marker, inline code renders as CommonMark renders it.
- The renderers register above CommonMark's own, so the order of `addExtension()` calls does not matter.
- Highlighted inline code always uses span HTML, even when the highlighter's default renderer is ANSI.

### Fence info strings

````markdown
```php {3-5} title="Create a user" filename="app/User.php" showLineNumbers

```
````

The first word is the language; a leading `language-` is dropped, and options may be attached to it (`php{1,4}`, `ts:line-numbers`). The notations of rehype-pretty-code, Expressive Code and VitePress are read:

| Notation                                                                               | Option                                     |
| -------------------------------------------------------------------------------------- | ------------------------------------------ |
| `{1,3-5}`, `mark=`, `highlight=`, `hl=`                                                | `highlight`                                |
| `ins=`, `add=`                                                                         | `add`                                      |
| `del=`, `remove=`                                                                      | `remove`                                   |
| `focus=`                                                                               | `focus`                                    |
| `collapse={1-5, 12-14}`                                                                | `collapse` (overlapping ranges are merged) |
| `showLineNumbers`, `lineNumbers`, `:line-numbers`; `{10}` or `=10` also sets the start | `lineNumbers` (and `firstLine`)            |
| `startLineNumber=`, `start=`                                                           | `lineNumbers: true` and `firstLine`        |
| `firstLine=`                                                                           | `firstLine` only                           |
| `title=`                                                                               | `title`                                    |
| `filename=`, `file=`                                                                   | `fileName`                                 |
| `wrap`                                                                                 | `wrap`                                     |
| `bracketPairs`, `indentGuides`, `diffStats`, `copyButton`                              | the flag of that name                      |
| `languageBadge` or `languageBadge="PHP"`                                               | `languageBadge`                            |
| `lineAnchors=`, `copyLabel=`, `bracketLevels=` (1 to 6), `tabSize=` (1 to 16)          | the option of that name                    |

Lists may be braced, quoted or bare. Keys ignore case, `-`, `_` and a leading `:`, so `bracket-pairs` and `tab_size=4` work too. A flag is on when it stands alone or has any value but `false`. Range numbers are gutter numbers: with `showLineNumbers{10}`, `{12}` marks the line labelled 12. An info string is author text, so it never throws: unknown keys, word highlights (`/needle/`) and values an option cannot take are dropped.

## Laravel

```sh
composer require helgesverre/highlighter
php artisan vendor:publish --tag=highlighter-config   # optional: config/highlighter.php
php artisan vendor:publish --tag=highlighter-css      # optional: public/vendor/highlighter/*.css
```

Laravel 12 or 13. Put `@highlightStyles` in the layout's `<head>` (or link a published stylesheet), then use the directive or the component in any view.

The service provider is discovered through `composer.json`. It binds `Highlighter` and `CodeBlocks` as singletons, built on first use from `config/highlighter.php` (`theme`, and default `options` for every block), and adds three things to Blade:

```blade
@highlightStyles

@highlight('php', ['lineNumbers' => true, 'highlight' => '2'])
<?php
echo 'hello';
@endhighlight

<x-highlight language="php" :line-numbers="true" first-line="5" highlight="6">
    <?php
    echo 'hello';
</x-highlight>

<x-highlight :language="$lang" :code="$snippet" :options="['wrap' => true]" />
```

- The body of `@highlight` and `<x-highlight>` is literal code: it is cut out before Blade compiles the template, so a `<?php` line does not run and `{{ }}` or `@if` is not compiled. It is dedented.
- `@verbatim`, `{{-- --}}` and `@@highlight` are left alone.
- Component attributes are option names, in kebab case (`line-numbers`, `copy-button`) or as written; `:code` passes code from a variable and `:options` an array. Any other attribute, `class` included, throws.
- `php artisan vendor:publish --tag=highlighter-config` copies the config; `--tag=highlighter-css` copies a stylesheet per built-in theme to `public/vendor/highlighter/`.
- In PHP: `app(CodeBlocks::class)->block($code, 'php', ['lineNumbers' => true])`.

## Twig

```sh
composer require helgesverre/highlighter twig/twig
```

Add the extension where the Twig environment is built, and print the stylesheet once with `highlight_css()`:

```php
$twig->addExtension(new \HelgeSverre\Highlighter\Bridge\Twig\HighlighterExtension());
```

```twig
<style>{{ highlight_css() }}</style>

{{ snippet.code|highlight(snippet.language, { lineNumbers: true }) }}
{{ code|highlight }}

{% highlight 'php' with { highlight: '2-3' } %}
    <?php
    echo 'hi';
{% endhighlight %}
```

`new HighlighterExtension(?Highlighter $highlighter = null, array $options = [])`. The filter works without a language (plain text). The tag's body is dedented, and values printed inside it are not escaped, since the highlighter escapes the whole block. Twig still runs the body, so code that contains Twig syntax goes inside `{% verbatim %}…{% endverbatim %}`, or through the filter.

## Symfony

```sh
composer require helgesverre/highlighter
```

Symfony 7.3 or later, or 8. There is no Flex recipe, so enable the bundle by hand in `config/bundles.php`:

```php
return [
    // …
    HelgeSverre\Highlighter\Bridge\Symfony\HighlighterBundle::class => ['all' => true],
];
```

Then, optionally, configure it in `config/packages/highlighter.yaml`:

```yaml
highlighter:
  theme: auto # github-dark (default), github-light, classic, auto
  options: # defaults for every block, named as in RenderOptions
    lineNumbers: true
    copyButton: true
```

In templates, use the filter, tag and `highlight_css()` shown under [Twig](#twig); put `<style>{{ highlight_css() }}</style>` in the base template.

It registers `Highlighter` (autowirable, and public as the `highlighter` service), `CodeBlocks`, and, when twig/twig is installed, the Twig extension tagged `twig.extension`, so TwigBundle picks it up. Option names are fixed by the configuration tree, and values are checked when the container is built.

## Craft CMS

```sh
composer require helgesverre/highlighter
```

There is no plugin to install from the Plugin Store: Craft's Twig gets the Twig extension, registered from the `init()` of a module (for example the `modules/Module.php` a new Craft project ships with) or of a plugin of your own:

```php
\Craft::$app->getView()->registerTwigExtension(new \HelgeSverre\Highlighter\Bridge\Twig\HighlighterExtension());
```

Templates then use the filter, tag and function shown under [Twig](#twig); put `<style>{{ highlight_css() }}</style>` in the layout. This line has not been run inside Craft; the tests cover the `addExtension()` call it makes.

## Statamic

```sh
composer require helgesverre/highlighter
```

Statamic 6. Put `{{ highlight:styles }}` in the layout's `<head>`; nothing else is needed for Markdown fields, Bard code blocks, the tag and the modifier. Two auto-discovered service providers do the rest. The Laravel one gives Statamic `config/highlighter.php`, `@highlightStyles` and the published stylesheets; the Statamic one, once Statamic has booted, registers:

- the `{{ highlight }}` tag and the `highlight` modifier;
- the CommonMark extension on Statamic's default Markdown parser (`Markdown::addExtension()`), so fenced code is highlighted in Markdown fields and by the `markdown` modifier and `{{ markdown }}` tag, with the same info strings as [CommonMark](#fence-info-strings);
- Bard's code block, replaced through `Augmentor::replaceExtension('codeBlock', …)`.

In an application without Statamic the second provider does nothing. This package is a library, not a Statamic addon, so it registers the way an application's own service provider would, as the Statamic docs show for tags, modifiers, Markdown and Bard.

```antlers
{{ highlight:styles }}

{{ highlight lang="php" line_numbers="true" highlight="2" }}
    <?php
    echo "{{ not_antlers }}";
{{ /highlight }}

{{ highlight:js copy_button="true" }}let a = 1;{{ /highlight:js }}
{{ highlight :code="snippet" lang="python" :options="block_options" }}

{{ snippet | highlight:php }}
{{ snippet | highlight:php:line_numbers:wrap }}
{{ snippet | highlight('php', block_options) }}
{{ code_field | highlight }}
```

- The body of a tag pair is literal code: Antlers inside it is not run, and it is dedented. Antlers writes `<?` as `&lt;?` in templates that may not run PHP, and the tag turns that back.
- The language comes from the tag (`highlight:php`), `lang` or `language`, or the mode of a Code field passed as `code` or piped into the modifier. A Code field's `<?php`, which Statamic stores as `&lt;?php`, is turned back too. No language, or an unknown one, renders as plain text.
- Tag parameters are option names, in snake case (`line_numbers`), kebab case or as written (`lineNumbers`); `:options` passes an array and the parameters win. Any other parameter throws.
- Modifier parameters after the language are flag names to switch on (`line_numbers`, `wrap`) or arrays of options. Antlers cannot pass `name=value` to a modifier.
- `config/highlighter.php` sets the theme and default options for every block, Markdown and Bard included. Its `statamic` key switches the Markdown and Bard integrations off: `'statamic' => ['markdown' => false, 'bard' => false]`.
- Bard: a code block whose `language` the highlighter knows is highlighted; one without a language, or with an unknown one, renders as before. Bard's editor sets the language from pasted `<pre><code class="language-…">` markup or a paste from VS Code.
- A named Markdown parser of your own (`Markdown::extend('docs', …)`) does not get the extension; add it with `->addExtension(fn () => app(\HelgeSverre\Highlighter\Bridge\CommonMark\HighlighterExtension::class))`.
- Antlers in content (a field with `antlers: true`, `Antlers::parse()` on user text) runs only allowed tags and modifiers. Allow these in `config/statamic/antlers.php`: `'allowedContentTags' => ['@default', 'highlight:*']`, `'allowedContentModifiers' => ['@default', 'highlight']`.
- In Blade views of a Statamic site, use the Laravel bridge's `@highlight` and `<x-highlight>`.

Docs relied on: [Markdown](https://statamic.dev/extending/markdown), [Tags](https://statamic.dev/extending/tags), [Modifiers](https://statamic.dev/extending/modifiers), [Bard](https://statamic.dev/extending/bard); the allowlist and the `&lt;?` handling are from the statamic/cms 6 source.

## Latte

```sh
composer require helgesverre/highlighter latte/latte
```

Latte 3.1 or later. Add the extension to the engine, and print the stylesheet once with `{highlightStyles()}`:

```php
$latte->addExtension(new \HelgeSverre\Highlighter\Bridge\Latte\HighlighterExtension());
```

In Nette, under `latte:` in the configuration:

```neon
latte:
	extensions:
		- HelgeSverre\Highlighter\Bridge\Latte\HighlighterExtension
```

```latte
{highlightStyles()}

{$snippet->code|highlight: $snippet->language, lineNumbers: true}
{$code|highlight: php, [wrap: true]}

{highlight php, highlight: '2-3'}
    <?php
    echo "{$not_a_variable}";
{/highlight}

{highlight $lang, ...$options}{$x}{/highlight}
```

`new HighlighterExtension(?Highlighter $highlighter = null, array $options = [])`.

- The filter's first argument is the language; options follow as named arguments or arrays. The filter returns HTML that Latte prints as is; in an attribute Latte turns it into escaped text.
- The tag's body is literal text: while it is read, Latte tags and HTML parsing are off, so `{$var}`, `{if}` and markup are code. It is dedented and replaces the tag in place, indentation included. The tag works only in HTML text, not inside `<script>`, `<style>` or attributes, and not as `n:highlight`.
- No language, or an unknown one, renders as plain text.

## Parsedown

```sh
composer require helgesverre/highlighter erusev/parsedown        # Parsedown ^1.8
composer require erusev/parsedown-extra                          # only for ParsedownExtra
```

Use the highlighting subclass where you used `Parsedown` or `ParsedownExtra`, and print the stylesheet once:

```php
use HelgeSverre\Highlighter\Bridge\Parsedown\HighlightedParsedown;
use HelgeSverre\Highlighter\Bridge\Parsedown\HighlightedParsedownExtra;

echo $highlighter->styleTag(), new HighlightedParsedown($highlighter, options: ['copyButton' => true])->text($markdown);
```

`HighlightedParsedown` and `HighlightedParsedownExtra` take `(?Highlighter $highlighter = null, array $options = [], ?string $defaultLanguage = null)`. Fenced code takes its language and options from the info string, as in [CommonMark](#fence-info-strings); indented code and fences without a language use `$defaultLanguage`. An unknown or missing language renders as Parsedown renders it. Highlighted blocks pass through safe mode, which still escapes the author's own HTML. For a Parsedown subclass of your own, `use HighlightsCodeBlocks` and call `$this->highlightCodeWith(new CodeBlocks(…))` in its constructor.

Kirby 5 parses Markdown with `new Parsedown()` or `new ParsedownExtra()` inside its `markdown` component, so a plugin replaces the component (checked against Kirby 5.6 source, not run):

```php
// site/plugins/highlighter/index.php
use HelgeSverre\Highlighter\Bridge\Parsedown\HighlightedParsedown;
use HelgeSverre\Highlighter\Bridge\Parsedown\HighlightedParsedownExtra;

Kirby::plugin('acme/highlighter', [
    'components' => [
        'markdown' => function (Kirby\Cms\App $kirby, ?string $text = null, array $options = []): string {
            $parser = ($options['extra'] ?? false) ? new HighlightedParsedownExtra() : new HighlightedParsedown();
            $parser->setBreaksEnabled($options['breaks'] ?? true);
            $parser->setSafeMode($options['safe'] ?? false);

            return ($options['inline'] ?? false) ? $parser->line($text ?? '') : $parser->text($text ?? '');
        },
    ],
]);
```

Pico passes its Parsedown instance by reference to `onParsedownRegistered(Parsedown &$parsedown)`, so a plugin can set `$parsedown = new HighlightedParsedownExtra();` (checked against Pico 2.1 source, not run).

## Fluid

```sh
composer require helgesverre/highlighter typo3fluid/fluid
```

Fluid 5 (in TYPO3 it is already installed). Import the namespace in the template; nothing is registered. Print `<hl:styles />` once per page:

```xml
{namespace hl=HelgeSverre\Highlighter\Bridge\Fluid\ViewHelpers}

<hl:styles />

<hl:highlight language="php" lineNumbers="1" highlight="2-3">
    <?php
    echo 'hi';
</hl:highlight>

<hl:highlight language="{snippet.language}" code="{snippet.code}" options="{wrap: 1}" copyButton="{true}" />

{code -> hl:highlight(language: 'js')}
```

- Every option is an argument of its own; `options` passes several and the named arguments win. `theme` picks a built-in theme, on `<hl:highlight>` and `<hl:styles>` alike. An undeclared argument is Fluid's own error.
- The code comes from `code`, or else from the body, dedented. Fluid still parses the body, so `{name}` in it is a variable (printed unescaped into the code, which the highlighter then escapes); braces that are not Fluid syntax, such as `{a: 1}` in JavaScript, stay code. Code that Fluid would misread belongs in `code`.
- Fluid creates view helpers without constructor arguments. In TYPO3, whose container builds view helpers, a configured `CodeBlocks` can be injected; a site-wide prefix is the usual `$GLOBALS['TYPO3_CONF_VARS']['SYS']['fluid']['namespaces']['hl'] = ['HelgeSverre\Highlighter\Bridge\Fluid\ViewHelpers'];` (TYPO3 itself has not been run).

## Other systems

Checked against each project's current source or docs; none of these was run.

| System                  | How                                                                                                                                                                                                                                                                                  |
| ----------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Laravel `Str::markdown` | `Str::markdown($text, [], [app(HighlighterExtension::class)])`: the Laravel provider binds the CommonMark extension built from `config/highlighter.php`.                                                                                                                             |
| spatie/laravel-markdown | In `config/markdown.php`: `'code_highlighting' => ['enabled' => false]` and `'extensions' => [HighlighterExtension::class]`. Class strings are built with `new`, so they get default options; `<x-markdown>` reads the same config.                                                  |
| HydePHP                 | Add `HighlighterExtension::class` to `extensions` in `config/markdown.php` (built with `new`). Hyde wraps every fence in its own code-block view, so the block sits inside that markup.                                                                                              |
| Jigsaw                  | In `config.php`: `'commonmark' => ['extensions' => [new HighlighterExtension()]]` switches Jigsaw to CommonMark. The list replaces Jigsaw's defaults (attributes, smart punctuation, strikethrough, tables): list the ones you want.                                                 |
| Livewire, Filament      | Blade, so the Laravel bridge. In a Filament infolist: `TextEntry::make('code')->formatStateUsing(fn ($state) => new HtmlString(app(CodeBlocks::class)->block($state, 'php')))`, and the stylesheet through a render hook.                                                            |
| Tempest                 | Bind a `MarkdownConverter` with `CommonMarkCoreExtension` and `HighlighterExtension` from an `Initializer`; `<x-markdown>` resolves it from the container. Tempest's own tempest/highlight is the built-in alternative.                                                              |
| Drupal 10/11            | A module's `*.services.yml`: a service of class `HelgeSverre\Highlighter\Bridge\Twig\HighlighterExtension` tagged `{ name: twig.extension }`. Drupal's own escape filter against `is_safe: html` is unchecked.                                                                       |
| Sulu                    | A Symfony application: add `HighlighterBundle` to `config/bundles.php` (Sulu 3 allows Symfony ^6.4, ^7.1 or ^8).                                                                                                                                                                     |
| Sculpin 4               | Return `HighlighterBundle::class` from `getAdditionalSculpinBundles()` in `app/SculpinKernel.php`; Sculpin adds `twig.extension` services to its Twig. Sculpin 4 is in alpha.                                                                                                        |
| October CMS, Winter CMS | A plugin's `registerMarkupTags()`: `['filters' => ['highlight' => fn ($code, $lang = '') => app(CodeBlocks::class)->block($code, $lang)], 'functions' => ['highlight_css' => fn () => app(CodeBlocks::class)->styleTag()]]`. They take filters and functions, not extension objects. |
| michelf/php-markdown    | `$parser->code_block_content_func = fn (string $code, string $lang) => $highlighter->highlight($code, ltrim($lang, '.') ?: 'text');`. The callback fills the parser's own `<pre><code>`, so the block markup and its header are not ours.                                            |
| cebe/markdown           | A subclass of `GithubMarkdown` with `protected function renderCode($block) { return $this->blocks->block($block['content'], $block['language'] ?? ''); }`.                                                                                                                           |
| Plates                  | `$plates->registerFunction('highlight', fn (string $code, string $lang = '') => $blocks->block($code, $lang));`, then `<?= $this->highlight($code, 'php') ?>`. Plates does not escape function output; pass the code unescaped.                                                      |
| Smarty 5                | `$smarty->registerPlugin(Smarty\Smarty::PLUGIN_MODIFIER, 'highlight', fn ($code, $lang = '') => $blocks->block((string) $code, $lang));`. With `escape_html` on, print it with `nofilter`.                                                                                           |
| Yii                     | Views are PHP: call `CodeBlocks` directly, or list the Twig extension in yii2-twig's `extensions` option.                                                                                                                                                                            |

Left out:

- WordPress, on request.
- Grav: plugins are packages of their own (class, blueprints, config) and Grav renders Markdown with its own Parsedown fork, which a plugin can only extend through `onMarkdownInitialized` block types.
- Bolt 6: requires Symfony ^6.4, below the Symfony bundle's ^7.3.
- phpDocumentor: a closed tool with its own templates and highlighting, not an extension point.

## Known limits

- Attributes other CommonMark extensions put on code nodes (for example the Attributes extension) are dropped on highlighted blocks and inline code; fallback blocks keep them.
- Highlighted code is right-trimmed, like all input to the highlighter; in inline code that also drops a space before `{:lang}`.
- CommonMark word highlights (`/needle/`) and the `{:.token}` inline form are not supported.
- A Blade body cannot contain its own `@endhighlight` or `</x-highlight>`. Directive arguments and tag attributes are limited to 2,000 bytes and cannot contain the next opener of their kind.
- An Antlers pair body, a Latte `{highlight}` body and a Fluid body cannot contain their own closing tag. In Antlers, a sample that means the literal text `&lt;?` comes out as `<?`.
- A bad option given to the Statamic modifier is thrown only with `app.debug` on; otherwise Statamic logs it and prints the value unmodified, as it does for every modifier. The tag always throws.
- Statamic's default Markdown parser includes the Attributes extension, whose attributes on fences are dropped as above.
- Bard code blocks take no options: Bard stores only a language.
- Parsedown inline code is not highlighted (`{:lang}` is CommonMark only), and the Parsedown bridge needs Parsedown 1.8.
- The Laravel tests use a plain container with Laravel's `ViewServiceProvider`, not a full application, and the Symfony tests run without FrameworkBundle. The Statamic tests boot Statamic in an Orchestra Testbench application with an empty Stache. The Fluid tests use standalone Fluid, not TYPO3.
