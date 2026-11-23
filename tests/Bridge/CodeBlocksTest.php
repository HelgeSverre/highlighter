<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Bridge\BlockOptions;
use HelgeSverre\Highlighter\Bridge\CodeBlocks;
use HelgeSverre\Highlighter\Bridge\InvalidOptionException;
use HelgeSverre\Highlighter\Bridge\Snippet;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Theme\Themes;

test('the option names are exactly the RenderOptions constructor parameters', function () {
    $parameters = array_map(
        static fn (ReflectionParameter $parameter): string => $parameter->getName(),
        new ReflectionMethod(RenderOptions::class, '__construct')->getParameters(),
    );

    expect(BlockOptions::names())->toBe($parameters)->and(BlockOptions::names())->toContain('lineNumbers', 'firstLine', 'highlight', 'add', 'remove', 'focus');
});

test('no options, or only defaults and nulls, resolve to no RenderOptions so the block stays out of line mode', function (array $options) {
    expect(BlockOptions::resolve($options, 10))->toBeNull();
})->with([
    'empty' => [[]],
    'nulls' => [['lineNumbers' => null, 'highlight' => null, 'title' => null]],
    'defaults' => [['lineNumbers' => false, 'firstLine' => 1, 'highlight' => [], 'wrap' => 'false']],
    'an empty line list' => [['highlight' => '']],
]);

test('template-style values become the types RenderOptions takes', function () {
    $options = BlockOptions::resolve([
        'lineNumbers' => 'true',
        'firstLine' => '10',
        'highlight' => '10, 12-13',
        'add' => 11,
        'remove' => ['14'],
        'wrap' => 1,
        'title' => 'app.php',
        'languageBadge' => 'true',
        'collapse' => '12-13',
    ], 5);

    expect($options)->toEqual(new RenderOptions(
        lineNumbers: true,
        firstLine: 10,
        highlight: [10, 12, 13],
        add: [11],
        remove: [14],
        collapse: ['12-13'],
        wrap: true,
        title: 'app.php',
        languageBadge: true,
    ));
});

test('line-list ranges count gutter numbers and are clamped to the lines the block has', function () {
    // Lines 10 to 14 exist; the range runs past both ends and is written backwards.
    $options = BlockOptions::resolve(['firstLine' => 10, 'highlight' => '20-1'], 5);

    expect($options)->toEqual(new RenderOptions(firstLine: 10, highlight: [10, 11, 12, 13, 14]));
});

test('a huge range costs one entry per line of code', function () {
    $start = hrtime(true);
    $options = BlockOptions::resolve(['highlight' => '1-999999999'], 3);

    expect($options)
        ->toEqual(new RenderOptions(highlight: [1, 2, 3]))
        ->and((hrtime(true) - $start) / 1e6)
        ->toBeLessThan(50.0);
});

test('list items may be ranges, numbers or digit strings', function () {
    expect(BlockOptions::resolve(['focus' => [1, '3', '4-5', ' 7 ']], 9))
        ->toEqual(new RenderOptions(focus: [1, 3, 4, 5, 7]));
});

test('an unknown option is an error naming the valid ones', function () {
    expect(static fn () => BlockOptions::resolve(['line_numbers' => true], 1))
        ->toThrow(InvalidOptionException::class, "Unknown highlighter option 'line_numbers'; the options are lineNumbers, firstLine, highlight");
});

test('a value an option cannot take is an error of the bridges\' own kind, also when RenderOptions finds it', function (string $name, mixed $value) {
    expect(static fn () => BlockOptions::resolve([$name => $value], 3))->toThrow(InvalidOptionException::class, $name);
})->with([
    'lineNumbers as a word' => ['lineNumbers', 'yes'],
    'firstLine zero' => ['firstLine', 0],
    'firstLine negative string' => ['firstLine', '-3'],
    'firstLine as a float' => ['firstLine', 1.5],
    'a line list of words' => ['highlight', 'one,two'],
    'a half-open range' => ['highlight', '3-'],
    'a line list as an object' => ['add', new stdClass()],
    'title as an array' => ['title', ['a']],
    'an id prefix RenderOptions rejects' => ['lineAnchors', '1L'],
    'an overlapping collapse' => ['collapse', '1-3,2-4'],
    'a collapse of one line number' => ['collapse', [3, 5]],
    'too many bracket levels' => ['bracketLevels', 7],
    'a tab size out of range' => ['tabSize', '17'],
]);

test('collapse ranges count gutter numbers, read backwards ranges forwards and are clamped to the block', function () {
    expect(BlockOptions::resolve(['firstLine' => 10, 'collapse' => ['5-11', [14, 13], '20-30']], 5)?->collapsedRanges())
        ->toBe([10 => 11, 13 => 14])
        ->and(BlockOptions::resolve(['collapse' => ' 2 - 3 , 5-6'], 9)?->collapsedRanges())
        ->toBe([2 => 3, 5 => 6]);
});

