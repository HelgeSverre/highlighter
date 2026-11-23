<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Renderer\SpanRenderer;
use HelgeSverre\Highlighter\Theme\Style;
use HelgeSverre\Highlighter\Theme\Themes;
use HelgeSverre\Highlighter\TokenKind as K;

const RUNS = [
    [K::Keyword,     'if'],
    [K::Plain,       ' x<y> & "z" '],
    [K::Punctuation, '('],
    [K::String,      "'s'"],
    [K::String,      '"t"'],
    [K::Punctuation, ')'],
];

test('without a theme every kind keeps its span and text is escaped exactly once', function () {
    expect(render(new SpanRenderer(), RUNS))
        ->toBe(
            '<span class="hl-keyword">if</span> x&lt;y&gt; &amp; &quot;z&quot; <span class="hl-punctuation">(</span><span class="hl-string">&#039;s&#039;&quot;t&quot;</span><span class="hl-punctuation">)</span>',
        );
});

test('with a theme, kinds it styles like plain text are emitted bare and adjacent runs merge', function () {
    // github-dark colors punctuation like plain text.
    expect(render(new SpanRenderer(Themes::githubDark()), RUNS))
        ->toBe(
            '<span class="hl-keyword">if</span> x&lt;y&gt; &amp; &quot;z&quot; (<span class="hl-string">&#039;s&#039;&quot;t&quot;</span>)',
        );
});

test('a kind the theme does style keeps its span', function () {
    $theme = Themes::githubDark()->withStyle(K::Punctuation, new Style('#ff0000'));

    expect(render(new SpanRenderer($theme), [[K::Punctuation, '('], [K::Plain, 'x']]))->toBe('<span class="hl-punctuation">(</span>x');
});

test('the class prefix comes from the theme', function () {
    $theme = Themes::classic()->withClassPrefix('code-');

    expect(render(new SpanRenderer($theme, new RenderOptions()), [[K::Keyword, 'if']]))->toBe('<span class="code-line"><span class="code-keyword">if</span></span>');
});

test('a renderer is reusable: flush resets it, and so does open', function () {
    $renderer = new SpanRenderer(null, new RenderOptions(lineNumbers: true));
    $first = render($renderer, RUNS);

    $renderer->write(K::Keyword, 'stale');
    $renderer->write(K::Plain, "\n");

    expect(render($renderer, RUNS))->toBe($first)->and($renderer->flush())->toBe('');
});

test('invalid UTF-8 is substituted, never dropped', function () {
    expect(render(new SpanRenderer(), [[K::String, "a\xFFb"]]))->toBe("<span class=\"hl-string\">a\u{FFFD}b</span>");
});

test('line mode wraps each line, keeps real newlines and blank lines, and splits multi-line tokens', function () {
    $html = render(new SpanRenderer(null, new RenderOptions(lineNumbers: true, firstLine: 9)), [
        [K::Keyword, 'a'],
        [K::Plain,   "\n\n"],
        [K::Comment, "/* one\ntwo */"],
        [K::Plain,   ' <'],
    ]);

    expect($html)
        ->toBe(implode("\n", [
            '<span class="hl-line" data-line="9"><span class="hl-keyword">a</span></span>',
            '<span class="hl-line" data-line="10"></span>',
            '<span class="hl-line" data-line="11"><span class="hl-comment">/* one</span></span>',
            '<span class="hl-line" data-line="12"><span class="hl-comment">two */</span> &lt;</span>',
        ]))
        ->and(html_entity_decode(strip_tags($html)))
        ->toBe("a\n\n/* one\ntwo */ <");
});

test('line mode: highlight, diff and focus map to per-line classes', function () {
    $options = new RenderOptions(highlight: [1], add: ['2'], remove: [3], focus: [1]);

    expect(render(new SpanRenderer(null, $options), [[
        K::Plain,
        "a\nb\nc\nd",
    ]]))->toBe(implode("\n", [
        '<span class="hl-line hl-highlighted hl-focused">a</span>',
        '<span class="hl-line hl-added hl-dimmed">b</span>',
        '<span class="hl-line hl-removed hl-dimmed">c</span>',
        '<span class="hl-line hl-dimmed">d</span>',
    ]));
});

