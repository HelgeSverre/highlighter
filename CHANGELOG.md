# Changelog

All notable changes to this package are recorded here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package follows [Semantic Versioning](https://semver.org/).

## Unreleased

First public version.

### Languages

- 57 languages: PHP, JavaScript, TypeScript, JSX/TSX, HTML, XML, Vue, Svelte, Astro, CSS, SCSS, Blade, Twig, Python, Ruby, Go, Rust, Java, Kotlin, Swift, C, C++, C#, Lua, Dart, F#, Scala, Zig, Elixir, Haskell, R, SQL, GraphQL, Protocol Buffers, Bash, PowerShell, Dockerfile, Makefile, HCL/Terraform, nginx, Apache configuration (`.htaccess`, `.apacheconf`), HTTP messages (`.http`, `.rest`), YAML, TOML, INI, dotenv, JSON, JSON5/JSONC, CSV, TSV, Markdown, MDX, LaTeX, Nix, regular expressions, diff and Sema.
- Templates and build files highlight what they embed: PHP in Blade, JavaScript and CSS in HTML, fenced code in Markdown, shell in Dockerfile `RUN` and Makefile recipes, template expressions in Vue, Svelte and Astro (as JavaScript, TypeScript or JSX; `lang` on `<script>` and `<style>` picks the language), JSX and `{expressions}` in MDX, JSON, XML and HTML bodies in HTTP messages by their `Content-Type`.
- Markdown reads YAML (`---`) and TOML (`+++`) front matter.
- Diffs are highlighted in the language of the file they change, detected from the `---` and `+++` paths, or fixed for the whole diff with an id such as `diff-php`. `diff-<lang>` ids are derived: `has()` and `idOf()` know them, `ids()` does not list them.
- Diff token kinds: `inserted` and `deleted` for changed lines, `diff-header`, `diff-path` and `diff-range` for file and hunk headers. Every theme colours them.
- File names are detected as well as extensions: `Dockerfile`, `Dockerfile.dev`, `Makefile`, `.env.local`, `.htaccess`, `.Rprofile`. A whole file name can be registered ahead of its extension: `nginx.conf` is nginx, `httpd.conf` is Apache, and `tsconfig.json`, `jsconfig.json`, `.eslintrc.json` and `.babelrc` are JSON with comments.
- Strings are read, not just delimited: escape sequences are their own token, and interpolations are highlighted as code in JavaScript template literals, Python f-strings, Kotlin, Dart, Swift, C#, Ruby, HCL, Scala (`s"…"`, `f"…"`, `sql"""…"""`), Elixir, Nix and PowerShell strings, and Ruby and HCL heredocs.
- Beyond keywords: properties (`point.x`, `$order->amount`), field, parameter and key names (`x: number`), named and keyword arguments, decorators, CSS selectors and custom properties, Python soft keywords (`match`, `case`), Go declared types and keyed fields, Rust attributes, Rust and Zig doc comments (`///`, `//!`), Zig labels and `@"quoted identifiers"`, PHP constants, SQL tables, aliases and columns, shell `case` patterns.
- Definitions are told from calls, and parameters from what surrounds them: token kinds `function-definition` (the name a function or method is given where it is defined) and `parameter` (a name a parameter list introduces, not its type or default). PHP, JavaScript, TypeScript, JSX, Python, Go, Rust, Kotlin, Swift, Scala, Zig, Lua, Ruby, Elixir, Haskell, R, PowerShell, Nix and Sema mark both, Protocol Buffers and Bash definitions only; arrow functions, Python lambdas and Ruby and Rust blocks name parameters too. `docs/adding-a-language.md` lists what each language marks and its limits.
- Comments have structure: token kinds `comment-marker` for task markers (`TODO`, `FIXME(alice):`, `HACK`, `XXX`, `NOTE`, `BUG`) in any comment of any language, and `doc-tag` for the tags of doc comments, with the type and name after a tag as `type` and `parameter`: PHPDoc, JSDoc and TSDoc, Javadoc, KDoc, Scaladoc and roxygen2, Doxygen in C and C++, YARD in Ruby, XML documentation in C# and F#, and Swift Markup callouts. Every grammar writes its comments through one shared scanner, `CommentScan`, so comments embedded in other languages are marked too. `///` and `//!` are now doc comments in C and C++, and `///` in C#, F# and Swift. `docs/adding-a-language.md` lists the dialects and their limits.
- New languages are added with a declarative `GrammarConfig` or a hand-written `Grammar`; both register on `LanguageRegistry`. `GrammarConfig` gained `interpolatorPrefixes`, `backtickNames`, `blockCalls`, `lineDocComments`, `colonLabels`, `quotedIdentifiers`, `parameterNames`, `arrowParameters`, `lambdaKeywords`, `pipeParameters` and `docTags` (a `DocDialect`); the name after a `functionDeclarators` keyword is now a `function-definition`.

### Rendering

- `Highlighter::block()` returns a complete code block; `css()` and `styleTag()` return the theme's stylesheet. The parts of a block, their classes and their custom properties are named in `docs/block-anatomy.md`.
- Renderers: `SpanRenderer` (HTML + CSS classes), `FontRenderer` (inline colours), `AnsiRenderer` (truecolour, 256, 16 or no colour), `JsonRenderer`, `SvgRenderer` (a standalone SVG image) and `PngRenderer` (a PNG drawn with ext-gd and a font file the caller supplies). Image layout is set with `ImageOptions`, including an optional window title bar.
- `RenderOptions` for line numbers, highlighted, added, removed and focused lines, line anchors (`lineAnchors`), collapsible ranges (`collapse`), wrap mode with a hanging indent (`wrap`), bracket-pair colouring (`bracketPairs`, `bracketLevels`), indent guides (`indentGuides`), the tab width (`tabSize`), and a header with a title, file name, language badge, diff stats and a copy button (`title`, `fileName`, `languageBadge`, `diffStats`, `copyButton`, `copyLabel`). Line states are readable through `isHighlighted()`, `isAdded()`, `isRemoved()`, `hasFocus()`, `isFocused()` and `isDimmed()`.
- In line mode a diff marks its own lines (added, removed, file header, hunk header), wraps the words that changed between paired lines in `hl-inline-change`, and can show `+N -M` in the header. A renderer can take part through the `DiffRenderer` interface.
- Every colour and spacing in the stylesheet is a custom property declared at zero specificity, on the block and on inline code (`hl-inline`), so a page restyles a block by setting properties. The dark palette of a dual theme redefines the same properties.
- Themes: `github-dark`, `github-light`, `classic` and `auto` (light and dark by `prefers-color-scheme` or a class). Each has six bracket colours and an unmatched-bracket colour; a custom `Theme` takes `bracketColors` and `unmatchedBracketColor`.
- The GitHub themes colour a definition the purple of a call and a parameter orange, as GitHub does; `classic` sets a definition in bold and a parameter in the colour of its variables. A theme without a style for `function-definition` uses its `function` style, and one without a `parameter` style its `variable` style (`TokenKind::fallback()`), so themes written before keep colouring definitions.
- Doc tags are the colour of keywords in the GitHub themes and grey in `classic`, italic like the comment around them; markers keep the comment colour in bold. A theme without a style for `doc-tag` uses its `doc-comment` style, and one without a `comment-marker` style its `comment` style.

### Framework bridges

- CommonMark: `Bridge\CommonMark\HighlighterExtension` highlights fenced and indented code, and inline code that ends in `{:language}`. Fence info strings take the notations of rehype-pretty-code, Expressive Code and VitePress (`{1,3-5}`, `ins=`, `del=`, `collapse=`, `showLineNumbers{10}`, `title=`, `filename=`, …).
- Laravel: an auto-discovered service provider with `@highlight … @endhighlight`, `<x-highlight>`, `@highlightStyles`, a config file and publishable stylesheets. The bodies are literal code, never compiled by Blade.
- Twig: `Bridge\Twig\HighlighterExtension` with the `highlight` filter, the `{% highlight %}` tag and `highlight_css()`; it also serves Craft CMS.
- Symfony: `Bridge\Symfony\HighlighterBundle` registers the highlighter, the shared `CodeBlocks` service and the Twig extension.
- Statamic: an auto-discovered service provider adds the `{{ highlight }}` tag (pairs with literal bodies, `{{ highlight:php }}`, `{{ highlight:styles }}`) and the `highlight` modifier, highlights fenced code in Statamic's Markdown and Bard code blocks, and reads Code fields' modes. It uses the Laravel config, whose new `statamic` key switches the Markdown and Bard parts off. The Laravel provider also binds the CommonMark extension, for `Str::markdown()` and other converters.
- Latte: `Bridge\Latte\HighlighterExtension` with the `highlight` filter, a `{highlight}` tag whose body is literal text, and `highlightStyles()`; registers in Nette under `latte: extensions:`.
- Parsedown: `Bridge\Parsedown\HighlightedParsedown`, `HighlightedParsedownExtra` and the `HighlightsCodeBlocks` trait highlight Parsedown 1.8 code blocks with the same info strings, for Kirby and Pico among others.
- Fluid: `<hl:highlight>` and `<hl:styles>` view helpers in `Bridge\Fluid\ViewHelpers`, for standalone Fluid and TYPO3.
- `docs/bridges.md` has recipes for systems the bridges already cover: Drupal, Sulu, Sculpin, October and Winter CMS, HydePHP, Jigsaw, spatie/laravel-markdown, Filament, Tempest, Plates, Smarty, michelf/php-markdown and cebe/markdown.
- Every bridge takes the `RenderOptions` names as options and throws `Bridge\InvalidOptionException` for an unknown name or a bad value. None of the framework packages is a dependency.

### Command line

- `bin/highlight <file>…` with `--lang`, `--renderer` (`ansi`, `span`, `font`, `json`, `svg`, `png`), `--theme`, `--color` and `--list`; reads standard input when given `-`.
- Line options `--line-numbers`, `--first-line`, `--highlight-lines`, `--add-lines`, `--remove-lines` and `--focus-lines`, also as a gutter in ANSI output.
- Block options for HTML: `--bracket-pairs`, `--indent-guides`, `--wrap`, `--diff-stats`, `--tab-size` and `--title`.
- `--html-page` writes a standalone HTML document; `--font` sets the font for PNG output.
- Several files and directories (`-r`, `--recursive`) in one run, `--output`, `--out-dir` with one file per input and a summary, `-p`/`--pager`, and `--` to end the options.

### Changed since earlier builds

These break output or code written against the unreleased builds before this entry.

- Block markup: `<pre class="hl-code"><code>` is now `<pre class="hl-block hl-scroll" data-lang="…"><code class="hl-code">`, and a block with a header is a `<figure class="hl-block">`.
- Line-state classes: `hl-highlight`, `hl-add`, `hl-del`, `hl-focus` and `hl-dim` are now `hl-highlighted`, `hl-added`, `hl-removed`, `hl-focused` and `hl-dimmed`.
- Custom properties: `--hl-gutter` is now `--hl-gutter-width`, and token colours are `--hl-<kind>-color` properties instead of colours written into each rule.
- Diff header lines are no longer `comment`, `keyword` and `annotation` tokens but `diff-header`, `diff-path` and `diff-range`. In line mode a diff now colours only the `+` or `-` marker when the file's language is known.
- `vue` and `svelte` are languages of their own instead of aliases of `html`, and `.vue` and `.svelte` files are no longer read as plain HTML.
- Rust `///` and `//!` comments are doc comments (`////` stays a plain comment).
- The classic theme's `deleted` colour is `#d00000` instead of `#ff0000`, which fell below 4.5:1 contrast.
- The command line exits 2 instead of 1 for a directory without `--recursive`, and for a named file whose language cannot be detected (checked before the file is read). Several files on one command line are no longer an error.
- The image renderer exceptions are `HelgeSverre\Highlighter\Exception\InvalidImageOptionsException` and `HelgeSverre\Highlighter\Exception\ImageRenderException`, alongside the other exceptions.
- `AnsiRenderer` no longer needs ext-mbstring; only the SVG and PNG renderers do.
