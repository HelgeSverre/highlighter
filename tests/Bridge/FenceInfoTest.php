<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Bridge\BlockOptions;
use HelgeSverre\Highlighter\Bridge\FenceInfo;

/**
 * What an info string does to a block of $lineCount lines, as one comparable string:
 * the gutter ("gutter:10" or "no gutter"), then each decorated line as
 * "number:class class", by its gutter number. "flat" means no line mode at all.
 */
function fence_lines(string $info, int $lineCount): string
{
    $options = BlockOptions::resolve(FenceInfo::parse($info)->options, $lineCount);
    if ($options === null) {
        return 'flat';
    }

    $out = [$options->lineNumbers ? 'gutter:' . $options->firstLine : 'no gutter'];
    for ($line = $options->firstLine; $line < ($options->firstLine + $lineCount); $line++) {
        $classes = substr($options->lineClasses($line), strlen('hl-line'));
        if ($classes !== '') {
            $out[] = $line . ':' . trim(str_replace('hl-', '', $classes));
        }
    }

    return implode(' | ', $out);
}

test('the first word is the language, and a bare language asks for no line mode', function () {
    $info = FenceInfo::parse('php');

    expect($info->language)
        ->toBe('php')
        ->and($info->options)
        ->toBe([])
        ->and(fence_lines('php', 3))
        ->toBe('flat');
});

test('an empty or missing info string has no language', function () {
    expect(FenceInfo::parse(null)->language)
        ->toBeNull()
        ->and(FenceInfo::parse('')->language)
        ->toBeNull()
        ->and(FenceInfo::parse('   ')->language)
        ->toBeNull()
        ->and(FenceInfo::parse('{2}')->language)
        ->toBeNull()
        ->and(fence_lines('{2}', 3))
        ->toBe('no gutter | 2:highlighted');
});

test('a language- prefix is dropped, as CommonMark adds it to the class anyway', function () {
    expect(FenceInfo::parse('language-php')->language)->toBe('php')->and(FenceInfo::parse('Language-JS {1}')->language)->toBe('JS');
});

test('the common notation: highlighted lines, a quoted title and line numbers', function () {
    $info = FenceInfo::parse('php {3-5} title="app.php" showLineNumbers');

    expect($info->language)
        ->toBe('php')
        ->and($info->options)
        ->toBe(['title' => 'app.php', 'lineNumbers' => true, 'highlight' => ['3-5']])
        ->and(fence_lines('php {3-5} title="app.php" showLineNumbers', 6))
        ->toBe('gutter:1 | 3:highlighted | 4:highlighted | 5:highlighted');
});

test('options attach to the language and to each other without spaces', function () {
    expect(FenceInfo::parse('php{1,4}')->language)
        ->toBe('php')
        ->and(fence_lines('php{1,4} ins={2} del={3}', 4))
        ->toBe('no gutter | 1:highlighted | 2:added | 3:removed | 4:highlighted');
});

test('ranges count gutter numbers, so they follow the number the gutter starts at', function () {
    expect(fence_lines('php {10,12} showLineNumbers{10}', 3))
        ->toBe('gutter:10 | 10:highlighted | 12:highlighted')
        ->and(fence_lines('php startLineNumber=5 {6}', 2))
        ->toBe('gutter:5 | 6:highlighted')
        ->and(fence_lines('php {1-9} showLineNumbers{10}', 3))
        ->toBe('gutter:10')
        ->and(fence_lines('php {9-11} collapse={8-10} showLineNumbers{10}', 3))
        ->toBe('gutter:10 | 10:highlighted | 11:highlighted')
        ->and(BlockOptions::resolve(FenceInfo::parse('php collapse={8-10} showLineNumbers{10}')->options, 3)?->collapsedRanges())
        ->toBe([10 => 10]);
});

test('the VitePress notation: line numbers after a colon, with an optional start', function () {
    expect(FenceInfo::parse('ts:line-numbers {2}')->language)
        ->toBe('ts')
        ->and(fence_lines('ts:line-numbers {2}', 2))
        ->toBe('gutter:1 | 2:highlighted')
        ->and(fence_lines('ts:line-numbers=5', 2))
        ->toBe('gutter:5');
});

test('the Expressive Code notation: mark, ins, del and focus take braced, quoted or bare lists', function () {
    expect(fence_lines('js mark={1} ins="2-3" del=4 focus={1,4}', 5))
        ->toBe('no gutter | 1:highlighted focused | 2:added dimmed | 3:added dimmed | 4:removed focused | 5:dimmed');
});