test('line mode: no gutter attribute without lineNumbers, and empty input renders nothing', function () {
    expect(render(new SpanRenderer(null, new RenderOptions()), [[K::Plain, 'a']]))
        ->toBe('<span class="hl-line">a</span>')
        ->and(render(new SpanRenderer(null, new RenderOptions()), []))
        ->toBe('');
});

test('line mode merges adjacent runs within a line, and open() discards a pending run', function () {
    $renderer = new SpanRenderer(null, new RenderOptions());
    $renderer->open();
    $renderer->write(K::Keyword, 'stale');
    $renderer->open();
    $renderer->write(K::String, "'a'");
    $renderer->write(K::String, "'b'\n'c'");

    expect($renderer->flush())
        ->toBe(
            "<span class=\"hl-line\"><span class=\"hl-string\">&#039;a&#039;&#039;b&#039;</span></span>\n<span class=\"hl-line\"><span class=\"hl-string\">&#039;c&#039;</span></span>",
        );
});

test('render options reject line numbers that cannot exist', function (Closure $build, string $message) {
    expect($build)->toThrow(HelgeSverre\Highlighter\Exception\InvalidRenderOptionsException::class, $message);
})->with([
    'first line zero' => [fn () => new RenderOptions(firstLine: 0), 'firstLine must be 1 or greater, got 0.'],
    'negative entry' => [fn () => new RenderOptions(highlight: [-1]), "'highlight' takes line numbers"],
    'non-numeric entry' => [fn () => new RenderOptions(add: ['x']), "'add' takes line numbers (positive whole numbers), got string 'x'."],
    'fractional entry' => [fn () => new RenderOptions(remove: ['2.7']), "'remove' takes line numbers"],
    'null entry' => [fn () => new RenderOptions(focus: [null]), "'focus' takes line numbers (positive whole numbers), got null."],
]);

test('a trailing newline fed straight to a line-mode renderer adds no empty last line', function () {
    expect(render(new SpanRenderer(null, new RenderOptions()), [[K::Plain, "a\n"]]))->toBe('<span class="hl-line">a</span>');
});

test('line anchors give every line an id from the prefix and its displayed number', function () {
    expect(render(new SpanRenderer(null, new RenderOptions(lineNumbers: true, firstLine: 7, lineAnchors: 'user-L')), [[K::Plain, "a\nb"]]))
        ->toBe("<span class=\"hl-line\" id=\"user-L7\" data-line=\"7\">a</span>\n<span class=\"hl-line\" id=\"user-L8\" data-line=\"8\">b</span>")
        ->and(render(new SpanRenderer(null, new RenderOptions(lineAnchors: 'x')), [[K::Plain, 'a']]))
        ->toBe('<span class="hl-line" id="x1">a</span>');
});

test('a line anchor prefix must be safe in an id and a URL fragment', function (string $prefix) {
    expect(fn () => new RenderOptions(lineAnchors: $prefix))
        ->toThrow(
            HelgeSverre\Highlighter\Exception\InvalidRenderOptionsException::class,
            'lineAnchors takes an id prefix',
        );
})->with(['', '1L', 'a b', 'L"', 'L#', "L\n", 'L/']);

test('a collapsible range folds its lines into details, with the newline that ends it inside', function () {
    $html = render(new SpanRenderer(null, new RenderOptions(collapse: ['2-3'])), [[K::Plain, "a\nb\nc\nd"]]);

    expect($html)
        ->toBe(implode('', [
            "<span class=\"hl-line\">a</span>\n",
            '<details class="hl-collapsible"><summary class="hl-collapsible-summary" data-line-count="2"></summary>',
            "<span class=\"hl-line\">b</span>\n<span class=\"hl-line\">c</span>\n</details>",
            '<span class="hl-line">d</span>',
        ]))
        ->and(html_entity_decode(strip_tags($html)))
        ->toBe("a\nb\nc\nd");
});

