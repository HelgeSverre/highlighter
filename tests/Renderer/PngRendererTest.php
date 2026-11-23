<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Exception\ImageRenderException;
use HelgeSverre\Highlighter\Exception\InvalidImageOptionsException;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\ImageOptions;
use HelgeSverre\Highlighter\Renderer\PngRenderer;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Theme\Themes;
use HelgeSverre\Highlighter\TokenKind as K;

/** A monospace font on this machine, or null: no font is bundled, so the tests look for a common one. */
function png_font(): ?string
{
    $candidates = [
        '/usr/share/fonts/truetype/dejavu/DejaVuSansMono.ttf',
        '/usr/share/fonts/dejavu/DejaVuSansMono.ttf',
        '/usr/share/fonts/TTF/DejaVuSansMono.ttf',
        '/usr/share/fonts/truetype/liberation/LiberationMono-Regular.ttf',
        '/System/Library/Fonts/Monaco.ttf',
        '/System/Library/Fonts/Menlo.ttc',
        'C:\\Windows\\Fonts\\consola.ttf',
    ];

    return array_find($candidates, static fn (string $path): bool => is_file($path) && is_readable($path));
}

/** @return array{int, int, int, int} red, green, blue and GD alpha (0 opaque, 127 transparent) of a pixel */
function png_pixel(GdImage $image, int $x, int $y): array
{
    $color = imagecolorat($image, $x, $y);

    return [($color >> 16) & 0xFF, ($color >> 8) & 0xFF, $color & 0xFF, ($color >> 24) & 0x7F];
}

/** Whether any pixel in the rectangle has exactly this opaque color. */
function png_has_color(GdImage $image, int $left, int $top, int $right, int $bottom, int $red, int $green, int $blue): bool
{
    for ($y = $top; $y < $bottom; $y++) {
        for ($x = $left; $x < $right; $x++) {
            if (png_pixel($image, $x, $y) === [$red, $green, $blue, 0]) {
                return true;
            }
        }
    }

    return false;
}

beforeEach(function () {
    if (! PngRenderer::isSupported()) {
        $this->markTestSkipped('ext-gd with FreeType is not loaded.');
    }
    if (png_font() === null) {
        $this->markTestSkipped('No monospace TrueType font found on this machine.');
    }
});

test('the output is a PNG of exactly the laid-out size', function () {
    // 12px cells (0.6 em of 10px at scale 2), 40px lines, 10px padding: 10 + 4 * 12 + 10 by 10 + 2 * 40 + 10.
    $renderer = new PngRenderer(Themes::githubDark(), (string) png_font(), null, new ImageOptions(fontSize: 10, lineHeight: 2, charWidth: 0.6, padding: 5), scale: 2);
    $png = render($renderer, [
        [K::Keyword, 'ab'],
        [K::Plain,   "\ncdef\n"],
    ]);

    expect(substr($png, 0, 8))
        ->toBe("\x89PNG\r\n\x1a\n")
        ->and(getimagesizefromstring($png))
        ->toMatchArray([0 => 68, 1 => 100, 'mime' => 'image/png']);
});

test('the default cell is the font\'s measured advance', function () {
    $font = (string) png_font();
    $box = imagettfbbox(750, 0, $font, str_repeat('M', 11));
    $one = imagettfbbox(750, 0, $font, 'M');
    $advance = (($box[2] - $box[0] - ($one[2] - $one[0])) / 10) / 1000;

    $png = render(new PngRenderer(Themes::githubDark(), $font, null, new ImageOptions(fontSize: 20, padding: 0)), [[K::Plain, str_repeat('x', 50)]]);

    expect(getimagesizefromstring($png)[0])->toBe((int) ceil(50 * $advance * 20));
});

test('background, token colors, bands, dimming and the title bar land on the canvas', function () {
    $renderer = new PngRenderer(
        Themes::githubDark(),
        (string) png_font(),
        new RenderOptions(highlight: [2], focus: [1, 2]),
        new ImageOptions(fontSize: 24, lineHeight: 2, charWidth: 0.6, padding: 10, windowTitle: 'x'),
        scale: 2,
    );
    $image = imagecreatefromstring(render($renderer, [[K::Keyword, 'MMMM'], [K::Plain, "\n\n"], [K::Keyword, 'MMMM']]));
    assert($image instanceof GdImage, "the renderer's output decodes as an image");

    // Geometry at scale 2: padding 20, cells 28.8, lines 96, title bar 123.43.
    $bar = 123;
    expect(png_pixel($image, 0, 0)[3])
        ->toBe(127, 'the rounded corner is transparent')
        ->and(png_pixel($image, 145, $bar + 10))
        ->toBe([0x0d, 0x11, 0x17, 0], 'background')
        ->and(png_pixel($image, (int) round(20 + ((3 * 48) / 7)), (int) round($bar / 2)))
        ->toBe([0xff, 0x5f, 0x57, 0], 'the close dot')
        ->and(png_has_color($image, 20, $bar, 20 + 116, $bar + 96, 0xff, 0x7b, 0x72))
        ->toBeTrue('a keyword glyph in the first line')
        ->and(png_pixel($image, 145, $bar + 96 + 48))
        ->toBe([0x1d, 0x20, 0x25, 0], 'the highlight band over the background')
        ->and(png_has_color($image, 20, $bar + 192, 20 + 116, $bar + 288, 0xff, 0x7b, 0x72))
        ->toBeFalse('the unfocused third line is not drawn at full strength')
        ->and(png_has_color($image, 20, $bar + 192, 20 + 116, $bar + 288, 0x7a, 0x41, 0x40))
        ->toBeTrue('it is faded toward the background');
});

