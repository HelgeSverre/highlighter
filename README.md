# helgesverre/highlighter

A clean, extensible, **fast** syntax highlighter for PHP 8.5.

- **Swappable renderers** — the same token stream renders to HTML `<span>` + CSS, retro inline `<font>`, ANSI for the terminal, or JSON for tooling. Implement one interface for anything else.
- **Co-existing language strategies** — most languages are described by a declarative `GrammarConfig` (no code). Languages a keyword table can't express (PHP, F#, HTML/XML) get hand-written lexers. Both implement one `Grammar` interface and share one rendering pipeline.
- **Single-pass and allocation-light** — grammars scan once with `strcspn`/`strspn`/`substr_compare` and stream whole runs straight into a buffer. Whole runs rather than characters wherever the language allows, no intermediate token-object graph, keyword lookup is an `O(1)` hashmap.

Ships out of the box with 37 languages: **php, blade, twig, html, xml, css, scss, js, ts, jsx, json, yaml, toml, ini, env, markdown, python, ruby, go, rust, java, kotlin, swift, c, cpp, csharp, lua, sql, graphql, bash, dockerfile, makefile, hcl, diff, dart, fsharp, sema**.

> Requires **PHP >= 8.5**.

## Install

```sh
composer require helgesverre/highlighter
```

## Quick start

```php
use HelgeSverre\Highlighter\Highlighter;

$highlighter = new Highlighter();

echo $highlighter->styleTag();            // <style>…</style> — once per page
echo $highlighter->block($code, 'php');   // <pre class="hl-code" data-lang="php"><code>…</code></pre>
```

Need the pieces instead?

```php
$highlighter->highlight($code, 'php');    // just the inner HTML, for your own <pre><code>
$highlighter->css();                      // the raw stylesheet, for your asset pipeline
```

The stylesheet is complete: token colors, the `.hl-code` container (background and text color), line-mode rules, and the dark palette of a dual theme. Markup and stylesheet come from the same theme, so they cannot drift apart.

```php
use HelgeSverre\Highlighter\Renderer\AnsiRenderer;
use HelgeSverre\Highlighter\Theme\Themes;

// Same engine, terminal output:
echo $highlighter->highlight($code, 'fsharp', new AnsiRenderer(Themes::classic()));

// A highlighter wired for the terminal: ANSI at the depth the environment supports
// (NO_COLOR, FORCE_COLOR, COLORTERM, TERM), and plain text when stdout is not a terminal:
echo Highlighter::forTerminal()->highlight($code, 'php');
```

## Renderers

Every renderer implements `Renderer` (`open()` / `write(TokenKind, string)` / `flush()`), owns its own escaping, and appends to an internal buffer.

| Renderer       | Output                                         | Use for                              |
| -------------- | ---------------------------------------------- | ------------------------------------ |
| `SpanRenderer` | `<span class="hl-keyword">…</span>` (default)  | Web pages, paired with `Theme::$css` |
| `FontRenderer` | Inline `<font color="…">` from the theme       | Self-contained HTML, no stylesheet   |
| `AnsiRenderer` | ANSI SGR escapes — truecolor / 256 / 16 / none | CLIs and terminal output             |
| `JsonRenderer` | `[{"kind":"keyword","text":"…"}, …]`           | Editors, tests, your own exporter    |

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

### Line numbers, highlighting & diffs

Pass `RenderOptions` to `block()` for line mode — each line is wrapped so it can carry a gutter number and decoration classes. Diff/focus are expressed as plain line-number lists; the renderer turns them into CSS classes (the engine never learns about presentation). Multi-line tokens are split so every line is self-contained.

```php
use HelgeSverre\Highlighter\Renderer\RenderOptions;

echo $highlighter->block($code, 'php', new RenderOptions(
    lineNumbers: true,
    highlight: [3],          // emphasized lines
    add: [5], remove: [6],   // diff + / -
    focus: [3, 4],           // keep sharp; all other lines get `hl-dim`
));
// => <span class="hl-line hl-highlight hl-focus" data-line="3">…</span>
```

Lines are separated by real newlines and gutter numbers are CSS-generated, so copying the code gives back the source exactly. For inner HTML only, use `new SpanRenderer($theme, $options)`.

### Small markup, fast pages

A browser pays for every element, so `SpanRenderer` emits as few as it can: plain text is bare, adjacent runs of the same kind share a span, and — given a theme — kinds that theme styles exactly like plain text (punctuation, in the built-in themes) get no span at all. Across the bundled samples that is 15–60% fewer elements than one span per token (most land between a third and a half). `new SpanRenderer()` without a theme keeps a span for every kind, for when you write the CSS yourself.