test('a collapsible range at the edges: from the first line, to the last, past the end, or after it', function (array $collapse, string $expected) {
    $html = render(new SpanRenderer(null, new RenderOptions(collapse: $collapse)), [[K::Plain, "a\nb\nc"]]);

    expect($html)->toBe($expected)->and(strip_tags($html))->toBe("a\nb\nc");
})->with([
    'first line' => [
        [[1, 1]],
        "<details class=\"hl-collapsible\"><summary class=\"hl-collapsible-summary\" data-line-count=\"1\"></summary><span class=\"hl-line\">a</span>\n</details><span class=\"hl-line\">b</span>\n<span class=\"hl-line\">c</span>",
    ],
    'to the last line' => [
        ['2-3'],
        "<span class=\"hl-line\">a</span>\n<details class=\"hl-collapsible\"><summary class=\"hl-collapsible-summary\" data-line-count=\"2\"></summary><span class=\"hl-line\">b</span>\n<span class=\"hl-line\">c</span></details>",
    ],
    'past the end counts only lines that exist' => [
        ['3-90'],
        "<span class=\"hl-line\">a</span>\n<span class=\"hl-line\">b</span>\n<details class=\"hl-collapsible\"><summary class=\"hl-collapsible-summary\" data-line-count=\"1\"></summary><span class=\"hl-line\">c</span></details>",
    ],
    'after the end is not rendered' => [['4-9'], "<span class=\"hl-line\">a</span>\n<span class=\"hl-line\">b</span>\n<span class=\"hl-line\">c</span>"],
    'the whole input' => [
        ['1-3'],
        '<details class="hl-collapsible"><summary class="hl-collapsible-summary" data-line-count="3"></summary><span class="hl-line">a</span>'
            . "\n"
            . '<span class="hl-line">b</span>'
            . "\n"
            . '<span class="hl-line">c</span></details>',
    ],
    'adjacent ranges stay apart' => [
        [[1, 1], '2-2'],
        "<details class=\"hl-collapsible\"><summary class=\"hl-collapsible-summary\" data-line-count=\"1\"></summary><span class=\"hl-line\">a</span>\n</details><details class=\"hl-collapsible\"><summary class=\"hl-collapsible-summary\" data-line-count=\"1\"></summary><span class=\"hl-line\">b</span>\n</details><span class=\"hl-line\">c</span>",
    ],
]);

test('lines inside a collapsible range keep their numbers, anchors and states, and ranges count from firstLine', function () {
    $options = new RenderOptions(lineNumbers: true, firstLine: 10, highlight: [11], focus: [12], collapse: [['11', '12']], lineAnchors: 'L');

    expect(render(new SpanRenderer(null, $options), [
        [K::Comment, "/* a\nb\nc */"],
        [K::Plain,   "\nd"],
    ]))->toBe(implode('', [
        "<span class=\"hl-line hl-dimmed\" id=\"L10\" data-line=\"10\"><span class=\"hl-comment\">/* a</span></span>\n",
        '<details class="hl-collapsible"><summary class="hl-collapsible-summary" data-line-count="2"></summary>',
        "<span class=\"hl-line hl-highlighted hl-dimmed\" id=\"L11\" data-line=\"11\"><span class=\"hl-comment\">b</span></span>\n",
        "<span class=\"hl-line hl-focused\" id=\"L12\" data-line=\"12\"><span class=\"hl-comment\">c */</span></span>\n</details>",
        '<span class="hl-line hl-dimmed" id="L13" data-line="13">d</span>',
    ]));
});

test('a renderer reused after a run that ended inside a collapsible range starts clean', function () {
    $renderer = new SpanRenderer(null, new RenderOptions(collapse: ['2-5']));
    $renderer->open();
    $renderer->write(K::Plain, "stale\nstale\nstale");
    $renderer->open();

    expect(render($renderer, [[K::Plain, "a\nb"]]))
        ->toBe(
            "<span class=\"hl-line\">a</span>\n<details class=\"hl-collapsible\"><summary class=\"hl-collapsible-summary\" data-line-count=\"1\"></summary><span class=\"hl-line\">b</span></details>",
        )
        ->and(render($renderer, [[K::Plain, 'x']]))
        ->toBe('<span class="hl-line">x</span>');
});

test('collapse takes [from, to] pairs and from-to strings, in any order', function () {
    expect(new RenderOptions(collapse: ['20-30', [1, '4'], '5-5'])->collapsedRanges())->toBe([1 => 4, 5 => 5, 20 => 30]);
});

