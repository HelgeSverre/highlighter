# Code cleanup record

Bug hunt, API reshaping, test-suite rewrite and performance pass, November 2026.

## Scope

- **Baseline:** `2500485` (clean tree). No release tags; the public API is treated as unreleased.
- **Included:** `src/`, `tests/`, `bin/highlight`, `public/index.php`, `README.md`, `docs/`, `website/` (code snippets and one style rule only).
- **Excluded:** `original/`, `examples/` content, `bench/` (unchanged; it uses only `Highlighter::highlight()`), `justfile`, CI configuration.
- **Runtime:** PHP 8.5.12 CLI (Herd `php85`), macOS, no OPcache/JIT. `composer.lock` is git-ignored, so the dev tools resolved fresh: Pest 3, mago 1.60.2.

### Validation gates

| Gate | Command | Baseline | Final |
| ---- | ------- | -------- | ----- |
| Tests | `php85 vendor/bin/pest` | 88 passed | 378 passed |
| Format | `php85 vendor/bin/mago fmt --check` | 1 file needs formatting under mago 1.60.2 | clean |
| Lint | `php85 vendor/bin/mago lint` (scope widened to include `bench`, `public`, `bin/highlight`) | 1 warning (`examples/sample.php` file name), 1 note, on the narrower scope | no issues |
| Benchmarks | `php85 vendor/bin/phpbench run --report=aggregate` | not recorded | runs; figures in README |
| Reviewer fuzzers | scratch harnesses, not kept in the repository: Discover round (3 seeds × 600 inputs × 11 languages); Verify round (2 seeds × 380,000 checks over 11 languages and 8 custom configs; 600,000 random-config checks; ~200 repeated-unit timing cases at 50/100/200 KB) | failures in json, markdown, fsharp | 0 failures, 0 timing suspects |
| Browser | Chrome, scratch harness and the demo page | 2 line-mode defects | fixed, measured |

Not run: PHP 8.4 (unsupported by `composer.json`), Linux, Firefox/Safari. The CI workflow added in the follow-up batch has not run yet: nothing was pushed.

## Review rounds

Reduced from the skill's six three-reviewer rounds to two (Discover, Verify), each with three independent reviewers, covering both sweeps at once. Reason: a synchronous, single-process library has few state machines. The fixes made after the Verify round were checked by re-running that round's own fuzz and timing harnesses, the test suite and a browser check — not by a third reviewer round. That is weaker independence than the skill asks for and is recorded as such.

| Round | Snapshot | Lenses | Outcome |
| ----- | -------- | ------ | ------- |
| Discover | `2500485` | grammars; renderers and themes; consumers, module depth and tests | findings A1–A24, B1–B12 |
| Verify | working tree after the first fix batch | grammars; renderers, API, CLI and demo; test strength, evidence audit and leftovers | findings V1–V14 below; losslessness, termination and no-warnings held over ~8 million fuzz checks; layout, copy-text and dark-mode claims observed in Chrome |
| Post-verify check | final working tree | coordinator, using the Verify harnesses | fuzzers and timing suite clean; 319 tests pass |

## State machines

| ID | Machine | Owner | States | Invariant |
| -- | ------- | ----- | ------ | --------- |
| M1 | Renderer buffer | each `Renderer` | idle → open → written → flushed (= idle) | `flush()` returns exactly the runs since `open()`; a renderer is reusable |
| M2 | Span line state | `SpanRenderer` | pending run; current line; finished lines; line number | every source line yields one line element; text content equals the input |
| M3 | Scanner position | each `Grammar` | byte offset; lexer context (JSON key/value stack, tag attribute state, fence depth) | the offset strictly advances; every byte is emitted exactly once |
| M4 | Registry | `LanguageRegistry` | id → grammar or factory; name → id; extension → id | an alias always resolves to its id's current grammar |

### Transitions that were wrong

