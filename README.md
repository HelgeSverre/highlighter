# helgesverre/highlighter

A clean, extensible, **fast** syntax highlighter for PHP 8.5.

- **Swappable renderers** — the same token stream renders to HTML `<span>` + CSS, retro inline `<font>`, ANSI for the terminal, or JSON for tooling. Implement one interface for anything else.
- **Co-existing language strategies** — most languages are described by a declarative `GrammarConfig` (no code). Languages a keyword table can't express (PHP, F#, HTML/XML) get hand-written lexers. Both implement one `Grammar` interface and share one rendering pipeline.
- **Single-pass and allocation-light** — grammars scan once with `strcspn`/`strspn`/`substr_compare` and stream whole runs straight into a buffer. No per-character work, no intermediate token-object graph, keyword lookup is an `O(1)` hashmap.

Ships out of the box with **php, js, ts, jsx, html, css, xml, dart, fsharp, markdown, json**.

> Requires **PHP >= 8.5**.

## Install

```sh
composer require helgesverre/highlighter
```

## Quick start

```php
use HelgeSverre\Highlighter\Highlighter;

$highlighter = new Highlighter();

// HTML <span> + CSS (default renderer)
echo $highlighter->highlight($code, 'php');

// Pair it with the active theme's stylesheet:
echo "<style>{$highlighter->theme()->css}</style>";
```

```php
use HelgeSverre\Highlighter\Renderer\AnsiRenderer;
use HelgeSverre\Highlighter\Theme\Themes;

// Same engine, terminal output:
echo $highlighter->highlight($code, 'fsharp', new AnsiRenderer(Themes::classic()));

// Intent-revealing constructors for common setups:
echo Highlighter::default()->highlight($code, 'php');        // span + CSS
echo Highlighter::forTerminal()->highlight($code, 'php');    // ANSI by default
```

## Renderers

Every renderer implements `Renderer` (`open()` / `write(TokenKind, string)` / `flush()`), owns its own escaping, and appends to an internal buffer.

| Renderer       | Output                                                 | Use for                              |
| -------------- | ------------------------------------------------------ | ------------------------------------ |
| `SpanRenderer` | `<span class="hl-keyword">…</span>` (default)          | Web pages, paired with `Theme::$css` |
| `FontRenderer` | Inline `<font color="…">` from the theme               | Self-contained HTML, no stylesheet   |
| `AnsiRenderer` | ANSI SGR escapes — truecolor / 256 / 16, auto-detected | CLIs and terminal output             |
| `JsonRenderer` | `[{"kind":"keyword","text":"…"}, …]`                   | Editors, tests, your own exporter    |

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

Pass `RenderOptions` to `SpanRenderer` to switch it into line mode — each line is wrapped so it can carry a gutter number and decoration classes. Diff/focus are expressed as plain line-number lists; the renderer turns them into CSS classes (the engine never learns about presentation). Multi-line tokens are split so every line is self-contained.

```php
use HelgeSverre\Highlighter\Renderer\{SpanRenderer, RenderOptions};

$options = new RenderOptions(
    lineNumbers: true,
    highlight: [3],          // emphasized lines
    add: [5], remove: [6],   // diff + / -
    focus: [3, 4],           // keep sharp; all other lines get `hl-dim`
);

echo $highlighter->highlight($code, 'php', new SpanRenderer('hl-', $options));
echo "<style>{$highlighter->theme()->css}\n" . RenderOptions::css() . "</style>";
// => <span class="hl-line hl-highlight hl-focus" data-line="3">…</span>
```

### ANSI color depth

`AnsiRenderer` degrades a theme's hex colors to the terminal's capability — 24-bit truecolor, the xterm-256 cube, the basic 16 colors, or none:

```php
use HelgeSverre\Highlighter\Renderer\{AnsiRenderer, ColorDepth};

new AnsiRenderer($theme, ColorDepth::Color256);   // explicit tier
AnsiRenderer::fromEnvironment($theme);             // reads COLORTERM / TERM / NO_COLOR
```

## Languages

Two strategies co-exist behind one `Grammar` interface. The choice per language is about whether a keyword table can express the language's tokens:

| Language(s)            | Strategy                     | Why                                                      |
| ---------------------- | ---------------------------- | -------------------------------------------------------- |
| js, ts, jsx, css, dart | `KeywordGrammar` + config    | Declarative data is enough                               |
| php                    | `PhpLexer` (`token_get_all`) | Use the engine's own correct tokenizer                   |
| html, xml              | `MarkupLexer`                | Meaning depends on tag/attribute structure               |
| fsharp                 | `FSharpLexer`                | `'a'` vs `'a`, nested comments, … (see below)            |
| markdown               | `MarkdownLexer`              | Block/inline structure; fenced code nests other grammars |

**Markdown nests the other grammars.** A fenced code block tagged with a language —
` ```php ` — is handed to that language's grammar and streamed into the same
renderer, so embedded code is highlighted as itself. That's the whole architecture in
miniature: one renderer, many grammars.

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
```