test('overlapping collapse ranges are an error that names both, even in options validated without code', function () {
    expect(static fn () => BlockOptions::validate(['collapse' => '5-9,1-5']))
        ->toThrow(InvalidOptionException::class, "'collapse' takes ranges that do not overlap, got 1-5 and 5-9.");
});

test('a value RenderOptions rejects keeps its own message', function () {
    expect(static fn () => BlockOptions::resolve(['lineAnchors' => '1L'], 1))->toThrow(InvalidOptionException::class, 'Invalid highlighter option: lineAnchors takes an id prefix');
});

test('many overlapping line ranges cost one pass over the block', function () {
    $start = hrtime(true);
    $options = BlockOptions::resolve(['highlight' => array_fill(0, 5_000, '1-999999')], 5_000);

    expect($options?->lineClasses(5_000))
        ->toBe('hl-line hl-highlighted')
        ->and((hrtime(true) - $start) / 1e6)
        ->toBeLessThan(200.0);
});

test('dedent drops leading blank lines and the indentation all lines share', function () {
    $code = "\n   \n    <?php\n      echo 1;\n\n    echo 2;\n  ";

    expect(Snippet::dedent($code))->toBe("<?php\n  echo 1;\n\necho 2;\n");
});

test('dedent compares indentation byte for byte and keeps what differs', function () {
    expect(Snippet::dedent("\t\tif (x) {\n\t    y();\n\t\t}"))
        ->toBe("\tif (x) {\n    y();\n\t}")
        ->and(Snippet::dedent("\r\n  a\r\n  b"))
        ->toBe("a\nb")
        ->and(Snippet::dedent(''))
        ->toBe('')
        ->and(Snippet::dedent("   \n  "))
        ->toBe('');
});

test('dedent never loses non-whitespace bytes, whatever the input', function () {
    mt_srand(7);
    $atoms = [' ', "\t", "\n", "\r\n", "\r", 'a', "\xff", '{{', '<?php'];
    for ($i = 0; $i < 2_000; $i++) {
        $code = '';
        for ($j = mt_rand(0, 30); $j > 0; $j--) {
            $code .= $atoms[mt_rand(0, count($atoms) - 1)];
        }
        $strip = static fn (string $s): string => str_replace([' ', "\t", "\n", "\r"], '', $s);

        expect($strip(Snippet::dedent($code)))->toBe($strip($code));
    }
});

test('a block matches Highlighter::block with the same options', function () {
    $code = "<?php\necho 1;\necho 2;";
    $blocks = new CodeBlocks();

    expect($blocks->block($code, 'php', ['lineNumbers' => true, 'highlight' => '2']))
        ->toBe(new Highlighter()->block($code, 'php', new RenderOptions(lineNumbers: true, highlight: [2])))
        ->and($blocks->block($code, 'php'))
        ->toBe(new Highlighter()->block($code, 'php'));
});

test('default options apply to every block and a block\'s own options win', function () {
    $blocks = new CodeBlocks(options: ['lineNumbers' => true, 'firstLine' => 5]);
    $highlighter = new Highlighter();

    expect($blocks->block('a', 'js'))
        ->toBe($highlighter->block('a', 'js', new RenderOptions(lineNumbers: true, firstLine: 5)))
        ->and($blocks->block('a', 'js', ['firstLine' => 1, 'lineNumbers' => null]))
        ->toBe($highlighter->block('a', 'js', new RenderOptions(lineNumbers: true)));
});

test('invalid default options fail when the blocks are built, not on first use', function () {
    expect(static fn () => new CodeBlocks(options: ['lineNumber' => true]))->toThrow(InvalidOptionException::class);
});

test('code in an unknown language renders as escaped plain text in the same block markup', function () {
    $html = new CodeBlocks()->block("<b>\n&amp;", 'no-such-language', ['lineNumbers' => true, 'highlight' => 2]);

    expect($html)
        ->toContain('data-lang="text"', '&lt;b&gt;', '&amp;amp;')
        ->not
        ->toContain('<b>')
        ->and(substr_count($html, 'data-line='))
        ->toBe(2);
});

test('the blocks use the highlighter\'s theme for their stylesheet', function () {
    $blocks = new CodeBlocks(new Highlighter(theme: Themes::classic()));

    expect($blocks->css())->toBe(Themes::classic()->css)->and($blocks->styleTag())->toBe(Themes::classic()->styleTag());
});

test('a theme is found by its configuration name, and an unknown name is an error', function () {
    expect(CodeBlocks::theme('github-light')->name)
        ->toBe('github-light')
        ->and(static fn () => CodeBlocks::theme('solarized'))
        ->toThrow(InvalidOptionException::class, "Unknown highlighter theme 'solarized'");
});
