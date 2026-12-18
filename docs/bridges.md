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

Every bridge prints the same block markup as `Highlighter::block()` ([Block anatomy](block-anatomy.md)), and the page needs the theme stylesheet once: `$highlighter->styleTag()`, `@highlightStyles` in Blade, `highlight_css()` in Twig, `{{ highlight:styles }}` in Antlers, `{highlightStyles()}` in Latte, `<hl:styles />` (or `<hl:css />` without the `<style>` element) in Fluid.

Every bridge and every recipe marked as run below was installed into a real application and checked in a browser: Laravel 13.43 (with Livewire 4 and spatie/laravel-markdown), Statamic 6.43, Craft 5.12, Symfony 8.1, Drupal 11.4, TYPO3 14.3, Winter 1.2, Filament 5.12, Nette 3.3, Kirby 5.6, Pico 2.1, Hyde 2.0, Jigsaw 1.8, and on their own league/commonmark 2.10, twig 3.31, latte 3.1, Parsedown 1.8, Fluid 5.3, michelf/php-markdown 2.0, cebe/markdown 1.2, Plates 3.6 and Smarty 5.9.

## Install

Every bridge takes the same three steps:

1. Install the library: `composer require helgesverre/highlighter` (PHP 8.5 or later).
2. Have the framework's package installed. In a Laravel, Symfony, Statamic, Craft or Nette project it already is; elsewhere require it, with the command each section gives.
3. Register the bridge (Laravel and Statamic do this on their own) and print the theme stylesheet once per page.

Each section below starts with these steps for its framework.

