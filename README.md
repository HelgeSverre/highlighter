# helgesverre/highlighter

A clean, extensible, **fast** syntax highlighter for PHP 8.5.

- **Swappable renderers** — the same token stream renders to HTML `<span>` + CSS, retro inline `<font>`, ANSI for the terminal, JSON for tooling, or an SVG or PNG image. Implement one interface for anything else.
- **Co-existing language strategies** — most languages are described by a declarative `GrammarConfig` (no code). Languages a keyword table can't express (PHP, F#, HTML/XML, …) get hand-written lexers. Both implement one `Grammar` interface and share one rendering pipeline.
- **Single-pass and allocation-light** — grammars scan once with `strcspn`/`strspn`/`substr_compare` and stream whole runs straight into a buffer. Whole runs rather than characters wherever the language allows, no intermediate token-object graph, keyword lookup is an `O(1)` hashmap.
- **Complete code blocks** — line numbers, highlighted, added and focused lines, a header with title, file name and copy button, line anchors, collapsible ranges, wrapping, bracket pairs and indent guides, all styled through CSS custom properties. Diffs are highlighted in the language of the file they change, with the changed words marked.
- **Framework bridges** — CommonMark, Laravel (Blade), Twig, Symfony, Craft CMS, Statamic (Antlers, Markdown, Bard), Latte, Parsedown (Kirby, Pico) and Fluid (TYPO3).

Ships out of the box with these languages: **php, blade, twig, html, xml, css, scss, js, ts, jsx, json, yaml, toml, ini, env, markdown, python, ruby, go, rust, java, kotlin, swift, c, cpp, csharp, lua, sql, graphql, bash, dockerfile, makefile, hcl, diff, dart, fsharp, sema, vue, svelte, astro, mdx, json5, csv, tsv, elixir, zig, haskell, r, powershell, protobuf, regex, nginx, apache, http, scala, nix, latex, text**.

> Requires **PHP >= 8.5**. The SVG and PNG renderers also need ext-mbstring, and PNG needs ext-gd with FreeType.

<img src="docs/images/hero.png" width="880" alt="A PHP code block in the github-dark theme: a header with the file name src/Billing/InvoiceTotals.php, a php badge and a Copy button, numbered lines, brackets coloured by depth, and line 12 highlighted.">

## Install

```sh
composer require helgesverre/highlighter
```

## Quick start

```php
use HelgeSverre\Highlighter\Highlighter;

$highlighter = new Highlighter();

echo $highlighter->styleTag();            // <style>…</style> — once per page
echo $highlighter->block($code, 'php');   // <pre class="hl-block hl-scroll" data-lang="php"><code class="hl-code">…</code></pre>
```

Need the pieces instead?

```php
$highlighter->highlight($code, 'php');    // just the inner HTML, for your own <pre><code>
$highlighter->inline('$user->name', 'php');   // <code class="hl-inline" data-lang="php">…</code>, inside prose
$highlighter->css();                      // the raw stylesheet, for your asset pipeline
```

The stylesheet is complete: token colors, the block (background and text color), every part a block can have, and the dark palette of a dual theme. Every color and spacing is a CSS custom property declared at zero specificity, so a page restyles a block by setting properties on `.hl-block` (`--hl-keyword-color`, `--hl-code-padding-inline`, …). Markup and stylesheet come from the same theme, so they cannot drift apart.

```php
use HelgeSverre\Highlighter\Renderer\AnsiRenderer;
use HelgeSverre\Highlighter\Theme\Themes;

// Same engine, terminal output:
echo $highlighter->highlight($code, 'fsharp', new AnsiRenderer(Themes::classic()));

// A highlighter wired for the terminal: ANSI at the depth the environment supports
// (NO_COLOR, FORCE_COLOR, COLORTERM, TERM), and plain text when stdout is not a terminal:
echo Highlighter::forTerminal()->highlight($code, 'php');
```

## Gallery

Every image here is real output, rendered by `block()` with the theme's own stylesheet and built by `composer gallery`. [The full gallery](docs/gallery.md) has one image per option with the code that made it, plus the terminal and PNG output.