For pages with many or very long code blocks, let the browser skip off-screen ones:

```css
.hl-code {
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

Control bytes in the source (ESC, BEL, …) are printed as visible symbols, so highlighted input can never drive the terminal.

## Languages

Two strategies co-exist behind one `Grammar` interface. The choice per language is about whether a keyword table can express the language's tokens:

| Language(s)                                                                                                       | Strategy                           | Why                                                           |
| ----------------------------------------------------------------------------------------------------------------- | ---------------------------------- | ------------------------------------------------------------- |
| js, ts, jsx, css, scss, python, ruby, go, rust, java, kotlin, swift, c, cpp, csharp, lua, sql, graphql, hcl, dart | `KeywordGrammar` + config          | Declarative data is enough (jsx adds element scanning)        |
| php                                                                                                               | `PhpLexer` (`token_get_all`)       | Use the engine's own correct tokenizer                        |
| html, xml                                                                                                         | `MarkupLexer`                      | Tag/attribute structure; `<script>`/`<style>` nest js/css     |
| blade, twig                                                                                                       | `BladeLexer`, `TwigLexer`          | HTML with template constructs spliced in; Blade nests PHP     |
| json                                                                                                              | `JsonLexer`                        | Keys and string values differ only by position                |
| yaml                                                                                                              | `YamlLexer`                        | Indentation, block scalars and plain scalars decide the kinds |
| bash                                                                                                              | `ShellLexer`                       | Command position, expansions, heredocs and quoting rules      |
| dockerfile, makefile                                                                                              | `DockerfileLexer`, `MakefileLexer` | Line-oriented instructions and rules; commands nest bash      |
| toml, ini, env                                                                                                    | `KeyValueLexer`                    | Keys, sections and values by position, one flavor each        |
| diff                                                                                                              | `DiffLexer`                        | The first character of a line decides everything              |
| sema                                                                                                              | `SemaLexer`                        | A Lisp: a symbol's meaning is its position in a list          |
| fsharp                                                                                                            | `FSharpLexer`                      | `'a'` vs `'a`, nested comments, … (see below)                 |
| markdown                                                                                                          | `MarkdownLexer`                    | Block/inline structure; fenced code nests other grammars      |

**Markdown nests the other grammars.** A fenced code block tagged with a language —
` ```php ` — is handed to that language's grammar and streamed into the same
renderer, so embedded code is highlighted as itself (an unknown language is left as
a plain string). That's the whole architecture in miniature: one renderer, many grammars.

**Templates keep their host language.** Blade and Twig are HTML with constructs spliced in, so `<div class="a {{ $b }} c">` is still one attribute value and a `<style>` block is still CSS. Blade expressions, directive arguments and `@php` blocks are highlighted as PHP; Twig expressions get their own tokens (filters, tests, `#{…}` interpolation). CSS at-rules such as `@media`, and attribute shorthands such as `@click`, are not mistaken for directives. A file named `*.blade.php` is detected as Blade.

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
$highlighter->languages()->detect('Dockerfile.dev'); // 'dockerfile' (by name; also Makefile, .env.local)
$highlighter->languages()->idOf('rs');             // 'rust'
```

Grammars may also be registered as a factory (`fn () => new MyLexer()`), built on first use; the built-ins are, so a new `Highlighter` costs nothing for languages a request never touches.

## Themes

A `Theme` maps each `TokenKind` to a `Style` (a hex color + optional bold/italic) and owns the CSS: the class prefix and the stylesheet. Built-ins: `Themes::githubDark()` (default), `Themes::githubLight()`, `Themes::classic()` and `Themes::auto()` (GitHub light, dark by OS preference).

```php
use HelgeSverre\Highlighter\Theme\{Themes, Style};
use HelgeSverre\Highlighter\TokenKind;

$theme = Themes::githubDark()
    ->withStyle(TokenKind::Comment, new Style('#7a7a7a', italic: true));

$highlighter = new Highlighter(theme: $theme->withClassPrefix('code-'));
echo $highlighter->styleTag();   // .code-keyword{…} — and the markup uses code-* too
echo $highlighter->theme()->css; // the same stylesheet, straight from the theme (a property hook)
```

Themes are immutable; `withStyle()` returns a modified copy. Colors and the class prefix are validated (`InvalidThemeException`), since they end up inside HTML, CSS and ANSI escapes.

### Dual light/dark themes

Combine two themes into one whose stylesheet carries both palettes — token colors and the `.hl-code` background alike. The dark palette activates by OS preference (`@media (prefers-color-scheme: dark)`) or under a `.hl-dark` class (on any ancestor, or on the block itself) — no second render, no JavaScript. (The light palette is the active one for the ANSI/font renderers.)

```php
use HelgeSverre\Highlighter\Theme\{Themes, DarkMode};

