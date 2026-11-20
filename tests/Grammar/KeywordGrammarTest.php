<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\GrammarConfig;
use HelgeSverre\Highlighter\Grammar\KeywordGrammar;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Language\LanguageRegistry;

test('config-driven languages tokenize', function (string $language, string $code, string $expected) {
    expect(tokens($language, $code))->toBe($expected);
})->with([
    'js: keywords, numbers, comments, a multi-line template string' => [
        'js',
        "const x = 0xFF; // c\nfunction foo(a) { return `t\n\${a}`; } /* b */ /** d */",
        "keyword:const | operator:= | number:0xFF | punctuation:; | comment:// c | keyword:function | function:foo | punctuation:( | punctuation:) | punctuation:{ | keyword:return | string:`t\n\${a}` | punctuation:; | punctuation:} | comment:/* b */ | doc-comment:/** d */",
    ],
    'js: capitalized names are types; a member named like a keyword is not one' => [
        'js',
        'new Widget(); map.get(k); get x() {}',
        'keyword:new | type:Widget | punctuation:( | punctuation:) | punctuation:; | punctuation:. | function:get | punctuation:( | punctuation:) | punctuation:; | keyword:get | function:x | punctuation:( | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'js: regex literals versus division' => [
        'js',
        "s.replace(/'\\/[/]/g, x); a = b / c / d; if (/re/.test(y)) {}",
        "punctuation:. | function:replace | punctuation:( | string:/'\\/[/]/g | punctuation:, | punctuation:) | punctuation:; | operator:= | operator:/ | operator:/ | punctuation:; | keyword:if | punctuation:( | string:/re/ | punctuation:. | function:test | punctuation:( | punctuation:) | punctuation:) | punctuation:{ | punctuation:}",
    ],
    'js: operators stop at comments; an open string stops at the line break' => [
        'js',
        "x = a =>/* c */ b; y *=// note\nz = 'open\nlet w = 1.5e-3 + 10n + .5",
        "operator:= | operator:=> | comment:/* c */ | punctuation:; | operator:*= | comment:// note | operator:= | string:'open | keyword:let | operator:= | number:1.5e-3 | operator:+ | number:10n | operator:+ | number:.5",
    ],
    'js: a keyword after a comment or a spread stays a keyword; only a real member is demoted' => [
        'js',
        "// Done.\nreturn s; [...new Set(b)]; a.return",
        'comment:// Done. | keyword:return | punctuation:; | punctuation:[ | punctuation:. | punctuation:. | punctuation:. | keyword:new | type:Set | punctuation:( | punctuation:) | punctuation:] | punctuation:; | punctuation:.',
    ],
    'js: a regex glued to an operator, at the start of input, and after a keyword' => [
        'js',
        "/start/.test(s); if (!/^\\d+$/.test(a) || !/^\\w+$/.test(b)) return /re/g",
        'string:/start/ | punctuation:. | function:test | punctuation:( | punctuation:) | punctuation:; | keyword:if | punctuation:( | operator:! | string:/^\\d+$/ | punctuation:. | function:test | punctuation:( | punctuation:) | operator:|| | operator:! | string:/^\\w+$/ | punctuation:. | function:test | punctuation:( | punctuation:) | punctuation:) | keyword:return | string:/re/g',
    ],
    'ts: division after a value is never a regex' => [
        'ts',
        'from / of / type; width! / 2 / scale; i++ / 2 / n; x = y /re/ z; (a) / 2 / b',
        'keyword:from | operator:/ | keyword:of | operator:/ | keyword:type | punctuation:; | operator:! | operator:/ | number:2 | operator:/ | punctuation:; | operator:++ | operator:/ | number:2 | operator:/ | punctuation:; | operator:= | operator:/ | operator:/ | punctuation:; | punctuation:( | punctuation:) | operator:/ | number:2 | operator:/',
    ],
    'jsx: a slash in element text is text, not a regex or an operator' => [
        'jsx',
        '<span>{done} / {total}</span>',
        'punctuation:< | tag:span | punctuation:> | punctuation:{ | punctuation:} | punctuation:{ | punctuation:} | punctuation:</ | tag:span | punctuation:>',
    ],
    'js: a regex never crosses a line; a backslash continues a string onto the next' => [
        'js',
        "x = /ab\\\n/; s = 'x\\\ny'; n = x-1",
        "operator:= | operator:/ | operator:/ | punctuation:; | operator:= | string:'x\\\ny' | punctuation:; | operator:= | operator:- | number:1",
    ],
    'ts: template strings and regex literals work as in js' => [
        'ts',
        "const t = `a\n\${b}`; t.match(/x/)",
        "keyword:const | operator:= | string:`a\n\${b}` | punctuation:; | punctuation:. | function:match | punctuation:( | string:/x/ | punctuation:)",
    ],
    'dart: double-quoted triple strings, spaced calls, empty block comment, radix numbers' => [
        'dart',
        "var s = \"\"\"a\nb\"\"\"; foo (1); /**/ 0b101 0x 1. ",
        "keyword:var | operator:= | string:\"\"\"a\nb\"\"\" | punctuation:; | function:foo | punctuation:( | number:1 | punctuation:) | punctuation:; | comment:/**/ | number:0b101 | number:0 | number:1 | punctuation:.",
    ],
    'css: hex colors are one number, id selectors are not; an unquoted url() is one string' => [
        'css',
        'a { color: #1e90ff; border-color: #ABC; background: url(img/*.png) #0d1117; src: url("a.png"); } #fed, div #add { }',
        'punctuation:{ | property:color | punctuation:: | number:#1e90ff | punctuation:; | property:border-color | punctuation:: | number:#ABC | punctuation:; | property:background | punctuation:: | function:url | punctuation:( | string:img/*.png | punctuation:) | number:#0d1117 | punctuation:; | punctuation:: | function:url | punctuation:( | string:"a.png" | punctuation:) | punctuation:; | punctuation:} | punctuation:# | punctuation:, | punctuation:# | punctuation:{ | punctuation:}',
    ],
    'css: a word that is both a property and a value is classified by position' => [
        'css',
        'a { display: flex; flex: 1; float: left; left : 0; transition: color .2s; }',
        'punctuation:{ | property:display | punctuation:: | constant:flex | punctuation:; | property:flex | punctuation:: | number:1 | punctuation:; | property:float | punctuation:: | constant:left | punctuation:; | property:left | punctuation:: | number:0 | punctuation:; | property:transition | punctuation:: | property:color | number:.2s | punctuation:; | punctuation:}',
    ],
    'css: a negative number may start with a dot' => [
        'css',
        'a { margin: -.5em; }',
        'punctuation:{ | property:margin | punctuation:: | number:-.5em | punctuation:; | punctuation:}',
    ],
    'js: an escaped delimiter does not end a string, single-line or multi-line' => [
        'js',
        "a = 'it\\'s'; b = `x\\`y`; c",
        "operator:= | string:'it\\'s' | punctuation:; | operator:= | string:`x\\`y` | punctuation:;",
    ],
    'ts: type-system keywords and primitive types' => [
        'ts',
        'interface P { x: number; y: Array<string> }',
        'keyword:interface | type:P | punctuation:{ | operator:: | type:number | punctuation:; | operator:: | type:Array | operator:< | type:string | operator:> | punctuation:}',
    ],
    'jsx: a self-closing element with an expression attribute' => [
        'jsx',
        'const a = <Foo bar={x} />;',
        'keyword:const | operator:= | punctuation:< | tag:Foo | attr-name:bar | operator:= | punctuation:{ | punctuation:} | punctuation:/> | punctuation:;',
    ],
    'jsx: nested elements, text, attributes and expressions that contain elements' => [
        'jsx',
        "return (\n  <div className=\"a\" onClick={() => go(1)} {...rest}>\n    Hi {user.name}, <b>bold</b> & {list.map((x) => <Item key={x.id} v='1' />)}\n  </div>\n);",
        "keyword:return | punctuation:( | punctuation:< | tag:div | attr-name:className | operator:= | attr-value:\"a\" | attr-name:onClick | operator:= | punctuation:{ | punctuation:( | punctuation:) | operator:=> | function:go | punctuation:( | number:1 | punctuation:) | punctuation:} | punctuation:{ | punctuation:. | punctuation:. | punctuation:. | punctuation:} | punctuation:> | punctuation:{ | punctuation:. | punctuation:} | punctuation:< | tag:b | punctuation:> | punctuation:</ | tag:b | punctuation:> | punctuation:{ | punctuation:. | function:map | punctuation:( | punctuation:( | punctuation:) | operator:=> | punctuation:< | tag:Item | attr-name:key | operator:= | punctuation:{ | punctuation:. | punctuation:} | attr-name:v | operator:= | attr-value:'1' | punctuation:/> | punctuation:) | punctuation:} | punctuation:</ | tag:div | punctuation:> | punctuation:) | punctuation:;",
    ],
    'jsx: fragments, dotted names, comparisons that are not elements, a brace inside a string' => [
        'jsx',
        'const f = () => <><A.B data-x="1"/>text</>; if (a < b && c > d) x = y<z; const s = "}" + <i>{"}"}</i>',
        'keyword:const | operator:= | punctuation:( | punctuation:) | operator:=> | punctuation:< | punctuation:> | punctuation:< | tag:A.B | attr-name:data-x | operator:= | attr-value:"1" | punctuation:/> | punctuation:</ | punctuation:> | punctuation:; | keyword:if | punctuation:( | operator:< | operator:&& | operator:> | punctuation:) | operator:= | operator:< | punctuation:; | keyword:const | operator:= | string:"}" | operator:+ | punctuation:< | tag:i | punctuation:> | punctuation:{ | string:"}" | punctuation:} | punctuation:</ | tag:i | punctuation:>',
    ],
    'tsx: generics stay operators and types; an element after a ternary is an element' => [
        'tsx',
        'function id<T>(x: T): Array<T> { return x as T; } const n = a < 3 ? <p>lt</p> : null',
        'keyword:function | operator:< | type:T | operator:> | punctuation:( | operator:: | type:T | punctuation:) | operator:: | type:Array | operator:< | type:T | operator:> | punctuation:{ | keyword:return | keyword:as | type:T | punctuation:; | punctuation:} | keyword:const | operator:= | operator:< | number:3 | operator:? | punctuation:< | tag:p | punctuation:> | punctuation:</ | tag:p | punctuation:> | operator:: | constant:null',
    ],
    'ts: without jsx, an angle bracket in value position is still an operator' => [
        'ts',
        'const a = <T>x;',
        'keyword:const | operator:= | operator:< | type:T | operator:> | punctuation:;',
    ],
    'css: at-rules, properties, constants, units and negative numbers' => [
        'css',
        '@media (min-width: 8px) { .a-b > p { color: red; margin-top: -8px !important; } }',
        'keyword:@media | punctuation:( | property:min-width | punctuation:: | number:8px | punctuation:) | punctuation:{ | punctuation:. | operator:> | punctuation:{ | property:color | punctuation:: | constant:red | punctuation:; | property:margin-top | punctuation:: | number:-8px | keyword:!important | punctuation:; | punctuation:} | punctuation:}',
    ],
    'css: functions, percentages, fractions and strings' => [
        'css',
        'a { width: calc(100% - 1.5rem); grid: 1fr 2fr; content: "x"; } /* c */',
        'punctuation:{ | property:width | punctuation:: | function:calc | punctuation:( | number:100% | number:1.5rem | punctuation:) | punctuation:; | property:grid | punctuation:: | number:1fr | number:2fr | punctuation:; | property:content | punctuation:: | string:"x" | punctuation:; | punctuation:} | comment:/* c */',
    ],
    'dart: doc lines and triple-quoted strings' => [
        'dart',
        "/// doc\nvoid main() { var s = '''multi\nit's'''; final w = Widget(key: null); }",
        "comment:/// doc | keyword:void | function:main | punctuation:( | punctuation:) | punctuation:{ | keyword:var | operator:= | string:'''multi\nit's''' | punctuation:; | keyword:final | operator:= | type:Widget | punctuation:( | operator:: | constant:null | punctuation:) | punctuation:; | punctuation:}",
    ],
]);

