# Block anatomy

This page names every part of a code block rendered by `Highlighter::block()`, and of inline code from `Highlighter::inline()`. The class names, data attributes and CSS custom properties below are the styling API. Each concept has one term, and code, CSS and documentation use that term and no other.

Every class and custom property starts with the theme's class prefix. The prefix is `hl-` unless the theme was given another with `Theme::withClassPrefix()`. The examples on this page use `hl-`.

## The whole block at a glance

The smallest block, from `block($code, 'php')` with no options:

```html
<pre
  class="hl-block hl-scroll"
  data-lang="php"
><code class="hl-code">…tokens…</code></pre>
```

A block with a header, line numbers, line anchors, wrap mode, line states and a collapsible range, from `block($code, 'php', new RenderOptions(...))`:

```html
<figure class="hl-block" data-lang="php">
  <figcaption class="hl-header">
    <span class="hl-title">Create a user</span>
    <span class="hl-file-name">app/Models/User.php</span>
    <span class="hl-language-badge">php</span>
    <div class="hl-toolbar">
      <button type="button" class="hl-copy-button" hidden>Copy</button>
    </div>
  </figcaption>
  <pre
    class="hl-scroll hl-wrap"
  ><code class="hl-code"><span class="hl-line" id="user-L1" data-line="1">…</span>
<span class="hl-line hl-highlighted" id="user-L2" data-line="2" style="--hl-line-indent:4ch">    …</span>
<details class="hl-collapsible"><summary class="hl-collapsible-summary" data-line-count="2"></summary><span class="hl-line" id="user-L3" data-line="3">…</span>
<span class="hl-line" id="user-L4" data-line="4">…</span>
</details><span class="hl-line hl-added" id="user-L5" data-line="5">…</span></code></pre>
</figure>
```

The block is a `<figure>` only when it has a header. Without a header the `<pre>` is both the block and the scroll area and carries both classes.

## Parts