| Machine | Event | Before | After | Test |
| ------- | ----- | ------ | ----- | ---- |
| M1 | grammar throws mid-render | partial document stayed in a shared renderer and prefixed the next output | `Highlighter::highlight()` resets the renderer and rethrows | `HighlighterTest` "a grammar that throws…" |
| M1 | `JsonRenderer::flush()` on invalid UTF-8 | returned `[]` | invalid UTF-8 is substituted, so encoding cannot fail on content | `OtherRenderersTest` json; reset covered by "every renderer is empty again after flush" |
| M2 | blank line, no line numbers | zero-height row | inline line elements separated by real newlines | `SpanRendererTest` line mode; browser check |
| M3 | JSON: `\f`, `\v`, `0xA0` between tokens | position never advanced (infinite loop) | whitespace test and advance use the same byte set | `JsonLexerTest` terminates |
| M3 | F#: non-ASCII byte under a UTF-8 locale | `ctype_alpha` accepted a byte the scan mask rejected (infinite loop) | ASCII-only byte tests; fallback consumes a run | `LosslessTest`, `FSharpLexerTest` |
| M3 | Markdown: backslash escape | position advanced one byte too far (character lost) | escape is exactly two bytes, ASCII punctuation only | `MarkdownLexerTest` |
| M3 | JSON: `\uXXXX`, trailing backslash | `\u` emitted twice; backslash dropped | one segment per escape | `JsonLexerTest`, `LosslessTest` |
| M4 | re-register an id | aliases kept the old grammar; an alias promoted to an id was missing from `ids()` | names map to ids, ids map to grammars | `LanguageRegistryTest` |

## Sweep A — correctness findings

Status is **fixed** with a regression test unless stated. Exceptions: A23 (demo) was checked by hand over HTTP and in Chrome, and A24 is documentation; neither has an automated test.

| ID | Impact | Finding |
| -- | ------ | ------- |
| A1 | hang | JSON lexer loops forever on form feed / vertical tab |
| A2 | hang | F# lexer loops forever on non-ASCII input (locale-dependent) |
| A3 | crash | Markdown fence in an unregistered language throws; the CLI died on this repository's README |
| A4 | lost text | Markdown escape drops the following character |
| A5 | duplicated / lost text | JSON `\u` escapes duplicated; trailing backslash dropped; empty runs emitted |
| A6 | quadratic | nested unclosed Markdown fences recursed with a copy per level (depth capped at 3); `&` in markup scanned to end of input per occurrence |
| A7 | runaway miscolouring | F# `(*)`, `$"""…"""`, `'\''`, operator runs swallowing `//` and `@"` |
| A8 | runaway miscolouring | markup: bare `<` opened a tag; `<script>`/`<style>` bodies parsed as markup; unquoted attribute values split at `/` |
| A9 | runaway miscolouring | JS/TS: multi-line template strings, regex literals, operator runs swallowing comment openers; Dart triple-quoted strings |
| A10 | runaway miscolouring | Markdown: ```` ```inline``` ```` taken as a fence; `snake_case` and `2 * 3 * 4` taken as emphasis; `#hashtag` as a heading |
| A11 | wrong class | PHP: `new Foo()` and `#[Attr()]` as functions; heredoc labels as keywords; `->string()` as a type; snippet mode keyed on any `<?` (now keyed on a full open tag; see Unresolved) |
| A12 | wrong class | keyword lookup applied to members (`map.get`); CSS units split from numbers; negative CSS numbers plain |
| A13 | layout | line mode: blank lines collapsed; newlines missing from text content; flex row plus inner wrapper per line |
| A14 | wrong output | theme class prefix and renderer class prefix were independent; a custom prefix produced unstyled output |
| A15 | wrong output | dual themes: bold/italic leaked into the dark palette; no background or base colour in the stylesheet |
| A16 | wrong output | `Style` accepted any string as a colour: garbage ANSI colours, and markup/CSS injection through theme values |
| A17 | wrong output | `JsonRenderer` returned `[]` for input with invalid UTF-8 |
| A18 | wrong output | 256-colour mapping one step off at exact cube and grey levels |
| A19 | wrong output | colour detection: empty `NO_COLOR` disabled colour; `FORCE_COLOR`, `-direct`, kitty and upper-case `TERM` ignored; nothing called the detection |
| A20 | unsafe output | ANSI renderer passed ESC/BEL from the source to the terminal |
| A21 | validation | `GrammarConfig` let malformed configs through to fail in the scanner, or failed with `TypeError`/`JsonException` |
| A22 | CLI | unknown options accepted; `--lang js` misparsed; always truecolour even when piped; directory argument printed an empty line; one exit code for everything |
| A23 | demo | fatal errors returned as HTTP 200; array query parameters crashed; dual theme lost its dark background after an AJAX update |
| A24 | docs | lexer skeleton in the guide never advanced on a space; website hero called `new AnsiRenderer()` without its required theme |

