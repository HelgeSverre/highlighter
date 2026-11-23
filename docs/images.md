# Images: SVG and PNG

Two renderers draw highlighted code as a picture, for social cards, slides, documentation that cannot run CSS, or anywhere a screenshot of code is wanted. Both implement `Renderer`, so they plug into `Highlighter::highlight()` like any other.

| Renderer      | Output                                             | Needs                                                          |
| ------------- | -------------------------------------------------- | -------------------------------------------------------------- |
| `SvgRenderer` | A standalone SVG document, deterministic per input | ext-mbstring                                                   |
| `PngRenderer` | PNG bytes                                          | ext-mbstring, ext-gd with FreeType, and a TTF or OTF font file |

No font is bundled. The SVG names a font family and the viewer draws with whatever it has; the PNG is drawn with the font file you pass.

```php
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\{ImageOptions, PngRenderer, RenderOptions, SvgRenderer};
use HelgeSverre\Highlighter\Theme\Themes;

$highlighter = new Highlighter();
$theme = Themes::githubDark();

$svg = $highlighter->highlight($code, 'php', new SvgRenderer(
    $theme,
    new RenderOptions(lineNumbers: true, highlight: [2]),
    new ImageOptions(windowTitle: 'hello.php'),
));

if (PngRenderer::isSupported()) {
    $png = $highlighter->highlight($code, 'php', new PngRenderer($theme, '/path/to/DejaVuSansMono.ttf', scale: 2));
    file_put_contents('hello.png', $png);
}
```

From the command line: `highlight App.php --renderer=svg > App.svg`, or `--renderer=png --font=<file> --output=App.png` (see [Command line](cli.md)).

## Layout

Text is laid out on a grid of character cells, which assumes a monospace font. Tabs go to tab stops; wide East Asian characters and most emoji take two cells; combining marks and zero-width characters take none, and a zero-width joiner merges the next character into one cell. Invalid UTF-8 becomes U+FFFD, control bytes are drawn as visible symbols (ESC as `␛`), text-direction override characters become U+FFFD so the picture shows the code in the order it is stored, and carriage returns are dropped.

The SVG has one `<text>` per line and one `<tspan>` per run of the same look. Every tspan has its own `x`, so text snaps back onto the grid at each run boundary, tab stop and wide character even when the viewer's font is slightly off. Ligatures are turned off and text is XML-escaped.

The PNG draws every character cluster at its own cell.

## Options

`RenderOptions` supplies what the picture shows per line; `ImageOptions` how it is drawn.

From `RenderOptions` the image renderers use:

- `lineNumbers` and `firstLine`: right-aligned numbers in a gutter;
- `highlight`, `add` and `remove`: full-width bands; a removal wins over an addition, and an addition over a highlight;
- `focus`: every other line is dimmed, its gutter number included.

They ignore `collapse`, `wrap`, `lineAnchors`, the header options (`title`, `fileName`, `languageBadge`, `copyButton`, `diffStats`), `bracketPairs`, `indentGuides` and `tabSize`; the tab width is `ImageOptions::$tabWidth`.

`ImageOptions` (lengths in CSS pixels; the PNG multiplies them by its scale):

| Argument      | Default | Meaning                                                                                               |
| ------------- | ------- | ----------------------------------------------------------------------------------------------------- |
| `fontSize`    | `14.0`  | Font size in pixels.                                                                                  |
| `lineHeight`  | `1.5`   | Line height as a multiple of the font size.                                                           |
| `charWidth`   | `null`  | The width of one cell in em. `null` means 0.6 for SVG and the font's measured advance for PNG.        |
| `tabWidth`    | `4`     | Columns between tab stops.                                                                            |
| `padding`     | `16.0`  | Space around the code.                                                                                |
| `windowTitle` | `null`  | Non-null draws a window title bar with three dots and this title; `''` draws the bar without a title. |
| `radius`      | `null`  | Corner radius; `null` means 8 with a title bar and 0 without.                                         |

`SvgRenderer` takes a fourth argument, `fontFamily`, which defaults to `SvgRenderer::DEFAULT_FONT`, a list of common monospace fonts.

`PngRenderer(Theme $theme, string $fontPath, ?RenderOptions $options = null, ImageOptions $image = new ImageOptions(), int $scale = 1, ?string $boldFontPath = null, ?string $italicFontPath = null, ?string $boldItalicFontPath = null, int $maxPixels = 16_000_000)`:

- `scale`, 1 to 8: device pixels per CSS pixel, 2 for a sharp image on a high-density screen.
- Bold and italic use the matching font files when given. Without a bold file, bold is drawn twice one pixel apart; without an italic file, italic text is upright. Bold italic falls back to the bold file, then the italic one.
- `maxPixels` refuses an image larger than this before allocating it (GD keeps four bytes per pixel).
- `PngRenderer::isSupported()` tells whether GD with FreeType is available.

The colours come from the theme. A dimmed line, a gutter number or the title is mixed toward the background, so the image is opaque. The dark half of a dual theme is not used; pass `$theme->dark` to render it.

## Errors

Both live in `HelgeSverre\Highlighter\Exception` and implement `HighlighterException`.

- `InvalidImageOptionsException` (an `InvalidArgumentException`): a size that is not positive or a padding or radius below zero, a tab width below 1, a scale outside 1 to 8.
- `ImageRenderException` (a `RuntimeException`): GD with FreeType is missing, a font file cannot be read, the image would exceed `maxPixels`, or encoding the PNG failed.

## Known limits

- Only the lines listed in `RenderOptions` get a band: a diff's own added and removed lines, which the span renderer finds from the token stream, get none in an image.
- GD cannot draw characters outside the Basic Multilingual Plane (most emoji), so the PNG draws U+FFFD in their place.
- The PNG has no font fallback and no shaping: characters missing from the font show as its missing-glyph box (for example CJK in Menlo), and complex scripts appear as isolated glyphs.
- GD reads only the first face of a font collection (`.ttc`), so bold and italic need separate files.
- Widths are approximate: an emoji written as a symbol plus the emoji variation selector (❤️) takes one cell where many fonts draw two, and a soft hyphen takes none.
- The SVG guesses font metrics: the baseline assumes an ascent of 0.8 em, and inside one run only the viewer's font decides where glyphs land.
- The PNG's rounded corners and title-bar dots are not antialiased.