- [Block anatomy](#block-anatomy): every part of a block, numbered, with the option that adds it
- [Themes side by side](#themes-side-by-side)
- [One image per option](docs/gallery.md)

### Block anatomy

<img src="docs/images/anatomy-block.png" width="880" alt="A PHP code block with ten numbered markers: 1 the title Apply a discount code, 2 the file name, 3 the php badge, 4 the Copy button, 5 the line numbers, 6 highlighted line 10, 7 brackets coloured by depth on line 11, 8 the indent guides, 9 line 15 wrapped onto a second row, 10 a folded range that reads 4 lines.">

| #   | Part             | `RenderOptions`                       | Fence info string                        | CLI                                 | What it does                                                                                 |
| --- | ---------------- | ------------------------------------- | ---------------------------------------- | ----------------------------------- | -------------------------------------------------------------------------------------------- |
| 1   | Title            | `title: 'Apply a discount code'`      | `title="Apply a discount code"`          | `--title=…`                         | Says what the sample shows                                                                   |
| 2   | File name        | `fileName: 'app/Http/…'`              | `filename="app/Http/…"`                  |                                     | The file the sample comes from                                                               |
| 3   | Language badge   | `languageBadge: true`                 | `languageBadge`                          |                                     | The language id, or the text you pass instead of `true`                                      |
| 4   | Copy button      | `copyButton: true`, `copyLabel`       | `copyButton`                             |                                     | Rendered `hidden`; [a few lines of script](docs/block-anatomy.md#the-copy-button) wire it up |
| 5   | Line numbers     | `lineNumbers: true`, `firstLine`      | `showLineNumbers`, `showLineNumbers{10}` | `--line-numbers`, `--first-line=10` | Drawn by CSS, so copying the code never copies them                                          |
| 6   | Highlighted line | `highlight: [10]`                     | `{10}`                                   | `--highlight-lines=10`              | A tint on every line listed                                                                  |
| 7   | Bracket pairs    | `bracketPairs: true`, `bracketLevels` | `bracketPairs`                           | `--bracket-pairs`                   | `()`, `[]` and `{}` in the colour of their depth                                             |
| 8   | Indent guides    | `indentGuides: true`                  | `indentGuides`                           | `--indent-guides`                   | A guide at every indent level; the unit is read from the code                                |
| 9   | Wrapped line     | `wrap: true`                          | `wrap`                                   | `--wrap`                            | Long lines wrap with a hanging indent instead of scrolling                                   |
| 10  | Collapsed range  | `collapse: ['18-21']`                 | `collapse={18-21}`                       |                                     | Lines folded into a `<details>` that opens on a click                                        |

<img src="docs/images/anatomy-diff.png" width="880" alt="A diff block with six numbered markers: 11 the diff stats +4 -2 in the header, 12 the file header lines, 13 the hunk header, 14 a removed line tinted red, 15 an added line tinted green, 16 the changed number 0.25 with a stronger tint.">

| #   | Part              | `RenderOptions`                                 | Fence info string | CLI                | What it does                                                                     |
| --- | ----------------- | ----------------------------------------------- | ----------------- | ------------------ | -------------------------------------------------------------------------------- |
| 11  | Diff stats        | `diffStats: true`                               | `diffStats`       | `--diff-stats`     | How many lines are added and removed                                             |
| 12  | File header lines | none: a `diff` marks its own lines              |                   |                    | `diff --git`, `---` and `+++`; the paths say the file is PHP, so the code is PHP |
| 13  | Hunk header       | none                                            |                   |                    | `@@ … @@`, with the section text after it in the file's language                 |
| 14  | Removed line      | none in a diff; `remove: [6]` in any other code | `del={6}`         | `--remove-lines=6` | A red tint                                                                       |
| 15  | Added line        | none in a diff; `add: [12]` in any other code   | `ins={12}`        | `--add-lines=12`   | A green tint                                                                     |
| 16  | Inline change     | none                                            |                   |                    | The words that changed between a removed line and the added line paired with it  |

The two blocks above are:

```php
$highlighter->block($code, 'php', new RenderOptions(
    lineNumbers: true, highlight: [10], collapse: ['18-21'], wrap: true,
    title: 'Apply a discount code', fileName: 'app/Http/Controllers/CartController.php',
    languageBadge: true, copyButton: true, bracketPairs: true, indentGuides: true,
));
$highlighter->block($diff, 'diff', new RenderOptions(title: 'Raise VAT and round the total', languageBadge: true, diffStats: true));
```

Focus, which dims every line but the ones you name, and the rest are in [the full gallery](docs/gallery.md). [Block anatomy](docs/block-anatomy.md) names every class and custom property.

### Themes side by side

The same sample in `Themes::githubDark()` (the default), `Themes::githubLight()` and `Themes::classic()`:

<img src="docs/images/themes-php.png" width="880" alt="A short PHP function in the three built-in themes, side by side: github-dark, github-light and classic.">
<img src="docs/images/themes-ts.png" width="880" alt="A TypeScript interface and function in github-dark, github-light and classic.">
<img src="docs/images/themes-python.png" width="880" alt="A Python function with a decorator, a docstring and a raw-string regex in github-dark, github-light and classic.">
<img src="docs/images/themes-html.png" width="880" alt="An HTML form with a script element in github-dark, github-light and classic.">

`Themes::auto()` is github-light, and github-dark when the reader's system is set to dark, with no script:

<table>
<tr>
<td width="50%"><img src="docs/images/theme-auto-light.png" width="400" alt="The PHP sample in the auto theme under a light colour scheme: github-light colours."></td>
<td width="50%"><img src="docs/images/theme-auto-dark.png" width="400" alt="The PHP sample in the auto theme under a dark colour scheme: github-dark colours."></td>
</tr>
</table>

## Renderers

Every renderer implements `Renderer` (`open()` / `write(TokenKind, string)` / `flush()`), owns its own escaping, and appends to an internal buffer.

| Renderer       | Output                                         | Use for                                |
| -------------- | ---------------------------------------------- | -------------------------------------- |
| `SpanRenderer` | `<span class="hl-keyword">…</span>` (default)  | Web pages, paired with `Theme::$css`   |
| `FontRenderer` | Inline `<font color="…">` from the theme       | Self-contained HTML, no stylesheet     |
| `AnsiRenderer` | ANSI SGR escapes — truecolor / 256 / 16 / none | CLIs and terminal output               |
| `JsonRenderer` | `[{"kind":"keyword","text":"…"}, …]`           | Editors, tests, your own exporter      |
| `SvgRenderer`  | A standalone SVG image                         | Slides, social cards, docs without CSS |
| `PngRenderer`  | PNG bytes, drawn with GD and a font you supply | Anywhere an image of code is wanted    |

Writing your own is the whole point of the seam:

````php
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

final class MarkdownRenderer implements Renderer
{
    private string $out = '';
    public function open(): void { $this->out = "```\n"; }
    public function write(TokenKind $kind, string $text): void { $this->out .= $text; }
    public function flush(): string { return $this->out . "\n```"; }
}
````

### Code blocks

Pass `RenderOptions` to `block()` for line mode: each line is wrapped so it can carry a gutter number, an anchor and line-state classes. Line states are plain line-number lists; the renderer turns them into classes (the engine never learns about presentation). Multi-line tokens are split so every line is self-contained.

```php
use HelgeSverre\Highlighter\Renderer\RenderOptions;

echo $highlighter->block($code, 'php', new RenderOptions(
    lineNumbers: true,
    highlight: [3],          // highlighted lines
    add: [5], remove: [6],   // added and removed lines
    focus: [3, 4],           // every other line is dimmed
));
// => <span class="hl-line hl-highlighted hl-focused" data-line="3">…</span>
```

More options build the rest of the block. [Block anatomy](docs/block-anatomy.md) names every part, its classes and its custom properties:

| Option                                             | Adds                                                                             |
| -------------------------------------------------- | -------------------------------------------------------------------------------- |
| `title`, `fileName`, `languageBadge`, `copyButton` | a header; the block becomes a `<figure>` with a `<figcaption class="hl-header">` |
| `lineAnchors: 'user-L'`                            | `id="user-L12"` on every line, so `#user-L12` links to line 12                   |
| `collapse: ['10-40', [60, 70]]`                    | ranges folded into `<details class="hl-collapsible">`                            |
| `wrap: true`                                       | long lines wrap with a hanging indent instead of scrolling                       |
| `bracketPairs: true`, `bracketLevels`              | `()`, `[]`, `{}` coloured by nesting depth; unmatched closers marked             |
| `indentGuides: true`                               | a guide at every indent level; the indent unit is detected from the code         |
| `tabSize: 4`                                       | the tab width of the block                                                       |
| `diffStats: true`                                  | `+3 -1` in the header                                                            |

The copy button is rendered `hidden` and no JavaScript ships; [Block anatomy](docs/block-anatomy.md#the-copy-button) has the few lines that wire it. Lines are separated by real newlines, and gutter numbers and the collapsed-range label are CSS-generated, so copying the code gives back the source exactly. For inner HTML only, use `new SpanRenderer($theme, $options)`.

Coming from an earlier build: the `<pre>` was `hl-code` and is now `hl-block hl-scroll` (with `hl-code` on the `<code>`), the line states are `hl-highlighted`, `hl-added`, `hl-removed`, `hl-focused` and `hl-dimmed`, and `--hl-gutter` is `--hl-gutter-width`. The full table is in [Block anatomy](docs/block-anatomy.md#renamed-from-earlier-versions).

### Diffs

`block($diff, 'diff')` is in line mode with or without `RenderOptions` and marks the lines itself: added, removed, file header and hunk header lines get their own classes, the words that changed between a removed and an added line are wrapped in `hl-inline-change`, and each file's lines are highlighted in that file's language, detected from its `---`/`+++` paths. `diff-php` (any `diff-<lang>`) reads the whole diff as one language. The header text has its own token kinds: `diff-header`, `diff-path` and `diff-range`. Through `highlight()` and the other renderers a diff is coloured line by line. See [Diffs](docs/diffs.md).

### Images

`SvgRenderer` draws a standalone SVG and `PngRenderer` a PNG (ext-gd with FreeType, and a TTF/OTF font file you pass; none is bundled). Both take line numbers, highlighted, added, removed and focused lines from `RenderOptions`, and an optional window title bar from `ImageOptions`:

```php
use HelgeSverre\Highlighter\Renderer\{ImageOptions, PngRenderer, RenderOptions, SvgRenderer};
use HelgeSverre\Highlighter\Theme\Themes;

$svg = $highlighter->highlight($code, 'php', new SvgRenderer(
    Themes::githubDark(),
    new RenderOptions(lineNumbers: true, highlight: [2]),
    new ImageOptions(windowTitle: 'hello.php'),
));
$png = $highlighter->highlight($code, 'php', new PngRenderer(Themes::githubDark(), '/path/to/Mono.ttf', scale: 2));
```

Layout, options and limits (no emoji or font fallback in PNG, among others) are in [Images](docs/images.md).

### Small markup, fast pages

A browser pays for every element, so `SpanRenderer` emits as few as it can: plain text is bare, adjacent runs of the same kind share a span, and — given a theme — kinds that theme styles exactly like plain text (punctuation, in the built-in themes) get no span at all. Across the bundled samples that is 15–60% fewer elements than one span per token (most land between a third and a half). `new SpanRenderer()` without a theme keeps a span for every kind, for when you write the CSS yourself. Bracket pairs and indent guides add spans, so they are off by default; with both off the markup is exactly what it is without them.

For pages with many or very long code blocks, let the browser skip off-screen ones:

```css
.hl-block {
  content-visibility: auto;
  contain-intrinsic-size: auto 20em;
}
```

### ANSI color depth

`AnsiRenderer` degrades a theme's hex colors to the terminal's capability — 24-bit truecolor, the xterm-256 cube, the basic 16 colors, or none:

```php
use HelgeSverre\Highlighter\Renderer\{AnsiRenderer, ColorDepth};

new AnsiRenderer($theme, ColorDepth::Color256);   // explicit tier
AnsiRenderer::fromEnvironment($theme);             // NO_COLOR / FORCE_COLOR / COLORTERM / TERM
ColorDepth::forStream(STDOUT);                     // …and no color when the stream is not a terminal
```

Control bytes in the source (ESC, BEL, …) are printed as visible symbols, so highlighted input can never drive the terminal. The ANSI, JSON and font renderers take no `RenderOptions`: they render tokens only.

## Languages

Two strategies co-exist behind one `Grammar` interface. The choice per language is about whether a keyword table can express the language's tokens:

| Language(s)                                                                                                                             | Strategy                                | Why                                                                         |
| --------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------- | --------------------------------------------------------------------------- |
| js, ts, jsx, css, scss, python, ruby, go, rust, java, kotlin, swift, c, cpp, csharp, lua, sql, graphql, hcl, dart, zig, protobuf, scala | `KeywordGrammar` + config               | Declarative data is enough (jsx adds element scanning)                      |
| php                                                                                                                                     | `PhpLexer` (`token_get_all`)            | Use the engine's own correct tokenizer                                      |
| html, xml                                                                                                                               | `MarkupLexer`                           | Tag/attribute structure; `<script>`/`<style>` nest js/css                   |
| vue, svelte, astro                                                                                                                      | `MarkupLexer` with a `MarkupFlavor`     | HTML plus each framework's expressions and directives, nested as js/ts/jsx  |
| blade, twig                                                                                                                             | `BladeLexer`, `TwigLexer`               | HTML with template constructs spliced in; Blade nests PHP                   |
| json, json5                                                                                                                             | `JsonLexer` (json5 in its relaxed mode) | Keys and string values differ only by position                              |
| yaml                                                                                                                                    | `YamlLexer`                             | Indentation, block scalars and plain scalars decide the kinds               |
| bash                                                                                                                                    | `ShellLexer`                            | Command position, expansions, heredocs and quoting rules                    |
| powershell                                                                                                                              | `PowerShellLexer`                       | Expandable strings, here-strings, `-operators` and `Verb-Noun` commands     |
| dockerfile, makefile                                                                                                                    | `DockerfileLexer`, `MakefileLexer`      | Line-oriented instructions and rules; commands nest bash                    |
| toml, ini, env                                                                                                                          | `KeyValueLexer`                         | Keys, sections and values by position, one flavor each                      |
| csv, tsv                                                                                                                                | `CsvLexer`                              | Fields by position: the header row, quoted fields, whole-field numbers      |
| nginx, apache                                                                                                                           | `NginxLexer`, `ApacheLexer`             | A directive's arguments mean what the directive says; regexes are strings   |
| http                                                                                                                                    | `HttpLexer`                             | Request or status line, headers, then a body nested by its `Content-Type`   |
| diff                                                                                                                                    | `DiffLexer`                             | The first character of a line decides; hunks nest the file's language       |
| regex                                                                                                                                   | `RegexLexer`                            | Escapes, classes, groups and quantifiers have their own syntax              |
| sema                                                                                                                                    | `SemaLexer`                             | A Lisp: a symbol's meaning is its position in a list                        |
| fsharp                                                                                                                                  | `FSharpLexer`                           | `'a'` vs `'a`, nested comments, … (see below)                               |
| elixir, nix                                                                                                                             | `ElixirLexer`, `NixLexer`               | Strings and code nest inside each other (`"#{f("#{x}")}"`, `"${f "${x}"}"`) |
| haskell                                                                                                                                 | `HaskellLexer`                          | `--` is a comment only as a run of dashes; `::` decides what a name is      |
| r                                                                                                                                       | `RLexer`                                | Dotted names, `%op%` operators, raw strings, argument names in calls        |
| latex                                                                                                                                   | `LatexLexer`                            | Text and math mode; verbatim environments                                   |
| markdown, mdx                                                                                                                           | `MarkdownLexer` (mdx as a mode)         | Block/inline structure; fenced code nests other grammars                    |
| text                                                                                                                                    | `PlainLexer`                            | Output that is not code: the whole input is one plain run                   |

**Markdown nests the other grammars.** A fenced code block tagged with a language —
` ```php ` — is handed to that language's grammar and streamed into the same
renderer, so embedded code is highlighted as itself (an unknown language is left as
a plain string). The label is read as `LanguageRegistry::resolve()` reads it, so `language-php` and `.php` work too, and fences inside blockquotes are code as well. YAML (`---`) and TOML (`+++`) front matter is read as YAML and TOML. MDX adds `import`/`export` blocks, JSX tags and `{expressions}`, read as jsx, with Markdown between the tags. That's the whole architecture in miniature: one renderer, many grammars.

**Templates keep their host language.** Blade and Twig are HTML with constructs spliced in, so `<div class="a {{ $b }} c">` is still one attribute value and a `<style>` block is still CSS. Blade expressions, directive arguments and `@php` blocks are highlighted as PHP; Twig expressions get their own tokens (filters, tests, `#{…}` interpolation). CSS at-rules such as `@media`, and attribute shorthands such as `@click`, are not mistaken for directives. A file named `*.blade.php` is detected as Blade.

**Components read their framework's syntax.** Vue `{{ }}` and directive values (`v-if`, `:prop`, `@click`), Svelte `{expression}` and `{#if}`/`{:else}`/`{/if}` blocks, and Astro's `---` front matter (as TypeScript) and `{expression}` (as JSX) are highlighted as code; `lang` on `<script>` and `<style>` picks the language.

**Strings that say what they hold are read as it.** A PHP heredoc or nowdoc whose label names a language (`<<<SQL`, `<<<'HTML'`), a Ruby, HCL, shell or Dockerfile heredoc named the same way (`<<~SQL`, `<<'PY'`), a JavaScript tagged template (`` sql`…` ``, `` html`…` ``, `` css`…` ``, `` gql`…` ``, `` styled.div`…` ``, `` /* html */ `…` ``), a Scala `sql"…"`, a Kotlin or Java string after `// language=SQL`, regex literals, Elixir `~r` sigils, Sema `#"…"` literals and the patterns of `preg_*`, Python `re`, Go `regexp` and Rust `Regex::new` calls, and LaTeX `minted`, `lstlisting` and `\mintinline` bodies are highlighted in their language, with their interpolations still highlighted as the host's code. Only explicit signals count; content is never guessed at.

**Shell and YAML are read by position.** In a shell script a word is a command, an argument, an assignment or a keyword depending on where it stands; expansions (`$x`, `${…}`, `$(…)`) are highlighted inside double quotes and unquoted heredocs. In YAML a scalar is a key when a separating colon follows it, and a number or constant only when the whole scalar is one.

**Every grammar is lossless and lenient.** Each input byte is emitted exactly once,
whatever the input — broken, truncated or not the claimed language at all — so
`highlight()` never throws on content and never drops text.

**Sema is highlighted by structure.** [Sema](https://sema-lang.com) is a Lisp, so there are no keywords at the token level: `SemaLexer` follows the reader's rules and tracks where each symbol stands. The head of a list is a special form, an operator or a call; parameters and `let` bindings are variables; quoted lists are data (and an unquote inside a quasiquote is code again); `match`/`cond` clauses start with a pattern, not a call; `f"…${expr}…"` interpolations are highlighted as code.

**Why F# needs a real lexer.** In F#, `'a'` is a char literal but `'a` / `'T` is a _generic type variable_. A naive "a quote opens a string" scanner treats `'a` as an unterminated string and miscolors the rest of the file. F# also has nestable `(* (* *) *)` comments and `|>`/`<|`/`->`/`::` operators. The config grammar genuinely can't do this; `FSharpLexer` does — that's the demonstration that the architecture supports both ends of the spectrum.

### Adding a language without writing code

```php
use HelgeSverre\Highlighter\Grammar\{GrammarConfig, KeywordGrammar};

$rust = new KeywordGrammar(GrammarConfig::fromArray([
    'keywords' => ['fn', 'let', 'mut', 'match', 'impl', 'pub', 'use', 'struct'],
    'types'    => ['i32', 'u8', 'String', 'Vec', 'Option', 'Result'],
    'lineComments' => ['//'],
    'capitalizedTypes' => true,
]));

$highlighter->languages()->register('rust', $rust, aliases: ['rs'], extensions: ['rs']);
echo $highlighter->highlight($rustCode, 'rust');

$highlighter->languages()->detect('src/main.rs'); // 'rust'
$highlighter->languages()->detect('Dockerfile.dev'); // 'dockerfile' (by name; also Makefile, .env.local, .htaccess)
$highlighter->languages()->idOf('rs');             // 'rust'
$highlighter->languages()->resolve('language-rs');  // 'rust' (as a Markdown fence or bridge reads a label: alias, class name or extension)
$highlighter->languages()->catalog();               // every language with its aliases, extensions and file names
```

Grammars may also be registered as a factory (`fn () => new MyLexer()`), built on first use; the built-ins are, so a new `Highlighter` costs nothing for languages a request never touches. [Adding a language](docs/adding-a-language.md) has the full `GrammarConfig` reference.

## Themes

A `Theme` maps each `TokenKind` to a `Style` (a hex color + optional bold/italic) and owns the CSS: the class prefix and the stylesheet. Built-ins: `Themes::githubDark()` (default), `Themes::githubLight()`, `Themes::classic()` and `Themes::auto()` (GitHub light, dark by OS preference); [the gallery](#themes-side-by-side) shows them side by side.

```php
use HelgeSverre\Highlighter\Theme\{Themes, Style};
use HelgeSverre\Highlighter\TokenKind;

$theme = Themes::githubDark()
    ->withStyle(TokenKind::Comment, new Style('#7a7a7a', italic: true));

$highlighter = new Highlighter(theme: $theme->withClassPrefix('code-'));
echo $highlighter->styleTag();   // .code-keyword{…} — and the markup uses code-* too
echo $highlighter->theme()->css; // the same stylesheet, straight from the theme (a property hook)
```

Themes are immutable; `withStyle()` returns a modified copy. Colors and the class prefix are validated (`InvalidThemeException`), since they end up inside HTML, CSS and ANSI escapes. Each built-in theme also brings six bracket-pair colors and an unmatched-bracket color; a custom `Theme` takes `bracketColors` and `unmatchedBracketColor`.

The GitHub themes use GitHub's current Primer syntax palette; `classic` is this library's own, on parchment. All three style every token kind on purpose: a function definition is its call colour in bold and a parameter its variable colour in italic, escapes and regex classes stand out from their string, doc tags from their doc comment and task markers from their comment, and the default bracket-pair levels use hues no token uses. Every token color is at least 4.5:1 against the block and stays readable on highlighted, added and removed lines, which a test enforces. [Block anatomy](docs/block-anatomy.md#the-built-in-themes) lists every colour.

### Dual light/dark themes

Combine two themes into one whose stylesheet carries both palettes — token colors and the block background alike. The dark palette activates by OS preference (`@media (prefers-color-scheme: dark)`) or under a `.hl-dark` class (on any ancestor, or on the block itself) — no second render, no JavaScript. (The light palette is the active one for the ANSI, font and image renderers.)

```php
use HelgeSverre\Highlighter\Theme\{Themes, DarkMode};

$theme = Themes::dual(Themes::githubLight(), Themes::githubDark());          // OS preference
$theme = Themes::dual(Themes::githubLight(), Themes::githubDark(), DarkMode::CssClass); // manual toggle

echo new Highlighter(theme: $theme)->styleTag(); // base rules + a dark override block
```

## Framework bridges

| Bridge     | Use                                                                                                                                                                |
| ---------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| CommonMark | `$environment->addExtension(new HighlighterExtension())`: fenced, indented and `` `inline{:php}` `` code                                                           |
| Laravel    | auto-discovered: `@highlight('php') … @endhighlight`, `<x-highlight language="php">`, `@highlightStyles`                                                           |
| Twig       | `$twig->addExtension(new HighlighterExtension())`: `\|highlight('php')`, `{% highlight %}`, `highlight_css()`                                                      |
| Symfony    | `HighlighterBundle`, configured under `highlighter:` with `theme` and default `options`                                                                            |
| Craft CMS  | `\Craft::$app->getView()->registerTwigExtension(new HighlighterExtension())`                                                                                       |
| Statamic   | auto-discovered: `{{ highlight:php }}…{{ /highlight:php }}`, `{{ code \| highlight:php }}`, `{{ highlight:styles }}`, Markdown fields and Bard code blocks         |
| Latte      | `$latte->addExtension(new HighlighterExtension())`: `\|highlight: php`, `{highlight php}…{/highlight}`, `{highlightStyles()}`                                      |
| Parsedown  | `new HighlightedParsedown()->text($markdown)`, or `HighlightedParsedownExtra`: fenced, indented and `` `inline{:php}` `` code; also for Kirby and Pico               |
| Fluid      | `{namespace hl=HelgeSverre\Highlighter\Bridge\Fluid\ViewHelpers}`: `<hl:highlight language="php">`, `<hl:styles />`, `<hl:css />` (no `<style>`, for TYPO3 assets) |

Fence info strings use the common notation, for example ` ```php {3-5} title="Create a user" showLineNumbers `. Every bridge takes the `RenderOptions` names as its options; a value typed as a string is read as content, so a typo drops that part instead of failing the page. [Framework bridges](docs/bridges.md) has install steps for each bridge, the setup, the info-string table, the limits, and recipes for other systems (Drupal, Hyde, Jigsaw, Winter, Filament, spatie/laravel-markdown, Sulu and more), and says which applications each was run in. The framework packages are not dependencies: require the one you use.

## Errors

Everything the library throws implements `HelgeSverre\Highlighter\Exception\HighlighterException`, so one `catch` traps it all.

- `UnknownLanguageException`, `InvalidGrammarConfigException`, `InvalidThemeException`, `InvalidRenderOptionsException` and `InvalidImageOptionsException` extend `InvalidArgumentException`. They are configuration errors — an unknown language id, a malformed grammar config, an unsafe color, a line number below 1, overlapping collapsible ranges — raised where the mistake is made; the content being highlighted never causes one.
- `HelgeSverre\Highlighter\Bridge\InvalidOptionException` (also an `InvalidArgumentException`) is a framework bridge's configuration error: an unknown option name or a value that cannot be read in default options or a config file, or an unknown default language. A block's own option values never throw, whatever their type, since they often come from content: what cannot be read is dropped and the default stays. An unknown option name in a template throws only in strict mode, which Laravel, Statamic and Symfony follow from their debug setting. `Bridge\Laravel\UnreadableHighlightException` is a `@highlight` or `<x-highlight>` that could let part of a body be compiled as Blade (arguments that cannot be read, an unbalanced or stray closer, a block inside an attribute), raised when the view is compiled.
- `ImageRenderException` extends `RuntimeException`: the PNG renderer found no GD with FreeType, could not read its font, would exceed its pixel limit, or failed to encode the image.

## CLI

```sh
highlight src/App.php                              # language from the file name, ANSI output
highlight src/App.php -p --line-numbers --highlight-lines=10-14
cat data.json | highlight - --lang=json
highlight src/App.php --html-page --output=App.html
highlight -r src --html-page --out-dir=build       # one page per file
highlight src/App.php --renderer=svg --title=App.php > App.svg
highlight src/App.php --renderer=png --font=DejaVuSansMono.ttf --output=App.png
highlight --list                                   # languages, renderers, themes
```

Renderers `ansi` (default), `span`, `font`, `json`, `svg` and `png`; line options (`--line-numbers`, `--first-line`, `--highlight-lines`, `--add-lines`, `--remove-lines`, `--focus-lines`); block options for HTML (`--bracket-pairs`, `--indent-guides`, `--wrap`, `--diff-stats`, `--tab-size`, `--title`); several files, directories (`-r`), `--output`, `--out-dir` and a pager (`-p`). Color is on only when writing to a terminal (`--color=auto`), honoring `NO_COLOR` and `FORCE_COLOR`. Exit status: `0` success, `1` an input could not be read, highlighted or written, `2` invalid command line. Every flag is in [Command line](docs/cli.md).

## Web demo

```sh
php -S localhost:8080 -t website website/router.php   # or: just site
```

The website: a few PHP pages whose code samples are all highlighted by the library when they are requested, and a playground at `/playground` to paste code and switch language, theme, renderer and block options, with the rendered output, the raw output and the token stream in tabs. The ANSI renderer's output is shown in a real terminal emulator ([xterm.js](https://xtermjs.org), bundled in `website/assets/xterm/`, with a server-rendered fallback). [website/README.md](website/README.md) has the server rule for deploying the site.

## Programmatic token stream

```php
foreach ($highlighter->tokens($code, 'php') as $token) {
    echo $token->kind->value, ': ', $token->text, "\n";
}
```

Concatenating the token texts gives back the input (with line endings normalized to `\n`, trailing whitespace trimmed and NUL bytes replaced by U+FFFD).

## How it stays fast

The hot path borrows its shape from the single-pass rewrite in [tempestphp/markdown #3](https://github.com/tempestphp/markdown/pull/3):

- **Scan in runs, not characters.** `strcspn`/`strspn`/`substr_compare` consume a whole keyword, comment, string, or stretch of plain text in one C-level call.
- **Stream straight to a buffer.** Each run is one `Renderer::write()` call that appends to a string. There's no array-of-tokens built up and walked — recursion and rendering never copy the token graph.
- **`O(1)` keyword lookup.** Words are matched with one hashmap lookup, not a regex pass per keyword.
- **Pay only for what you use.** Grammars are built on first use; opening tags and ANSI escapes are precomputed per token kind.

The one deliberate cost is a single virtual call per _run_ (not per character) to keep renderers swappable — runs are far fewer than characters, and the run-scanning more than pays for it.

### Caching

The library has no cache, on purpose. A 40-line snippet highlights as a block in about 0.09 ms, and a page of 40 fenced blocks of five lines in about 1.3 ms: 0.03 ms a block, against 0.01 ms to read a cached copy of one from disk. Turn on OPcache first: without it, loading the classes for the first block takes about 2.3 ms, far more than the highlighting.

Caching pays off only when whole source files are rendered on every request: 30 KB takes 1 to 7 ms, depending on the language. Wrap the call in the cache you already have, with a key made of everything that changes the output (language, code, theme, options, and the library version, since output changes between releases):

```php
$key = 'hl:' . hash('xxh3', implode("\0", [$version, 'github-dark', $language, $code]));

$html = Cache::rememberForever($key, fn () => $highlighter->highlight($code, $language));
```

## PHP 8.5 / 8.4 features used (and why)

| Feature                    | Where                                                              | Why it fits                                   |
| -------------------------- | ------------------------------------------------------------------ | --------------------------------------------- |
| `clone with` (8.5)         | `Style`, `Theme` withers                                           | Immutable value objects with ergonomic copies |
| `array_last()` (8.5)       | `JsonLexer` nesting stack                                          | Read the top without mutating                 |
| `#[\NoDiscard]` (8.5)      | `Highlighter::highlight()`, every `with*()`                        | Discarding the result is always a bug         |
| Pipe operator `\|>` (8.5)  | `Support\Source::normalize()`                                      | The transform reads in the order it runs      |
| Property hooks (8.4)       | `Theme::$css`                                                      | Computed, read as data                        |
| `new` without parens (8.4) | call sites throughout                                              | Less noise                                    |
| Enums (8.1)                | `TokenKind`, `ColorDepth`, `DarkMode`, `MarkupFlavor`              | Closed sets of options                        |
| `readonly` classes (8.2)   | `Style`, `GrammarConfig`, `RenderOptions`, `ImageOptions`, `Token` | Immutability by construction                  |

## Benchmarks

`composer bench` (PHP 8.5.13 CLI, no OPcache/JIT, Apple M2 Max; every figure below is the best of several runs on an idle machine):

| Benchmark                     | Input  | Time     | Throughput |
| ----------------------------- | ------ | -------- | ---------- |
| Config grammar (JS)           | 29 KB  | ~5.7 ms  | ~5.1 MB/s  |
| PHP lexer (`token_get_all`)   | 0.6 KB | ~0.10 ms | —          |
| F# lexer                      | 1 KB   | ~0.11 ms | —          |
| Markdown (with embedded code) | 0.6 KB | ~0.08 ms | —          |

Against [tempest/highlight](https://github.com/tempestphp/highlight) 2.30 and [highlight.php](https://github.com/scrivo/highlight.php) 9.18.1.10 on the same machine, ~30 KB of each `examples/` sample (`composer compare`; best of several runs). The libraries tokenize to different granularity, so treat the times as an order of magnitude, not a ranking. The last column is the share of non-whitespace characters inside a token span on the sample itself: it measures coverage, not correctness, and tempest's Go and Rust figures include brackets, commas and dots, which this library emits as punctuation and the default themes leave uncolored. highlight.php has no grammar for blade or sema, so those show `n/a`, and tempest's twig output does not reproduce the source (`alters text`). `composer compare -- css go` lists the text that only one of the three colors:

| Language | This library | tempest/highlight | highlight.php | Spans (this / tempest / highlight.php) | Characters colored (this / tempest / highlight.php) |
| -------- | ------------ | ----------------- | ------------- | -------------------------------------- | --------------------------------------------------- |
| php      | 3.6 ms       | 15.8 ms           | 32.9 ms       | 3,431 / 2,538 / 2,350                  | 89% / 86% / 73%                                     |
| blade    | 4.9 ms       | 21.1 ms           | n/a           | 3,341 / 2,526 / —                      | 76% / 65% / n/a                                     |
| twig     | 7.2 ms       | 29.2 ms           | 887.9 ms      | 3,672 / 3,599 / 3,348                  | 76% / alters text / 96%                             |
| html     | 2.5 ms       | 3.5 ms            | 46.6 ms       | 3,619 / 2,079 / 4,466                  | 70% / 35% / 84%                                     |
| xml      | 1.5 ms       | 2.8 ms            | 27.5 ms       | 2,025 / 1,500 / 2,550                  | 84% / 56% / 82%                                     |
| css      | 4.4 ms       | 4.2 ms            | 43.0 ms       | 3,225 / 1,650 / 2,775                  | 84% / 63% / 75%                                     |
| js       | 5.8 ms       | 6.1 ms            | 67.0 ms       | 3,328 / 2,028 / 2,132                  | 73% / 59% / 58%                                     |
| ts       | 7.2 ms       | 8.9 ms            | 65.1 ms       | 4,944 / 3,408 / 2,256                  | 79% / 70% / 57%                                     |
| jsx      | 5.3 ms       | 6.8 ms            | 129.8 ms      | 3,024 / 1,944 / 2,880                  | 65% / 55% / 68%                                     |
| json     | 3.2 ms       | 5.0 ms            | 45.6 ms       | 4,368 / 2,821 / 2,639                  | 91% / 75% / 86%                                     |
| yaml     | 2.4 ms       | 4.4 ms            | 34.2 ms       | 2,331 / 2,730 / 2,688                  | 91% / 53% / 100%                                    |
| markdown | 2.2 ms       | 1.9 ms            | 15.7 ms       | 1,556 / 1,034 / 897                    | 51% / 32% / 53%                                     |
| python   | 5.9 ms       | 8.9 ms            | 50.5 ms       | 3,978 / 2,358 / 1,764                  | 70% / 55% / 49%                                     |
| go       | 6.2 ms       | 11.1 ms           | 22.2 ms       | 2,982 / 5,586 / 1,659                  | 67% / 68% / 51%                                     |
| rust     | 5.3 ms       | 12.4 ms           | 27.9 ms       | 3,406 / 6,175 / 1,495                  | 72% / 81% / 42%                                     |
| sql      | 4.9 ms       | 7.3 ms            | 16.9 ms       | 3,906 / 2,358 / 2,664                  | 92% / 61% / 63%                                     |
| bash     | 5.9 ms       | 6.5 ms            | 20.2 ms       | 5,415 / 2,812 / 2,280                  | 90% / 69% / 60%                                     |
| sema     | 4.4 ms       | 13.1 ms           | n/a           | 2,582 / 2,292 / —                      | 74% / 76% / n/a                                     |

The other languages are not compared; on the same ~30 KB they take:

| Language | Time   | Language   | Time   | Language   | Time   | Language | Time   |
| -------- | ------ | ---------- | ------ | ---------- | ------ | -------- | ------ |
| scss     | 3.7 ms | toml       | 3.0 ms | ini        | 3.3 ms | env      | 1.7 ms |
| ruby     | 6.3 ms | java       | 4.3 ms | kotlin     | 6.0 ms | swift    | 5.8 ms |
| c        | 7.1 ms | cpp        | 6.5 ms | csharp     | 5.0 ms | lua      | 5.5 ms |
| graphql  | 5.0 ms | dockerfile | 4.1 ms | makefile   | 5.8 ms | hcl      | 4.3 ms |
| diff     | 1.2 ms | dart       | 5.6 ms | fsharp     | 3.1 ms | vue      | 6.4 ms |
| svelte   | 6.8 ms | astro      | 4.8 ms | mdx        | 5.7 ms | json5    | 2.8 ms |
| csv      | 2.7 ms | tsv        | 3.3 ms | elixir     | 6.2 ms | zig      | 5.8 ms |
| haskell  | 4.8 ms | r          | 6.6 ms | powershell | 4.7 ms | protobuf | 4.4 ms |
| regex    | 6.4 ms | nginx      | 2.4 ms | apache     | 2.0 ms | http     | 2.5 ms |
| scala    | 6.9 ms | nix        | 6.2 ms | latex      | 3.1 ms |          |        |

A cold start — construct a highlighter and highlight one 616-byte PHP snippet — takes ~0.12 ms (tempest: ~0.43 ms, highlight.php: ~1.44 ms, which scans its bundled language definitions on construction). `composer figures` prints these and the caching figures above.

In the browser (Chrome, 3,500 lines of PHP in one block; HTML parse + style + layout, `bench/browser.php`): 21 ms flat and 47 ms with line numbers, against 13 ms and 25 ms for tempest's output, which carries fewer token classes, and 15 ms for highlight.php. The gutter's `::before` numbers account for about 17 ms of the line-mode figure; they are what keeps line numbers out of copied text.

## Testing

```sh
composer test     # Pest
composer bench    # phpbench
composer compare  # time and coverage against tempest/highlight and highlight.php
composer figures  # the caching, cold-start and per-language figures above
```

## License

MIT © Helge Sverre