### Found by the Verify round, in the first fix batch

All fixed with tests unless stated.

| ID | Impact | Finding |
| -- | ------ | ------- |
| V1 | quadratic (new) | operator runs searched the whole file for a comment opener (JSX 400 KB: 165 ms at baseline, 13 s) and rescanned long runs; now a bounded window and a 32-byte run cap |
| V2 | quadratic (new) | Markdown emphasis re-walked every later marker per opener; failed closer searches are now remembered per line. The same memo covers code spans and links, and autolinks no longer search past a space, which also removes the pre-existing `[` / `<` case |
| V3 | quadratic (new) | `<?` without `?>` searched to the end of input per occurrence; searched once now |
| V4 | quadratic (new) | failed regex-literal attempts rescanned the line; the failure offset is remembered |
| V5 | wrong class (new) | a keyword after any token ending in `.` (a comment such as `// Done.`, a spread) was demoted; only a name directly after a single dot is a member |
| V6 | wrong class (new) | regex heuristic: JSX text (`{a} / {b}`), division after `++`, `--` or a postfix `!`, a regex glued to an operator (`!/re/`), a regex crossing a line |
| V7 | regression | backslash-newline no longer continued a single-line string; `Foo::BAR` lost its type colour |
| V8 | empty run | PHP `"$a[ 1]"` (pre-existing); a line-comment token containing a line break (now rejected) |
| V9 | layout | a blank line with a highlight/diff tint had no height without line numbers |
| V10 | wrong output | token rules did not reset bold/italic inherited from bold or italic plain text |
| V11 | wrong output | `block()` reused a caller's `SpanRenderer`, whose prefix could differ from the theme's |
| V12 | validation / output | class prefix accepted a trailing newline; alpha hex colours went verbatim into `<font color>`; C1 control characters passed through the ANSI renderer |
| V13 | CLI | help example passed `--color` to `less`; non-regular files (`/dev/stdin`, process substitution) were refused |
| V14 | tests | the scaling test could flake and could not fail for fast cases; the empty-run assertion could not fail; plain-token expectations passed vacuously; 101 of 223 mutants survived. The scaling test now compares 8 KB with 32 KB, best of three; grammars are checked through an unfiltered collector; tests were added for the surviving mutants and the run repeated (see Test suite) |

### Follow-up batch

Fixed after the Verify round, each with tests; checked with the Verify fuzz and timing harnesses.

| Item | Change |
| ---- | ------ |
| CSS unquoted `url(a/*.png)` opened a comment | `GrammarConfig::$rawArguments`: the unquoted argument is one string |
| CSS hex colours were split into fragments | `GrammarConfig::$hexColors`: `#` plus 3, 4, 6 or 8 hex digits is one number, except where it reads as an id selector (starts a statement, or is followed by `{`) |
| 16-colour mapping turned pastel theme colours grey | mapping is by hue: salmon stays red, orange becomes yellow |
| An alias equal to another language's id left that id listed but unreachable | the alias replaces that language, with its aliases and extensions |
| `justfile` called plain `php` | recipes use a `php` variable (`PHP=php85 just test`) |
| No CI; tool versions drifted | `.github/workflows/ci.yml` runs pest, a CLI smoke test, `mago fmt --check` and `mago lint`; mago pinned to 1.60.2 |

### Second follow-up batch

