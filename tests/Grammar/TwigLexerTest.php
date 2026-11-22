<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\TwigLexer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

test('twig tokenizes', function (string $code, string $expected) {
    expect(tokens('twig', $code))->toBe($expected);
})->with([
    'expressions, tags and comments; whitespace control belongs to the delimiter' => [
        "<h1>{{ title }}</h1>{{- a -}}{%~ if b ~%}{% endif %}{# note\n<b> {{ x }} #}<i>",
        "punctuation:< | tag:h1 | punctuation:> | punctuation:{{ | variable:title | punctuation:}} | punctuation:< | punctuation:/ | tag:h1 | punctuation:> | punctuation:{{- | variable:a | punctuation:-}} | punctuation:{%~ | keyword:if | variable:b | punctuation:~%} | punctuation:{% | keyword:endif | punctuation:%} | comment:{# note\n<b> {{ x }} #} | punctuation:< | tag:i | punctuation:>",
    ],
    'the first word of a tag is its name' => [
        '{% extends "base.html.twig" %}{% block content %}{% endblock content %}{% set total = price * 2 %}{% custom_tag x %}',
        'punctuation:{% | keyword:extends | string:"base.html.twig" | punctuation:%} | punctuation:{% | keyword:block | variable:content | punctuation:%} | punctuation:{% | keyword:endblock | variable:content | punctuation:%} | punctuation:{% | keyword:set | variable:total | operator:= | variable:price | operator:* | number:2 | punctuation:%} | punctuation:{% | keyword:custom_tag | variable:x | punctuation:%}',
    ],
    'words that are syntax inside a tag' => [
        '{% include \'row.twig\' with {item: item} only %}{% include \'a.twig\' ignore missing %}{% from \'forms.twig\' import input as field %}',
        'punctuation:{% | keyword:include | string:\'row.twig\' | keyword:with | punctuation:{ | variable:item | punctuation:: | variable:item | punctuation:} | keyword:only | punctuation:%} | punctuation:{% | keyword:include | string:\'a.twig\' | keyword:ignore | keyword:missing | punctuation:%} | punctuation:{% | keyword:from | string:\'forms.twig\' | keyword:import | variable:input | keyword:as | variable:field | punctuation:%}',
    ],
    'for with a filter condition, else and a macro definition' => [
        '{% for key, user in users if user.active %}{% else %}{% endfor %}{% macro input(name, value = \'\') %}',
        'punctuation:{% | keyword:for | variable:key | punctuation:, | variable:user | keyword:in | variable:users | keyword:if | variable:user | punctuation:. | property:active | punctuation:%} | punctuation:{% | keyword:else | punctuation:%} | punctuation:{% | keyword:endfor | punctuation:%} | punctuation:{% | keyword:macro | function:input | punctuation:( | variable:name | punctuation:, | variable:value | operator:= | string:\'\' | punctuation:) | punctuation:%}',
    ],
    'tag words are names in an expression; ignore is a name without missing' => [
        '{{ with ~ only ~ as }}{% if ignore %}',
        'punctuation:{{ | variable:with | operator:~ | variable:only | operator:~ | variable:as | punctuation:}} | punctuation:{% | keyword:if | variable:ignore | punctuation:%}',
    ],
    'word operators and tests' => [
        '{{ not a and b or c in list }}{{ a is not defined }}{{ n is divisible by(3) }}{{ x is same as(false) }}{{ v is null }}',
        'punctuation:{{ | keyword:not | variable:a | keyword:and | variable:b | keyword:or | variable:c | keyword:in | variable:list | punctuation:}} | punctuation:{{ | variable:a | keyword:is | keyword:not | function:defined | punctuation:}} | punctuation:{{ | variable:n | keyword:is | function:divisible | function:by | punctuation:( | number:3 | punctuation:) | punctuation:}} | punctuation:{{ | variable:x | keyword:is | function:same | function:as | punctuation:( | constant:false | punctuation:) | punctuation:}} | punctuation:{{ | variable:v | keyword:is | constant:null | punctuation:}}',
    ],
    'two-word operators need both words' => [
        '{{ s starts with "a" or s ends with "b" or s matches "/x/" }}{{ starts ~ ends }}',
        'punctuation:{{ | variable:s | keyword:starts | keyword:with | string:"a" | keyword:or | variable:s | keyword:ends | keyword:with | string:"b" | keyword:or | variable:s | keyword:matches | string:"/x/" | punctuation:}} | punctuation:{{ | variable:starts | operator:~ | variable:ends | punctuation:}}',
    ],
    'strings: escapes, and interpolation in double quotes only' => [
        '{{ \'it\\\'s #{x}\' ~ "a #{user.name|upper ~ "}"} b\\n" ~ "#" }}',
        'punctuation:{{ | string:\'it | string-escape:\\\' | string:s #{x}\' | operator:~ | string:"a  | punctuation:#{ | variable:user | punctuation:. | property:name | operator:| | function:upper | operator:~ | string:"}" | punctuation:} | string: b | string-escape:\\n | string:" | operator:~ | string:"#" | punctuation:}}',
    ],
    'numbers and arithmetic operators' => [
        '{{ 42 + 3.14 - 1_000 * 1e3 / 2 // 3 % 4 ** 5 ~ 1.5e-3 }}{{ 1..5 }}',
        'punctuation:{{ | number:42 | operator:+ | number:3.14 | operator:- | number:1_000 | operator:* | number:1e3 | operator:/ | number:2 | operator:// | number:3 | operator:% | number:4 | operator:** | number:5 | operator:~ | number:1.5e-3 | punctuation:}} | punctuation:{{ | number:1 | operator:.. | number:5 | punctuation:}}',
    ],
    'constants, ternaries and comparison operators' => [
        '{{ true ? none : NULL }}{{ a ?: b ?? c }}{{ a == b != c <= d >= e < f > g }}{% set x = false %}',
        'punctuation:{{ | constant:true | operator:? | constant:none | punctuation:: | constant:NULL | punctuation:}} | punctuation:{{ | variable:a | operator:?: | variable:b | operator:?? | variable:c | punctuation:}} | punctuation:{{ | variable:a | operator:== | variable:b | operator:!= | variable:c | operator:<= | variable:d | operator:>= | variable:e | operator:< | variable:f | operator:> | variable:g | punctuation:}} | punctuation:{% | keyword:set | variable:x | operator:= | constant:false | punctuation:%}',
    ],
    'filters, functions, properties and methods' => [
        '{{ users|filter(u => u.active)|join(", ") }}{{ range(1, 3) }}{{ user.address.city }}{{ user.getName() }}',
        'punctuation:{{ | variable:users | operator:| | function:filter | punctuation:( | variable:u | operator:=> | variable:u | punctuation:. | property:active | punctuation:) | operator:| | function:join | punctuation:( | string:", " | punctuation:) | punctuation:}} | punctuation:{{ | function:range | punctuation:( | number:1 | punctuation:, | number:3 | punctuation:) | punctuation:}} | punctuation:{{ | variable:user | punctuation:. | property:address | punctuation:. | property:city | punctuation:}} | punctuation:{{ | variable:user | punctuation:. | function:getName | punctuation:( | punctuation:) | punctuation:}}',
    ],
    'brackets, and a hash whose braces do not close the expression' => [
        '{{ items[0]["k"] }}{{ {a: {b: 1}}|length }}{{ {"b": [2]} }}',
        'punctuation:{{ | variable:items | punctuation:[ | number:0 | punctuation:] | punctuation:[ | string:"k" | punctuation:] | punctuation:}} | punctuation:{{ | punctuation:{ | variable:a | punctuation:: | punctuation:{ | variable:b | punctuation:: | number:1 | punctuation:} | punctuation:} | operator:| | function:length | punctuation:}} | punctuation:{{ | punctuation:{ | string:"b" | punctuation:: | punctuation:[ | number:2 | punctuation:] | punctuation:} | punctuation:}}',
    ],
    'verbatim and raw bodies are not Twig' => [
        '{% verbatim %}{{ raw }} {% if %}{% endverbatim %}{{ a }}{% raw %}{# x #}{%- endraw -%}{{ b }}',
        'punctuation:{% | keyword:verbatim | punctuation:%} | punctuation:{% | keyword:endverbatim | punctuation:%} | punctuation:{{ | variable:a | punctuation:}} | punctuation:{% | keyword:raw | punctuation:%} | punctuation:{%- | keyword:endraw | punctuation:-%} | punctuation:{{ | variable:b | punctuation:}}',
    ],
    'an attribute value continues after an expression that has quotes of its own' => [
        '<a class="btn {{ active ? "on" : "off" }} x" href="{{ path("home") }}" id="y">',
        'punctuation:< | tag:a | attr-name:class | operator:= | attr-value:"btn  | punctuation:{{ | variable:active | operator:? | string:"on" | punctuation:: | string:"off" | punctuation:}} | attr-value: x" | attr-name:href | operator:= | attr-value:" | punctuation:{{ | function:path | punctuation:( | string:"home" | punctuation:) | punctuation:}} | attr-value:" | attr-name:id | operator:= | attr-value:"y" | punctuation:>',
    ],
    'script and style stay JavaScript and CSS around Twig' => [
        '<script>var d = {{ data|json_encode|raw }}; if (a < b) { s = "{{ name }}"; }</script><style>a { color: {{ color }}; }</style>',
        'punctuation:< | tag:script | punctuation:> | keyword:var | operator:= | punctuation:{{ | variable:data | operator:| | function:json_encode | operator:| | function:raw | punctuation:}} | punctuation:; | keyword:if | punctuation:( | operator:< | punctuation:) | punctuation:{ | operator:= | string:" | punctuation:{{ | variable:name | punctuation:}} | string:" | punctuation:; | punctuation:} | punctuation:< | punctuation:/ | tag:script | punctuation:> | punctuation:< | tag:style | punctuation:> | tag:a | punctuation:{ | property:color | punctuation:: | punctuation:{{ | variable:color | punctuation:}} | punctuation:; | punctuation:} | punctuation:< | punctuation:/ | tag:style | punctuation:>',
    ],
    'a closer inside a string does not end the expression' => [
        '{{ "}}" ~ \'%}\' }}{% set a = "%}" %}<b>',
        'punctuation:{{ | string:"}}" | operator:~ | string:\'%}\' | punctuation:}} | punctuation:{% | keyword:set | variable:a | operator:= | string:"%}" | punctuation:%} | punctuation:< | tag:b | punctuation:>',
    ],
    'bytes that mean nothing in an expression are plain' => [
        '{{ $x # é }}',
        'punctuation:{{ | variable:x | punctuation:}}',
    ],
    'unterminated {{ is text' => [
        '<b>{{ a',
        'punctuation:< | tag:b | punctuation:>',
    ],
    'unterminated {% is text' => [
        '{% if a <b>',
        'punctuation:< | tag:b | punctuation:>',
    ],
    'unterminated {# is text' => [
        '{# x <b>',
        'punctuation:< | tag:b | punctuation:>',
    ],
    'unterminated {{ inside an attribute value stays in the value' => [
        '<a href="{{ u">x</a>',
        'punctuation:< | tag:a | attr-name:href | operator:= | attr-value:"{{ u" | punctuation:> | punctuation:< | punctuation:/ | tag:a | punctuation:>',
    ],
    'a quote without a partner is one character' => [
        '{{ it\'s }}<b>',
        'punctuation:{{ | variable:it | string:\' | variable:s | punctuation:}} | punctuation:< | tag:b | punctuation:>',
    ],
    'an unclosed parenthesis does not keep the expression open' => [
        '{{ ( }}<b>',
        'punctuation:{{ | punctuation:( | punctuation:}} | punctuation:< | tag:b | punctuation:>',
    ],
    'an expression whose string swallows the closer runs to the end of input' => [
        '{{ "a }}<b>" c',
        'punctuation:{{ | string:"a }}<b>" | variable:c',
    ],
    'verbatim without its end tag is an ordinary tag' => [
        '{% verbatim %}{{ a }}',
        'punctuation:{% | keyword:verbatim | punctuation:%} | punctuation:{{ | variable:a | punctuation:}}',
    ],
    'exponents' => [
        '{{ 1e5 + 2.5E-3 + 1e + 3.e }}',
        'punctuation:{{ | number:1e5 | operator:+ | number:2.5E-3 | operator:+ | number:1 | variable:e | operator:+ | number:3 | punctuation:. | property:e | punctuation:}}',
    ],
]);