$theme = Themes::dual(Themes::githubLight(), Themes::githubDark());          // OS preference
$theme = Themes::dual(Themes::githubLight(), Themes::githubDark(), DarkMode::CssClass); // manual toggle

echo new Highlighter(theme: $theme)->styleTag(); // base rules + a dark override block
```

## Errors

Everything the library throws implements `HelgeSverre\Highlighter\Exception\HighlighterException`, so one `catch` traps it all. Concrete types (`UnknownLanguageException`, `InvalidGrammarConfigException`, `InvalidThemeException`, `InvalidRenderOptionsException`) extend `InvalidArgumentException`. They are all configuration errors — an unknown language id, a malformed grammar config, an unsafe color, a line number below 1 — raised where the mistake is made; the content being highlighted never causes one.

## CLI

```sh
highlight src/App.php                       # language from the extension, ANSI output
highlight notes.fsx --theme=classic
highlight style.css --renderer=span > out.html   # <style> + <pre>, viewable as is
cat data.json | highlight - --lang=json
highlight app.js --color=always | less -R
highlight --list                            # languages, renderers, themes
```

Color is on only when writing to a terminal (`--color=auto`), honoring `NO_COLOR` and `FORCE_COLOR`. Exit status: `0` success, `1` the input could not be read or highlighted, `2` invalid command line.

## Web demo

```sh
php -S localhost:8080 -t public
```

A single page to paste code and live-switch language, renderer and theme. The ANSI renderer's output is shown in a real terminal emulator ([xterm.js](https://xtermjs.org), bundled in `public/assets/`, with a server-rendered fallback).

To serve the marketing site with the demo mounted at `/demo`, the layout its links assume:

```sh
php -S localhost:8080 -t website website/router.php   # or: just site
```

## Programmatic token stream

```php
foreach ($highlighter->tokens($code, 'php') as $token) {
    echo $token->kind->value, ': ', $token->text, "\n";
}
```

Concatenating the token texts gives back the input (with line endings normalized to `\n` and trailing whitespace trimmed).

## How it stays fast

The hot path borrows its shape from the single-pass rewrite in [tempestphp/markdown #3](https://github.com/tempestphp/markdown/pull/3):

- **Scan in runs, not characters.** `strcspn`/`strspn`/`substr_compare` consume a whole keyword, comment, string, or stretch of plain text in one C-level call.
- **Stream straight to a buffer.** Each run is one `Renderer::write()` call that appends to a string. There's no array-of-tokens built up and walked — recursion and rendering never copy the token graph.
- **`O(1)` keyword lookup.** Words are matched with one hashmap lookup, not a regex pass per keyword.
- **Pay only for what you use.** Grammars are built on first use; opening tags and ANSI escapes are precomputed per token kind.

The one deliberate cost is a single virtual call per _run_ (not per character) to keep renderers swappable — runs are far fewer than characters, and the run-scanning more than pays for it.

## PHP 8.5 / 8.4 features used (and why)

| Feature                    | Where                                              | Why it fits                                   |
| -------------------------- | -------------------------------------------------- | --------------------------------------------- |
| `clone with` (8.5)         | `Style`, `Theme` withers                           | Immutable value objects with ergonomic copies |
| `array_last()` (8.5)       | `JsonLexer` nesting stack                          | Read the top without mutating                 |
| `#[\NoDiscard]` (8.5)      | `Highlighter::highlight()`, every `with*()`        | Discarding the result is always a bug         |
| Pipe operator `\|>` (8.5)  | `Support\Source::normalize()`                      | The transform reads in the order it runs      |
| `array_first()` (8.5)      | CLI argument handling                              | Intent-revealing, non-mutating                |
| Property hooks (8.4)       | `Theme::$css`                                      | Computed, read as data                        |
| `new` without parens (8.4) | call sites throughout                              | Less noise                                    |
| Enums (8.1)                | `TokenKind`, `ColorDepth`, `DarkMode`              | Closed sets of options                        |
| `readonly` classes (8.2)   | `Style`, `GrammarConfig`, `RenderOptions`, `Token` | Immutability by construction                  |

## Benchmarks

`composer bench` (PHP 8.5.13 CLI, no OPcache/JIT, Apple Silicon):