| Term                | Definition                                                                                                                                                                                    | Element                                                          | Class                                                                          | Data attributes                                 | Custom properties                                                                                                                                                                                                                                          |
| ------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------- | ------------------------------------------------------------------------------ | ----------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| block               | The outermost element of one rendered code sample; every custom property is declared on it.                                                                                                   | `<figure>` with a header, else `<pre>`                           | `hl-block`                                                                     | `data-lang`: the canonical language id          | `--hl-block-background`, `--hl-block-color`, `--hl-block-margin`, `--hl-block-border-radius`, `--hl-selection-background`                                                                                                                                  |
| header              | The bar above the scroll area that holds the title, file name, language badge and toolbar.                                                                                                    | `<figcaption>`, first child of the block                         | `hl-header`                                                                    |                                                 | `--hl-header-background`, `--hl-header-color`, `--hl-header-border-color`, `--hl-header-padding`, `--hl-header-gap`, `--hl-header-font-size`, `--hl-header-text-lines`                                                                                     |
| title               | Free text in the header that says what the sample shows.                                                                                                                                      | `<span>`                                                         | `hl-title`                                                                     |                                                 | none; it takes the header's colour                                                                                                                                                                                                                         |
| file name           | The path or name of the file the sample comes from, shown in the header.                                                                                                                      | `<span>`                                                         | `hl-file-name`                                                                 |                                                 | none; it takes the header's colour                                                                                                                                                                                                                         |
| diff stats          | The number of added lines and of removed lines in the block, shown in the header as `+3 -1`.                                                                                                  | `<span>` holding a `<span>` for each count                       | `hl-diff-stats`, with `hl-diff-stats-added` and `hl-diff-stats-removed` inside |                                                 | none; the counts take `--hl-inserted-color` and `--hl-deleted-color`                                                                                                                                                                                       |
| language badge      | The short language label in the header.                                                                                                                                                       | `<span>`                                                         | `hl-language-badge`                                                            |                                                 | `--hl-language-badge-color`                                                                                                                                                                                                                                |
| toolbar             | The slot at the end of the header that holds the copy button and any controls a page adds.                                                                                                    | `<div>`                                                          | `hl-toolbar`                                                                   |                                                 | `--hl-toolbar-gap`                                                                                                                                                                                                                                         |
| copy button         | A button that copies the code to the clipboard once a script wires it up; it is rendered `hidden` until then.                                                                                 | `<button type="button" hidden>`                                  | `hl-copy-button`                                                               | `data-copied`: set by the script after a copy   | `--hl-copy-button-background`, `--hl-copy-button-color`, `--hl-copy-button-border-color`, `--hl-copy-button-padding`, `--hl-copy-button-border-radius`, `--hl-copy-button-max-width`, `--hl-copy-button-hover-background`, `--hl-copy-button-copied-color` |
| scroll area         | The element that scrolls sideways when a line is wider than the block.                                                                                                                        | `<pre>`                                                          | `hl-scroll`                                                                    |                                                 | `--hl-scroll-tab-size`                                                                                                                                                                                                                                     |
| wrap mode           | A state of the scroll area in which long lines wrap instead of scrolling, with a hanging indent.                                                                                              | the scroll area                                                  | `hl-wrap`                                                                      |                                                 | `--hl-hanging-indent`                                                                                                                                                                                                                                      |
| hanging indent      | How much deeper than the line's own indent the second and later rows of a wrapped line start.                                                                                                 | none; padding and `text-indent` on each line                     |                                                                                |                                                 | `--hl-hanging-indent`                                                                                                                                                                                                                                      |
| line indent         | The width of a line's leading whitespace, which the renderer measures in wrap mode so wrapped rows hang from it.                                                                              | `style` on the line, in wrap mode, when the line is indented     |                                                                                |                                                 | `--hl-line-indent`                                                                                                                                                                                                                                         |
| code                | The element that contains the tokens, and in line mode the lines; its text content is exactly the source.                                                                                     | `<code>`                                                         | `hl-code`                                                                      |                                                 | `--hl-code-padding-block`, `--hl-code-padding-inline`                                                                                                                                                                                                      |
| line                | One source line in line mode, separated from the next by a real newline.                                                                                                                      | `<span>`                                                         | `hl-line`                                                                      | `data-line`: the line number, with line numbers | `--hl-line-indent`, in wrap mode                                                                                                                                                                                                                           |
| line anchor         | The `id` of a line, the anchor prefix followed by the line number, so `#user-L12` links to line 12.                                                                                           | `id` on the line                                                 |                                                                                |                                                 |                                                                                                                                                                                                                                                            |
| gutter              | The column at the start of every line that holds the line numbers; it is not an element of its own.                                                                                           | none                                                             |                                                                                |                                                 | `--hl-gutter-width`, `--hl-gutter-gap`                                                                                                                                                                                                                     |
| line number         | The number of a line, drawn in the gutter from `data-line` so it is never part of copied text.                                                                                                | `::before` of the line                                           |                                                                                | reads `data-line`                               | `--hl-line-number-color`                                                                                                                                                                                                                                   |
| highlighted line    | A line the author marked for attention; it gets a background tint.                                                                                                                            | the line                                                         | `hl-highlighted`                                                               |                                                 | `--hl-highlighted-background`                                                                                                                                                                                                                              |
| added line          | A line a diff adds; it gets a green background tint.                                                                                                                                          | the line                                                         | `hl-added`                                                                     |                                                 | `--hl-added-background`                                                                                                                                                                                                                                    |
| removed line        | A line a diff removes; it gets a red background tint.                                                                                                                                         | the line                                                         | `hl-removed`                                                                   |                                                 | `--hl-removed-background`                                                                                                                                                                                                                                  |
| file header line    | A line of a diff that introduces a file: `diff --git …`, the extended header lines after it (`index`, mode, rename, `Binary files`) and the `---` and `+++` lines.                            | the line                                                         | `hl-file-header`                                                               |                                                 | `--hl-file-header-background`                                                                                                                                                                                                                              |
| hunk header line    | A line of a diff that opens a hunk, `@@ -12,9 +12,10 @@ section`.                                                                                                                             | the line                                                         | `hl-hunk-header`                                                               |                                                 | `--hl-hunk-header-background`                                                                                                                                                                                                                              |
| inline change       | The part of an added or removed line that differs from the line it pairs with; it gets a stronger tint than its line.                                                                         | `<span>` around the tokens it covers, inside the line            | `hl-inline-change`                                                             |                                                 | `--hl-added-change-background`, `--hl-removed-change-background`                                                                                                                                                                                           |
| focused line        | A line the author wants read; once any line is focused, every other line is dimmed.                                                                                                           | the line                                                         | `hl-focused`                                                                   |                                                 | none; it is a hook with no style of its own                                                                                                                                                                                                                |
| dimmed line         | A line that is not focused while some other line is; it is drawn faded.                                                                                                                       | the line                                                         | `hl-dimmed`                                                                    |                                                 | `--hl-dimmed-opacity`                                                                                                                                                                                                                                      |
| targeted line       | The line whose line anchor is the URL fragment; it gets a background tint.                                                                                                                    | the line, matched by `:target`                                   |                                                                                |                                                 | `--hl-targeted-background`                                                                                                                                                                                                                                 |
| collapsible range   | A run of consecutive lines folded behind a collapsible summary, closed until the reader opens it.                                                                                             | `<details>`                                                      | `hl-collapsible`                                                               |                                                 |                                                                                                                                                                                                                                                            |
| collapsible summary | The clickable row that stands for a collapsible range and shows how many lines it holds.                                                                                                      | `<summary>`, first child of the collapsible range                | `hl-collapsible-summary`                                                       | `data-line-count`: lines in the range           | `--hl-collapsible-summary-background`, `--hl-collapsible-summary-color`, `--hl-collapsible-summary-label`, `--hl-collapsible-summary-label-one`                                                                                                            |
| bracket pair        | An opening `(`, `[` or `{` and the closer that matches it, both given the class of their nesting depth.                                                                                       | `<span>` around the bracket                                      | `hl-bracket-1` to `hl-bracket-6`                                               |                                                 | `--hl-bracket-1-color` to `--hl-bracket-6-color`                                                                                                                                                                                                           |
| unmatched bracket   | A closing bracket with no opener of its kind open.                                                                                                                                            | `<span>` around the bracket                                      | `hl-bracket-unmatched`                                                         |                                                 | `--hl-bracket-unmatched-color`, `--hl-bracket-unmatched-decoration`                                                                                                                                                                                        |
| indent              | The leading whitespace of a line, with indent guides on; the stylesheet draws a guide at every indent unit inside it.                                                                         | `<span>`, first in the line                                      | `hl-indent`                                                                    |                                                 | `--hl-indent-unit`, `--hl-indent-guide-color`, `--hl-indent-guide-width`                                                                                                                                                                                   |
| indent unit         | How many columns one indent level is wide, detected from the code by `block()`.                                                                                                               | `style` on the block, with indent guides                         |                                                                                |                                                 | `--hl-indent-unit`                                                                                                                                                                                                                                         |
| token               | One run of source text of a single token kind.                                                                                                                                                | `<span>`; plain text and kinds the theme draws as plain are bare | `hl-` + the kind, e.g. `hl-keyword`                                            |                                                 | `--hl-` + the kind + `-color`, e.g. `--hl-keyword-color`                                                                                                                                                                                                   |
| inline code         | A code sample inside a line of prose, from `Highlighter::inline()` or inline Markdown code that ends in a `{:language}` marker; it is not a block, so it has no header, lines or scroll area. | `<code>`                                                         | `hl-inline`                                                                    | `data-lang`: the canonical language id          | `--hl-inline-padding`, `--hl-inline-border-radius`; `--hl-block-background`, `--hl-block-color` and every token colour are declared on it as on the block                                                                                                  |
| dark class          | The class that switches a dual theme built with `DarkMode::CssClass` to its dark palette, on the block, the inline code or any ancestor.                                                      | any element                                                      | `hl-dark`                                                                      |                                                 | redefines `--hl-block-background`, `--hl-block-color`, every token colour and every bracket colour                                                                                                                                                         |