test('the Expressive Code collapse notation folds ranges, and overlapping ones are merged', function () {
    expect(BlockOptions::resolve(FenceInfo::parse('php collapse={1-3, 12-14}')->options, 20)?->collapsedRanges())
        ->toBe([1 => 3, 12 => 14])
        ->and(BlockOptions::resolve(FenceInfo::parse('php collapse={5-9,1-3,2-6,12} collapse=13-14')->options, 20)?->collapsedRanges())
        ->toBe([1 => 9, 12 => 12, 13 => 14])
        ->and(BlockOptions::resolve(FenceInfo::parse('php collapse={4-9}')->options, 6)?->collapsedRanges())
        ->toBe([4 => 6]);
});

test('title and file name are separate header parts', function () {
    expect(FenceInfo::parse('php title="Create a user" filename="app/User.php"')->options)
        ->toBe(['title' => 'Create a user', 'fileName' => 'app/User.php'])
        ->and(FenceInfo::parse('php file=x.php')->options)
        ->toBe(['fileName' => 'x.php']);
});

test('a title may be single-quoted, bare or unclosed, and an empty one is no title', function () {
    expect(FenceInfo::parse("php title='a b.php'")->options)
        ->toBe(['title' => 'a b.php'])
        ->and(FenceInfo::parse('php title=src/App.php')->options)
        ->toBe(['title' => 'src/App.php'])
        ->and(FenceInfo::parse('php title="" filename=')->options)
        ->toBe([])
        ->and(FenceInfo::parse('php title="unclosed')->options)
        ->toBe(['title' => 'unclosed']);
});

test('a title or file name on its own gives the block a header', function () {
    $options = BlockOptions::resolve(FenceInfo::parse('php title="a.php"')->options, 2);

    expect($options?->hasHeader())->toBeTrue()->and($options?->title)->toBe('a.php')->and($options?->lineNumbers)->toBeFalse();
});

test('wrap, bracket pairs, indent guides, diff stats and the copy button are flags', function () {
    expect(FenceInfo::parse('php wrap bracketPairs indent-guides diff_stats copyButton')->options)
        ->toBe(['wrap' => true, 'bracketPairs' => true, 'indentGuides' => true, 'diffStats' => true, 'copyButton' => true])
        ->and(FenceInfo::parse('php wrap=false bracketPairs=true copyButton=FALSE')->options)
        ->toBe(['wrap' => false, 'bracketPairs' => true, 'copyButton' => false]);
});

test('every other option is set by its own name', function () {
    $info = FenceInfo::parse('php languageBadge="PHP 8.5" copyLabel=Kopier lineAnchors=user-L bracketLevels=4 tabSize=2 firstLine=7');
    $resolved = BlockOptions::resolve($info->options, 10);

    expect($resolved?->languageBadge)
        ->toBe('PHP 8.5')
        ->and($resolved?->copyLabel)
        ->toBe('Kopier')
        ->and($resolved?->lineAnchors)
        ->toBe('user-L')
        ->and($resolved?->bracketLevels)
        ->toBe(4)
        ->and($resolved?->tabSize)
        ->toBe(2)
        ->and($resolved?->firstLine)
        ->toBe(7)
        ->and(FenceInfo::parse('php languageBadge')->options)
        ->toBe(['languageBadge' => true])
        ->and(FenceInfo::parse('php languageBadge=false')->options)
        ->toBe(['languageBadge' => false]);
});

test('values an option cannot take are dropped, not passed on to fail', function () {
    expect(BlockOptions::resolve(FenceInfo::parse('php lineAnchors=1L lineAnchors="a b" bracketLevels=7 bracketLevels=0 tabSize=17 tabSize=x firstLine=x')->options, 2))
        ->toBeNull()
        ->and(fence_lines('php lineAnchors=1L bracketLevels=99 tabSize=0', 2))
        ->toBe('flat');
});

test('keys ignore case, dashes, underscores and a leading colon', function () {
    expect(fence_lines('php SHOW_LINE_NUMBERS', 1))
        ->toBe('gutter:1')
        ->and(fence_lines('php show-line-numbers', 1))
        ->toBe('gutter:1')
        ->and(fence_lines('php :lineNumbers', 1))
        ->toBe('gutter:1');
});

test('line numbers can be switched off explicitly', function () {
    expect(fence_lines('php showLineNumbers=false', 2))->toBe('flat')->and(fence_lines('php showLineNumbers=false {1}', 2))->toBe('no gutter | 1:highlighted');
});