## Themes

A `Theme` maps each `TokenKind` to a `Style` (color + optional bold/italic). Built-ins: `Themes::githubDark()` (default), `Themes::light()`, `Themes::classic()`.

```php
use HelgeSverre\Highlighter\Theme\{Themes, Style};
use HelgeSverre\Highlighter\TokenKind;

$theme = Themes::githubDark()
    ->withStyle(TokenKind::Comment, new Style('#7a7a7a', italic: true));

echo $theme->css; // ready-to-use stylesheet (generated by a property hook)
```

Themes are immutable; `withStyle()` returns a modified copy.

### Dual light/dark themes

Combine two themes into one whose stylesheet carries both palettes. The dark palette activates by OS preference (`@media (prefers-color-scheme: dark)`) or under a `.hl-dark` class — no second render, no JavaScript. (The light palette is the active one for the ANSI/font renderers.)

```php
use HelgeSverre\Highlighter\Theme\{Themes, DarkMode};

$theme = Themes::dual(Themes::light(), Themes::githubDark());          // OS preference
$theme = Themes::dual(Themes::light(), Themes::githubDark(), DarkMode::CssClass); // manual toggle

echo $theme->css; // base rules + a dark override block
```

## Errors

Everything the library throws implements `HelgeSverre\Highlighter\Exception\HighlighterException`, so one `catch` traps it all. Concrete types (`UnknownLanguageException`, `InvalidGrammarConfigException`) extend `InvalidArgumentException`, so existing catches keep working. `GrammarConfig::fromArray()` validates at the boundary — an unknown key or malformed shape fails loudly there, not deep in the scanner.

## CLI

```sh
highlight src/App.php                       # auto-detected language, ANSI output
highlight notes.fsx --theme=classic
highlight style.css --renderer=span > out.html
cat data.json | highlight - --lang=js
highlight --list                            # languages, renderers, themes
```

## Web demo

```sh
php -S localhost:8080 -t public
```

A single page to paste code and live-switch language, renderer (incl. an ANSI preview), and theme.

## Programmatic token stream

```php
foreach ($highlighter->tokens($code, 'php') as $token) {
    echo $token->kind->value, ': ', $token->text, "\n";
}
```

## How it stays fast

The hot path borrows its shape from the single-pass rewrite in [tempestphp/markdown #3](https://github.com/tempestphp/markdown/pull/3):

- **Scan in runs, not characters.** `strcspn`/`strspn`/`substr_compare` consume a whole keyword, comment, string, or stretch of plain text in one C-level call.
- **Stream straight to a buffer.** Each run is one `Renderer::write()` call that appends to a string. There's no array-of-tokens built up and walked — recursion and rendering never copy the token graph.
- **`O(1)` keyword lookup.** Words are matched with `isset($map[$word])`, not a regex pass per keyword.

The one deliberate cost is a single virtual call per _run_ (not per character) to keep renderers swappable — runs are far fewer than characters, and the run-scanning more than pays for it.

## PHP 8.5 / 8.4 features used (and why)

| Feature                    | Where                                              | Why it fits                                   |
| -------------------------- | -------------------------------------------------- | --------------------------------------------- |
| `clone with` (8.5)         | `Style`, `Theme` withers                           | Immutable value objects with ergonomic copies |
| `#[\NoDiscard]` (8.5)      | `Highlighter::highlight()`, every `with*()`        | Discarding the result is always a bug         |
| Pipe operator `\|>` (8.5)  | `Support\Source::normalize()`                      | The transform reads in the order it runs      |
| `array_first()` (8.5)      | CLI argument handling                              | Intent-revealing, non-mutating                |
| Property hooks (8.4)       | `Theme::$css`, `GrammarConfig::$stopChars`         | Computed, read as data                        |
| `new` without parens (8.4) | call sites throughout                              | Less noise                                    |
| Enums (8.1)                | `TokenKind`, `ColorDepth`, `DarkMode`              | Closed sets of options                        |
| `readonly` classes (8.2)   | `Style`, `GrammarConfig`, `RenderOptions`, `Token` | Immutability by construction                  |

## Benchmarks

`composer bench` (PHP 8.5, OPcache+JIT):

| Benchmark                     | Input  | Time     | Throughput |
| ----------------------------- | ------ | -------- | ---------- |
| Config grammar (JS)           | 29 KB  | ~4.9 ms  | ~5.9 MB/s  |
| PHP lexer (`token_get_all`)   | 0.6 KB | ~0.07 ms | —          |
| F# lexer                      | 1 KB   | ~0.10 ms | —          |
| Markdown (with embedded code) | 0.6 KB | ~0.05 ms | —          |

Single pass, run-scanning, and O(1) keyword lookup keep throughput roughly constant per byte across strategies.

## Testing

```sh
composer test     # Pest
composer bench    # phpbench
```

## License

MIT © Helge Sverre