test('twig splits a run around a construct and keeps every byte, also the filler byte itself', function () {
    expect(runs('twig', "<a b=\"x\x1A{{ y }}\x1A\">\x1A{# c #}"))->toBe([
        'punctuation:<',
        'tag:a',
        'plain: ',
        'attr-name:b',
        'operator:=',
        "attr-value:\"x\x1A",
        'punctuation:{{',
        'plain: ',
        'variable:y',
        'plain: ',
        'punctuation:}}',
        "attr-value:\x1A\"",
        'punctuation:>',
        "plain:\x1A",
        'comment:{# c #}',
    ]);
});

test('twig nests interpolations only so deep, then leaves them as string text', function () {
    $code = '{{ ' . str_repeat('"#{', 40) . ' }}';

    expect(implode('', array_map(static fn (string $run): string => substr($run, strpos($run, ':') + 1), runs('twig', $code))))
        ->toBe($code)
        ->and(substr_count(tokens('twig', $code), 'punctuation:#{'))
        ->toBe(20);
});

test('twig without a registry still highlights its own constructs', function () {
    $collector = new class implements Renderer {
        /** @var list<string> */
        public array $runs = [];

        public function open(): void {}

        public function write(TokenKind $kind, string $text): void
        {
            $this->runs[] = $kind->value . ':' . $text;
        }

        public function flush(): string
        {
            return '';
        }
    };
    new TwigLexer()->tokenize('<script>{{ a|b }}</script>', $collector);

    expect(implode(' | ', $collector->runs))
        ->toBe(
            'punctuation:< | tag:script | punctuation:> | punctuation:{{ | plain:  | variable:a | operator:| | function:b | plain:  | punctuation:}} | punctuation:< | punctuation:/ | tag:script | punctuation:>',
        );
});