test('ranges outside the block, reversed, malformed or zero are clamped, flipped or dropped, and nothing left asks for no line mode', function () {
    expect(fence_lines('php {0,3-2,x,4-,-1,7-99,2}', 3))
        ->toBe('no gutter | 2:highlighted | 3:highlighted')
        ->and(fence_lines('php {0-1}', 3))
        ->toBe('flat')
        ->and(fence_lines('php {99}', 3))
        ->toBe('flat')
        ->and(fence_lines('php {1-3', 3))
        ->toBe('no gutter | 1:highlighted | 2:highlighted | 3:highlighted');
});

test('a block with no lines takes any range without error', function () {
    expect(fence_lines('php {1-5} collapse={1-5} showLineNumbers', 0))->toBe('gutter:1');
});

test('unknown keys, word highlights and words starting with punctuation are skipped whole', function () {
    $info = FenceInfo::parse('php /needle/ "x" foo=bar ={1} frame=none {2}');

    expect($info->language)->toBe('php')->and(fence_lines('php /needle/ "x" foo=bar ={1} frame=none {2}', 3))->toBe('no gutter | 2:highlighted');
});

test('numbers too large for any block are dropped, as in every other bridge, rather than clamped to a line nobody asked for', function () {
    expect(fence_lines('php {2-99999999999999999999999,3}', 3))
        ->toBe('no gutter | 3:highlighted')
        ->and(fence_lines('php {2-999999999}', 3))
        ->toBe('no gutter | 2:highlighted | 3:highlighted')
        ->and(fence_lines('php showLineNumbers{1000000000}', 1))
        ->toBe('gutter:1')
        ->and(fence_lines('php showLineNumbers{999999999}', 1))
        ->toBe('gutter:999999999')
        ->and(fence_lines('php showLineNumbers{0}', 1))
        ->toBe('gutter:1')
        ->and(fence_lines('php start=0', 1))
        ->toBe('flat')
        ->and(fence_lines('php start=9999999999', 1))
        ->toBe('flat')
        ->and(fence_lines('php firstLine=0001000000000 {1}', 1))
        ->toBe('no gutter | 1:highlighted');
});

test('lineAnchors alone, or as a flag, uses the prefix L; a prefix that cannot be used is dropped', function (string $info, ?string $prefix) {
    expect(BlockOptions::resolve(FenceInfo::parse($info)->options, 2)?->lineAnchors)->toBe($prefix);
})->with([
    'alone' => ['php lineAnchors', 'L'],
    'true' => ['php lineAnchors=true', 'L'],
    'a prefix' => ['php line-anchors="code-"', 'code-'],
    'false' => ['php lineAnchors=false', null],
    'a prefix that cannot be an id' => ['php lineAnchors="1 x"', null],
]);

test('overlapping ranges cost one pass over the block, not one per range', function (string $key) {
    $time = function (int $ranges) use ($key): float {
        $info = "php {$key}{" . implode(',', array_fill(0, $ranges, '1-999999')) . '}';
        $start = hrtime(true);
        BlockOptions::resolve(FenceInfo::parse($info)->options, 20_000);

        return (hrtime(true) - $start) / 1e9;
    };

    $time(10);
    $small = $time(2_000);
    $large = $time(8_000);

    expect($large / max($small, 1e-4))->toBeLessThan(10.0);
})->with(['highlight' => [''], 'collapse' => ['collapse=']]);

test('hostile info strings never throw', function (string $info) {
    $parsed = FenceInfo::parse($info);
    BlockOptions::resolve($parsed->options, 5);
    BlockOptions::resolve($parsed->options, 0);

    expect(true)->toBeTrue();
})->with([
    'only braces' => ['{{{{}}}}'],
    'only equals' => ['php ====='],
    'only quotes' => ['php """"\'\'\''],
    'nul and high bytes' => ["php \0\xFF\xFE {1}"],
    'commas and dashes' => ['php {,,,---,-,}'],
    'repeated openers' => [str_repeat('{', 30_000)],
    'repeated keys' => ['php ' . str_repeat('title=" ', 10_000)],
    'every option at once, badly' => ['php collapse={0-0,3-1,1-2} lineAnchors= tabSize= bracketLevels={} languageBadge="" copyLabel firstLine=0 start=x'],
    'overlapping collapses' => ['php collapse={1-5,2-3,5-9,9}'],
]);
