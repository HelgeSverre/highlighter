# Framework bridges

The bridges in `src/Bridge/` put the highlighter into Markdown, templates and frameworks. None of their packages is a dependency of this one: require the one you use.

| Bridge     | Package                          | Entry point                                                   |
| ---------- | -------------------------------- | ------------------------------------------------------------- |
| CommonMark | `league/commonmark` ^2.7         | `Bridge\CommonMark\HighlighterExtension`                      |
| Laravel    | `illuminate/view` ^12 or ^13     | `Bridge\Laravel\HighlighterServiceProvider` (auto-discovered) |
| Twig       | `twig/twig` ^3.21                | `Bridge\Twig\HighlighterExtension`                            |
| Symfony    | `symfony/http-kernel` ^7.3 or ^8 | `Bridge\Symfony\HighlighterBundle`                            |
| Craft CMS  | `twig/twig`                      | the Twig extension, registered from a module or plugin        |

Every bridge prints the same block markup as `Highlighter::block()` ([Block anatomy](block-anatomy.md)), and the page needs the theme stylesheet once: `$highlighter->styleTag()`, `@highlightStyles` in Blade, `highlight_css()` in Twig.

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

Enable `HelgeSverre\Highlighter\Bridge\Symfony\HighlighterBundle` in `config/bundles.php`, then configure it in `config/packages/highlighter.yaml`:

```yaml
highlighter:
  theme: auto # github-dark (default), github-light, classic, auto
  options: # defaults for every block, named as in RenderOptions
    lineNumbers: true
    copyButton: true
```

It registers `Highlighter` (autowirable, and public as the `highlighter` service), `CodeBlocks`, and, when twig/twig is installed, the Twig extension tagged `twig.extension`, so TwigBundle picks it up. Option names are fixed by the configuration tree, and values are checked when the container is built.

## Craft CMS

There is no plugin class: Craft's Twig gets the Twig extension, registered from a module's or plugin's `init()`:

```php
\Craft::$app->getView()->registerTwigExtension(new \HelgeSverre\Highlighter\Bridge\Twig\HighlighterExtension());
```

Templates then use the filter, tag and function shown under Twig. This line has not been run inside Craft; the tests cover the `addExtension()` call it makes.

## Known limits

- Attributes other CommonMark extensions put on code nodes (for example the Attributes extension) are dropped on highlighted blocks and inline code; fallback blocks keep them.
- Highlighted code is right-trimmed, like all input to the highlighter; in inline code that also drops a space before `{:lang}`.
- CommonMark word highlights (`/needle/`) and the `{:.token}` inline form are not supported.
- A Blade body cannot contain its own `@endhighlight` or `</x-highlight>`. Directive arguments and tag attributes are limited to 2,000 bytes and cannot contain the next opener of their kind.
- The Laravel tests use a plain container with Laravel's `ViewServiceProvider`, not a full application, and the Symfony tests run without FrameworkBundle.