test('a language can be added from plain data, with every option honored', function () {
    $registry = new LanguageRegistry();
    $registry->register(
        'toy',
        new KeywordGrammar(GrammarConfig::fromArray([
            'keywords' => ['SELECT', 'from'],
            'builtins' => ['count'],
            'lineComments' => ['--'],
            'blockComments' => [],
            'docComment' => null,
            'stringDelimiters' => ["'"],
            'escape' => '',
            'caseSensitive' => false,
            'functionCalls' => false,
            'numberSuffixes' => '',
        ])),
    );

    $tokens = [];
    foreach (new Highlighter($registry)->tokens("select COUNT(x), other(1f) FROM t -- note\n'a\\' /* b", 'toy') as $token) {
        if (trim($token->text) === '') {
            continue;
        }

        $tokens[] = $token->kind->value . ':' . $token->text;
    }

    expect(implode(' | ', $tokens))
        ->toBe(
            "keyword:select | function:COUNT | punctuation:( | plain:x | punctuation:) | punctuation:, | plain:other | punctuation:( | number:1 | plain:f | punctuation:) | keyword:FROM | plain:t | comment:-- note | string:'a\\' | operator:/* | plain:b",
        );
});

test('jsx element text is plain, and an unclosed element runs to the end without losing text', function () {
    expect(runs('jsx', 'x = <p>if (a) return 1</p>'))
        ->toContain('plain:if (a) return 1')
        ->and(implode('', array_map(static fn (string $run): string => substr($run, strpos($run, ':') + 1), runs('jsx', '<div>unclosed {a <b'))))
        ->toBe('<div>unclosed {a <b');
});