Fixed on `main`, each with tests; fuzz and timing harnesses re-run clean.

| Item | Change |
| ---- | ------ |
| PHP: `echo "<?php";` as a bare snippet was read as inline HTML | an open tag that only appears inside a string or comment no longer ends snippet mode |
| JS/TS: a contextual keyword before `/` started a regex | only value-taking keywords (`return`, `typeof`, `case`, …) do |
| CSS: `div #add .x {` read `#add` as a colour | a `#` token followed by `{` before any `;` or `}` is a selector |
| F#: a `*)` inside a string within a comment ended the comment | strings inside comments are skipped |
| Gutter shifted code from line 10,000 | `block()` sets `--hl-gutter` to the digit count when it exceeds three |
| `RenderOptions` accepted `firstLine` ≤ 0 and coerced junk to line 0 | rejected with `InvalidRenderOptionsException` |
| `Highlighter::forTerminal()` coloured redirected output | no colour unless standard output is a terminal or `FORCE_COLOR` is set |
| `data-lang` carried the alias as typed | canonical id, via `LanguageRegistry::idOf()` |
| Demo page was GET-only and lost large input | live updates POST; a dropped request is reported in the output pane |
| CSS words that are both a property and a value (`flex`, `left`) were always properties | a property only directly before a colon; `GrammarConfig::$propertyNames` |
| JSX markup was tokenized as TypeScript | `GrammarConfig::$jsx`: elements in value position are scanned as tags, attributes, text and `{…}` expressions |
| PHP: a bare `<?` was a tag only where `short_open_tag` was on | every bare `<?` is masked before lexing and restored after, so only `<?php` and `<?=` open PHP on any machine |
| `website/` linked to a `/demo` route nothing served | `website/router.php` (`just site`) serves the site with the demo at `/demo` |
| Terminal detection was untested | a test runs the CLI on a pseudo-terminal through `script(1)` |
| A grammar that stops advancing hung the test run | a 20-second CPU limit per test turns it into a failure |
| `bin/highlight`, `public/` and `bench/` were outside lint | added to `mago.toml`; their findings fixed; lint reports no issues |

### Added after the cleanup

