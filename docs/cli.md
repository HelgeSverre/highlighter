# Command line

`bin/highlight` (installed as `vendor/bin/highlight`) highlights files for the terminal, as HTML, as JSON tokens or as SVG and PNG images. It is a thin launcher over `HelgeSverre\Highlighter\Cli\Command`, which uses the same `Highlighter` as the library. `highlight --help` prints the reference below in short form.

```sh
highlight src/App.php                              # language from the file name, ANSI output
highlight notes.fsx --theme=classic --color=always | less -R
highlight src/App.php -p --line-numbers --highlight-lines=10-14
cat data.json | highlight - --lang=json
highlight style.css --renderer=span > style.html   # a <style> element and a <pre> block
highlight src/App.php --html-page --output=App.html
highlight -r src --html-page --out-dir=build
highlight src/App.php --renderer=svg --title=App.php > App.svg
highlight src/App.php --renderer=png --font=DejaVuSansMono.ttf --output=App.png
highlight --list                                   # languages, renderers, themes
```

Values are always given as `--name=value`; `--lang js` is an error. The only short options are `-h`, `-p` and `-r`.

## Input

| Option            | Meaning                                                                                                                     |
| ----------------- | --------------------------------------------------------------------------------------------------------------------------- |
| `<file>…`         | One or more files. `-` (or `/dev/stdin`) reads standard input.                                                              |
| `--lang=<id>`     | A language id or alias for every named file and for standard input. Without it the language is detected from the file name. |
| `-r, --recursive` | Highlight every file under a directory argument. Files whose language is not known from their name are skipped.             |
| `--`              | Every later argument is a file name, so a file name may start with a dash.                                                  |

A file named on the command line whose language cannot be detected is an error (exit 2) before anything is read. `--lang` accepts derived ids such as `diff-php` (see [Diffs](diffs.md)).

With `--recursive`, files are processed in sorted order; `.git`, `.hg` and `.svn` are skipped, symlinked directories are not followed, and an `--out-dir` inside the tree is left out.

## Output

| Option              | Meaning                                                                                                                                                                                                                                                                              |
| ------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `--renderer=<name>` | `ansi` (default), `span`, `font`, `json`, `svg` or `png`. `span` prints a `<style>` element and a `<pre>` block.                                                                                                                                                                     |
| `--html-page`       | A complete HTML document with the theme stylesheet inlined. Page colours and `color-scheme` follow the theme, including the system dark mode for `auto`.                                                                                                                             |
| `--title=<text>`    | `--html-page`: the page `<title>` (default: the file name). `span`: a title in the block header. `svg` and `png`: a window title bar with this title. Exit 2 with `ansi`, `font` and `json`.                                                                                         |
| `--font=<file>`     | The TrueType or OpenType font `png` draws with. Required for `png`, which also needs ext-gd with FreeType.                                                                                                                                                                           |
| `--theme=<name>`    | `github-dark` (default), `github-light`, `classic` or `auto`.                                                                                                                                                                                                                        |
| `--color=<when>`    | `auto` (default), `always` or `never`. `auto` colours only a terminal and honours `NO_COLOR`, `FORCE_COLOR`, `COLORTERM` and `TERM`.                                                                                                                                                 |
| `--output=<file>`   | Write to a file instead of standard output. Colour is off unless `--color=always` or `FORCE_COLOR` is set.                                                                                                                                                                           |
| `--out-dir=<dir>`   | One output file per input under `<dir>`, named after the input with `.html`, `.json`, `.svg`, `.png` or `.txt` added. A relative path is kept; an absolute path, or one with `..`, keeps the part below the named directory or just the file name. A summary goes to standard error. |
| `-p, --pager`       | When standard output is a terminal, page the output through `$PAGER`, or `less -R` when it is unset. `LESS=FRX` is set unless `LESS` already is, as git does; `PAGER=cat` prints directly.                                                                                           |

`png` output is binary and is never written to a terminal: pass `--output` or redirect standard output. `svg` and `png` draw one image per input, so several inputs need `--out-dir`.

The summary on standard error reads, for example, `highlight: 3 files highlighted, 1 skipped (unknown language), 0 failed`. Two inputs that would write the same output file are reported as a failure.

## Lines

These work with the `ansi`, `span`, `svg` and `png` renderers and with `--html-page`; with `font` or `json` they exit 2.

| Option                     | Meaning                                    |
| -------------------------- | ------------------------------------------ |
| `--line-numbers`           | Number each line.                          |
| `--first-line=<n>`         | The number of the first line (default 1).  |
| `--highlight-lines=<list>` | Highlighted lines, for example `3-5,9`.    |
| `--add-lines=<list>`       | Added lines.                               |
| `--remove-lines=<list>`    | Removed lines.                             |
| `--focus-lines=<list>`     | Focused lines; every other line is dimmed. |

Lists use the displayed numbers, counted from `--first-line`, and are clamped to the lines a file has. For `span`, `--html-page`, `svg` and `png` they become [`RenderOptions`](block-anatomy.md). For `ansi` they become a gutter: `>` marks a highlighted line, `+` an added one and `-` a removed one, followed by the line number. In colour, lines outside `--focus-lines` are dimmed; without colour, `--focus-lines` has no visible effect.

## Blocks

These work with the `span` renderer and `--html-page` only (exit 2 otherwise), except `--tab-size`, which `svg` and `png` take as well.

| Option            | Meaning                                                                                               |
| ----------------- | ----------------------------------------------------------------------------------------------------- |
| `--bracket-pairs` | Colour `()`, `[]` and `{}` by nesting depth.                                                          |
| `--indent-guides` | Draw a guide at every indent level.                                                                   |
| `--wrap`          | Wrap long lines with a hanging indent instead of scrolling.                                           |
| `--diff-stats`    | Count the added and removed lines in the block header.                                                |
| `--tab-size=<n>`  | Columns per tab, 1 to 16. Default: 4 for `--html-page` and the images, the stylesheet's 8 for `span`. |

There is no copy-button flag: the button needs a script, and the CLI ships none.

## Several inputs

Several files, or a directory, print one document:

- `ansi`: a `==> name <==` header before each file.
- `span` and `--html-page`: one block per file, whose header shows the file name.
- `font`: a `<figure>` per file with the name as its caption.
- `json`: a list of `{"file", "tokens"}` objects.

A file that cannot be read is reported, the others still print, and the exit status is 1.

## Exit status

| Status | Meaning                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                    |
| ------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `0`    | Success.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                   |
| `1`    | An input could not be read, highlighted or written.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                        |
| `2`    | Invalid command line: an unknown option, a missing or invalid value (an unknown renderer, theme or colour, a bad line list, `--first-line` or `--tab-size`), a file whose language cannot be detected, standard input without `--lang`, a directory without `--recursive`, `--lang` with a directory, standard input read twice, `--out-dir` with standard input, `--output` with `--out-dir`, a flag the chosen renderer does not take, `--html-page` with a renderer other than `span`, `png` without a readable font or written to a terminal, or several inputs to `svg` or `png` without `--out-dir`. |