A line can be in several states at once: a line can be highlighted, added and dimmed. Added and removed are line states; `hl-inserted` and `hl-deleted` are token kinds that colour the text of a diff, which is why the line states use different words. In the same way the file header line and hunk header line are line states, and `hl-diff-header`, `hl-diff-path` and `hl-diff-range` are the token kinds of the text in them.

Inline code is not a block: it carries `hl-inline` instead of `hl-block` and `hl-code`, so it takes none of the block's margin, padding or full width.

Two modes decide which parts exist:

- **Flat mode**, the default: the code holds tokens directly. There are no lines, so line states, line numbers, line anchors, collapsible ranges and wrap mode do not exist.
- **Line mode**: any `RenderOptions` turns it on, and `block()` uses it for a `diff` or `diff-<lang>` block without options too. Every source line becomes a line element, and the options add the rest.

## Token kinds

Every token carries one kind. Its class is `hl-` and the kind, and its colour is the custom property `--hl-` and the kind and `-color`.

| Kind                  | Marks                                                                                                                    |
| --------------------- | ------------------------------------------------------------------------------------------------------------------------ |
| `keyword`             | reserved words: `if`, `return`, `class`                                                                                  |
| `type`                | type names: `int`, `String`, a declared class                                                                            |
| `function`            | a function or method where it is called: `add(1, 2)`, `items.map(…)`, and built-in functions                             |
| `function-definition` | the name a function or method is given where it is defined: `add` in `function add(`, `def add`, `fn add`, `func add`    |
| `parameter`           | a name a definition's parameter list introduces, not its type or default: `a` in `fn add(a: i32 = 1)`                    |
| `variable`            | variables: `$total`, `@items`; named and keyword arguments in a call                                                     |
| `string`              | string literals                                                                                                          |
| `string-escape`       | escape sequences inside strings: `\n`                                                                                    |
| `number`              | numbers                                                                                                                  |
| `comment`             | comments                                                                                                                 |
| `doc-comment`         | documentation comments: `/** … */`, `///`                                                                                |
| `doc-tag`             | a tag in a doc comment: `@param`, `{@link`, `\brief`, `<summary>`; the type and name after it are `type` and `parameter` |
| `comment-marker`      | a task marker in a comment: `TODO`, `FIXME(alice):`, `HACK`, `XXX`, `NOTE`, `BUG`                                        |
| `operator`            | operators                                                                                                                |
| `punctuation`         | brackets, commas, semicolons                                                                                             |
| `tag`                 | markup tag names, CSS selectors                                                                                          |
| `attr-name`           | markup attribute names                                                                                                   |
| `attr-value`          | markup attribute values                                                                                                  |
| `property`            | members, fields and keys: `point.x`, `{ x: 0 }`                                                                          |
| `constant`            | constants: `true`, `null`, `MAX_SIZE`                                                                                    |
| `annotation`          | decorators, attributes, labels: `@Override`, `#[derive]`                                                                 |
| `inserted`            | added lines of a diff                                                                                                    |
| `deleted`             | removed lines of a diff                                                                                                  |
| `diff-header`         | a diff's file header text other than the path                                                                            |
| `diff-path`           | the path in a diff's file header                                                                                         |
| `diff-range`          | the line ranges of a hunk header                                                                                         |

