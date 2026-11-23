# Changelog

All notable changes to this package are recorded here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package follows [Semantic Versioning](https://semver.org/).

## Unreleased

First public version.

### Languages

- 37 languages: PHP, JavaScript, TypeScript, JSX/TSX, HTML (also Vue and Svelte files), XML, CSS, SCSS, Blade, Twig, Python, Ruby, Go, Rust, Java, Kotlin, Swift, C, C++, C#, Lua, Dart, F#, SQL, GraphQL, Bash, Dockerfile, Makefile, HCL/Terraform, YAML, TOML, INI, dotenv, JSON, Markdown, diff and Sema.
- Templates and build files highlight what they embed: PHP in Blade, JavaScript and CSS in HTML, fenced code in Markdown, shell in Dockerfile `RUN` and Makefile recipes.
- Diffs use two token kinds of their own, `inserted` and `deleted`, coloured by every theme.
- File names are detected as well as extensions: `Dockerfile`, `Dockerfile.dev`, `Makefile`, `.env.local`.
- Strings are read, not just delimited: escape sequences are their own token, and interpolations are highlighted as code in JavaScript template literals, Python f-strings, Kotlin, Dart, Swift, C#, Ruby and HCL strings, and Ruby and HCL heredocs.
- Beyond keywords: properties (`point.x`, `$order->amount`), field, parameter and key names (`x: number`), named and keyword arguments, decorators, CSS selectors and custom properties, Python soft keywords (`match`, `case`), Go declared types and keyed fields, Rust attributes, PHP constants, SQL tables, aliases and columns, shell `case` patterns.
- New languages are added with a declarative `GrammarConfig` or a hand-written `Grammar`; both register on `LanguageRegistry`.

### Rendering

- `Highlighter::block()` returns a complete `<pre><code>` block; `css()` and `styleTag()` return the theme's stylesheet.
- Renderers: `SpanRenderer` (HTML + CSS classes), `FontRenderer` (inline colours), `AnsiRenderer` (truecolour, 256, 16 or no colour) and `JsonRenderer`.
- Line numbers, highlighted lines, diff markers and dimmed lines through `RenderOptions`.
- Themes: `github-dark`, `github-light`, `classic` and `auto` (light and dark by `prefers-color-scheme` or a class).

### Command line

- `bin/highlight <file>` with `--lang`, `--renderer`, `--theme`, `--color` and `--list`; reads standard input when given `-`.
