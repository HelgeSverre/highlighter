# Gallery

One image per option and feature. Every image is real output: [`docs/gallery/build.php`](gallery/build.php) renders each block with `Highlighter::block()` and the theme's own stylesheet, and headless Chrome takes the picture. The caption under each image is the code that made it. The README shows the [block anatomy](../README.md#block-anatomy) with every part numbered, and the [themes](../README.md#themes-side-by-side) side by side.

All blocks here use the default `github-dark` theme. `$highlighter` is a `new Highlighter()` and `$code` the sample in the image.

- [Lines and diffs](#lines-and-diffs): line numbers, highlighted lines, focus, added and removed lines, diffs, wrapping
- [Structure](#structure): collapsible ranges, bracket pairs, indent guides
- [Header and inline code](#header-and-inline-code)
- [What gets highlighted](#what-gets-highlighted): code inside strings, doc tags and task markers, definitions and parameters
- [Other outputs](#other-outputs): the terminal and PNG images

To build the images again after a change, run `composer gallery` (see [Regenerating](#regenerating)).

## Lines and diffs

<table>
<tr>
<td valign="top" width="50%">
<img src="images/option-line-numbers.png" width="400" alt="A PHP method whose lines are numbered 41 to 49 in a gutter on the left.">
<br><b>Line numbers</b>, counted from any line<br>
<code>new RenderOptions(lineNumbers: true, firstLine: 41)</code>
</td>
<td valign="top" width="50%">
<img src="images/option-highlight.png" width="400" alt="A TypeScript function with lines 3 to 5, the if block that throws, on a lighter band.">
<br><b>Highlighted lines</b><br>
<code>new RenderOptions(lineNumbers: true, highlight: [3, 4, 5])</code>
</td>
</tr>
<tr>
<td valign="top">
<img src="images/option-focus.png" width="400" alt="A Python function where lines 3 and 4, the member discount, are at full strength and every other line is faded.">
<br><b>Focus</b>: every other line is dimmed<br>
<code>new RenderOptions(lineNumbers: true, focus: [3, 4])</code>
</td>
<td valign="top">
<img src="images/option-add-remove.png" width="400" alt="A Docker Compose file where line 3, image php:8.4-fpm, has a red band and line 4, image php:8.5-fpm, a green band.">
<br><b>Added and removed lines</b> in any language<br>
<code>new RenderOptions(lineNumbers: true, add: [4], remove: [3])</code>
</td>
</tr>
<tr>
<td valign="top">
<img src="images/option-diff.png" width="400" alt="A PHP diff with the header src/Invoice.php +2 -2. The removed and added lines are tinted red and green, the changed values 14 and 30 and the types DateTime and DateTimeImmutable more strongly.">
<br><b>A diff</b>, highlighted as PHP<br>
<code>$highlighter->block($diff, 'diff-php', new RenderOptions(fileName: 'src/Invoice.php', diffStats: true))</code>
</td>
<td valign="top">
<img src="images/option-wrap.png" width="400" alt="PHP whose line 2, a long abort message, wraps over three rows; the second and third rows start further right than the line's own indent.">
<br><b>Wrapping</b> with a hanging indent instead of scrolling<br>
<code>new RenderOptions(lineNumbers: true, wrap: true)</code>
</td>
</tr>
</table>

A diff marks its own lines: no `add` or `remove` list is needed. `diff-php` reads the code as PHP, the changed words of each removed and added pair get a stronger tint, and `diffStats` counts the lines in the header. Without a language suffix the language comes from the `---` and `+++` paths; the [anatomy](../README.md#block-anatomy) shows a diff with file and hunk headers.

## Structure

<table>
<tr>
<td valign="top" width="50%">
<img src="images/option-collapse.png" width="400" alt="A TypeScript module whose first four lines, the imports, are folded into a row that reads 4 lines.">
<br><b>Collapsible ranges</b>, closed<br>
<code>new RenderOptions(lineNumbers: true, collapse: ['1-4'])</code>
</td>
<td valign="top" width="50%">
<img src="images/option-collapse-open.png" width="400" alt="The same module after a click on the folded row: the four import lines are shown under it.">
<br><b>Collapsible ranges</b>, opened by a click (a <code>&lt;details&gt;</code>, no script)<br>
<code>new RenderOptions(lineNumbers: true, collapse: ['1-4'])</code>
</td>
</tr>
<tr>
<td valign="top">
<img src="images/option-bracket-pairs.png" width="400" alt="JavaScript with nested brackets. Each pair has the colour of its depth: yellow outermost, then pink, then teal, then yellow again.">
<br><b>Bracket pairs</b>, coloured by depth (three levels by default)<br>
<code>new RenderOptions(bracketPairs: true)</code>
</td>
<td valign="top">
<img src="images/option-indent-guides.png" width="400" alt="A Python decorator class nested five levels deep, with a thin vertical guide at every indent level.">
<br><b>Indent guides</b>; the indent unit is detected from the code<br>
<code>new RenderOptions(indentGuides: true)</code>
</td>
</tr>
</table>

## Header and inline code

<table>
<tr>
<td valign="top" width="50%">
<img src="images/option-header.png" width="400" alt="A bash script under a header that reads Build the docs, bin/docs, a bash badge and a Copy button.">
<br><b>Header</b>: title, file name, language badge and copy button<br>
<code>new RenderOptions(title: 'Build the docs', fileName: 'bin/docs', languageBadge: true, copyButton: true)</code>
</td>
<td valign="top" width="50%">
<img src="images/inline-code.png" width="400" alt="A sentence of prose with two highlighted PHP calls and one TypeScript call set inline, next to plain inline code.">
<br><b>Inline code</b> in Markdown, through the CommonMark extension<br>
<code>`$highlighter->styleTag(){:php}`</code>
</td>
</tr>
</table>

The copy button is rendered `hidden`; [a few lines of script](block-anatomy.md#the-copy-button) wire it up and show it. The images show it as it looks once wired.

## What gets highlighted

<table>
<tr>
<td valign="top" width="50%">
<img src="images/embedded-sql.png" width="400" alt="PHP calling a select method with a heredoc labelled SQL; the query inside is highlighted as SQL, with keywords, a table name, columns and a parameter.">
<br><b>Code inside strings</b>: a <code>&lt;&lt;&lt;SQL</code> heredoc is SQL<br>
<code>$highlighter->block($code, 'php')</code>
</td>
<td valign="top" width="50%">
<img src="images/embedded-templates.png" width="400" alt="TypeScript with an sql tagged template highlighted as SQL and a css tagged template highlighted as CSS.">
<br><b>Tagged templates</b>: <code>sql`…`</code> and <code>css`…`</code><br>
<code>$highlighter->block($code, 'ts')</code>
</td>
</tr>
<tr>
<td valign="top">
<img src="images/doc-tags.png" width="400" alt="A PHP doc comment whose @param and @throws tags stand out in the keyword colour with the type and name after them in their own colours, and two comments with bold TODO and FIXME markers.">
<br><b>Doc tags and task markers</b> inside comments<br>
<code>$highlighter->block($code, 'php')</code>
</td>
<td valign="top">
<img src="images/definitions.png" width="400" alt="Rust: the function name area is bold where it is defined and regular where it is called, and the parameters width and height are italic.">
<br><b>Definitions, calls and parameters</b>: a definition is bold, a parameter italic<br>
<code>$highlighter->block($code, 'rust')</code>
</td>
</tr>
</table>

## Other outputs

The same eight lines of PHP, as the CLI prints them to a terminal and as `PngRenderer` draws them.

<table>
<tr>
<td valign="top" width="50%">
<img src="images/terminal.png" width="400" alt="A terminal window running highlight gross.php with line numbers and line 5 highlighted: coloured PHP with a gutter of line numbers, and a bold marker on line 5.">
<br><b>Terminal</b>: ANSI from <code>bin/highlight</code><br>
<code>highlight gross.php --line-numbers --highlight-lines=5</code>
</td>
<td valign="top" width="50%">
<img src="images/png-renderer.png" width="367" alt="A PNG of the same PHP in a window with three dots and the title gross.php, line numbers and line 5 on a lighter band.">
<br><b>PNG</b>, drawn by <code>PngRenderer</code> with GD; no browser involved<br>
<code>new PngRenderer(Themes::githubDark(), $font, new RenderOptions(lineNumbers: true, highlight: [5]), new ImageOptions(fontSize: 15, windowTitle: 'gross.php'), scale: 2)</code>
</td>
</tr>
</table>

The terminal image is the CLI's real output with its escape codes turned into styled text. The PNG is written by the renderer as it is: Menlo has no separate bold or italic face that GD can read, so bold is drawn twice and italic stays upright (see [Images](images.md)).

## Regenerating

```sh
composer gallery                                  # every image
php docs/gallery/build.php hero option-wrap       # only these
```

The script needs Google Chrome or Chromium (`CHROME_BIN`, default `/Applications/Google Chrome.app/Contents/MacOS/Google Chrome`) and, for the PNG image, ext-gd with FreeType and a monospace font (`GALLERY_FONT`, default Menlo on macOS or DejaVu Sans Mono on Linux; `GALLERY_FONT_BOLD`, `GALLERY_FONT_ITALIC` and `GALLERY_FONT_BOLD_ITALIC` are optional). Each page is measured first and captured at exactly its size, at 2x. Images are reduced to 256 colours with pngquant, or ImageMagick when pngquant is missing, and compressed with oxipng when it is installed; without either quantizer they stay truecolor and about three times larger. A test checks that every image in `docs/images/` is linked from the README or a page in `docs/`, and that every linked image exists.
