# Diffs

The `diff` language (alias `patch`, extensions `.diff` and `.patch`) reads unified and git diffs. In a code block it does more than colour lines: each line gets a line state, the words that changed inside a pair of lines are marked, and the code is highlighted in the language of the file it belongs to. The markup and the custom properties are named in [Block anatomy](block-anatomy.md#diffs); this page is about using it.

```php
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\RenderOptions;

$highlighter = new Highlighter();

echo $highlighter->block($diff, 'diff', new RenderOptions(diffStats: true));
echo $highlighter->block($hunk, 'diff-php');   // read every line as PHP
```

## Line mode and flat mode

The extra work needs line mode. `block()` renders a `diff` or `diff-<lang>` block in line mode with or without `RenderOptions`, so a bare fence in Markdown gets the same detail as one with a title:

- **Line states.** A line takes its state from the token kind of its first run, so a diff needs no `add` or `remove` lists: an added line (`hl-added`), a removed line (`hl-removed`), a file header line (`hl-file-header`) and a hunk header line (`hl-hunk-header`). Lines listed in `add` and `remove` keep those states too.
- **Inline changes.** When a run of removed lines is followed by a run of added lines, they pair by position, and the words that differ in each pair are wrapped in `hl-inline-change`. Words are compared, not characters, and changed words separated only by whitespace form one change. A pair that shares less than a quarter of its non-blank text gets none, nor does a line over 1,000 bytes; the work per pair is bounded, so a diff of any size renders in linear time.
- **The file's own language.** When the language of a file is known, its lines are highlighted in that language and only the `+` or `-` marker carries the inserted or deleted colour. The old side (context and removed lines) and the new side of each hunk are each read as a whole, so a comment or string that spans lines is highlighted as one. The section text after a hunk header is highlighted in the language too.
- **Diff stats.** `diffStats: true` puts `+N -M` in the block header, counted from the line states.

In flat mode (`highlight()` with the default renderer), and with the ANSI, JSON, font, SVG and PNG renderers, a diff renders plain: each changed line is one `inserted` or `deleted` run, with no inline changes and no file language. A renderer that cannot show a line state would otherwise lose the difference between an added and a removed line.

## A change without headers

Documentation often shows a change as bare `+`, `-` and context lines, with no `---`, `+++` or `@@` line. In line mode such a diff is read as one hunk that runs to the end of the input, so it gets inline changes and, with `diff-<lang>`, the file's language, as a diff with headers does. It counts as headerless when no line starts with `@@` or `diff `, and its first line is not a `---` or `+++` file header line (a snippet whose first line removes `-- a SQL comment` is therefore read as a file header).

PHP needs no `<?php` in a `diff-php` snippet or hunk: code without an open tag is read as PHP code, as `block($code, 'php')` reads it.

## Which language

The language of each file comes from the paths of its `---` and `+++` lines, through `LanguageRegistry::detect()`. The new path wins unless it is `/dev/null` or its language is unknown; quoted paths work, and a `diff ` line starts the next file afresh. A file whose language is unknown keeps the plain diff colours, still with inline changes.

`diff-<lang>` fixes the language for the whole diff and wins over the paths. It is derived, not registered: `has('diff-php')` is true, `idOf('diff-javascript')` is `'diff-js'`, and `ids()` does not list it. A hand-built lexer does the same: `new DiffLexer($registry, 'php')`.

## Token kinds

| Kind          | Class            | Text                                                                                              |
| ------------- | ---------------- | ------------------------------------------------------------------------------------------------- |
| `inserted`    | `hl-inserted`    | An added line in a plain diff; the `+` marker in a language-aware one                             |
| `deleted`     | `hl-deleted`     | A removed line in a plain diff; the `-` marker in a language-aware one                            |
| `diff-header` | `hl-diff-header` | The `diff …` line, the extended header lines after it, the `---` and `+++` markers and timestamps |
| `diff-path`   | `hl-diff-path`   | The path on a `---` or `+++` line                                                                 |
| `diff-range`  | `hl-diff-range`  | The `@@ -12,9 +12,10 @@` of a hunk header                                                         |
| `comment`     | `hl-comment`     | `\ No newline at end of file`                                                                     |

These kinds exist in every mode. The built-in themes colour the three header kinds as follows, each at least 4.5:1 against the background:

| Theme        | `diff-header` | `diff-path` (bold) | `diff-range` |
| ------------ | ------------- | ------------------ | ------------ |
| github-dark  | `#9198a1`     | `#f0f6fc`          | `#d2a8ff`    |
| github-light | `#59636e`     | `#1f2328`          | `#6639ba`    |
| classic      | `#5c5c5c`     | `#000000`          | `#6f008a`    |

## In your own renderer

A renderer that wants line states and inline changes implements `HelgeSverre\Highlighter\Renderer\DiffRenderer`, which extends `Renderer`:

```php
interface DiffRenderer extends Renderer
{
    public function drawsLineStates(): bool;   // lines are elements that show the state their first run gives them
    public function openInlineChange(): void;  // the runs from here to closeInlineChange() changed
    public function closeInlineChange(): void;
}
```

The lexer does the language and inline-change work only when `drawsLineStates()` returns true; `SpanRenderer` returns true in line mode only. Both inline-change calls come on the same line, between writes, and never nest.

## Known limits

See [Block anatomy, Known limits](block-anatomy.md#known-limits): a hunk is read without the rest of its file; lines pair by position; combined diffs (`@@@`) and hunk headers without line counts get the plain kinds; indent guides and the wrap-mode indent see no leading whitespace on changed lines of a language-aware diff; diff stats are one total per block. Images band only the lines listed in `RenderOptions` (see [Images](images.md#known-limits)).