[Other systems](#other-systems) lists recipes for systems the bridges already cover (Kirby, Drupal, Hyde, Jigsaw, spatie/laravel-markdown and more) and the ones left out.

## Options

The bridges take block options as an array whose keys are the `RenderOptions` constructor parameters: `lineNumbers`, `firstLine`, `highlight`, `add`, `remove`, `focus`, `collapse`, `lineAnchors`, `wrap`, `title`, `fileName`, `languageBadge`, `copyButton`, `copyLabel`, `bracketPairs`, `bracketLevels`, `indentGuides`, `tabSize` and `diffStats`. The list is read from `RenderOptions` itself, so a new option reaches every bridge.

Values are read in the forms templates, content fields and query strings produce:

- flags as a bool, `1`/`0`, or the strings `'true'`/`'false'`, `'1'`/`'0'`, `'yes'`/`'no'` and `'on'`/`'off'`, in any case;
- `languageBadge`, a flag that may instead be the badge text, as a bool, `1`/`0`, or `'true'`/`'false'`/`'1'`/`'0'`; any other text, `'yes'` and `'on'` included, is the label;
- text (`title`, `fileName`, `copyLabel`) as a string, a Stringable, an int or a float, so a title of `2024` that Fluid or a CMS turned into a number still shows; a boolean is not text;
- `lineAnchors` as an id prefix, or as a flag: on (`true`, `1`, `'yes'`, …) is the prefix `L`, off is no anchors. Give every block on a page its own prefix, or ids repeat;
- numbers (`firstLine`, `tabSize`, `bracketLevels`) as an int or a digit string, up to 999,999,999;
- `highlight`, `add`, `remove` and `focus` as an int, a string such as `'1,3-5'`, or a list whose items are any of those;
- `collapse` as a string such as `'3-5,9-12'`, or a list of such strings and `[from, to]` pairs;
- `null`, an empty string and a string of only whitespace as "not set", so a blank form field leaves the default in place.

Line numbers in ranges are the numbers in the gutter: with `firstLine: 10`, `highlight: '10-11'` marks the first two lines. A range written backwards is read forwards, and ranges are clamped to the lines the block has.

**A block's option values never throw**, whatever their type: they often come from content, such as a field an editor typed into, a query parameter (`?wrap[]=1` gives an array), or a CMS that turned `true` into a boolean and an Integer field into `0` or `-1`. A value that cannot be read is dropped, and dropped means "as if not given": the default from configuration stays, or the built-in one.

- a list keeps the items that can be read: `'3-4,6,-8'` marks lines 3, 4 and 6, and so does `['3-4,6,-8']`; a list with nothing readable is dropped;
- a value an option cannot take is dropped: `tabSize: 'banana'`, `tabSize: 99`, `wrap: 2`, `firstLine: -1`, `highlight: 0`, `title: true`, an array for a flag, a number above 999,999,999;
- collapse ranges that overlap are merged, in every form: `'1-3,2-4'` and `['1-3', '2-4']` are `1-4`.

**An unknown option name** is a mistake only a developer makes, where a developer writes it. `CodeBlocks` takes a `strict` switch (off by default): strict, an unknown name throws `HelgeSverre\Highlighter\Bridge\InvalidOptionException`, which implements `HighlighterException`; not strict, it is ignored, so a name an editor typed into content (an Antlers parameter in a field with `antlers: true`) cannot take a page down. Laravel and Statamic follow `app.debug` unless the config's `strict` says otherwise, Symfony follows `kernel.debug` unless `highlighter.strict` does, and the Twig and Latte extensions take `strict: true` in their constructor. CommonMark and Parsedown read only the names an info string can hold, so they have nothing to be strict about. For Fluid, inject a `CodeBlocks` built with `strict: true`.

Options set once (in a constructor or a config file) apply to every block, and a block's own options win. They are configuration, so they are checked strictly when they are set, in every mode, and a typo fails at once: an unknown name, a value that cannot be read (`'3-4,6,-8'` included) or collapse ranges that overlap all throw `InvalidOptionException`, which names the option and the whole value. `BlockOptions::validate()` does this for the bridges.

Code and language are read the same forgiving way in every bridge: `null` is empty, a number or a Stringable is text, and anything else (an array from a misconfigured field) is nothing. The language name is read as people write it: surrounding whitespace and newlines, case, a leading `language-` or `lang-` and a leading `.` do not matter, so `' PHP '`, `"php\n"`, `language-php` and `.php` are all `php`. A registered file extension names its language too: `.blade.php` is Blade, `mjs` JavaScript and `hpp` C++ (`LanguageRegistry::resolve()` reads a name this way). A language the highlighter does not know renders as plain, escaped text in the same block markup, as the `text` language (`data-lang="text"`), rather than failing the page. The exceptions are CommonMark, Parsedown and Bard, which hand such a block back to their own renderer. A _default_ language given to a constructor is configuration: one the highlighter does not know throws there.

`Bridge\CodeBlocks` is what the bridges share and can be used directly: `new CodeBlocks($highlighter, options: ['lineNumbers' => true], strict: true)`, then `->block($code, 'php', ['highlight' => '2'])`, `->css()` and `->styleTag()`. `->blockIfKnown()` takes the same arguments and returns null for a language the highlighter does not know, for a host that renders such code itself. `->withTheme($theme)` gives the same blocks, default options and strictness included, in another theme, `->knows($language)` says whether a language name is highlighted, `CodeBlocks::language($name)` strips a name as `block()` does before looking it up (`' PHP '` is `php`), and `CodeBlocks::inline($highlighter, $literal)` highlights inline code that ends in a `{:language}` marker (null when it has none, or names a language the highlighter does not know).

## Copy button

`copyButton: true` renders a button that is `hidden` until a script wires it up; no bridge ships JavaScript. Add the script from [Block anatomy](block-anatomy.md#the-copy-button) once per page, for example at the end of the layout. It catches clicks on the document and un-hides buttons as they appear, so it does not need to run again after Livewire, htmx or Turbo replace part of the page. A stylesheet rule cannot show the button instead: Tailwind's preflight hides every `[hidden]` element with `!important`.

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

- Fenced blocks take their language and options from the info string (below). Indented blocks, and fences without a language, use `$defaultLanguage`; without one they render as CommonMark renders them. A `$defaultLanguage` the highlighter does not know throws `InvalidOptionException` when the extension is built.
- An unknown language falls back to CommonMark's own output (`<pre><code class="language-x">`).
- With `$inlineCode`, inline code that ends in a `{:language}` marker (read as a fence language is, so `{:language-php}` works) is highlighted: `` `composer install{:bash}` `` renders `<code class="hl-inline" data-lang="bash">…</code>`. Without a marker, with an unknown language, or with only the marker, inline code renders as CommonMark renders it.
- The renderers register above CommonMark's own, so the order of `addExtension()` calls does not matter.
- Highlighted inline code always uses span HTML, even when the highlighter's default renderer is ANSI. `Highlighter::inline($code, $language)` renders the same element without Markdown.

### Fence info strings

````markdown
```php {3-5} title="Create a user" filename="app/User.php" showLineNumbers

```
````

The first word is the language, read as every bridge reads one (`PHP`, `language-php` and `.php` are php), and options may be attached to it (`php{1,4}`, `ts:line-numbers`). A ` ```text ` fence (or `plain`, `plaintext`, `txt`) is a block of plain text with the same options; `none` is no language, and is left to CommonMark. The notations of rehype-pretty-code, Expressive Code and VitePress are read:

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
| `lineAnchors` alone                                                                    | `lineAnchors: 'L'`                         |

Lists may be braced, quoted or bare. Keys ignore case, `-`, `_` and a leading `:`, so `bracket-pairs` and `tab_size=4` work too. A flag is on when it stands alone or has any value but `false`. Range numbers are gutter numbers: with `showLineNumbers{10}`, `{12}` marks the line labelled 12. An info string is author text, so it never throws: unknown keys, word highlights (`/needle/`) and values an option cannot take are dropped, numbers above 999,999,999 included (`{1000000000}` marks nothing rather than a line nobody asked for).

## Laravel

```sh
composer require helgesverre/highlighter
php artisan vendor:publish --tag=highlighter-config   # optional: config/highlighter.php
php artisan vendor:publish --tag=highlighter-css      # optional: public/vendor/highlighter/*.css
```

Laravel 12 or 13. Put `@highlightStyles` in the layout's `<head>` (or link a published stylesheet), then use the directive or the component in any view.

The service provider is discovered through `composer.json`. It binds `Highlighter`, `CodeBlocks` and the CommonMark `HighlighterExtension` as singletons, built on first use from `config/highlighter.php` (`theme`, and default `options` for every block), and adds three things to Blade:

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

- The body of `@highlight` and `<x-highlight>` (or `<x:highlight>`) is literal code: it is cut out before Blade compiles the template, so a `<?php` line does not run and `{{ }}` or `@if` is not compiled. It is dedented.
- `@highlight` without an argument list is plain text; the `(` may also follow on the next line.
- The argument list is read as PHP: a string, comment or heredoc in it may hold `@highlight`, `@endhighlight` or `)`.
- Blocks nest, so a body may show `@highlight(…) … @endhighlight` or `<x-highlight>…</x-highlight>` itself: a block ends at the closer that balances its opener. In a body, only `@highlight` with an argument list opens a nested block; the bare word is text. In a body, `@@endhighlight` and `@@highlight` are the literal text `@endhighlight` and `@highlight`, for a sample that holds one without the other.
- A body is never left to Blade. Compiling fails with `Bridge\Laravel\UnreadableHighlightException`, which names the line, when an argument list or tag that has a closer after it cannot be read (an unclosed bracket or string, more than 2,000 bytes, a `<` outside a quoted attribute value, `<x-highlight` in an attribute), when no closer balances an opener, when a closer is left that no opener claims (which is how a body that holds its own `@endhighlight` shows itself), when a component tag is never closed, and when a block stands inside an HTML attribute value.
- `@verbatim`, `@php … @endphp`, `{{-- --}}`, echoes (`{{ }}`, `{!! !!}`, `@{{ }}`), `<?php … ?>` and `@@highlight` are left alone.
- Component attributes are option names, in kebab case (`line-numbers`, `copy-button`) or as written; `:code` passes code from a variable and `:options` an array. Strings are passed to the block as given and escaped once, by the highlighter. `:code` wins over a body; with both, strict mode throws. An attribute that is no option, `class` included, is ignored, or throws in strict mode.
- `config/highlighter.php` has `strict` (default `null`, which follows `app.debug`): whether an unknown option name throws.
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

`new HighlighterExtension(?Highlighter $highlighter = null, array $options = [], bool $strict = false)`; with `strict`, an unknown option name throws (see [Options](#options)). The filter works without a language (plain text), and takes code, language and options of any type: a null field is empty, and options that are not an array are none. The tag's body is dedented, and values printed inside it are not escaped, since the highlighter escapes the whole block. Twig still runs the body, so code that contains Twig syntax goes inside `{% verbatim %}…{% endverbatim %}`, or through the filter.

## Symfony

```sh
composer require helgesverre/highlighter symfony/twig-bundle
```

Symfony 7.3 or later, or 8. The skeleton (`symfony/skeleton`) has no Twig; `symfony/twig-bundle` is needed for the templates below, and a webapp project already has it. There is no Flex recipe, so enable the bundle by hand in `config/bundles.php`:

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
  strict: true # unknown option names in templates throw; default %kernel.debug%
  options: # defaults for every block, named as in RenderOptions
    lineNumbers: true
    copyButton: true
```

In templates, use the filter, tag and `highlight_css()` shown under [Twig](#twig); put `<style>{{ highlight_css() }}</style>` in the base template.

It registers `Highlighter` (autowirable, and public as the `highlighter` service), `CodeBlocks`, and, when twig/twig is installed, the Twig extension tagged `twig.extension`, so TwigBundle picks it up. Option names are fixed by the configuration tree, and values are checked when the container is built; an error names the path and the whole value, as in `Invalid configuration for path "highlighter.options.tabSize": Highlighter option 'tabSize' takes a whole number from 1 to 16, got int 99.`

## Craft CMS

```sh
composer require helgesverre/highlighter
```

There is no plugin to install from the Plugin Store: Craft's Twig gets the Twig extension, registered from the `init()` of a module or of a plugin of your own. A new Craft 5 project has no `modules/` folder, so a module takes three steps.

1. The module class, in `modules/Module.php`:

   ```php
   <?php

   namespace modules;

   use Craft;
   use HelgeSverre\Highlighter\Bridge\Twig\HighlighterExtension;

   class Module extends \yii\base\Module
   {
       public function init(): void
       {
           Craft::setAlias('@modules', __DIR__);
           parent::init();

           Craft::$app->getView()->registerTwigExtension(new HighlighterExtension());
       }
   }
   ```

2. Load it on every request, in `config/app.php`:

   ```php
   return [
       'id' => App::env('CRAFT_APP_ID') ?: 'CraftCMS',
       'modules' => ['highlighter' => \modules\Module::class],
       'bootstrap' => ['highlighter'],
   ];
   ```

3. Autoload the namespace, in `composer.json`, then run `composer dump-autoload`:

   ```json
   "autoload": {
       "psr-4": { "modules\\": "modules/" }
   }
   ```

Templates then use the filter, tag and function shown under [Twig](#twig); put `<style>{{ highlight_css() }}</style>` in the layout. A Dropdown field can be passed as the language as it is: `{{ entry.code|highlight(entry.language) }}`.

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
- Tag parameters are option names, in snake case (`line_numbers`), kebab case or as written (`lineNumbers`); `:options` passes an array and the parameters win. Values Antlers turns into booleans or numbers never throw (see [Options](#options)). Any other parameter is ignored, or throws with `app.debug` on; the `strict` key of `config/highlighter.php` overrides that.
- Modifier parameters after the language are flag names to switch on (`line_numbers`, `wrap`) or arrays of options. Antlers cannot pass `name=value` to a modifier.
- `config/highlighter.php` sets the theme and default options for every block, Markdown and Bard included. Its `statamic` key switches the Markdown and Bard integrations off: `'statamic' => ['markdown' => false, 'bard' => false]`. The file exists in the application only once it is published: `php artisan vendor:publish --tag=highlighter-config`.
- Bard: a code block whose `language` the highlighter knows is highlighted; one without a language, or with an unknown one, renders as before. Bard's editor sets the language from pasted `<pre><code class="language-…">` markup or a paste from VS Code.
- A named Markdown parser of your own (`Markdown::extend('docs', …)`) does not get the extension; add it with `->addExtension(fn () => app(\HelgeSverre\Highlighter\Bridge\CommonMark\HighlighterExtension::class))`.
- Antlers in content (a field with `antlers: true`, `Antlers::parse()` on user text) runs only allowed tags and modifiers. Allow these in `config/statamic/antlers.php`: `'allowedContentTags' => ['@default', 'highlight:*']`, `'allowedContentModifiers' => ['@default', 'highlight']`. Without them a `{{ highlight }}` tag in content is dropped without an error.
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

{highlight $lang, ...$options}let a = 1;{/highlight}
{$code|highlight: $lang, ...$options}
```

`new HighlighterExtension(?Highlighter $highlighter = null, array $options = [], bool $strict = false)`; with `strict`, an unknown option name throws.

- The filter's first argument is the language; options follow as named arguments or arrays. The filter returns HTML that Latte prints as is; in an attribute Latte turns it into escaped text.
- The tag's body is literal text: while it is read, Latte tags and HTML parsing are off, so `{$var}`, `{if}` and markup are code, and `{highlight php}{$x}{/highlight}` prints the text `{$x}`. Code in a variable goes through the filter. It is dedented and replaces the tag in place, indentation included. The tag works only in HTML text, not inside `<script>`, `<style>` or attributes, and not as `n:highlight`.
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

`HighlightedParsedown` and `HighlightedParsedownExtra` take `(?Highlighter $highlighter = null, array $options = [], ?string $defaultLanguage = null, bool $inlineCode = true)`. Fenced code takes its language and options from the info string, as in [CommonMark](#fence-info-strings); indented code and fences without a language use `$defaultLanguage`. With `$inlineCode`, inline code that ends in a `{:language}` marker is highlighted as in CommonMark. An unknown or missing language renders as Parsedown renders it. Highlighted blocks pass through safe mode, which still escapes the author's own HTML. For a Parsedown subclass of your own, `use HighlightsCodeBlocks` and call `$this->highlightCodeWith(new CodeBlocks(…), $defaultLanguage, $inlineCode)` in its constructor.

Kirby 5 parses Markdown with `new Parsedown()` or `new ParsedownExtra()` inside its `markdown` component, so a plugin replaces the component (run in Kirby 5.6):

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

Print the stylesheet in the site's template, for example `<?= (new HelgeSverre\Highlighter\Highlighter())->styleTag() ?>` in `site/snippets/header.php`.

Pico passes its Parsedown instance by reference to `onParsedownRegistered(Parsedown &$parsedown)`, so a plugin can replace it, and hand the theme the stylesheet as a Twig variable (run in Pico 2.1). The replacement must take over the site's `content_config` (`extra`, `breaks`, `escape`, `auto_urls`), which Pico had applied to the parser it replaces: without it `escape: true` is lost, and an author's `<script>` in Markdown would run.

```php
// plugins/PicoHighlighter.php
use HelgeSverre\Highlighter\Bridge\Parsedown\HighlightedParsedown;
use HelgeSverre\Highlighter\Bridge\Parsedown\HighlightedParsedownExtra;
use HelgeSverre\Highlighter\Highlighter;

class PicoHighlighter extends AbstractPicoPlugin
{
    const API_VERSION = 3;

    public function onParsedownRegistered(Parsedown &$parsedown)
    {
        $config = $this->getPico()->getConfig('content_config');
        $parsedown = $config['extra'] ? new HighlightedParsedownExtra() : new HighlightedParsedown();
        $parsedown->setBreaksEnabled((bool) $config['breaks']);
        $parsedown->setMarkupEscaped((bool) $config['escape']);
        $parsedown->setUrlsLinked((bool) $config['auto_urls']);
    }

    public function onPageRendering(&$templateName, array &$twigVariables)
    {
        $twigVariables['highlighter_css'] = new Highlighter()->styleTag();
    }
}
```

Then `{{ highlighter_css|raw }}` in the theme's `<head>`. A Composer install of Pico needs `composer config allow-plugins.picocms/composer-installer true` before `composer require helgesverre/highlighter`. Pico pins Parsedown 1.8.0-beta-7, which the bridge works with.

## Fluid

```sh
composer require helgesverre/highlighter typo3fluid/fluid
```

Fluid 5. In TYPO3 that means TYPO3 14 or later: TYPO3 13 ships Fluid 4. Import the namespace in the template; nothing is registered. Print the stylesheet once per page:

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

- Every option is an argument of its own; `options` passes several and the named arguments win. `language`, `code`, `options` and the options take values of any type, so a field that is a number, a list or blank never fails the page. An undeclared argument is Fluid's own error; `theme` has a message of its own, since the theme is set on `<hl:styles>`. An unknown name inside `options` is ignored, unless an injected `CodeBlocks` is strict.
- The code comes from `code`, or else from the body, dedented. Fluid still parses the body, so `{name}` in it is a variable (printed unescaped into the code, which the highlighter then escapes); braces that are not Fluid syntax, such as `{a: 1}` in JavaScript, stay code. Code that Fluid would misread belongs in `code`.
- `<hl:styles />` prints the theme's `<style>` element; `theme="auto"` (or `github-light`, `classic`) picks a built-in theme. `<hl:css />` takes the same argument and prints the stylesheet alone. A block has no theme of its own: every theme renders the same markup, and a theme's stylesheet styles every block on the page.

### TYPO3

1. The base distribution pins `config.platform.php` to 8.2, so set it first: `composer config platform.php 8.5.0`, then `composer require helgesverre/highlighter`.
2. A site-wide prefix, so templates need no `{namespace}` line, in an extension's `ext_localconf.php`: `$GLOBALS['TYPO3_CONF_VARS']['SYS']['fluid']['namespaces']['hl'] = ['HelgeSverre\Highlighter\Bridge\Fluid\ViewHelpers'];`
3. Optionally, a configured `CodeBlocks` for every block, in the extension's `Configuration/Services.yaml`. TYPO3's container builds view helpers, so it injects it:

   ```yaml
   services:
     hl.code_blocks:
       class: HelgeSverre\Highlighter\Bridge\CodeBlocks
       arguments:
         $options: { lineNumbers: true, copyButton: true }

     HelgeSverre\Highlighter\Bridge\Fluid\ViewHelpers\HighlightViewHelper:
       public: true
       shared: false
       arguments: ["@hl.code_blocks"]
   ```

   The same entry for `StylesViewHelper` and `CssViewHelper` makes them print the theme of that `CodeBlocks` when no `theme` is given.

4. TYPO3's frontend Content-Security-Policy blocks an inline `<style>` element, so `<hl:styles />` is not applied when it is enforced. Hand the stylesheet to the asset collector instead, which hashes it into the policy:

   ```xml
   <f:asset.css identifier="highlighter" csp="1"><hl:css /></f:asset.css>
   ```

   and allow hashes in the site's `config/sites/<site>/csp.yaml`:

   ```yaml
   enforce: true
   behavior:
     useHash: true
   ```

A `<hl:highlight>` in a content element template takes its code from a field, as in `<hl:highlight language="{data.subheader}" code="{data.bodytext}" title="{data.header}" />`.

## Other systems

Every recipe needs the stylesheet once per page, and says how to print it.

| System                  | Tested with   | How                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                              |
| ----------------------- | ------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Laravel `Str::markdown` | Laravel 13.43 | `Str::markdown($text, [], [app(HighlighterExtension::class)])`: the Laravel provider binds the CommonMark extension built from `config/highlighter.php`. Stylesheet: `@highlightStyles`.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                         |
| spatie/laravel-markdown | Laravel 13.43 | In `config/markdown.php`: `'code_highlighting' => ['enabled' => false]` and `'extensions' => [HighlighterExtension::class]`. Class strings are built with `new`, so they get default options; `<x-markdown>` reads the same config. Stylesheet: `@highlightStyles`.                                                                                                                                                                                                                                                                                                                                                                                                                                                                              |
| HydePHP                 | Hyde 2.0      | Add `HighlighterExtension::class` to `extensions` in `config/markdown.php` (built with `new`), and the stylesheet to the head in `config/hyde.php`: `'head' => (new \HelgeSverre\Highlighter\Highlighter())->styleTag()`. Hyde 2.0 has no code-block view around fences, so the block is ours alone. Hyde removes a `// filepath:` first line from a fence before the extension sees it, so that label is lost, not shown; use `filename=` in the info string.                                                                                                                                                                                                                                                                                   |
| Jigsaw                  | Jigsaw 1.8    | Needs the renderers below, not the extension: see [Jigsaw](#jigsaw).                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                             |
| Livewire                | Livewire 4    | Blade, so the Laravel bridge; blocks re-rendered by Livewire keep working, and the [copy button](#copy-button) script needs no re-run.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                           |
| Filament                | Filament 5.12 | In an infolist: `TextEntry::make('code')->formatStateUsing(fn ($state, $record) => new HtmlString(app(CodeBlocks::class)->block($state, $record?->language)))`. `block()` takes a null code or language (a nullable column), as plain text. Stylesheet, in the panel provider: `->renderHook(PanelsRenderHook::HEAD_END, fn (): string => app(CodeBlocks::class)->styleTag())`.                                                                                                                                                                                                                                                                                                                                                                  |
| Tempest                 |               | Bind a `MarkdownConverter` with `CommonMarkCoreExtension` and `HighlighterExtension` from an `Initializer`; `<x-markdown>` resolves it from the container. Tempest's own tempest/highlight is the built-in alternative.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                          |
| Drupal 10/11            | Drupal 11.4   | A module's `*.services.yml`: a service of class `HelgeSverre\Highlighter\Bridge\Twig\HighlighterExtension` tagged `{ name: twig.extension }`. The filter's output is not escaped again by Drupal. Stylesheet: `<style>{{ highlight_css() }}</style>` in a template.                                                                                                                                                                                                                                                                                                                                                                                                                                                                              |
| Sulu                    |               | A Symfony application: add `HighlighterBundle` to `config/bundles.php` (Sulu 3 allows Symfony ^6.4, ^7.1 or ^8). Stylesheet as under [Symfony](#symfony).                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                        |
| Sculpin 4               |               | Return `HighlighterBundle::class` from `getAdditionalSculpinBundles()` in `app/SculpinKernel.php`; Sculpin adds `twig.extension` services to its Twig. Sculpin 4 is in alpha. Stylesheet: `highlight_css()`.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                     |
| October CMS, Winter CMS | Winter 1.2    | A plugin. Winter sets `'loadDiscoveredPackages' => false`, so register the Laravel provider in the plugin's `register()`: `$this->app->register(\HelgeSverre\Highlighter\Bridge\Laravel\HighlighterServiceProvider::class);`. Then `registerMarkupTags()`: `['filters' => ['highlight' => fn ($code, $lang = null, $options = []) => app(CodeBlocks::class)->block($code, $lang, is_array($options) ? $options : [])], 'functions' => ['highlight_css' => fn () => app(CodeBlocks::class)->styleTag()]]`; the parameters are untyped, so a null field is plain text rather than a type error, used as `{{ code\|highlight('php', { lineNumbers: true }) }}` and `{{ highlight_css() }}`. They take filters and functions, not extension objects. |
| michelf/php-markdown    | michelf 2.0   | `$parser->code_block_content_func = fn (string $code, string $lang) => $highlighter->languages()->has($l = ltrim($lang, '.')) ? $highlighter->highlight($code, $l) : htmlspecialchars($code);`. `highlight()` throws for a language it does not know, hence the guard. The callback fills the parser's own `<pre><code>` with bare token spans: the token colours apply once `$highlighter->styleTag()` is on the page, but the block background, padding and header need `.hl-block`, so the parser's markup is not ours. So is the rest of its HTML: michelf passes raw HTML in Markdown through unless `no_markup` is set, which this recipe does not change.                                                                                 |
| cebe/markdown           | cebe 1.2      | A subclass of `GithubMarkdown` with `protected function renderCode($block) { $info = FenceInfo::parse($block['language'] ?? ''); return $this->blocks->block($block['content'], $info->language, $info->options); }` (`Bridge\FenceInfo`). cebe hands over the whole info string as the language, so it is read as in [CommonMark](#fence-info-strings): ` ``` php {1-3} title="x"` works. Stylesheet: `$blocks->styleTag()`.                                                                                                                                                                                                                                                                       |
| Plates                  | Plates 3.6    | `$plates->registerFunction('highlight', fn ($code, $lang = null) => $blocks->block($code, $lang));` and `registerFunction('highlight_css', fn () => $blocks->styleTag())`, then `<?= $this->highlight($code, 'php') ?>`. Plates does not escape function output; pass the code unescaped. The parameters are untyped, so a null code or language is plain text rather than a type error.                                                                                                                                                                                                                                                                                                                                                         |
| Smarty 5                | Smarty 5.9    | `$smarty->registerPlugin(Smarty\Smarty::PLUGIN_MODIFIER, 'highlight', fn ($code, $lang = null) => $blocks->block($code, $lang));`; `block()` takes a null or numeric code and language as they come. With `escape_html` on, print it with `nofilter`. Stylesheet: assign `$blocks->styleTag()` and print it with `nofilter`.                                                                                                                                                                                                                                                                                                                                                                                                                     |
| Yii                     |               | Views are PHP: call `CodeBlocks` directly, or list the Twig extension in yii2-twig's `extensions` option. Stylesheet: `$blocks->styleTag()`.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                     |

### Jigsaw

Jigsaw rewrites a Markdown file before parsing it (`<?php` to `<{{'?php'}}`, `@` to `{{'@'}}`, `{{` to `@{{`, `{!!` to `@{!!`) and compiles the HTML that comes out as Blade. The highlighter then sees the rewritten code and splits those Blade expressions across token spans, so a fence that holds `<?php`, `@` (a diff's `@@` included) or `{{` breaks the build with a PHP parse error. The renderers therefore go through a wrapper that undoes the rewrite in the code and the info string, and writes `@` and `{` in the HTML as character references, which Blade does not read. A `commonmark` key in the config switches Jigsaw to its CommonMark parser, whose default extensions include smart punctuation; that curls the quotes of Jigsaw's own `{{'@'}}` rewrite, so any `@` in prose (`user@example.com`) breaks the build. The config therefore lists the other defaults (attributes, strikethrough, tables) without it. In `config.php`:

```php
use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\CommonMark\CodeBlockRenderer;
use HelgeSverre\Highlighter\Bridge\CommonMark\InlineCodeRenderer;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\Attributes\AttributesExtension;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

$bladeSafe = static fn (NodeRendererInterface $inner): NodeRendererInterface => new readonly class($inner) implements NodeRendererInterface {
    public function __construct(private NodeRendererInterface $inner) {}

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        $unrewrite = ["{{'@'}}" => '@', "<{{'?php'}}" => '<?php', '@{{' => '{{', '@{!!' => '{!!'];
        $node->setLiteral(strtr($node->getLiteral(), $unrewrite));
        if ($node instanceof FencedCode) {
            $node->setInfo(strtr((string) $node->getInfo(), $unrewrite));
        }

        return str_replace(['@', '{'], ['&#64;', '&#123;'], (string) $this->inner->render($node, $childRenderer));
    }
};
$blocks = new CodeBlocks(options: ['copyButton' => true]);

return [
    // …
    'commonmark' => [
        // Jigsaw's defaults without smart punctuation, which breaks its own rewrite of `@`.
        'extensions' => [new AttributesExtension(), new StrikethroughExtension(), new TableExtension()],
        'renderers' => [
            FencedCode::class => $bladeSafe(new CodeBlockRenderer($blocks)),
            IndentedCode::class => $bladeSafe(new CodeBlockRenderer($blocks)),
            Code::class => $bladeSafe(new InlineCodeRenderer($blocks->highlighter)),
        ],
    ],
];
```

Print the stylesheet in the layout with `{!! (new \HelgeSverre\Highlighter\Highlighter())->styleTag() !!}`. Run with Jigsaw 1.8.8, with fences holding `<?php`, `@foreach`, `{{ }}`, `{!! !!}` and a `diff-php` hunk. An indented code block gets no language, so set one with `new CodeBlockRenderer($blocks, 'php')` if it should be highlighted. The wrapper undoes the rewrite of `.md` files; a `.blade.md` file, which Jigsaw rewrites only at `<?php`, keeps any `@{{` its author wrote as `{{`. A `.blade.md` file is compiled as Blade before its Markdown is read, so a directive in a fence there (`@foreach`) must be written `@@foreach`, as anywhere in Blade.

Left out:

- WordPress, on request.
- Grav: plugins are packages of their own (class, blueprints, config) and Grav renders Markdown with its own Parsedown fork, which a plugin can only extend through `onMarkdownInitialized` block types.
- Bolt 6: requires Symfony ^6.4, below the Symfony bundle's ^7.3.
- phpDocumentor: a closed tool with its own templates and highlighting, not an extension point.

## Known limits

- Attributes other CommonMark extensions put on code nodes (for example the Attributes extension) are dropped on highlighted blocks and inline code; fallback blocks keep them.
- Highlighted code is right-trimmed, like all input to the highlighter; in inline code that also drops a space before `{:lang}`.
- CommonMark word highlights (`/needle/`) and the `{:.token}` inline form are not supported.
- A Blade body holds its own `@endhighlight` only as `@@endhighlight`, or balanced by an `@highlight(…)` before it; an `<x-highlight>` body holds `</x-highlight>` only balanced by an opening tag, so code with a stray one goes through `:code` or the directive. Directive arguments and tag attributes are limited to 2,000 bytes, and an `<x-highlight>` attribute cannot contain `<x-highlight` or `</x-highlight`; with a body after them, any of these fails the compile rather than compiling the body. `@highlight` followed on the next line by a body that starts with `(` reads that line as arguments.
- A Blade attribute string with an echo in it (`title="{{ $t }}"`) is escaped by Blade before the component sees it, and then again by the highlighter: pass such a value bound (`:title="$t"`).
- An Antlers pair body, a Latte `{highlight}` body and a Fluid body cannot contain their own closing tag. In Antlers, a sample that means the literal text `&lt;?` comes out as `<?`.
- An unknown option name given to the Statamic modifier throws only in strict mode, and then, with `app.debug` off but `strict` on, Statamic logs it and prints the value unmodified, as it does for every modifier.
- Statamic's default Markdown parser includes the Attributes extension, whose attributes on fences are dropped as above.
- Bard code blocks take no options: Bard stores only a language.
- league/commonmark throws on Markdown that is not valid UTF-8 before the extension runs.
- A `{:php}` marker in inline code inside a heading stays in the heading's slug and table-of-contents text, which other extensions build from the raw text.
- The Parsedown bridge needs Parsedown 1.8.
