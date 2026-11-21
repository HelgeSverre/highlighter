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
    'python: decorators, docstrings, string prefixes, builtins and number forms' => [
        'python',
        "@cache\ndef area(r: float = 1e3) -> None:\n    \"\"\"Doc\n    string.\"\"\"\n    print(f\"{r}\", rb'\\d', len(xs), 0x1F, 1_000, 3j)  # c",
        "operator:@ | keyword:def | function:area | punctuation:( | operator:: | type:float | operator:= | number:1e3 | punctuation:) | operator:-> | constant:None | operator:: | string:\"\"\"Doc\n    string.\"\"\" | function:print | punctuation:( | string:\"{r}\" | punctuation:, | string:'\\d' | punctuation:, | function:len | punctuation:( | punctuation:) | punctuation:, | number:0x1F | punctuation:, | number:1_000 | punctuation:, | number:3j | punctuation:) | comment:# c",
    ],
    'python: an open string stops at the line break; a triple-quoted one runs on; a member is not a keyword' => [
        'python',
        "x = 'open\nm = re.match(p, s) is not None\ny = '''a\nb",
        "operator:= | string:'open | operator:= | punctuation:. | function:match | punctuation:( | punctuation:, | punctuation:) | keyword:is | keyword:not | constant:None | operator:= | string:'''a\nb",
    ],
    'python: capitalized names are types, and keywords read case-sensitively' => [
        'python',
        "class Foo(Base): pass\\nraise ValueError(None) if True else none",
        'keyword:class | type:Foo | punctuation:( | type:Base | punctuation:) | operator:: | keyword:pass | type:ValueError | punctuation:( | constant:None | punctuation:) | keyword:if | constant:True | keyword:else',
    ],
    'go: declarations, short assignment, runes, raw strings, imaginary numbers' => [
        'go',
        "func (s *Server) Run(n int) error {\n\tx := `raw\n\"str\"`\n\treturn fmt.Errorf(\"e %d\", len(x)+2i, 'a', nil) // c\n}",
        "keyword:func | punctuation:( | operator:* | punctuation:) | function:Run | punctuation:( | type:int | punctuation:) | type:error | punctuation:{ | operator::= | string:`raw\n\"str\"` | keyword:return | punctuation:. | function:Errorf | punctuation:( | string:\"e %d\" | punctuation:, | function:len | punctuation:( | punctuation:) | operator:+ | number:2i | punctuation:, | string:'a' | punctuation:, | constant:nil | punctuation:) | comment:// c | punctuation:}",
    ],
    'go: a raw string has no escapes, so a trailing backslash does not hide its closing backtick' => [
        'go',
        'p := `C:\\`; q := "x\\"y"',
        'operator::= | string:`C:\\` | punctuation:; | operator::= | string:"x\\"y"',
    ],
    'go: channels, generics and block comments' => [
        'go',
        "/* b */ type Box[T any] struct{ ch chan<- T }\ngo func() { defer close(done) }()",
        'comment:/* b */ | keyword:type | punctuation:[ | type:any | punctuation:] | keyword:struct | punctuation:{ | keyword:chan | operator:<- | punctuation:} | keyword:go | keyword:func | punctuation:( | punctuation:) | punctuation:{ | keyword:defer | function:close | punctuation:( | punctuation:) | punctuation:} | punctuation:( | punctuation:)',
    ],
    'rust: lifetimes versus character literals' => [
        'rust',
        "fn f<'a>(x: &'a str) -> &'static str { let c = ['x', '\\n', '\\u{1F600}', 'é', '\\'']; 'outer: loop { break 'outer; } }",
        "keyword:fn | operator:< | annotation:'a | operator:> | punctuation:( | operator:: | operator:& | annotation:'a | type:str | punctuation:) | operator:-> | operator:& | annotation:'static | type:str | punctuation:{ | keyword:let | operator:= | punctuation:[ | string:'x' | punctuation:, | string:'\\n' | punctuation:, | string:'\\u{1F600}' | punctuation:, | string:'é' | punctuation:, | string:'\\'' | punctuation:] | punctuation:; | annotation:'outer | operator:: | keyword:loop | punctuation:{ | keyword:break | annotation:'outer | punctuation:; | punctuation:} | punctuation:}",
    ],
    'rust: raw strings, macros, attributes, numeric suffixes and doc comments' => [
        'rust',
        "/// Doc\n#[derive(Debug)]\nlet s = r#\"a \"q\" b\"#; let t = r\"c\\\"; println!(\"{}\", vec![1u8, 2.5f64, 0xFF_u32]); x != y; /** d */ //! inner",
        "comment:/// Doc | punctuation:# | punctuation:[ | function:derive | punctuation:( | type:Debug | punctuation:) | punctuation:] | keyword:let | operator:= | string:r#\"a \"q\" b\"# | punctuation:; | keyword:let | operator:= | string:r\"c\\\" | punctuation:; | function:println | operator:! | punctuation:( | string:\"{}\" | punctuation:, | function:vec | operator:! | punctuation:[ | number:1u8 | punctuation:, | number:2.5f64 | punctuation:, | number:0xFF_u32 | punctuation:] | punctuation:) | punctuation:; | operator:!= | punctuation:; | doc-comment:/** d */ | comment://! inner",
    ],
    'rust: a string spans lines; an open quote, raw string or label at the end of input' => [
        'rust',
        "let s = \"a\nb\"; br\"x\"; r##\"open\"# '",
        "keyword:let | operator:= | string:\"a\nb\" | punctuation:; | string:\"x\" | punctuation:; | string:r##\"open\"# '",
    ],
    'sql: keywords in any case, quoted identifiers, escaped quotes, comments' => [
        'sql',
        "SELECT u.id, COUNT(*) AS n FROM `users` u left join \"Orders\" o ON o.uid = u.id WHERE name = 'it\\'s' AND x IS NOT NULL -- c\n/* b */",
        "keyword:SELECT | punctuation:. | punctuation:, | function:COUNT | punctuation:( | operator:* | punctuation:) | keyword:AS | keyword:FROM | string:`users` | keyword:left | keyword:join | string:\"Orders\" | keyword:ON | punctuation:. | operator:= | punctuation:. | keyword:WHERE | operator:= | string:'it\\'s' | keyword:AND | keyword:IS | keyword:NOT | constant:NULL | comment:-- c | comment:/* b */",
    ],
    'sql: types and listed functions are highlighted; a table name before a parenthesis is not a call' => [
        'sql',
        "create table t (id BIGINT primary key, v varchar(20) default 'a'); select my_fn(1), coalesce(v, 1.5) from t limit 10",
        "keyword:create | keyword:table | punctuation:( | type:BIGINT | keyword:primary | keyword:key | punctuation:, | type:varchar | punctuation:( | number:20 | punctuation:) | keyword:default | string:'a' | punctuation:) | punctuation:; | keyword:select | punctuation:( | number:1 | punctuation:) | punctuation:, | function:coalesce | punctuation:( | punctuation:, | number:1.5 | punctuation:) | keyword:from | keyword:limit | number:10",
    ],
    'jsx: a generic arrow function is not an element; an element with an extends attribute is' => [
        'jsx',
        'const a = <T,>(x: T) => x; const b = <T extends object>(x: T) => x; const c = <T = unknown>(x: T) => x; const d = <T extends>y</T>; const e = <Foo extends="a" />',
        'keyword:const | operator:= | operator:< | type:T | punctuation:, | operator:> | punctuation:( | operator:: | type:T | punctuation:) | operator:=> | punctuation:; | keyword:const | operator:= | operator:< | type:T | keyword:extends | type:object | operator:> | punctuation:( | operator:: | type:T | punctuation:) | operator:=> | punctuation:; | keyword:const | operator:= | operator:< | type:T | operator:= | type:unknown | operator:> | punctuation:( | operator:: | type:T | punctuation:) | operator:=> | punctuation:; | keyword:const | operator:= | punctuation:< | tag:T | attr-name:extends | punctuation:> | punctuation:</ | tag:T | punctuation:> | punctuation:; | keyword:const | operator:= | punctuation:< | tag:Foo | attr-name:extends | operator:= | attr-value:"a" | punctuation:/>',
    ],
    'rust: a raw string at the very start of the input' => [
        'rust',
        "r\"a\\\" + br#\"b\"#",
        "string:r\"a\\\" | operator:+ | punctuation:# | string:\"b\" | punctuation:#",
    ],
    'css: hex colors have 3, 4, 6 or 8 digits; an id at the start of the input is a selector' => [
        'css',
        '#fed, a { color: #abcd; b: #abcdef12 #abcde #ab; }',
        'punctuation:# | punctuation:, | punctuation:{ | property:color | punctuation:: | number:#abcd | punctuation:; | punctuation:: | number:#abcdef12 | punctuation:# | punctuation:# | punctuation:; | punctuation:}',
    ],
    'css: a quoted url is an ordinary string, and an open url( at the end of input is harmless' => [
        'css',
        'a{b:url("x/*.png")} url(',
        'punctuation:{ | punctuation:: | function:url | punctuation:( | string:"x/*.png" | punctuation:) | punctuation:} | function:url | punctuation:(',
    ],
    'js: a slash with no closing slash on the line is a division, also at the end of input' => [
        'js',
        "a = /b\nc = 0 / 0",
        'operator:= | operator:/ | operator:= | number:0 | operator:/ | number:0',
    ],
    'js: a zero, an exponent marker and a dot at the very end of the input' => [
        'js',
        'x = 1e',
        'operator:= | number:1',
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
