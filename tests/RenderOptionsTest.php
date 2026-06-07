<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Renderer\SpanRenderer;

/** Highlight $code in line mode with the given options. */
function line_mode(string $code, RenderOptions $options): string
{
    return new Highlighter()->highlight($code, 'php', new SpanRenderer('hl-', $options));
}

test('without options the output has no line wrappers (flat mode unchanged)', function () {
    $out = new Highlighter()->highlight('<?php echo 1;', 'php');

    expect($out)->not->toContain('hl-line');
});

test('line mode wraps each line and numbers it', function () {
    $out = line_mode("<?php\n\$x = 1;", new RenderOptions(lineNumbers: true));

    expect($out)
        ->toContain('<span class="hl-line" data-line="1"><span class="hl-content">')
        ->and($out)
        ->toContain('data-line="2"');
});

test('firstLine offsets the gutter', function () {
    $out = line_mode("\$a;\n\$b;", new RenderOptions(lineNumbers: true, firstLine: 10));

    expect($out)->toContain('data-line="10"')->and($out)->toContain('data-line="11"');
});

test('highlight, diff and focus map to the right per-line classes', function () {
    $out = line_mode("\$a;\n\$b;\n\$c;\n\$d;", new RenderOptions(
        highlight: [1],
        add: [2],
        remove: [3],
        focus: [1],
    ));

    expect($out)
        ->toContain('class="hl-line hl-highlight hl-focus"') // line 1
        ->and($out)
        ->toContain('class="hl-line hl-add hl-dim"') // line 2 (not focused)
        ->and($out)
        ->toContain('class="hl-line hl-del hl-dim"') // line 3
        ->and($out)
        ->toContain('class="hl-line hl-dim"'); // line 4
});

test('focus dims only when a focus set exists', function () {
    $out = line_mode("\$a;\n\$b;", new RenderOptions());

    expect($out)
        ->not->toContain('hl-dim')->and($out)
        ->not->toContain('hl-focus');
});

test('a token spanning multiple lines is split into one span per line', function () {
    // The block comment crosses a line boundary; each line must be self-contained.
    $out = line_mode("<?php\n/* one\ntwo */", new RenderOptions());

    expect(substr_count($out, 'hl-comment'))
        ->toBeGreaterThanOrEqual(2)
        // no hl-line span contains a raw newline inside the comment text
        ->and($out)
        ->toContain('hl-comment">/* one</span></span>');
});

test('the structural CSS helper exposes the line-feature selectors', function () {
    $css = RenderOptions::css();

    expect($css)
        ->toContain('.hl-line')
        ->and($css)
        ->toContain('.hl-highlight')
        ->and($css)
        ->toContain('.hl-add')
        ->and($css)
        ->toContain('.hl-del')
        ->and($css)
        ->toContain('.hl-dim')
        ->and($css)
        ->toContain('attr(data-line)');
});