A definition and a call are separate kinds so a theme can tell them apart, and a parameter and a variable too. The built-in themes follow one rule for both: a definition is its call colour in bold, and a parameter is its variable colour in italic, so a parameter also stands apart from the type next to it. A theme that gives no style to `function-definition` uses its `function` style, and one with no `parameter` style uses its `variable` style. Which languages mark definitions and parameters, and how far, is listed in [Adding a language](adding-a-language.md#definitions-and-parameters).

Inside comments, the GitHub themes colour a doc tag the colour of their keywords, as GitHub does, and `classic` sets it in grey, as Visual Studio does; all three keep it italic like the comment around it. A marker keeps the comment's colour and is set in bold. A theme that gives no style to `doc-tag` uses its `doc-comment` style, and one with no `comment-marker` style its `comment` style. Which languages mark which tags is listed in [Adding a language](adding-a-language.md#comments-markers-and-doc-tags).

### The built-in themes

`github-dark` and `github-light` take their colours from GitHub's Primer `prettylights` palette (`@primer/primitives` 10) and share one mapping from kind to colour; where GitHub's web view would give two kinds this library tells apart the same colour, they follow GitHub's VS Code theme. `classic` is this library's own light theme, on parchment. `auto` is `github-light` with `github-dark` for a dark colour scheme.

| Kind                  | github-dark            | github-light           | classic                |
| --------------------- | ---------------------- | ---------------------- | ---------------------- |
| `plain`               | `#f0f6fc` on `#0d1117` | `#1f2328` on `#ffffff` | `#000000` on `#fffdf7` |
| `keyword`             | `#ff7b72`              | `#cf222e`              | `#0000ff`              |
| `type`                | `#ffa657`              | `#953800`              | `#1e6f86`              |
| `function`            | `#d2a8ff`              | `#6639ba`              | `#795e26`              |
| `function-definition` | `#d2a8ff` bold         | `#6639ba` bold         | `#795e26` bold         |
| `parameter`           | `#79c0ff` italic       | `#0550ae` italic       | `#001080` italic       |
| `variable`            | `#79c0ff`              | `#0550ae`              | `#001080`              |
| `string`              | `#a5d6ff`              | `#0a3069`              | `#a31515`              |
| `string-escape`       | `#7ee787`              | `#116329`              | `#0000ff`              |
| `number`              | `#79c0ff`              | `#0550ae`              | `#6f008a`              |
| `comment`             | `#9198a1` italic       | `#59636e` italic       | `#008000` italic       |
| `doc-comment`         | `#9198a1` italic       | `#59636e` italic       | `#008000` italic       |
| `doc-tag`             | `#ff7b72` italic       | `#cf222e` italic       | `#5c5c5c` italic       |
| `comment-marker`      | `#9198a1` bold, italic | `#59636e` bold, italic | `#008000` bold, italic |
| `operator`            | `#ff7b72`              | `#cf222e`              | plain                  |
| `punctuation`         | plain                  | plain                  | plain                  |
| `tag`                 | `#7ee787`              | `#116329`              | `#800000`              |
| `attr-name`           | `#79c0ff`              | `#0550ae`              | `#0451a5`              |
| `attr-value`          | `#a5d6ff`              | `#0a3069`              | `#a31515`              |
| `property`            | `#79c0ff`              | `#0550ae`              | `#0451a5`              |
| `constant`            | `#79c0ff`              | `#0550ae`              | `#6f008a`              |
| `annotation`          | `#d2a8ff`              | `#6639ba`              | `#6f008a`              |
| `inserted`            | `#7ee787`              | `#116329`              | `#006400`              |
| `deleted`             | `#ffa198`              | `#82071e`              | `#c00000`              |
| `diff-header`         | `#9198a1`              | `#59636e`              | `#5c5c5c`              |
| `diff-path`           | `#f0f6fc` bold         | `#1f2328` bold         | `#000000` bold         |
| `diff-range`          | `#d2a8ff`              | `#6639ba`              | `#6f008a`              |

Every colour is at least 4.5:1 against its background, and stays at least 4.5:1 on a highlighted, added, removed, targeted and hunk header line; comments, doc comments, markers and diff headers may drop to 3:1 on a tinted line, as GitHub's do, and every kind stays at least 3:1 on an inline change. `tests/Theme/ThemeTest.php` checks these figures against the stylesheet's own tints, so a change to a colour or a tint that breaks one fails there.

Kinds of one colour are kinds that rarely sit side by side or that GitHub itself does not tell apart, such as a property and a constant. The richer kinds of a language reach a theme through these: a Markdown heading is a `keyword`, bold text a `type`, emphasis a `constant`, inline code a `string`; in a regular expression anchors are `keyword`, group syntax `annotation`, group names `property`, quantifiers `operator`, escapes and classes `string-escape` and backreferences `variable`; in SQL tables and aliases are `type` and columns `property`; Rust lifetimes, and labels where a grammar marks them, are `annotation`.

## Options that create each part

| `RenderOptions` argument        | Creates                                                                                       |
| ------------------------------- | --------------------------------------------------------------------------------------------- |
| `title: 'Create a user'`        | header, title                                                                                 |
| `fileName: 'app/User.php'`      | header, file name                                                                             |
| `languageBadge: true`           | header, language badge showing the canonical language id; pass a string for a different label |
| `copyButton: true`              | header, toolbar, copy button; `copyLabel` sets its text (default `Copy`)                      |
| `lineNumbers: true`             | `data-line` on every line, which draws the gutter                                             |
| `firstLine: 10`                 | numbers lines from 10, for line numbers, line anchors and every line list                     |
| `lineAnchors: 'user-L'`         | a line anchor on every line; give each block on a page its own prefix, or ids repeat          |
| `highlight: [3]`                | highlighted lines                                                                             |
| `add: [5]`, `remove: [6]`       | added lines, removed lines                                                                    |
| `focus: [3, 4]`                 | focused lines, and dimmed lines for every other line                                          |
| `collapse: ['10-40', [60, 70]]` | collapsible ranges; ranges must not overlap                                                   |
| `wrap: true`                    | wrap mode on the scroll area, and a line indent on every indented line                        |
| `bracketPairs: true`            | bracket pairs and unmatched brackets                                                          |
| `bracketLevels: 4`              | how many depth classes bracket pairs cycle through, 1 to 6 (default 3)                        |
| `indentGuides: true`            | an indent on every indented line, and the indent unit on the block                            |
| `tabSize: 4`                    | `--hl-scroll-tab-size` on the block, 1 to 16; without it the stylesheet's 8 applies           |
| `diffStats: true`               | header, diff stats                                                                            |

Bracket pairs and indent guides are off by default; with both off the markup is exactly what it is without them.

Line lists take whole numbers or numeric strings, counted from `firstLine`. A collapsible range is `[from, to]` or `'from-to'`, both ends included. A range that runs past the last line ends at the last line; a range that starts after it is not rendered.

Header text that is empty or only whitespace counts as not set: a `title: ''` draws no header, and a blank `copyLabel` falls back to `Copy`. A long title, file name or badge wraps inside the header and stops after `--hl-header-text-lines` lines. Bidirectional override and isolate characters (U+202A to U+202E, U+2066 to U+2069) are removed from header text, so a title cannot reorder the text around it; code keeps them, since they are part of the source. A NUL byte, in code or header, is written as U+FFFD. A header that would hold nothing but the copy button is not drawn until a script shows the button.

## Custom properties

The theme stylesheet declares every custom property on `:where(.hl-block,.hl-inline)`, which has zero specificity. A page restyles a block by setting a property on `.hl-block` or any more specific selector, in any order, without overriding a rule:

```css
.hl-block {
  --hl-highlighted-background: rgb(250 200 0 / 0.2);
  --hl-code-padding-inline: 1.5em;
  --hl-keyword-color: #c678dd;
}
```

Chrome colours are mixed from `--hl-block-background` and `--hl-block-color`, so they follow the dark palette of a dual theme and any change to those two.

| Property                                        | Default                                                                        | Styles                                                                                                    |
| ----------------------------------------------- | ------------------------------------------------------------------------------ | --------------------------------------------------------------------------------------------------------- |
| `--hl-block-background`                         | the theme background                                                           | block background                                                                                          |
| `--hl-block-color`                              | the theme's plain text colour                                                  | block text colour                                                                                         |
| `--hl-block-margin`                             | `1em 0`                                                                        | space around the block                                                                                    |
| `--hl-block-border-radius`                      | `0`                                                                            | block corners; the header follows the top two, and a site's `pre` radius does not reach a block           |
| `--hl-header-background`                        | `--hl-block-color` mixed 6% into `--hl-block-background`                       | header background                                                                                         |
| `--hl-header-color`                             | `--hl-block-color` mixed 85% into `--hl-block-background`                      | header text                                                                                               |
| `--hl-header-border-color`                      | `--hl-block-color` mixed 15% into `--hl-block-background`                      | the 1px rule between header and scroll area                                                               |
| `--hl-header-padding`                           | `.5em 1em`                                                                     | header padding                                                                                            |
| `--hl-header-gap`                               | `.75em`                                                                        | space between header items                                                                                |
| `--hl-header-font-size`                         | `.875em`                                                                       | header text size                                                                                          |
| `--hl-header-text-lines`                        | `3`                                                                            | lines the title, file name and language badge may take before they end in an ellipsis                     |
| `--hl-language-badge-color`                     | `--hl-block-color` mixed 70% into `--hl-block-background`                      | language badge text                                                                                       |
| `--hl-toolbar-gap`                              | `.5em`                                                                         | space between toolbar items                                                                               |
| `--hl-copy-button-background`                   | `transparent`                                                                  | copy button background                                                                                    |
| `--hl-copy-button-color`                        | `currentColor`                                                                 | copy button text                                                                                          |
| `--hl-copy-button-border-color`                 | `--hl-block-color` mixed 30% into `--hl-block-background`                      | copy button border, all four sides                                                                        |
| `--hl-copy-button-padding`                      | `.125em .625em`                                                                | copy button padding                                                                                       |
| `--hl-copy-button-border-radius`                | `.375em`                                                                       | copy button corners                                                                                       |
| `--hl-copy-button-max-width`                    | `16em`                                                                         | the widest the copy button gets; a longer label ends in an ellipsis on one line                           |
| `--hl-copy-button-hover-background`             | `--hl-block-color` mixed 10% into `--hl-block-background`                      | copy button background under the pointer                                                                  |
| `--hl-copy-button-copied-color`                 | `--hl-inserted-color`, else `currentColor`                                     | copy button text and outline while `data-copied` is set                                                   |
| `--hl-code-padding-block`                       | `.75em`                                                                        | space above and below the code                                                                            |
| `--hl-code-padding-inline`                      | `1em`                                                                          | space left and right of the code; tinted lines bleed into it                                              |
| `--hl-inline-padding`                           | `.125em .375em`                                                                | space around inline code                                                                                  |
| `--hl-inline-border-radius`                     | `.25em`                                                                        | corner radius of inline code                                                                              |
| `--hl-gutter-width`                             | `3ch`; `block()` sets it on the block when line numbers need more digits       | minimum width of the gutter                                                                               |
| `--hl-gutter-gap`                               | `1em`                                                                          | space between the gutter and the code                                                                     |
| `--hl-line-number-color`                        | `--hl-block-color` mixed 60% into `--hl-block-background`                      | line numbers                                                                                              |
| `--hl-highlighted-background`                   | `rgba(127,127,127,.14)`                                                        | highlighted lines                                                                                         |
| `--hl-added-background`                         | `rgba(46,160,67,.15)`                                                          | added lines                                                                                               |
| `--hl-removed-background`                       | `rgba(248,81,73,.13)`                                                          | removed lines                                                                                             |
| `--hl-added-change-background`                  | `rgba(46,160,67,.35)`                                                          | inline changes in added lines                                                                             |
| `--hl-removed-change-background`                | `rgba(248,81,73,.3)`                                                           | inline changes in removed lines                                                                           |
| `--hl-file-header-background`                   | `--hl-block-color` at 8%                                                       | file header lines                                                                                         |
| `--hl-hunk-header-background`                   | `rgba(56,139,253,.12)`                                                         | hunk header lines                                                                                         |
| `--hl-targeted-background`                      | `rgba(212,167,44,.2)`                                                          | the targeted line                                                                                         |
| `--hl-dimmed-opacity`                           | `.45`                                                                          | dimmed lines                                                                                              |
| `--hl-collapsible-summary-background`           | `--hl-block-color` at 8%                                                       | collapsible summary                                                                                       |
| `--hl-collapsible-summary-color`                | `--hl-block-color` mixed 70% into `--hl-block-background`                      | collapsible summary text                                                                                  |
| `--hl-collapsible-summary-label`                | `" lines"`                                                                     | the words after the count, as a CSS string                                                                |
| `--hl-collapsible-summary-label-one`            | `" line"`                                                                      | the words after a count of 1                                                                              |
| `--hl-hanging-indent`                           | `2ch`                                                                          | hanging indent in wrap mode                                                                               |
| `--hl-line-indent`                              | `0ch` on the block; set per line by the renderer in wrap mode                  | where wrapped rows of that line start, before the hanging indent; not meant to be set by a page           |
| `--hl-scroll-tab-size`                          | `8`, the browser default                                                       | `tab-size` of the scroll area, and the tab width in `--hl-line-indent`                                    |
| `--hl-<kind>-color`                             | the theme's colour for that kind                                               | tokens of that kind                                                                                       |
| `--hl-bracket-1-color` … `--hl-bracket-6-color` | the theme's bracket colours; a theme with fewer than six repeats them in order | bracket pairs at that depth, outermost first                                                              |
| `--hl-bracket-unmatched-color`                  | the theme's unmatched bracket colour                                           | unmatched brackets                                                                                        |
| `--hl-bracket-unmatched-decoration`             | `underline wavy`                                                               | the `text-decoration` of unmatched brackets, so they differ by more than colour                           |
| `--hl-indent-unit`                              | `4`; `block()` sets the detected unit on the block                             | the distance between indent guides, in columns (a number, not a length)                                   |
| `--hl-indent-guide-color`                       | `--hl-block-color` mixed 15% into `--hl-block-background`                      | indent guides                                                                                             |
| `--hl-indent-guide-width`                       | `1px`                                                                          | indent guide thickness                                                                                    |
| `--hl-selection-background`                     | `rgba(56,139,253,.3)`                                                          | selected text in a block or inline code, so a token colour never meets a selection colour too close to it |

A site's own styles for `pre`, `code`, `figure`, `figcaption` and `button`, including typography plugins such as Tailwind's `.prose :where(pre)`, do not reach into a block: the block, its scroll area, its code, its header and its copy button set their own margin, padding, border, background and colour, and inline code its border and background, with selectors of an element and a class, or of two classes (`:is(pre,figure).hl-block`, `code.hl-code`, `.hl-block>.hl-header`), which outrank `pre`, `pre code` and `.prose :where(pre)` whatever order the stylesheets come in. Generated `::before` and `::after` content on code, the backticks typography styles add, is removed. A page restyles these parts through the custom properties above; a rule of its own on one of them needs that specificity too.

Tinted lines are coloured with a background across the full width of the code. No part uses a coloured side border as an accent; a page that wants a stronger mark can add an `outline` to the line state class.

## Bracket pairs

With `bracketPairs: true`, every `(`, `[` and `{` that the grammar emits as punctuation gets the class of its nesting depth, and the bracket that closes it gets the same class. The depth counts all three kinds together, as editors do, and the classes cycle: with the default three levels, depth 4 is `hl-bracket-1` again. Brackets inside strings, comments and regexes are other token kinds, so they are never counted.

```html
<span class="hl-line"
  ><span class="hl-function">f</span><span class="hl-bracket-1">(</span>a<span class="hl-bracket-2">[</span
  >0<span class="hl-bracket-2">]</span><span class="hl-bracket-1">)</span
  ><span class="hl-bracket-unmatched">)</span></span
>
```

- A closer with no opener of its kind open is an unmatched bracket and leaves the depth alone.
- A closer whose opener is further out, as `}` in `{ ( }`, closes that opener and every opener left open inside it.
- Where the theme styles punctuation, a bracket keeps the punctuation class too (`hl-punctuation hl-bracket-1`); the bracket rules come later in the stylesheet, so their colour wins.

Each built-in theme brings six bracket colours and an unmatched colour, each at least 4.5:1 against its background. The first three, the default levels, are far apart in hue and use hues no token of that theme uses (yellow, pink and teal in the GitHub themes; magenta, orange and olive in `classic`), so a bracket never looks like the code next to it. A custom `Theme` takes `bracketColors` (one to six) and `unmatchedBracketColor`; one without them gets the GitHub themes' bracket colours and a red unmatched colour, for a light or a dark background.

## Indent guides

With `indentGuides: true`, the leading spaces and tabs of every line are wrapped in one indent element, also inside a multi-line comment or string, whose token span is split around it. The stylesheet draws a 1px guide at the start of every indent unit inside it, as a repeating background, so the markup does not depend on the unit:

```html
<pre
  class="hl-block hl-scroll"
  data-lang="php"
  style="--hl-indent-unit:4"
><code class="hl-code">…</code></pre>
```

`block()` detects the unit from the code, as editors do: the most frequent step by which a line is indented deeper than the line before, from 1 to 8 columns, ignoring blank lines and the `*` lines of block comments. When most indented lines start with a tab, the unit is `var(--hl-scroll-tab-size)`, so the guides follow `tabSize`. Code with no indented line gets 4. A page that renders with `SpanRenderer` directly gets the same value from `IndentGuides::unit($code)` and sets `--hl-indent-unit` itself.

The indent element holds only the whitespace it wraps, so the text content of the code stays the source.

## Diffs

A diff marks its own lines: in line mode a line takes a state from the token kind of its first run, and `block()` renders a diff in line mode even without options, so `block($diff, 'diff')` needs no `add` or `remove` lists. An `inserted` run makes an added line, `deleted` a removed line, `diff-header` a file header line and `diff-range` a hunk header line. Lines the options add or remove keep those states too; a line in both is listed once.

```html
<span class="hl-line hl-file-header"
  ><span class="hl-diff-header">--- </span
  ><span class="hl-diff-path">a/src/Oven.php</span></span
>
<span class="hl-line hl-file-header"
  ><span class="hl-diff-header">+++ </span
  ><span class="hl-diff-path">b/src/Oven.php</span></span
>
<span class="hl-line hl-hunk-header"
  ><span class="hl-diff-range">@@ -12,9 +12,10 @@</span>
  <span class="hl-keyword">final</span> <span class="hl-keyword">class</span>
  <span class="hl-type">Oven</span></span
>
<span class="hl-line hl-removed"
  ><span class="hl-deleted">-</span> <span class="hl-variable">$this</span
  ><span class="hl-operator">-&gt;</span
  ><span class="hl-function">heat</span>(<span class="hl-inline-change"
    ><span class="hl-number">220</span></span
  >);</span
>
<span class="hl-line hl-added"
  ><span class="hl-inserted">+</span> <span class="hl-variable">$this</span
  ><span class="hl-operator">-&gt;</span
  ><span class="hl-function">heat</span>(<span class="hl-inline-change"
    ><span class="hl-variable">$loaf</span><span class="hl-operator">-&gt;</span
    ><span class="hl-function">temperature</span>()</span
  >);</span
>
```

In line mode the diff lexer also does two things the token colours alone cannot, also for a change shown without any file or hunk header (bare `+`, `-` and context lines), which it reads as one hunk:

- **Inline changes.** When a run of removed lines is followed by a run of added lines, the first removed line pairs with the first added one, the second with the second, and so on. Within each pair the words that differ are wrapped in an inline change. Words are compared, not characters, and changed words that only whitespace separates form one change. A pair that shares less than a quarter of its non-blank text is a rewrite and gets none, and so does a line over 1,000 bytes. The work per pair is bounded, so a diff of any size renders in linear time.
- **The file's own language.** When the language of a file is known, its lines are highlighted in that language and the `+` or `-` marker alone carries the inserted or deleted colour; the line state shows the rest. The language comes from the path of the file's `---` and `+++` lines (the new path wins, unless it is `/dev/null`), or is fixed for the whole diff by a language id such as `diff-php`; PHP without a `<?php` is read as code. The old and the new side of each hunk are each read as a whole, so a comment or string that spans lines is highlighted as one. The section text after a hunk header is highlighted in the language too. A file whose language is unknown keeps the plain diff colours.

In flat mode, from `highlight()` or a `SpanRenderer` without options, there are no lines to carry a state, so a diff is rendered plain: whole changed lines in the inserted and deleted colours, with no inline changes and no file language. The ANSI, JSON and font renderers get the same plain diff. The diff token kinds exist in every mode.

With `diffStats: true` the header shows how many lines of the block are added and removed, counted from the line states, so lines marked through `add` and `remove` count as well. A block with neither shows no diff stats.

## The copy button

`block()` renders the copy button `hidden` and ships no JavaScript, so a page without a script never shows a button that does nothing. The hook is the `hl-copy-button` class; the text to copy is the text content of the block's code, which is exactly the source (line numbers and the collapsible summary label are generated by CSS and are not part of it, and lines inside a closed collapsible range are). This snippet, once per page, wires every copy button, including those of blocks added later by Livewire, htmx, Turbo or any other script:

```html
<script>
  if (navigator.clipboard && !window.hlCopyButtons) {
    window.hlCopyButtons = true;
    document.addEventListener("click", async (event) => {
      const button = event.target.closest(".hl-copy-button");
      if (!button) return;
      await navigator.clipboard.writeText(
        button.closest(".hl-block").querySelector(".hl-code").textContent,
      );
      button.dataset.copied = "";
      setTimeout(() => delete button.dataset.copied, 1500);
    });
    const show = () => {
      for (const button of document.querySelectorAll(".hl-copy-button[hidden]"))
        button.hidden = false;
    };
    show();
    new MutationObserver(show).observe(document.documentElement, {
      childList: true,
      subtree: true,
    });
  }
</script>
```

The click is caught on the document, so it works for buttons that did not exist when the script ran, and the observer un-hides them as they arrive. While `data-copied` is set, the stylesheet draws the button's text and outline in `--hl-copy-button-copied-color`, the inserted colour; restyle that state through the property or with `.hl-copy-button[data-copied]`. A label longer than `--hl-copy-button-max-width` stays on one line and ends in an ellipsis.

The button is un-hidden by the script rather than shown by a stylesheet rule keyed to a class the script sets, because Tailwind's preflight hides `[hidden]` with `!important` inside a cascade layer, which no rule of the theme stylesheet can override.

## Known limits

- A collapsible range puts `<details>` inside `<pre>` and `<code>`, which the HTML content model does not allow. Every browser parses and renders it as intended, and the text content stays exact, but an HTML validator reports it.
- A link to a line anchor inside a closed collapsible range opens the range in browsers that implement the HTML auto-expand rule for `<details>` (Chromium 97+); elsewhere the line stays hidden until the reader opens the range.
- In wrap mode a line indented with tabs only gets a line indent of one tab more than its tabs, less the hanging indent, so its tab stops stay in place and its wrapped rows hang exactly one tab deeper. A line indented with a mix of tabs and spaces adds them up, which can be off by part of a tab, and a tab after the first non-blank character can land on another stop than it would without wrap mode.
- With line numbers and without wrap mode, a leading tab can land on a stop short of where it would without line numbers: the line number takes room at the start of the line, and tab stops are measured from the edge of the code. Space indentation is not affected.
- Indent guides stop at a line with no leading whitespace, so an empty line inside an indented block leaves a gap in its guides, and they do not continue down the wrapped rows of a long line in wrap mode.
- An indent that mixes tabs and spaces, or a space unit that does not divide the tab size, can put a guide off a tab stop: the guides are spaced by columns from the start of the line.
- An opening bracket that is never closed keeps its depth class: the renderer streams, so it cannot know at the opener that no closer follows.
- Bracket pairs follow the token stream, so a grammar that emits a bracket as another kind than punctuation (an operator, or plain text such as a CSS attribute selector) leaves it out of the count.
- A hunk is highlighted without the rest of its file, so a hunk that starts inside a comment or string is read as code until the comment or string ends. Context lines take their tokens from the new side.
- Inline changes pair lines by position within a run of removed and added lines; a removed line that moved further than its partner is compared with the wrong line, and then usually shares too little to get any.
- A combined diff (`@@@`, from a merge) and a hunk header without line counts get the plain diff colours and no inline changes, also in line mode.
- A site's `font-size`, `line-height` and `box-shadow` for `pre` still apply to a block without a header, which is a `<pre>`, and its `font-size` to the scroll area of a block with one. Corners come from `--hl-block-border-radius` alone.
- In a language-aware diff the marker is the first character of every line, so indent guides and the wrap-mode line indent see no leading whitespace on added and removed lines.
- Diff stats count the whole block; a diff of several files gets one total, not one per file.
- The language badge shows the canonical language id (`js`, not `JavaScript`). Pass a string to `languageBadge` for another label.
- The ANSI, JSON and font renderers take no `RenderOptions`, so they have no bracket pairs or indent guides either: they render tokens only, and `block()` always renders HTML through the span renderer, so no header, line state or collapsible range reaches them.

## Renamed from earlier versions

| Before                               | Now                                                      | Why                                                                                        |
| ------------------------------------ | -------------------------------------------------------- | ------------------------------------------------------------------------------------------ |
| `<pre class="hl-code"><code>`        | `<pre class="hl-block hl-scroll"><code class="hl-code">` | `hl-code` named the `<pre>`, which is the block and the scroll area, not the code          |
| `hl-highlight`                       | `hl-highlighted`                                         | line states are named for the state, not the action                                        |
| `hl-add`                             | `hl-added`                                               | same; and `hl-inserted` is already a token kind                                            |
| `hl-del`                             | `hl-removed`                                             | the option is `remove`, so the class now says the same thing; `hl-deleted` is a token kind |
| `hl-focus`                           | `hl-focused`                                             | line states are named for the state                                                        |
| `hl-dim`                             | `hl-dimmed`                                              | line states are named for the state                                                        |
| `--hl-gutter`                        | `--hl-gutter-width`                                      | custom properties are named part, then CSS property                                        |
| token colours written into each rule | `--hl-<kind>-color`                                      | every colour is a custom property                                                          |
