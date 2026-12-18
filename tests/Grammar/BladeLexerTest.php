<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\BladeLexer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

test('blade tokenizes', function (string $code, string $expected) {
    expect(tokens('blade', $code))->toBe($expected);
})->with([
    'echoes: the delimiters are punctuation, the expression is PHP' => [
        '<p>{{ $user->name }} {!! $html !!} {{{ $old }}}</p>',
        'punctuation:< | tag:p | punctuation:> | punctuation:{{ | variable:$user | operator:-> | property:name | punctuation:}} | punctuation:{!! | variable:$html | punctuation:!!} | punctuation:{{{ | variable:$old | punctuation:}}} | punctuation:< | punctuation:/ | tag:p | punctuation:>',
    ],
    'a comment may span lines and holds no markup or directives' => [
        "{{-- one\ntwo <b> @if --}}<b>",
        "comment:{{-- one\ntwo <b> @if --}} | punctuation:< | tag:b | punctuation:>",
    ],
    'directives: the name is a keyword, a balanced argument is PHP; a parenthesis inside a string does not count' => [
        '@extends(\'layouts.app\') @csrf @foreach($users as $user) @endforeach @customThing("a)", fn () => (1)) @datatable::scripts',
        'keyword:@extends | punctuation:( | string:\'layouts.app\' | punctuation:) | keyword:@csrf | keyword:@foreach | punctuation:( | variable:$users | keyword:as | variable:$user | punctuation:) | keyword:@endforeach | keyword:@customThing | punctuation:( | string:"a)" | punctuation:, | keyword:fn | punctuation:( | punctuation:) | operator:=> | punctuation:( | number:1 | punctuation:) | punctuation:) | keyword:@datatable::scripts',
    ],
    'only a directive Blade defines may have a space before its argument' => [
        '@if ($a > (1)) @endif @props (["type" => "info"]) @mention (text)',
        'keyword:@if | punctuation:( | variable:$a | operator:> | punctuation:( | number:1 | punctuation:) | punctuation:) | keyword:@endif | keyword:@props | punctuation:( | punctuation:[ | string:"type" | operator:=> | string:"info" | punctuation:] | punctuation:) | keyword:@mention',
    ],
    'a @php block is PHP up to @endphp; @php(...) is an ordinary directive' => [
        '@php $a = strtoupper(\'x\'); @endphp @php($b = 1)',
        'keyword:@php | variable:$a | operator:= | function:strtoupper | punctuation:( | string:\'x\' | punctuation:) | punctuation:; | keyword:@endphp | keyword:@php | punctuation:( | variable:$b | operator:= | number:1 | punctuation:)',
    ],
    'raw PHP tags are PHP; a bare <? stays markup' => [
        '<?php echo 1 ?> <?= $c ?> <?xml ?>',
        'annotation:<?php  | keyword:echo | number:1 | annotation:?> | annotation:<?= | variable:$c | annotation:?> | annotation:<?xml ?>',
    ],
    'a @verbatim body is not Blade' => [
        '@verbatim {{ a }} @if(x) @endverbatim {{ $b }}',
        'keyword:@verbatim | keyword:@endverbatim | punctuation:{{ | variable:$b | punctuation:}}',
    ],
    '@@name and @{{ }} are escapes; an @ inside a word, alone or before a digit is text' => [
        '@@if @{{ raw }} @{!! raw !!} mail@example.com a @ b @1 {{ $ok }}',
        'punctuation:{{ | variable:$ok | punctuation:}}',
    ],
    'CSS at-rules in a style element stay CSS, and Blade still works there' => [
        '<style>@media (min-width: 1px) { a { color: {{ $c }} } } @font-face {} @import "x"; @if($x) b {} @endif</style>',
        'punctuation:< | tag:style | punctuation:> | keyword:@media | punctuation:( | property:min-width | punctuation:: | number:1px | punctuation:) | punctuation:{ | tag:a | punctuation:{ | property:color | punctuation:: | punctuation:{{ | variable:$c | punctuation:}} | punctuation:} | punctuation:} | keyword:@font-face | punctuation:{ | punctuation:} | keyword:@import | string:"x" | punctuation:; | keyword:@if | punctuation:( | variable:$x | punctuation:) | tag:b | punctuation:{ | punctuation:} | keyword:@endif | punctuation:< | punctuation:/ | tag:style | punctuation:>',
    ],
    'Alpine and Livewire attributes are attributes, not directives' => [
        '<button @click="open = ! open" @keydown.escape="x" wire:click="go" x-on:click.prevent>',
        'punctuation:< | tag:button | attr-name:@click | operator:= | attr-value:"open = ! open" | attr-name:@keydown.escape | operator:= | attr-value:"x" | attr-name:wire:click | operator:= | attr-value:"go" | attr-name:x-on:click.prevent | punctuation:>',
    ],
    'a JSON-LD key is a string, not a directive' => [
        '<script type="application/ld+json">{"@context": "https://schema.org", "n": @json($n)}</script>',
        'punctuation:< | tag:script | attr-name:type | operator:= | attr-value:"application/ld+json" | punctuation:> | punctuation:{ | property:"@context" | operator:: | string:"https://schema.org" | punctuation:, | property:"n" | operator:: | keyword:@json | punctuation:( | variable:$n | punctuation:) | punctuation:} | punctuation:< | punctuation:/ | tag:script | punctuation:>',
    ],
    'an attribute value continues after an echo; constructs at tag level sit between the attributes' => [
        '<x-alert :type="$t" class="a {{ $b }} c" {{ $attributes->merge() }} @disabled($off) id="x">',
        'punctuation:< | tag:x-alert | attr-name::type | operator:= | attr-value:"$t" | attr-name:class | operator:= | attr-value:"a  | punctuation:{{ | variable:$b | punctuation:}} | attr-value: c" | punctuation:{{ | variable:$attributes | operator:-> | function:merge | punctuation:( | punctuation:) | punctuation:}} | keyword:@disabled | punctuation:( | variable:$off | punctuation:) | attr-name:id | operator:= | attr-value:"x" | punctuation:>',
    ],
    'a script stays JavaScript around Blade, also inside a JavaScript string' => [
        '<script>const u = {{ Js::from($u) }}; if (a < b) { f("@lang(\'x\')") }</script><b>',
        'punctuation:< | tag:script | punctuation:> | keyword:const | operator:= | punctuation:{{ | type:Js | operator::: | function:from | punctuation:( | variable:$u | punctuation:) | punctuation:}} | punctuation:; | keyword:if | punctuation:( | operator:< | punctuation:) | punctuation:{ | function:f | punctuation:( | string:" | keyword:@lang | punctuation:( | string:\'x\' | punctuation:) | string:" | punctuation:) | punctuation:} | punctuation:< | punctuation:/ | tag:script | punctuation:> | punctuation:< | tag:b | punctuation:>',
    ],
    'quotes and angle brackets inside a construct do not reach the markup' => [
        '<a title="{{ $a ? "x" : \'>\' }}" href="{{ url(\'/\') }}">{{ $a > 1 ? "</a>" : "" }}</a>',
        'punctuation:< | tag:a | attr-name:title | operator:= | attr-value:" | punctuation:{{ | variable:$a | operator:? | string:"x" | operator:: | string:\'>\' | punctuation:}} | attr-value:" | attr-name:href | operator:= | attr-value:" | punctuation:{{ | function:url | punctuation:( | string:\'/\' | punctuation:) | punctuation:}} | attr-value:" | punctuation:> | punctuation:{{ | variable:$a | operator:> | number:1 | operator:? | string:"</a>" | operator:: | string:"" | punctuation:}} | punctuation:< | punctuation:/ | tag:a | punctuation:>',
    ],
    'an echo ends at the first closer, as in the compiler' => [
        '{{ "}}" }}',
        'punctuation:{{ | string:" | punctuation:}}',
    ],
    'an echo in tag-name position leaves the bracket as text' => [
        '<{{ $tag }}>',
        'punctuation:{{ | variable:$tag | punctuation:}}',
    ],
    'unterminated {{ is text' => [
        '<b>{{ $a',
        'punctuation:< | tag:b | punctuation:>',
    ],
    'unterminated {{-- is text' => [
        '{{-- x <b>',
        'punctuation:< | tag:b | punctuation:>',
    ],
    'unterminated {!! is text' => [
        '{!! $a <b>',
        'punctuation:< | tag:b | punctuation:>',
    ],
    'unterminated {{ inside an attribute value stays in the value' => [
        '<a href="{{ $u">x</a>',
        'punctuation:< | tag:a | attr-name:href | operator:= | attr-value:"{{ $u" | punctuation:> | punctuation:< | punctuation:/ | tag:a | punctuation:>',
    ],
    'a directive argument without its closing parenthesis runs to the end of input' => [
        '@if($a > (1 <b>',
        'keyword:@if | punctuation:( | variable:$a | operator:> | punctuation:( | number:1 | operator:< | operator:>',
    ],
    '@php without @endphp and @verbatim without @endverbatim are plain directives' => [
        '@php <b> @verbatim {{ $a }}',
        'keyword:@php | punctuation:< | tag:b | punctuation:> | keyword:@verbatim | punctuation:{{ | variable:$a | punctuation:}}',
    ],
]);

