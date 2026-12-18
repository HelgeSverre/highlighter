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

test('a flag that also takes a label reads 1 and 0 as on and off, and other words as the label', function (mixed $value, bool|string $badge) {
    $options = BlockOptions::resolve(['languageBadge' => $value, 'lineNumbers' => true], 1);

    expect($options?->languageBadge)->toBe($badge);
})->with([
    'int 1' => [1, true],
    'int 0' => [0, false],
    'string 1' => ['1', true],
    'string 0' => ['0', false],
    'true' => ['true', true],
    'false' => ['false', false],
    'a label' => ['PHP 8.5', 'PHP 8.5'],
    'a word other flags read as on' => ['on', 'on'],
]);

test('a flag that also takes a label reads other numbers as the label', function () {
    expect(BlockOptions::resolve(['languageBadge' => 2], 1)?->languageBadge)->toBe('2');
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

test('an unknown option name is ignored, or in strict mode an error naming the valid ones', function () {
    expect(BlockOptions::resolve(['line_numbers' => true, 'wrap' => true], 1))
        ->toEqual(new RenderOptions(wrap: true))
        ->and(static fn () => BlockOptions::resolve(['line_numbers' => true], 1, strict: true))
        ->toThrow(InvalidOptionException::class, "Unknown highlighter option 'line_numbers'; the options are lineNumbers, firstLine, highlight");
});

test('a value of any type never throws for a block: what cannot be read is dropped', function (string $name, mixed $value) {
    expect(BlockOptions::resolve([$name => $value], 3))->toBeNull();
})->with([
    'lineNumbers as an array' => ['lineNumbers', ['yes']],
    'lineNumbers as a number that is not 0 or 1' => ['lineNumbers', 2],
    'wrap as an object' => ['wrap', new stdClass()],
    'firstLine zero' => ['firstLine', 0],
    'firstLine negative' => ['firstLine', -3],
    'firstLine as a float' => ['firstLine', 1.5],
    'firstLine as an array' => ['firstLine', ['1']],
    'a negative line' => ['highlight', -8],
    'line zero' => ['highlight', 0],
    'a list with only a negative line' => ['highlight', [-8]],
    'a line list as an object' => ['add', new stdClass()],
    'a line list as a bool' => ['focus', true],
    'title as an array' => ['title', ['a']],
    'title as a bool' => ['title', true],
    'title as false' => ['title', false],
    'a collapse of one line number' => ['collapse', [3, 5]],
    'too many bracket levels' => ['bracketLevels', 7],
    'a tab size out of range' => ['tabSize', 17],
    'a tab size as an array, as a query string gives ?tabSize[]=4' => ['tabSize', ['4']],
    'a huge first line' => ['firstLine', 1_000_000_000],
    'an id prefix as a number' => ['lineAnchors', 5],
]);

test('typed values as CMS fields and query strings give them are read where they can be', function (array $options, ?RenderOptions $expected) {
    expect(BlockOptions::resolve($options, 9))->toEqual($expected);
})->with([
    'a number as the title, as Fluid passes title="2024"' => [['title' => 2024], new RenderOptions(title: '2024')],
    'a float as the file name' => [['fileName' => 1.5], new RenderOptions(fileName: '1.5')],
    'an int line list' => [['highlight' => 3], new RenderOptions(highlight: [3])],
    'a list with a negative line' => [['highlight' => [3, -8]], new RenderOptions(highlight: [3])],
    'a list item holding a comma list' => [['highlight' => ['3-4,6,-8']], new RenderOptions(highlight: [3, 4, 6])],
    'a list of overlapping collapse strings is merged' => [['collapse' => ['1-3', '2-4']], new RenderOptions(collapse: [[1, 4]])],
    'overlapping collapse pairs are merged' => [['collapse' => [[1, 3], [2, 4], [8, 9]]], new RenderOptions(collapse: [[1, 4], [8, 9]])],
    'a collapse list item holding a comma list' => [['collapse' => ['1-2,2-3', [5, 6]]], new RenderOptions(collapse: [[1, 3], [5, 6]])],
    'a flag as a word in capitals' => [['wrap' => 'TRUE', 'copyButton' => ' On '], new RenderOptions(wrap: true, copyButton: true)],
    'a numeric string with spaces' => [['tabSize' => ' 4 ', 'lineNumbers' => 1], new RenderOptions(lineNumbers: true, tabSize: 4)],
    'leading zeros' => [['firstLine' => '007', 'lineNumbers' => true], new RenderOptions(lineNumbers: true, firstLine: 7)],
]);

test('a dropped value leaves the configured default in place, and so does an empty one', function (mixed $value) {
    $defaults = ['lineNumbers' => true, 'highlight' => '2', 'tabSize' => 4, 'title' => 'Default'];
    $options = BlockOptions::resolve(['lineNumbers' => $value, 'highlight' => $value, 'tabSize' => $value, 'title' => $value], 3, $defaults);

    expect($options)->toEqual(new RenderOptions(lineNumbers: true, highlight: [2], tabSize: 4, title: 'Default'));
})->with([
    'an empty string, as a blank TYPO3 field gives' => [''],
    'whitespace' => ["  \n"],
    'null' => [null],
    'an array of nothing readable' => [[[]]],
    'an object' => [new stdClass()],
]);

test('a word no option but a text option can read leaves the other defaults in place', function () {
    $defaults = ['lineNumbers' => true, 'highlight' => '2', 'tabSize' => 4];

    expect(BlockOptions::resolve(['lineNumbers' => 'banana', 'highlight' => 'banana', 'tabSize' => 'banana', 'title' => 'banana'], 3, $defaults))
        ->toEqual(new RenderOptions(lineNumbers: true, highlight: [2], tabSize: 4, title: 'banana'));
});

test('a readable value wins over the default, also when it switches the default off', function () {
    $defaults = ['lineNumbers' => true, 'highlight' => '2', 'lineAnchors' => 'code-'];

    expect(BlockOptions::resolve(['lineNumbers' => 'off', 'highlight' => '3', 'lineAnchors' => 'false', 'wrap' => 'yes'], 3, $defaults))
        ->toEqual(new RenderOptions(highlight: [3], wrap: true));
});

test('lineAnchors given as a flag that is on uses the prefix L', function (mixed $value) {
    expect(BlockOptions::resolve(['lineAnchors' => $value], 3)?->lineAnchors)->toBe(BlockOptions::DEFAULT_ANCHOR_PREFIX)->toBe('L');
})->with([true, 1, '1', 'true', 'yes', 'ON']);

test('a string is content: what cannot be read in it is dropped, and the page still renders', function (array $options, ?RenderOptions $expected) {
    expect(BlockOptions::resolve($options, 9))->toEqual($expected);
})->with([
    'a stray negative in a line list' => [['highlight' => '3-4,6,-8'], new RenderOptions(highlight: [3, 4, 6])],
    'a line list of words' => [['highlight' => 'one,two'], null],
    'words between numbers' => [['highlight' => '2, banana, 5-6, 7-, -, 1.5, 0'], new RenderOptions(highlight: [2, 5, 6])],
    'a huge number' => [['highlight' => '99999999999999999999,3'], new RenderOptions(highlight: [3])],
    'a range ending in a huge number' => [['highlight' => '2-1000000000,3'], new RenderOptions(highlight: [3])],
    'the largest number' => [['highlight' => '2-999999999'], new RenderOptions(highlight: [2, 3, 4, 5, 6, 7, 8, 9])],
    'an empty string' => [['highlight' => '', 'firstLine' => '', 'tabSize' => ' ', 'lineNumbers' => ''], null],
    'a flag as a word' => [['lineNumbers' => 'Yes', 'wrap' => 'off', 'copyButton' => 'maybe'], new RenderOptions(lineNumbers: true)],
    'firstLine that is not a number' => [['firstLine' => '-3', 'highlight' => '2'], new RenderOptions(highlight: [2])],
    'firstLine too large for any block' => [['firstLine' => '99999999999999999999', 'lineNumbers' => true], new RenderOptions(lineNumbers: true)],
    'a tab size out of range' => [['tabSize' => '17', 'lineNumbers' => true], new RenderOptions(lineNumbers: true)],
    'too many bracket levels' => [['bracketLevels' => '7', 'bracketPairs' => true], new RenderOptions(bracketPairs: true)],
    'an id prefix RenderOptions rejects' => [['lineAnchors' => '1L', 'lineNumbers' => true], new RenderOptions(lineNumbers: true)],
    'overlapping collapse ranges are merged' => [['collapse' => '1-3,2-4,x,7-8'], new RenderOptions(collapse: [[1, 4], [7, 8]])],
    'strings inside a list' => [['highlight' => ['3', 'x', '5-6']], new RenderOptions(highlight: [3, 5, 6])],
    'blank text options' => [['title' => '  ', 'fileName' => '', 'copyLabel' => ' ', 'languageBadge' => "\t", 'copyButton' => true], new RenderOptions(copyButton: true)],
]);

test('options set in configuration are checked strictly, strings included', function (array $options) {
    expect(static fn () => BlockOptions::validate($options))->toThrow(InvalidOptionException::class);
})->with([
    'an unknown name' => [['line_numbers' => true]],
    'a stray negative in a line list' => [['highlight' => '3-4,6,-8']],
    'a flag as a word nobody knows' => [['lineNumbers' => 'maybe']],
    'a flag as a number that is not 0 or 1' => [['lineNumbers' => 2]],
    'a tab size out of range' => [['tabSize' => '17']],
    'a tab size out of range as an int' => [['tabSize' => 99]],
    'an id prefix RenderOptions rejects' => [['lineAnchors' => '1L']],
    'firstLine zero' => [['firstLine' => 0]],
    'firstLine as a float' => [['firstLine' => 1.5]],
    'title as an array' => [['title' => ['a']]],
    'title as a bool' => [['title' => true]],
    'a collapse of one line number' => [['collapse' => [3, 5]]],
    'a huge line' => [['highlight' => '1000000000']],
]);

test('an option that cannot be read is named in the error with its whole value', function (array $options, string $message) {
    expect(static fn () => BlockOptions::validate($options))->toThrow(InvalidOptionException::class, $message);
})->with([
    'a line list' => [
        ['highlight' => '2,a-b'],
        "Highlighter option 'highlight' takes line numbers and ranges, such as '1,3-5', got string '2,a-b', in which string 'a-b' is not one.",
    ],
    'a negative line' => [['highlight' => '3-4,6,-8'], "got string '3-4,6,-8', in which string '-8' is not one."],
    'a collapse pair' => [['collapse' => [[1, 'x'], [3, 4]]], 'got array [[1,"x"],[3,4]], in which array [1,"x"] is not one.'],
    'a tab size' => [['tabSize' => 99], "Highlighter option 'tabSize' takes a whole number from 1 to 16, got int 99."],
    'a first line' => [['firstLine' => 0], "Highlighter option 'firstLine' takes a whole number from 1 to 999,999,999, got int 0."],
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

test('an id prefix that cannot be used is named in the error', function () {
    expect(static fn () => BlockOptions::validate(['lineAnchors' => '1L']))
        ->toThrow(
            InvalidOptionException::class,
            "Highlighter option 'lineAnchors' takes an id prefix (a letter or underscore, then letters, digits, _ : . -), or true for the prefix L, got string '1L'.",
        );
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

test('invalid default options fail when the blocks are built, not on first use, strict or not', function () {
    expect(static fn () => new CodeBlocks(options: ['lineNumber' => true]))
        ->toThrow(InvalidOptionException::class)
        ->and(static fn () => new CodeBlocks(options: ['tabSize' => 'banana']))
        ->toThrow(InvalidOptionException::class);
});

test('a block option name that does not exist is ignored, or an error when the blocks are strict', function () {
    $code = "<?php\necho 1;";

    expect(new CodeBlocks()->block($code, 'php', ['colour' => 'red', 'lineNumbers' => true]))
        ->toBe(new Highlighter()->block($code, 'php', new RenderOptions(lineNumbers: true)))
        ->and(static fn () => new CodeBlocks(strict: true)->block($code, 'php', ['colour' => 'red']))
        ->toThrow(InvalidOptionException::class, "Unknown highlighter option 'colour'")
        ->and(new CodeBlocks(strict: true)->withTheme(Themes::classic())->strict)
        ->toBeTrue();
});

test('a value a block cannot read never throws, in strict mode too, and keeps the default', function () {
    $blocks = new CodeBlocks(options: ['lineNumbers' => true], strict: true);

    expect($blocks->block('a', 'js', ['lineNumbers' => '', 'highlight' => -1, 'firstLine' => [], 'title' => false, 'wrap' => 2]))
        ->toBe(new Highlighter()->block('a', 'js', new RenderOptions(lineNumbers: true)));
});

test('code and language may be null, numbers, Stringables or anything else, and never throw', function (mixed $code, mixed $language, string $expected) {
    expect(new CodeBlocks()->block($code, $language))->toBe($expected);
})->with([
    'null code and language' => [null, null, new Highlighter()->block('', 'text')],
    'an int as code' => [42, 'php', new Highlighter()->block('42', 'php')],
    'a float as code' => [1.5, null, new Highlighter()->block('1.5', 'text')],
    'a bool as code' => [true, 'php', new Highlighter()->block('', 'php')],
    'an array as code' => [['a'], 'php', new Highlighter()->block('', 'php')],
    'a Stringable' => [
        new class {
            public function __toString(): string
            {
                return '$a';
            }
        },
        'php',
        new Highlighter()->block('$a', 'php'),
    ],
    'an array as language' => ['a', ['php'], new Highlighter()->block('a', 'text')],
    'a number as language' => ['a', 7, new Highlighter()->block('a', 'text')],
]);

test('a language name is read as people write it', function (string $language) {
    expect(CodeBlocks::language($language))
        ->toBe('php')
        ->and(new CodeBlocks()->block('$a', $language))
        ->toBe(new Highlighter()->block('$a', 'php'));
})->with([' php ', "php\n", "\tPHP\r\n", 'language-php', 'LANG-php', '.php', ' .PHP ', 'language-.php']);

test('a language name that is not one stays unknown and renders as plain text', function (string $language) {
    expect(new CodeBlocks()->block('<b>', $language))->toContain('data-lang="text"', '&lt;b&gt;');
})->with(['', 'none', 'language-', '.', '<b>', '__proto__', 'php7', str_repeat('a', 10_000)]);

test('a default language the highlighter does not know is an error, and one it knows is read as a block\'s is', function () {
    expect(new CodeBlocks()->defaultLanguage(' Language-PHP '))
        ->toBe('php')
        ->and(new CodeBlocks()->defaultLanguage(''))
        ->toBeNull()
        ->and(new CodeBlocks()->defaultLanguage(null))
        ->toBeNull()
        ->and(static fn () => new CodeBlocks()->defaultLanguage('klingon'))
        ->toThrow(InvalidOptionException::class, "Unknown default language 'klingon'");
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

test('header text that is empty or only whitespace is not set, so no empty header bar is drawn', function () {
    $highlighter = new Highlighter();

    expect($highlighter->block('a', 'js', new RenderOptions(title: '  ', fileName: '', languageBadge: ' ', lineNumbers: true)))
        ->toBe($highlighter->block('a', 'js', new RenderOptions(lineNumbers: true)))
        ->and($highlighter->block('a', 'js', new RenderOptions(copyButton: true, copyLabel: ' ')))
        ->toContain('hidden>Copy</button>')
        ->and(new RenderOptions(title: "\t")->hasHeader())
        ->toBeFalse();
});

test('diff stats of a block without added or removed lines show nothing', function () {
    $highlighter = new Highlighter();

    expect($highlighter->block('{"a": 1}', 'json', new RenderOptions(diffStats: true)))
        ->toBe(
            '<pre class="hl-block hl-scroll" data-lang="json"><code class="hl-code"><span class="hl-line">' . $highlighter->highlight('{"a": 1}', 'json') . '</span></code></pre>',
        )
        ->and($highlighter->block("+a\n b", 'diff', new RenderOptions(diffStats: true)))
        ->toContain('<span class="hl-diff-stats-added">+1</span> <span class="hl-diff-stats-removed">-0</span>');
});

test('header text loses bidirectional controls, and a NUL byte becomes U+FFFD in header and code', function () {
    $html = new Highlighter()->block("a\0b", 'text', new RenderOptions(title: "x\u{202E}y\u{2066}z\0", fileName: "\xE2\x80\xAEf\xFF"));

    expect($html)
        ->toContain('<span class="hl-title">xyz' . "\u{FFFD}" . '</span>', '<span class="hl-file-name">f' . "\u{FFFD}" . '</span>', 'a' . "\u{FFFD}" . 'b')
        ->not->toContain("\0", "\u{202E}", "\u{2066}");
});

test('a collapsed range of one line says line, not lines', function () {
    expect(Themes::default()->css)
        ->toContain(
            '.hl-collapsible-summary[data-line-count="1"]::before{content:"\25B8\A0" attr(data-line-count) var(--hl-collapsible-summary-label-one)}',
            '--hl-collapsible-summary-label-one:" line"',
        );
});

test('a file extension names a language too, with or without its dot', function (string $label, string $id) {
    expect(new CodeBlocks()->block('$a = 1', $label))->toBe(new Highlighter()->block('$a = 1', $id));
})->with([
    'a compound extension' => ['.blade.php', 'blade'],
    'a module extension' => ['.mjs', 'js'],
    'a header extension' => ['hpp', 'cpp'],
    'a variables file' => ['.tfvars', 'hcl'],
    'a template' => ['.phtml', 'php'],
]);

test('inline code ending in a language marker is highlighted; without one, or for an unknown language, it is left alone', function () {
    $highlighter = new Highlighter();

    expect(CodeBlocks::inline($highlighter, '$a{:.php}'))
        ->toBe('<code class="hl-inline" data-lang="php"><span class="hl-variable">$a</span></code>')
        ->and(CodeBlocks::inline($highlighter, 'let a{:mjs}'))
        ->toBe($highlighter->inline('let a', 'js'))
        ->and(CodeBlocks::inline($highlighter, '$a'))
        ->toBeNull()
        ->and(CodeBlocks::inline($highlighter, '{:php}'))
        ->toBeNull()
        ->and(CodeBlocks::inline($highlighter, '$a{:no such}'))
        ->toBeNull()
        ->and(CodeBlocks::inline($highlighter, '$a{:klingon}'))
        ->toBeNull();
});