| Benchmark                     | Input  | Time     | Throughput |
| ----------------------------- | ------ | -------- | ---------- |
| Config grammar (JS)           | 29 KB  | ~4.9 ms  | ~5.9 MB/s  |
| PHP lexer (`token_get_all`)   | 0.6 KB | ~0.08 ms | —          |
| F# lexer                      | 1 KB   | ~0.11 ms | —          |
| Markdown (with embedded code) | 0.6 KB | ~0.05 ms | —          |

Against [tempest/highlight](https://github.com/tempestphp/highlight) 2.30 on the same machine, ~30 KB of each `examples/` sample (`composer compare`; best of several runs). The two libraries tokenize to different granularity, so treat the times as an order of magnitude, not a ranking. The last column is the share of non-whitespace characters inside a token span on the sample itself: it measures coverage, not correctness, and tempest's Go and Rust figures include brackets, commas and dots, which this library emits as punctuation and the default themes leave uncolored. `composer compare -- css go` lists the text only one of the two colors:

| Language | This library | tempest/highlight | Spans (this / tempest) | Characters colored (this / tempest) |
| -------- | ------------ | ----------------- | ---------------------- | ----------------------------------- |
| php      | 4.1 ms       | 16.6 ms           | 3,431 / 2,538          | 89% / 86%                           |
| blade    | 5.1 ms       | 21.7 ms           | 3,341 / 2,526          | 76% / 65%                           |
| twig     | 7.5 ms       | 31.0 ms           | 3,672 / 3,599          | n/a (tempest alters the text)       |
| html     | 2.6 ms       | 3.7 ms            | 3,619 / 2,079          | 70% / 35%                           |
| xml      | 1.6 ms       | 2.8 ms            | 2,025 / 1,500          | 84% / 56%                           |
| css      | 4.4 ms       | 4.3 ms            | 3,225 / 1,650          | 84% / 63%                           |
| js       | 4.7 ms       | 6.3 ms            | 3,120 / 2,028          | 70% / 59%                           |
| ts       | 5.9 ms       | 9.0 ms            | 4,944 / 3,408          | 79% / 70%                           |
| jsx      | 4.0 ms       | 7.3 ms            | 2,808 / 1,944          | 60% / 55%                           |
| json     | 3.5 ms       | 5.2 ms            | 4,368 / 2,821          | 91% / 75%                           |
| yaml     | 2.5 ms       | 4.6 ms            | 2,331 / 2,730          | 91% / 53%                           |
| markdown | 2.3 ms       | 2.0 ms            | 1,643 / 1,060          | 46% / 36%                           |
| python   | 5.0 ms       | 9.4 ms            | 3,654 / 2,358          | 70% / 55%                           |
| go       | 5.5 ms       | 12.5 ms           | 2,835 / 5,586          | 66% / 68%                           |
| rust     | 4.8 ms       | 13.4 ms           | 3,302 / 6,175          | 70% / 81%                           |
| sql      | 4.8 ms       | 7.5 ms            | 3,906 / 2,358          | 92% / 61%                           |
| bash     | 6.2 ms       | 6.9 ms            | 5,301 / 2,812          | 89% / 69%                           |
| sema     | 4.6 ms       | 13.6 ms           | 2,495 / 2,292          | 74% / 76%                           |

The other 19 languages are not compared; on the same ~30 KB they take:

| Language | Time   | Language   | Time   | Language | Time   | Language | Time   |
| -------- | ------ | ---------- | ------ | -------- | ------ | -------- | ------ |
| scss     | 3.5 ms | toml       | 2.9 ms | ini      | 2.6 ms | env      | 1.7 ms |
| ruby     | 5.1 ms | java       | 3.7 ms | kotlin   | 5.1 ms | swift    | 4.8 ms |
| c        | 5.2 ms | cpp        | 5.4 ms | csharp   | 4.3 ms | lua      | 4.8 ms |
| graphql  | 4.7 ms | dockerfile | 3.9 ms | makefile | 5.5 ms | hcl      | 4.1 ms |
| diff     | 1.1 ms | dart       | 4.8 ms | fsharp   | 3.0 ms |          |        |

A cold start — construct a highlighter and highlight one 640-byte PHP snippet — takes ~0.10 ms (tempest: ~0.48 ms).

In the browser (Chrome, 3,500 lines of PHP in one block; HTML parse + style + layout): 26 ms flat and 50 ms with line numbers, against 21 ms and 38 ms for tempest's output, which carries fewer token classes. The gutter's `::before` numbers account for about 15 ms of the line-mode figure; they are what keeps line numbers out of copied text.

## Testing

```sh
composer test     # Pest
composer bench    # phpbench
composer compare  # time and coverage against tempest/highlight
```

## License

MIT © Helge Sverre