test('collapse ranges that cannot exist are rejected', function (array $collapse, string $message) {
    expect(fn () => new RenderOptions(collapse: $collapse))->toThrow(HelgeSverre\Highlighter\Exception\InvalidRenderOptionsException::class, $message);
})->with([
    'backwards' => [['5-2'], "'collapse' ranges run forwards, got 5-2."],
    'overlapping' => [['1-5', [4, 8]], "'collapse' ranges must not overlap, got one starting at 4 inside one ending at 5."],
    'same start' => [['3-4', '3-9'], "'collapse' ranges must not overlap, got two starting at 3."],
    'nested' => [['1-10', '2-3'], "'collapse' ranges must not overlap"],
    'a bare number' => [[7], "'collapse' takes ranges as [from, to] or 'from-to', got int 7."],
    'a string without a dash' => [['7'], "'collapse' takes ranges as [from, to] or 'from-to', got string '7'."],
    'three numbers' => [[[1, 2, 3]], "'collapse' takes ranges as [from, to] or 'from-to', got array."],
    'a keyed pair' => [[['from' => 1, 'to' => 2]], "'collapse' takes ranges as [from, to] or 'from-to', got array."],
    'zero' => [['0-2'], "'collapse' takes line numbers (positive whole numbers), got string '0'."],
    'a negative end' => [['1--2'], "'collapse' takes ranges as [from, to] or 'from-to'"],
    'a non-numeric end' => [[[1, 'x']], "'collapse' takes line numbers (positive whole numbers), got string 'x'."],
]);

test('header options do not change what a renderer emits: the header belongs to the block', function () {
    $plain = render(new SpanRenderer(null, new RenderOptions()), RUNS);
    $chrome = render(new SpanRenderer(null, new RenderOptions(title: 'T', fileName: 'f', languageBadge: true, copyButton: true, wrap: true)), RUNS);

    expect($chrome)->toBe($plain);
});

test('wrap mode measures each line\'s leading whitespace, across runs, so wrapped rows hang from it', function () {
    $html = render(new SpanRenderer(null, new RenderOptions(wrap: true)), [
        [K::Plain,   '    '],
        [K::Keyword, 'return'],
        [K::Plain,   "\n"],
        [K::Comment, "  /* a\n     b */"],
        [K::Plain,   "\nx\n   \n\t\tfoo\n\t  bar"],
    ]);

    expect($html)->toBe(implode("\n", [
        '<span class="hl-line" style="--hl-line-indent:4ch">    <span class="hl-keyword">return</span></span>',
        '<span class="hl-line" style="--hl-line-indent:2ch"><span class="hl-comment">  /* a</span></span>',
        '<span class="hl-line" style="--hl-line-indent:5ch"><span class="hl-comment">     b */</span></span>',
        '<span class="hl-line">x</span>',
        // A blank line has nothing to wrap, so it needs no indent.
        '<span class="hl-line">   </span>',
        // Tabs only: one tab more than the line has, less the hanging indent, so tab stops stay put.
        '<span class="hl-line" style="--hl-line-indent:calc(3ch*var(--hl-scroll-tab-size) - var(--hl-hanging-indent))">		foo</span>',
        "<span class=\"hl-line\" style=\"--hl-line-indent:calc(2ch + 1ch*var(--hl-scroll-tab-size))\">\t  bar</span>",
    ]));
});

test('outside wrap mode lines carry no indent', function () {
    expect(render(new SpanRenderer(null, new RenderOptions(lineNumbers: true)), [[K::Plain, "    a\n\tb"]]))
        ->toBe("<span class=\"hl-line\" data-line=\"1\">    a</span>\n<span class=\"hl-line\" data-line=\"2\">\tb</span>");
});

test('a line\'s indent never leaks into the next line, nor into the next render', function () {
    $renderer = new SpanRenderer(null, new RenderOptions(wrap: true));
    $renderer->open();
    $renderer->write(K::Plain, '        ');
    $renderer->open();

    expect(render($renderer, [[K::Plain, "  a\nb"]]))->toBe("<span class=\"hl-line\" style=\"--hl-line-indent:2ch\">  a</span>\n<span class=\"hl-line\">b</span>");
});