test('blade splits a run around a construct and keeps every byte, also the filler byte itself', function () {
    expect(runs('blade', "<a b=\"x\x1A{{ \$y }}\x1A\">\x1A@csrf"))->toBe([
        'punctuation:<',
        'tag:a',
        'plain: ',
        'attr-name:b',
        'operator:=',
        "attr-value:\"x\x1A",
        'punctuation:{{',
        'plain: ',
        'variable:$y',
        'plain: ',
        'punctuation:}}',
        "attr-value:\x1A\"",
        'punctuation:>',
        "plain:\x1A",
        'keyword:@csrf',
    ]);
});

test('blade without a registry leaves expressions plain and stays lossless', function () {
    $code = '<p class="{{ $a }}">@if($b) <?php echo 1 ?> @php $c @endphp {{-- d --}}</p><script>{{ $e }}</script>';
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
    new BladeLexer()->tokenize($code, $collector);

    expect(implode('', array_map(static fn (string $run): string => substr($run, strpos($run, ':') + 1), $collector->runs)))
        ->toBe($code)
        ->and($collector->runs)
        ->toContain('plain: $a ', 'keyword:@if', 'plain:$b', 'plain:<?php echo 1 ?>', 'plain: $c ', 'comment:{{-- d --}}', 'plain: $e ')
        ->not->toContain('variable:$a');
});
