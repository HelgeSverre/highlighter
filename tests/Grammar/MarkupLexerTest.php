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
    'xml has no raw-text elements; a processing instruction is one annotation' => [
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

test('xml leaves a script body as text, where html hands it to the js grammar', function () {
    expect(runs('xml', '<script>if (a) b</script>'))->toContain('plain:if (a) b')->and(runs('html', '<script>if (a) b</script>'))->toContain('keyword:if');
});

test('html gives component syntax no meaning', function () {
    expect(tokens('html', '<p v-if="a > 1" on:click={go} :x=\'y\'>{{ a }} {#if b}</p><script lang="ts">let n: number</script>'))
        ->toBe(
            'punctuation:< | tag:p | attr-name:v-if | operator:= | attr-value:"a > 1" | attr-name:on:click | operator:= | attr-value:{go} | attr-name::x | operator:= | attr-value:\'y\' | punctuation:> | punctuation:< | punctuation:/ | tag:p | punctuation:> | punctuation:< | tag:script | attr-name:lang | operator:= | attr-value:"ts" | punctuation:> | keyword:let | property:n | operator:: | punctuation:< | punctuation:/ | tag:script | punctuation:>',
        );
});
