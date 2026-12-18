<?php

declare(strict_types=1);

test('markup tokenizes', function (string $language, string $code, string $expected) {
    expect(tokens($language, $code))->toBe($expected);
})->with([
    'tags, attributes and quoted values' => [
        'html',
        '<a href="https://x.test" data-id=\'1\'>hi</a>',
        'punctuation:< | tag:a | attr-name:href | operator:= | attr-value:"https://x.test" | attr-name:data-id | operator:= | attr-value:\'1\' | punctuation:> | punctuation:< | punctuation:/ | tag:a | punctuation:>',
    ],
    'unquoted values may contain slashes; a bare attribute is a name' => [
        'html',
        '<img width=120 src=/a/b.png alt>',
        'punctuation:< | tag:img | attr-name:width | operator:= | attr-value:120 | attr-name:src | operator:= | attr-value:/a/b.png | attr-name:alt | punctuation:>',
    ],
    'doctype, comment, entities and CDATA; a bare ampersand is text' => [
        'html',
        '<!DOCTYPE html><!-- c -->&amp;&#x1F600; & <![CDATA[<raw>]]>',
        'annotation:<!DOCTYPE html> | comment:<!-- c --> | constant:&amp; | constant:&#x1F600; | string:<![CDATA[<raw>]]>',
    ],
    'namespaced and dotted tag names stay whole' => [
        'xml',
        '<book:item id="1"/><a.b.C/>',
        'punctuation:< | tag:book:item | attr-name:id | operator:= | attr-value:"1" | punctuation:/ | punctuation:> | punctuation:< | tag:a.b.C | punctuation:/ | punctuation:>',
    ],
    'a bare less-than is text, not a tag' => ['html', '<p>1 < 2 && 3 > 2</p>', 'punctuation:< | tag:p | punctuation:> | punctuation:< | punctuation:/ | tag:p | punctuation:>'],
    'script and style bodies are highlighted as js and css' => [
        'html',
        "<script>if (a < b) { x = '</p>'; }</script><style>p{color:red}</style>",
        "punctuation:< | tag:script | punctuation:> | keyword:if | punctuation:( | operator:< | punctuation:) | punctuation:{ | operator:= | string:'</p>' | punctuation:; | punctuation:} | punctuation:< | punctuation:/ | tag:script | punctuation:> | punctuation:< | tag:style | punctuation:> | tag:p | punctuation:{ | property:color | punctuation:: | constant:red | punctuation:} | punctuation:< | punctuation:/ | tag:style | punctuation:>",
    ],
    'a processing instruction is one annotation' => [
        'xml',
        '<?xml version="1.0"?><script>a</script>',
        'annotation:<?xml version="1.0"?> | punctuation:< | tag:script | punctuation:> | punctuation:< | punctuation:/ | tag:script | punctuation:>',
    ],
    'raw-text elements match case-insensitively; a self-closed script has no body' => [
        'html',
        '<SCRIPT>a<b</SCRIPT><script/><input disabled/>&; <?php if ($a > 1) ?>x',
        'punctuation:< | tag:SCRIPT | punctuation:> | operator:< | punctuation:< | punctuation:/ | tag:SCRIPT | punctuation:> | punctuation:< | tag:script | punctuation:/ | punctuation:> | punctuation:< | tag:input | attr-name:disabled | punctuation:/ | punctuation:> | annotation:<?php if ($a > 1) ?>',
    ],
    'an unterminated tag runs to the end of input' => ['html', '<div class="open', 'punctuation:< | tag:div | attr-name:class | operator:= | attr-value:"open'],
]);

test('html script bodies', function (string $code, string $expected) {
    expect(tokens('html', $code))->toBe($expected);
})->with([
    'a json script type is read by the json grammar' => [
        '<script type="application/json">{"a": 1}</script>',
        'punctuation:< | tag:script | attr-name:type | operator:= | attr-value:"application/json" | punctuation:> | punctuation:{ | property:"a" | operator:: | number:1 | punctuation:} | punctuation:< | punctuation:/ | tag:script | punctuation:>',
    ],
    'so is json-ld' => [
        '<script type="application/ld+json">{"@type": "x"}</script>',
        'punctuation:< | tag:script | attr-name:type | operator:= | attr-value:"application/ld+json" | punctuation:> | punctuation:{ | property:"@type" | operator:: | string:"x" | punctuation:} | punctuation:< | punctuation:/ | tag:script | punctuation:>',
    ],
    'a longer tag name in the script does not close it' => [
        '<script>var s = "</scripted>"; x()</script>',
        'punctuation:< | tag:script | punctuation:> | keyword:var | operator:= | string:"</scripted>" | punctuation:; | function:x | punctuation:( | punctuation:) | punctuation:< | punctuation:/ | tag:script | punctuation:>',
    ],
    'a closing tag in another case and with a blank before its bracket closes it' => [
        '<script>x()</SCRIPT >y',
        'punctuation:< | tag:script | punctuation:> | function:x | punctuation:( | punctuation:) | punctuation:< | punctuation:/ | tag:SCRIPT | punctuation:>',
    ],
]);