test('line mode: a line takes its diff state from the kind of its first run', function () {
    expect(render(new SpanRenderer(null, new RenderOptions(highlight: [2], add: [2])), [
        [K::Inserted,   '+'],
        [K::Keyword,    'return'],
        [K::Plain,      "\n"],
        [K::Inserted,   '+x'],
        [K::Plain,      "\n"],
        [K::Deleted,    "-y\n"],
        [K::DiffHeader, '--- '],
        [K::DiffPath,   "a/x\n"],
        [K::DiffRange,  '@@ -1 +1 @@'],
        [K::Plain,      " f\n x "],
        [K::Inserted,   '+'],
    ]))
        ->toBe(implode("\n", [
            '<span class="hl-line hl-added"><span class="hl-inserted">+</span><span class="hl-keyword">return</span></span>',
            // An added line from the options and from the run is added once, before the other states.
            '<span class="hl-line hl-highlighted hl-added"><span class="hl-inserted">+x</span></span>',
            '<span class="hl-line hl-removed"><span class="hl-deleted">-y</span></span>',
            '<span class="hl-line hl-file-header"><span class="hl-diff-header">--- </span><span class="hl-diff-path">a/x</span></span>',
            '<span class="hl-line hl-hunk-header"><span class="hl-diff-range">@@ -1 +1 @@</span> f</span>',
            // Only the first run counts.
            '<span class="hl-line"> x <span class="hl-inserted">+</span></span>',
        ]));
});

test('line mode: an inline change wraps the runs inside it, and a change left open closes with its line', function () {
    $renderer = new SpanRenderer(Themes::githubDark(), new RenderOptions());
    $renderer->open();
    $renderer->write(K::Deleted, '-');
    $renderer->write(K::Variable, '$a');
    $renderer->write(K::Plain, ' = ');
    $renderer->openInlineChange();
    $renderer->openInlineChange(); // already open: no second span
    $renderer->write(K::Number, '1');
    $renderer->write(K::Plain, ' ');
    $renderer->closeInlineChange();
    $renderer->closeInlineChange();
    $renderer->write(K::Plain, ";\n");
    $renderer->write(K::Inserted, '+');
    $renderer->openInlineChange();
    $renderer->write(K::Number, "2\n3");

    expect($renderer->drawsLineStates())
        ->toBeTrue()
        ->and($renderer->flush())
        ->toBe(implode("\n", [
            '<span class="hl-line hl-removed"><span class="hl-deleted">-</span><span class="hl-variable">$a</span> = <span class="hl-inline-change"><span class="hl-number">1</span> </span>;</span>',
            '<span class="hl-line hl-added"><span class="hl-inserted">+</span><span class="hl-inline-change"><span class="hl-number">2</span></span></span>',
            '<span class="hl-line"><span class="hl-number">3</span></span>',
        ]))
        ->and(new SpanRenderer()->drawsLineStates())
        ->toBeFalse();
});

test('a definition and a parameter get their own classes, which the stylesheet styles', function () {
    $theme = Themes::githubDark();
    $html = render(new SpanRenderer($theme), [
        [K::Keyword,            'def'],
        [K::Plain,              ' '],
        [K::FunctionDefinition, 'f'],
        [K::Plain,              '('],
        [K::Parameter,          'x'],
        [K::Plain,              ')'],
    ]);

    expect($html)
        ->toBe('<span class="hl-keyword">def</span> <span class="hl-function-definition">f</span>(<span class="hl-parameter">x</span>)')
        ->and($theme->css)
        ->toContain('.hl-function-definition{color:var(--hl-function-definition-color,#d2a8ff);font-weight:bold}')
        ->toContain('.hl-parameter{color:var(--hl-parameter-color,#79c0ff);font-style:italic}');
});

test('a doc tag and a comment marker get their own classes, which the stylesheet styles', function () {
    $theme = Themes::githubDark();
    $html = render(new SpanRenderer($theme), [
        [K::DocComment,    '/** '],
        [K::DocTag,        '@param'],
        [K::DocComment,    ' */'],
        [K::Plain,         ' '],
        [K::Comment,       '// '],
        [K::CommentMarker, 'TODO:'],
    ]);

    expect($html)
        ->toBe(
            '<span class="hl-doc-comment">/** </span><span class="hl-doc-tag">@param</span><span class="hl-doc-comment"> */</span> <span class="hl-comment">// </span><span class="hl-comment-marker">TODO:</span>',
        )
        ->and($theme->css)
        ->toContain('.hl-doc-tag{color:var(--hl-doc-tag-color,#ff7b72);font-style:italic}')
        ->toContain('.hl-comment-marker{color:var(--hl-comment-marker-color,#9198a1);font-weight:bold;font-style:italic}');
});