test('line numbers widen the image by the gutter', function () {
    $plain = render(new PngRenderer(Themes::githubLight(), (string) png_font(), null, new ImageOptions(fontSize: 10, charWidth: 1, padding: 0)), [[K::Plain, "a\nb"]]);
    $numbered = render(
        new PngRenderer(Themes::githubLight(), (string) png_font(), new RenderOptions(lineNumbers: true, firstLine: 99), new ImageOptions(fontSize: 10, charWidth: 1, padding: 0)),
        [[K::Plain, "a\nb"]],
    );

    // 99 and 100: three digits plus two cells of gap.
    expect(getimagesizefromstring($plain)[0])->toBe(10)->and(getimagesizefromstring($numbered)[0])->toBe(60);
});

test('hostile text renders without warnings: controls, invalid UTF-8, references, astral characters, tabs', function () {
    $renderer = new PngRenderer(Themes::githubDark(), (string) png_font(), new RenderOptions(lineNumbers: true), new ImageOptions(windowTitle: "&#65; \x00😀"));
    $png = render($renderer, [
        [K::String,  "&#65; &amp; \x00\e\xFF\xC3 😀 中 e\u{0301}\t\u{202E}x\r\n"],
        [K::Comment, "\u{200D}"],
    ]);

    expect(getimagesizefromstring($png)['mime'])->toBe('image/png');
});

test('the renderer resets between uses and gives the same bytes for the same input', function () {
    $renderer = new PngRenderer(Themes::githubDark(), (string) png_font());
    $first = render($renderer, [[K::Keyword, 'fn'], [K::Plain, ' x']]);
    $renderer->write(K::Plain, str_repeat("long\n", 20));
    $renderer->flush();

    expect(render($renderer, [[K::Keyword, 'fn'], [K::Plain, ' x']]))->toBe($first);
});

test('the highlighter drives it like any renderer', function () {
    $png = new Highlighter()->highlight("<?php\necho 1;\n", 'php', new PngRenderer(Themes::githubLight(), (string) png_font(), null, new ImageOptions(charWidth: 0.6, padding: 0)));

    // "echo 1;" is the widest line: 7 cells of 8.4px; two lines of 21px.
    expect(getimagesizefromstring($png))->toMatchArray([0 => 59, 1 => 42]);
});

test('a font that cannot be read is reported, for every face', function (?string $regular, ?string $bold) {
    expect(static fn () => new PngRenderer(Themes::githubDark(), $regular ?? (string) png_font(), boldFontPath: $bold))->toThrow(ImageRenderException::class);
})->with([
    'missing regular' => ['/nonexistent/font.ttf', null],
    'not a font' => [__FILE__, null],
    'missing bold' => [null, '/nonexistent/bold.ttf'],
]);

test('a scale outside 1 to 8 is rejected', function (int $scale) {
    expect(static fn () => new PngRenderer(Themes::githubDark(), (string) png_font(), scale: $scale))->toThrow(InvalidImageOptionsException::class);
})->with([0, 9]);

test('an image larger than the pixel limit is refused before it is allocated', function () {
    $renderer = new PngRenderer(Themes::githubDark(), (string) png_font(), null, new ImageOptions(fontSize: 10, charWidth: 1, padding: 0), maxPixels: 10_000);
    $renderer->open();
    $renderer->write(K::Plain, str_repeat('x', 101));

    expect(static fn () => $renderer->flush())->toThrow(ImageRenderException::class, 'The image would be 1010x15 pixels; the limit is 10000 pixels in total.');
});

test('a definition and a parameter are drawn in their own colours', function () {
    $png = render(new PngRenderer(Themes::githubDark(), (string) png_font(), null, new ImageOptions(fontSize: 20, padding: 0)), [
        [K::FunctionDefinition, 'MM'],
        [K::Plain,              "\n"],
        [K::Parameter,          'MM'],
    ]);
    $image = imagecreatefromstring($png);
    assert($image instanceof GdImage, 'the PNG decodes');
    $width = imagesx($image);
    $half = intdiv(imagesy($image), 2);

    // github-dark: a definition is #d2a8ff, a parameter #79c0ff.
    expect(png_has_color($image, 0, 0, $width, $half, 0xd2, 0xa8, 0xff))
        ->toBeTrue()
        ->and(png_has_color($image, 0, $half, $width, imagesy($image), 0x79, 0xc0, 0xff))
        ->toBeTrue();
});

test('a doc tag and a comment marker are drawn in their own colours', function () {
    $png = render(new PngRenderer(Themes::githubLight(), (string) png_font(), null, new ImageOptions(fontSize: 20, padding: 0)), [
        [K::DocTag,        'MM'],
        [K::Plain,         "\n"],
        [K::CommentMarker, 'MM'],
    ]);
    $image = imagecreatefromstring($png);
    assert($image instanceof GdImage, 'the PNG decodes');
    $width = imagesx($image);
    $half = intdiv(imagesy($image), 2);

    // github-light: a doc tag is #cf222e, a marker #59636e.
    expect(png_has_color($image, 0, 0, $width, $half, 0xcf, 0x22, 0x2e))
        ->toBeTrue()
        ->and(png_has_color($image, 0, $half, $width, imagesy($image), 0x59, 0x63, 0x6e))
        ->toBeTrue();
});