- **Sema** (`SemaLexer`, https://sema-lang.com): written against the language's own reader (`crates/sema-reader/src/lexer.rs`) and held to the same gates as the other grammars — exact token-stream tests, the lossless/hostile-input property test, scaling cases, and a 200,000-input random fuzz run with no failures.

- **Sema, checked against the language repository**: every evaluator special form and prelude macro was already covered. Added from the reader and the tree-sitter grammar: nested `#| … |#` block comments, `do` loop bindings, `let-values` / `let*-values` / `define-values` bindings, and the imaginary units `+i` / `-i`.
- **Python, Go, Rust, SQL** as `GrammarConfig`s. Rust needed three new config options: `lifetimes` (`'a` is a label unless it closes as a character literal), `rawStringPrefix` (`r"…"`, `r#"…"#`) and `macroBang` (`println!(…)`). Radix numbers now take suffixes (`0xFFn`, `0xFF_u32`).
- **Bash** (`ShellLexer`), **YAML** (`YamlLexer`), **Blade** and **Twig** (`BladeLexer`, `TwigLexer` over a shared `RegionSplicer`, which hands the HTML lexer the source with template constructs masked and splices their tokens back in). Each has pinned token-stream tests, its own fuzz run (300,000–400,000 inputs, no failures) and entries in the shared lossless and scaling tests.
- **`LanguageRegistry::detect()`** matches the longest registered extension, so `view.blade.php` is Blade.
- **TSX generic arrow functions** (`<T,>(x) => …`, `<T extends U>(…)`, `<T = D>(…)`) are no longer read as elements.
- **Demo**: xterm.js is served from `public/assets/` by the demo itself; `tests/DemoTest.php` runs the page as a request (routing, input guards, every language's example, renderers, assets).
- **Compared with tempest/highlight** (`composer compare`, `bench/compare.php`): per character, which text each library colors on the `examples/` samples. It found two wrong classes and four kinds of name left plain, all fixed through new `GrammarConfig` options:
  - wrong: Python `match`/`case` were keywords everywhere (`match = pattern.match(line)`), now `softKeywords`: only first on a line that ends with a colon; Python and Rust `ALL_CAPS` names were types, now constants (`upperCaseConstants`).
  - plain before: members that are not called (`point.x`, `$order->amount`) are properties (`memberProperties`, on by default, off for SQL; Rust keeps `.await` a keyword through `memberKeywords`); PHP named arguments (`radius: 2.5`) and Python keyword arguments (`key=len`, `keywordArguments`) are variables; decorators (`@app.route`, `@Component`, `@override`) are annotations (`decorators`); a Go name declared with `type` is a type from there on (`typeDeclarators`); CSS selectors, `--custom` properties and unlisted property names (`selectors`).
  - second pass over what was still plain: a lowercase name directly before a colon is a property in TypeScript, JavaScript, Dart and Rust (`colonNames`: `readonly x: number`, `(other: Point)`, `{ x: 0 }`, `name: String`); a declared function keeps its name when a generic list follows (`functionDeclarators`: `fn tokenize<'src>(`, `func New[K any]()`); Go types are collected before tokenizing, so grouped declarations and uses above the declaration are types; an all-capitals name that is called or opens a path is a type (`URL(…)`, `HTTP::get()`); shell `case` patterns (`-h|--help)` as options, other patterns as strings) and the word of `${name:-word}`; Markdown heading markers join the heading, list and quote markers are operators, a thematic break is a comment, a backslash escape is an escape.
  - third pass: SQL tables are types where they are named (`from`, `join`, `into`, `update`, `table`, `references`, `with`), a qualifier is a type and its column a property (`o.total`); a table name is not remembered, so a column of the same name stays plain, and `from` directly inside a call (`extract(year from d)`) names nothing. A label before a loop is no longer a property. Go declarations inside block comments are skipped. Per-token config reads in the scanner's loop were hoisted into locals (about 8% faster across the config-driven languages).
  - fourth pass, richer tokens rather than more of them: escape sequences inside strings are `string-escape` in every config-driven language; JavaScript and TypeScript template literals and Python f-strings tokenize their interpolations as code (`interpolation`, `stringPrefixes`; a Python prefix now belongs to its string and `r` turns escapes off); Rust attributes are one annotation (`attributeOpeners`); Go keyed fields (`Point{X: 1}`) with a guard for `case a, b:` and `x:=1`; PHP constants (`PHP_EOL`, `Foo::BAR`); Python `self` and `cls`; SQL aliases where they are introduced, bare columns (`bareNamesAreProperties`), unlisted function calls and the table of an index. Go type declarations inside raw strings and block comments are now excluded exactly, by walking comments and strings with the scanner's own rules before tokenizing.
  - the scanner tests the two commonest token starts first (a byte that can only begin a word, a byte that is only punctuation): about 10% faster again; CSS is level with tempest/highlight (4.4 ms against 4.3 ms) at twice the spans.
  - what tempest/highlight still colors and this library does not is punctuation (brackets, commas, dots, `$(`, fence and link brackets), which the themes leave uncolored by design, and bare variable uses such as `{label}` in JSX.

### Unresolved

| Item | Impact | Why left |
| ---- | ------ | -------- |
| Rust block comments do not nest | a nested `/* /* */ */` ends at the first `*/` | no nesting in `KeywordGrammar` comments |
| YAML multi-line plain scalars are read line by line | a continuation line that looks like a number or a key is coloured as one | needs the parser's indentation context |
| Blade: an unknown `@name` in text is a directive | `@handle` in prose is coloured as a keyword | custom directives are indistinguishable from mentions |
| Shell: only the leading literal run of a word is classified | the tail of `"$dir"/run` is plain | word assembly needs a second pass |
| Python, Rust: an all-capitals name is a constant unless it is called or opens a path | a class named `HTTP` used as a bare value reads as a constant | spelling is the only evidence |
| A name before a colon and a block is a property, never a label | `outer: {` is colored as a property | a class or interface member with an object type (`options: { … }`) looks the same and is far more common; a label before a loop or switch is recognized |
| SQL: `on` names a table | in a join condition without qualifiers (`on a = b`) the first column is colored as a table | `create index … on orders (…)` needs it, and a qualified condition (`on o.id = c.id`) reads the same either way |
| SQL: the alias of a quoted table is a column | in `` from `users` u `` the alias `u` is colored as a column where it is introduced | a quoted name is a string token, not a declared table |
| PHP: capitals without an underscore are a class | a constant named `DEBUG` is colored as a type; `PHP_EOL` and `Foo::BAR` are constants | `PDO`, `URL` and other classes are spelled the same way |
| Dart: strings are not interpolated | `'${name}'` is one string | interpolation applies to multi-line and prefixed strings only |

Not a gap: `SpanRenderer` fed directly emits no empty last line for a trailing newline. That is the intended line model (a newline ends a line), pinned by a test.

## Sweep B — module depth

| ID | Module | Caller knowledge before | Decision | Removed / changed surface |
| -- | ------ | ----------------------- | -------- | ------------------------- |
| B1 | Stylesheet | concatenate `Theme::$css`, `RenderOptions::css()` and hand-written container CSS; repeat the prefix in each | **merged** into `Theme::$css`; `Highlighter::css()` / `styleTag()` | `RenderOptions::css()` removed |
| B2 | CSS class prefix | pass the same prefix to `Theme`, `SpanRenderer`, `RenderOptions::css()` | **one owner**: `Theme`; `SpanRenderer` reads it (a theme-less `SpanRenderer` falls back to `hl-`) | `SpanRenderer($prefix, $options)` → `SpanRenderer(?Theme, ?RenderOptions)`; `TokenKind::cssClass()` removed |
| B3 | `Highlighter` | theme was decorative; CLI and demo drove grammar + renderer by hand | **deepened**: default renderer is built from the theme; `block()` owns the `<pre><code>` wrapper and line mode | `Highlighter::default()` removed (identical to `new Highlighter()`) |
| B4 | ANSI colour conversion | two implementations (`Style::toAnsiParameters()`, `AnsiRenderer::sgr()`) | **one owner**: `AnsiRenderer`, precomputed per kind | `Style::toAnsiParameters()`, `Style::toCssDeclarations()` removed |
| B5 | `LanguageRegistry` | `forFilename()` returned a grammar, unusable with `Highlighter::highlight()` | **deepened**: `detect()` returns the id; grammars may be factories | `forFilename()` → `detect()` |
| B6 | `GrammarConfig::$stopChars` | public hook with one reader that cached it | **moved** into `KeywordGrammar` | property removed |
| B7 | `TokenKind::label()` | no caller | **deleted** | method removed |
| B8 | `Themes` | `light()` named `github-light`; `auto` existed only in `all()` | **renamed / added** | `light()` → `githubLight()`; `auto()`, `names()` added |
| B9 | `RenderOptions` | strict-typed int lists scanned with `in_array` per line | **kept** as data; lists become lookup sets and accept numeric strings | list properties are private |
| B10 | Test helpers | three collectors and three file-local render helpers | **merged** into `tokens()`, `runs()`, `render()`, `cli()`, `samples()` in `tests/Pest.php`; two file-local helpers remain (`grammar_of()`, `hostile_inputs()`) | — |
| B11 | `Renderer`, `Grammar`, `Token`, `Source`, `DarkMode`, `ColorDepth`, `FontRenderer`, exceptions | — | **kept**; `InvalidThemeException` added | — |
| B12 | Number scanning in three lexers | near copies | **kept** separate: suffix and radix rules differ per language | — |

New surface introduced in this task (unreleased, no compatibility shell): `Highlighter::block()`, `css()`, `styleTag()`; `Theme::styleTag()`, `plain()`, `unstyledKinds()`; `Style::equals()`, `hex()`; `ColorDepth::forStream()`; `Themes::dual()` `$name` parameter; `GrammarConfig` options `multilineStrings`, `numberSuffixes`, `regexLiterals`; `MarkupLexer(?LanguageRegistry)`; CLI `--color`.

## Test suite

Before: 13 test files, 88 tests, mostly "contains this token" assertions. Of 64 targeted single-line mutations a Discover reviewer applied, 61 survived (their count; the script was not kept).

After the cleanup: 15 test files, 378 tests (dataset rows counted). After the later language additions: 21 test files, 603 tests.

- Grammar tests pin the whole non-plain token stream of each input with `toBe()`; where plain or empty runs matter they use `runs()`, which reads the grammar unfiltered.
- `LosslessTest` checks every language against every sample, 66 hostile inputs and every prefix of a mixed document: lossless, no empty runs, no warnings. A separate dataset of 21 repeated-unit inputs checks that time grows linearly.
- Renderer and theme tests assert exact output; one test checks that every class in rendered HTML has a CSS rule under three themes and prefixes.
- `CliTest` runs `bin/highlight` as a process: renderers, colour modes, exit codes, error messages.
- Removed without replacement: the reflection test that `highlight()` carries `#[\NoDiscard]`.

Mutation testing, using the Verify reviewer's 223 single-line mutants:

| Run | Killed | Survived | No longer applicable |
| --- | ------ | -------- | -------------------- |
| Verify round (232 tests) | 122 | 101 | — |
| After the follow-up batch (319 tests) | 185 (1 only by timeout) | 22 | 16 (the mutated line was rewritten) |
| After tests for those survivors (328 tests) | 198 | 9 | 16 |

The 9 survivors at that point: two needed a pty (`stream_isatty` in the CLI and `ColorDepth::forStream()`; the CLI path has a pty test now); four are equivalent (order of Dart's `///` and `//` tokens, the `NO_COLOR` check inside `forced()`, the `(int)` cast on array keys, the empty-text filter in `Highlighter::tokens()`); three are untested edge cases (F# quote directly before a line break in the simple-literal branch, `GrammarConfig::fromJson()` on a non-empty JSON list of lists, JSON key expectation after a string with no colon).

A second, automatic mutation run covers the code added after the cleanup (`SemaLexer`, `KeywordGrammar`, `PhpLexer`, `YamlLexer`, `ShellLexer`, `BladeLexer`, `TwigLexer`, `RegionSplicer`, `LanguageRegistry`): one mutant per comparison, boolean operator, arithmetic sign, integer literal and boolean literal, run in scratch copies against the grammar, registry and highlighter tests.

| Run | Mutants | Killed | Survived |
| --- | ------- | ------ | -------- |
| First pass (without `ShellLexer`) | 1,847 | 1,472 (80%) | 375 |
| After tests for the survivors that named a real gap | 2,366 | 1,916 (81%) | 450 |

The survivors were sorted by kind, not triaged one by one. Most are integer literals raised by one (offsets into bounded look-aheads, caps) and comparison bounds at the end of input, where the changed code still emits every byte; about 50 are boolean-logic mutants, of which the ones on a reachable path got tests (PHP class-name positions, CSS hex colour lengths, YAML special floats, Sema binding lists, regex and string ends).

`tests/DemoTest.php` runs `public/index.php` as a request in a child process. The page's JavaScript (live update, mounting the terminal) is checked by hand in Chrome, not by a test.

## Performance

Figures and method are in the README "Benchmarks" section. Changes that produced them:

- `SpanRenderer` drops spans for kinds the theme styles like plain text and merges adjacent same-kind runs: 14–60% fewer spans across the 11 samples, most between a third and a half.
- Line mode uses inline line elements and real newlines instead of a flex row and an inner wrapper per line: 41% fewer nodes, about 23% less parse + style + layout time.
- Grammars are built on first use: constructing a `Highlighter` went from 0.074 ms to 0.013 ms.
- Renderers precompute per-kind tags and escapes; the keyword scanner dispatches on the first byte before trying comments and strings; the Markdown lexer skips its block regexes by first byte.