test('xml and svg hand style and script bodies to css and js', function (string $language, string $code, string $expected) {
    expect(tokens($language, $code))->toBe($expected);
})->with([
    'a style body in svg' => [
        'svg',
        '<svg><style>.a { fill: red }</style></svg>',
        'punctuation:< | tag:svg | punctuation:> | punctuation:< | tag:style | punctuation:> | punctuation:. | tag:a | punctuation:{ | property:fill | punctuation:: | constant:red | punctuation:} | punctuation:< | punctuation:/ | tag:style | punctuation:> | punctuation:< | punctuation:/ | tag:svg | punctuation:>',
    ],
    'a script body' => [
        'xml',
        '<script>if (a) b()</script>',
        'punctuation:< | tag:script | punctuation:> | keyword:if | punctuation:( | punctuation:) | function:b | punctuation:( | punctuation:) | punctuation:< | punctuation:/ | tag:script | punctuation:>',
    ],
    'a CDATA section keeps its markers, and a closing tag inside it is code' => [
        'svg',
        "<script>\n<![CDATA[ if (a < b) x(\"</script>\") ]]>\n</script><rect/>",
        'punctuation:< | tag:script | punctuation:> | string:<![CDATA[ | keyword:if | punctuation:( | operator:< | punctuation:) | function:x | punctuation:( | string:"</script>" | punctuation:) | string:]]> | punctuation:< | punctuation:/ | tag:script | punctuation:> | punctuation:< | tag:rect | punctuation:/ | punctuation:>',
    ],
    'code on both sides of sections' => [
        'xml',
        '<style>a{}<![CDATA[b{}]]>c{}<![CDATA[d{}]]></style>',
        'punctuation:< | tag:style | punctuation:> | tag:a | punctuation:{ | punctuation:} | string:<![CDATA[ | tag:b | punctuation:{ | punctuation:} | string:]]> | tag:c | punctuation:{ | punctuation:} | string:<![CDATA[ | tag:d | punctuation:{ | punctuation:} | string:]]> | punctuation:< | punctuation:/ | tag:style | punctuation:>',
    ],
    'an unclosed CDATA section runs to the end of the input' => [
        'xml',
        '<style><![CDATA[ a{} </style>',
        'punctuation:< | tag:style | punctuation:> | string:<![CDATA[ | tag:a | punctuation:{ | punctuation:} | operator:/ | operator:>',
    ],
    'a json script type' => [
        'xml',
        '<script type="application/json">{"a": 1}</script>',
        'punctuation:< | tag:script | attr-name:type | operator:= | attr-value:"application/json" | punctuation:> | punctuation:{ | property:"a" | operator:: | number:1 | punctuation:} | punctuation:< | punctuation:/ | tag:script | punctuation:>',
    ],
    'names are case-sensitive: another case is another element, and does not close' => [
        'xml',
        '<Script>if (a) b</Script><script>if (a) b</SCRIPT></script>',
        'punctuation:< | tag:Script | punctuation:> | punctuation:< | punctuation:/ | tag:Script | punctuation:> | punctuation:< | tag:script | punctuation:> | keyword:if | punctuation:( | punctuation:) | operator:< | operator:/ | type:SCRIPT | operator:> | punctuation:< | punctuation:/ | tag:script | punctuation:>',
    ],
    'a longer tag name does not close the body; a self-closed style has none' => [
        'xml',
        '<style/><script>a</scripts>b</script>',
        'punctuation:< | tag:style | punctuation:/ | punctuation:> | punctuation:< | tag:script | punctuation:> | operator:< | operator:/ | operator:> | punctuation:< | punctuation:/ | tag:script | punctuation:>',
    ],
]);

test('xml script and style bodies keep every byte', function () {
    foreach (['<script>', '<style><![CDATA[', '<script><![CDATA[]]>', '<script><![CDATA[</script>]]>', '</script>', "<style>\xff<![CDATA[\xfe", '<script>]]>'] as $unit) {
        foreach ([$unit, $unit . "a\n", str_repeat($unit, 20), str_repeat($unit . ' x ', 20)] as $input) {
            $runs = runs('xml', $input);

            expect(implode('', array_map(static fn (string $run): string => substr($run, strpos($run, ':') + 1), $runs)))->toBe($input);
            expect(array_filter($runs, static fn (string $run): bool => str_ends_with($run, ':')))->toBe([]);
        }
    }
});

test('xml script and style bodies scale linearly', function (string $unit) {
    $highlighter = new HelgeSverre\Highlighter\Highlighter();
    // Best of three, so a busy machine does not turn into a false alarm.
    $time = static function (string $input) use ($highlighter): float {
        $best = INF;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $start = hrtime(true);
            (void) $highlighter->tokens($input, 'xml');
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    };

    // 4x the input: linear work takes ~4x the time, quadratic ~16x.
    $small = $time(str_repeat($unit, (int) (8_192 / strlen($unit))));
    $large = $time(str_repeat($unit, (int) (32_768 / strlen($unit))));

    expect($large)->toBeLessThan(max(1.0, $small * 10), "{$small} ms at 8 KB, {$large} ms at 32 KB");
})->with([
    'unclosed script openers' => ['<script>'],
    'CDATA sections in one unclosed script' => ['<script><![CDATA[a]]>'],
    'closing tags inside sections' => ['<script><![CDATA[</script>]]>'],
    'unclosed CDATA openers' => ['<style><![CDATA['],
    'longer closing tag names' => ['<script></scripts>'],
    'closed scripts' => ['<script>a</script>'],
]);

test('html gives component syntax no meaning', function () {
    expect(tokens('html', '<p v-if="a > 1" on:click={go} :x=\'y\'>{{ a }} {#if b}</p><script lang="ts">let n: number</script>'))
        ->toBe(
            'punctuation:< | tag:p | attr-name:v-if | operator:= | attr-value:"a > 1" | attr-name:on:click | operator:= | attr-value:{go} | attr-name::x | operator:= | attr-value:\'y\' | punctuation:> | punctuation:< | punctuation:/ | tag:p | punctuation:> | punctuation:< | tag:script | attr-name:lang | operator:= | attr-value:"ts" | punctuation:> | keyword:let | property:n | operator:: | punctuation:< | punctuation:/ | tag:script | punctuation:>',
        );
});
