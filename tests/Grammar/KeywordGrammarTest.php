<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\GrammarConfig;
use HelgeSverre\Highlighter\Grammar\KeywordGrammar;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Language\Configs;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

test('config-driven languages tokenize', function (string $language, string $code, string $expected) {
    expect(tokens($language, $code))->toBe($expected);
})->with([
    'js: keywords, numbers, comments, a multi-line template string' => [
        'js',
        "const x = 0xFF; // c\nfunction foo(a) { return `t\n\${a}`; } /* b */ /** d */",
        "keyword:const | operator:= | number:0xFF | punctuation:; | comment:// c | keyword:function | function-definition:foo | punctuation:( | parameter:a | punctuation:) | punctuation:{ | keyword:return | string:`t\n | punctuation:\${ | punctuation:} | string:` | punctuation:; | punctuation:} | comment:/* b */ | doc-comment:/** d */",
    ],
    'js: capitalized names are types; a member named like a keyword is not one' => [
        'js',
        'new Widget(); map.get(k); get x() {}',
        'keyword:new | type:Widget | punctuation:( | punctuation:) | punctuation:; | punctuation:. | function:get | punctuation:( | punctuation:) | punctuation:; | keyword:get | function-definition:x | punctuation:( | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'js: regex literals versus division' => [
        'js',
        "s.replace(/'\\/[/]/g, x); a = b / c / d; if (/re/.test(y)) {}",
        "punctuation:. | function:replace | punctuation:( | string:/ | string-escape:\\/ | punctuation:[ | punctuation:] | string:/g | punctuation:, | punctuation:) | punctuation:; | operator:= | operator:/ | operator:/ | punctuation:; | keyword:if | punctuation:( | string:/ | string:/ | punctuation:. | function:test | punctuation:( | punctuation:) | punctuation:) | punctuation:{ | punctuation:}",
    ],
    'js: operators stop at comments; an open string stops at the line break' => [
        'js',
        "x = a =>/* c */ b; y *=// note\nz = 'open\nlet w = 1.5e-3 + 10n + .5",
        "operator:= | parameter:a | operator:=> | comment:/* c */ | punctuation:; | operator:*= | comment:// note | operator:= | string:'open | keyword:let | operator:= | number:1.5e-3 | operator:+ | number:10n | operator:+ | number:.5",
    ],
    'js: a keyword after a comment or a spread stays a keyword; only a real member is demoted' => [
        'js',
        "// Done.\nreturn s; [...new Set(b)]; a.return",
        'comment:// Done. | keyword:return | punctuation:; | punctuation:[ | punctuation:. | punctuation:. | punctuation:. | keyword:new | type:Set | punctuation:( | punctuation:) | punctuation:] | punctuation:; | punctuation:. | property:return',
    ],
    'js: a regex glued to an operator, at the start of input, and after a keyword' => [
        'js',
        "/start/.test(s); if (!/^\\d+$/.test(a) || !/^\\w+$/.test(b)) return /re/g",
        'string:/ | string:/ | punctuation:. | function:test | punctuation:( | punctuation:) | punctuation:; | keyword:if | punctuation:( | operator:! | string:/ | keyword:^ | string-escape:\\d | operator:+ | keyword:$ | string:/ | punctuation:. | function:test | punctuation:( | punctuation:) | operator:|| | operator:! | string:/ | keyword:^ | string-escape:\\w | operator:+ | keyword:$ | string:/ | punctuation:. | function:test | punctuation:( | punctuation:) | punctuation:) | keyword:return | string:/ | string:/g',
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
        "keyword:const | operator:= | string:`a\n | punctuation:\${ | punctuation:} | string:` | punctuation:; | punctuation:. | function:match | punctuation:( | string:/ | string:/ | punctuation:)",
    ],
    'dart: double-quoted triple strings, spaced calls, empty block comment, radix numbers' => [
        'dart',
        "var s = \"\"\"a\nb\"\"\"; foo (1); /**/ 0b101 0x 1. ",
        "keyword:var | operator:= | string:\"\"\"a\nb\"\"\" | punctuation:; | function:foo | punctuation:( | number:1 | punctuation:) | punctuation:; | comment:/**/ | number:0b101 | number:0 | number:1 | punctuation:.",
    ],
    'css: hex colors are one number, id selectors are not; an unquoted url() is one string' => [
        'css',
        'a { color: #1e90ff; border-color: #ABC; background: url(img/*.png) #0d1117; src: url("a.png"); } #fed, div #add { }',
        'tag:a | punctuation:{ | property:color | punctuation:: | number:#1e90ff | punctuation:; | property:border-color | punctuation:: | number:#ABC | punctuation:; | property:background | punctuation:: | function:url | punctuation:( | string:img/*.png | punctuation:) | number:#0d1117 | punctuation:; | property:src | punctuation:: | function:url | punctuation:( | string:"a.png" | punctuation:) | punctuation:; | punctuation:} | punctuation:# | tag:fed | punctuation:, | tag:div | punctuation:# | tag:add | punctuation:{ | punctuation:}',
    ],
    'css: a word that is both a property and a value is classified by position' => [
        'css',
        'a { display: flex; flex: 1; float: left; left : 0; transition: color .2s; }',
        'tag:a | punctuation:{ | property:display | punctuation:: | constant:flex | punctuation:; | property:flex | punctuation:: | number:1 | punctuation:; | property:float | punctuation:: | constant:left | punctuation:; | property:left | punctuation:: | number:0 | punctuation:; | property:transition | punctuation:: | property:color | number:.2s | punctuation:; | punctuation:}',
    ],
    'css: a negative number may start with a dot' => [
        'css',
        'a { margin: -.5em; }',
        'tag:a | punctuation:{ | property:margin | punctuation:: | number:-.5em | punctuation:; | punctuation:}',
    ],
    'js: an escaped delimiter does not end a string, single-line or multi-line' => [
        'js',
        "a = 'it\\'s'; b = `x\\`y`; c",
        "operator:= | string:'it | string-escape:\\' | string:s' | punctuation:; | operator:= | string:`x | string-escape:\\` | string:y` | punctuation:;",
    ],
    'ts: type-system keywords and primitive types' => [
        'ts',
        'interface P { x: number; y: Array<string> }',
        'keyword:interface | type:P | punctuation:{ | property:x | operator:: | type:number | punctuation:; | property:y | operator:: | type:Array | operator:< | type:string | operator:> | punctuation:}',
    ],
    'jsx: a self-closing element with an expression attribute' => [
        'jsx',
        'const a = <Foo bar={x} />;',
        'keyword:const | operator:= | punctuation:< | tag:Foo | attr-name:bar | operator:= | punctuation:{ | punctuation:} | punctuation:/> | punctuation:;',
    ],
    'jsx: nested elements, text, attributes and expressions that contain elements' => [
        'jsx',
        "return (\n  <div className=\"a\" onClick={() => go(1)} {...rest}>\n    Hi {user.name}, <b>bold</b> & {list.map((x) => <Item key={x.id} v='1' />)}\n  </div>\n);",
        "keyword:return | punctuation:( | punctuation:< | tag:div | attr-name:className | operator:= | attr-value:\"a\" | attr-name:onClick | operator:= | punctuation:{ | punctuation:( | punctuation:) | operator:=> | function:go | punctuation:( | number:1 | punctuation:) | punctuation:} | punctuation:{ | punctuation:. | punctuation:. | punctuation:. | punctuation:} | punctuation:> | punctuation:{ | punctuation:. | property:name | punctuation:} | punctuation:< | tag:b | punctuation:> | punctuation:</ | tag:b | punctuation:> | punctuation:{ | punctuation:. | function:map | punctuation:( | punctuation:( | parameter:x | punctuation:) | operator:=> | punctuation:< | tag:Item | attr-name:key | operator:= | punctuation:{ | punctuation:. | property:id | punctuation:} | attr-name:v | operator:= | attr-value:'1' | punctuation:/> | punctuation:) | punctuation:} | punctuation:</ | tag:div | punctuation:> | punctuation:) | punctuation:;",
    ],
    'jsx: fragments, dotted names, comparisons that are not elements, a brace inside a string' => [
        'jsx',
        'const f = () => <><A.B data-x="1"/>text</>; if (a < b && c > d) x = y<z; const s = "}" + <i>{"}"}</i>',
        'keyword:const | operator:= | punctuation:( | punctuation:) | operator:=> | punctuation:< | punctuation:> | punctuation:< | tag:A.B | attr-name:data-x | operator:= | attr-value:"1" | punctuation:/> | punctuation:</ | punctuation:> | punctuation:; | keyword:if | punctuation:( | operator:< | operator:&& | operator:> | punctuation:) | operator:= | operator:< | punctuation:; | keyword:const | operator:= | string:"}" | operator:+ | punctuation:< | tag:i | punctuation:> | punctuation:{ | string:"}" | punctuation:} | punctuation:</ | tag:i | punctuation:>',
    ],
    'tsx: generics stay operators and types; an element after a ternary is an element' => [
        'tsx',
        'function id<T>(x: T): Array<T> { return x as T; } const n = a < 3 ? <p>lt</p> : null',
        'keyword:function | function-definition:id | operator:< | type:T | operator:> | punctuation:( | parameter:x | operator:: | type:T | punctuation:) | operator:: | type:Array | operator:< | type:T | operator:> | punctuation:{ | keyword:return | keyword:as | type:T | punctuation:; | punctuation:} | keyword:const | operator:= | operator:< | number:3 | operator:? | punctuation:< | tag:p | punctuation:> | punctuation:</ | tag:p | punctuation:> | operator:: | constant:null',
    ],
    'ts: without jsx, an angle bracket in value position is still an operator' => [
        'ts',
        'const a = <T>x;',
        'keyword:const | operator:= | operator:< | type:T | operator:> | punctuation:;',
    ],
    'css: at-rules, properties, constants, units and negative numbers' => [
        'css',
        '@media (min-width: 8px) { .a-b > p { color: red; margin-top: -8px !important; } }',
        'keyword:@media | punctuation:( | property:min-width | punctuation:: | number:8px | punctuation:) | punctuation:{ | punctuation:. | tag:a-b | operator:> | tag:p | punctuation:{ | property:color | punctuation:: | constant:red | punctuation:; | property:margin-top | punctuation:: | number:-8px | keyword:!important | punctuation:; | punctuation:} | punctuation:}',
    ],
    'css: functions, percentages, fractions and strings' => [
        'css',
        'a { width: calc(100% - 1.5rem); grid: 1fr 2fr; content: "x"; } /* c */',
        'tag:a | punctuation:{ | property:width | punctuation:: | function:calc | punctuation:( | number:100% | number:1.5rem | punctuation:) | punctuation:; | property:grid | punctuation:: | number:1fr | number:2fr | punctuation:; | property:content | punctuation:: | string:"x" | punctuation:; | punctuation:} | comment:/* c */',
    ],
    'dart: doc lines and triple-quoted strings' => [
        'dart',
        "/// doc\nvoid main() { var s = '''multi\nit's'''; final w = Widget(key: null); }",
        "comment:/// doc | keyword:void | function-definition:main | punctuation:( | punctuation:) | punctuation:{ | keyword:var | operator:= | string:'''multi\nit's''' | punctuation:; | keyword:final | operator:= | type:Widget | punctuation:( | property:key | operator:: | constant:null | punctuation:) | punctuation:; | punctuation:}",
    ],
    'python: decorators, docstrings, string prefixes, builtins and number forms' => [
        'python',
        "@cache\ndef area(r: float = 1e3) -> None:\n    \"\"\"Doc\n    string.\"\"\"\n    print(f\"{r}\", rb'\\d', len(xs), 0x1F, 1_000, 3j)  # c",
        "annotation:@cache | keyword:def | function-definition:area | punctuation:( | parameter:r | operator:: | type:float | operator:= | number:1e3 | punctuation:) | operator:-> | constant:None | operator:: | string:\"\"\"Doc\n    string.\"\"\" | function:print | punctuation:( | string:f\" | punctuation:{ | punctuation:} | string:\" | punctuation:, | string:rb'\\d' | punctuation:, | function:len | punctuation:( | punctuation:) | punctuation:, | number:0x1F | punctuation:, | number:1_000 | punctuation:, | number:3j | punctuation:) | comment:# c",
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
        "keyword:func | punctuation:( | parameter:s | operator:* | punctuation:) | function-definition:Run | punctuation:( | parameter:n | type:int | punctuation:) | type:error | punctuation:{ | operator::= | string:`raw\n\"str\"` | keyword:return | punctuation:. | function:Errorf | punctuation:( | string:\"e %d\" | punctuation:, | function:len | punctuation:( | punctuation:) | operator:+ | number:2i | punctuation:, | string:'a' | punctuation:, | constant:nil | punctuation:) | comment:// c | punctuation:}",
    ],
    'go: a raw string has no escapes, so a trailing backslash does not hide its closing backtick' => [
        'go',
        'p := `C:\\`; q := "x\\"y"',
        'operator::= | string:`C:\\` | punctuation:; | operator::= | string:"x | string-escape:\\" | string:y"',
    ],
    'go: channels, generics and block comments' => [
        'go',
        "/* b */ type Box[T any] struct{ ch chan<- T }\ngo func() { defer close(done) }()",
        'comment:/* b */ | keyword:type | type:Box | punctuation:[ | type:any | punctuation:] | keyword:struct | punctuation:{ | keyword:chan | operator:<- | punctuation:} | keyword:go | keyword:func | punctuation:( | punctuation:) | punctuation:{ | keyword:defer | function:close | punctuation:( | punctuation:) | punctuation:} | punctuation:( | punctuation:)',
    ],
    'rust: lifetimes versus character literals' => [
        'rust',
        "fn f<'a>(x: &'a str) -> &'static str { let c = ['x', '\\n', '\\u{1F600}', 'é', '\\'']; 'outer: loop { break 'outer; } }",
        "keyword:fn | function-definition:f | operator:< | annotation:'a | operator:> | punctuation:( | parameter:x | operator:: | operator:& | annotation:'a | type:str | punctuation:) | operator:-> | operator:& | annotation:'static | type:str | punctuation:{ | keyword:let | operator:= | punctuation:[ | string:'x' | punctuation:, | string:'\\n' | punctuation:, | string:'\\u{1F600}' | punctuation:, | string:'é' | punctuation:, | string:'\\'' | punctuation:] | punctuation:; | annotation:'outer | operator:: | keyword:loop | punctuation:{ | keyword:break | annotation:'outer | punctuation:; | punctuation:} | punctuation:}",
    ],
    'rust: raw strings, macros, attributes, numeric suffixes and doc comments' => [
        'rust',
        "/// Doc\n#[derive(Debug)]\nlet s = r#\"a \"q\" b\"#; let t = r\"c\\\"; println!(\"{}\", vec![1u8, 2.5f64, 0xFF_u32]); x != y; /** d */ //! inner",
        "doc-comment:/// Doc | annotation:#[derive(Debug)] | keyword:let | operator:= | string:r#\"a \"q\" b\"# | punctuation:; | keyword:let | operator:= | string:r\"c\\\" | punctuation:; | function:println | operator:! | punctuation:( | string:\"{}\" | punctuation:, | function:vec | operator:! | punctuation:[ | number:1u8 | punctuation:, | number:2.5f64 | punctuation:, | number:0xFF_u32 | punctuation:] | punctuation:) | punctuation:; | operator:!= | punctuation:; | doc-comment:/** d */ | doc-comment://! inner",
    ],
    'rust: three slashes and a bang open doc comments, four slashes a plain one' => [
        'rust',
        "//// rule\n/// outer\n//! inner\n//!/ still inner\n// plain\nfn f() {}",
        'comment://// rule | doc-comment:/// outer | doc-comment://! inner | doc-comment://!/ still inner | comment:// plain | keyword:fn | function-definition:f | punctuation:( | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'rust: a string spans lines; an open quote, raw string or label at the end of input' => [
        'rust',
        "let s = \"a\nb\"; br\"x\"; r##\"open\"# '",
        "keyword:let | operator:= | string:\"a\nb\" | punctuation:; | string:\"x\" | punctuation:; | string:r##\"open\"# '",
    ],
    'sql: keywords in any case, quoted identifiers, escaped quotes, comments' => [
        'sql',
        "SELECT u.id, COUNT(*) AS n FROM `users` u left join \"Orders\" o ON o.uid = u.id WHERE name = 'it\\'s' AND x IS NOT NULL -- c\n/* b */",
        "keyword:SELECT | type:u | punctuation:. | property:id | punctuation:, | function:COUNT | punctuation:( | operator:* | punctuation:) | keyword:AS | property:n | keyword:FROM | string:`users` | property:u | keyword:left | keyword:join | string:\"Orders\" | property:o | keyword:ON | type:o | punctuation:. | property:uid | operator:= | type:u | punctuation:. | property:id | keyword:WHERE | property:name | operator:= | string:'it | string-escape:\\' | string:s' | keyword:AND | property:x | keyword:IS | keyword:NOT | constant:NULL | comment:-- c | comment:/* b */",
    ],
    'sql: types and listed functions are highlighted; a table name before a parenthesis is not a call' => [
        'sql',
        "create table t (id BIGINT primary key, v varchar(20) default 'a'); select my_fn(1), coalesce(v, 1.5) from t limit 10",
        "keyword:create | keyword:table | type:t | punctuation:( | property:id | type:BIGINT | keyword:primary | keyword:key | punctuation:, | property:v | type:varchar | punctuation:( | number:20 | punctuation:) | keyword:default | string:'a' | punctuation:) | punctuation:; | keyword:select | function:my_fn | punctuation:( | number:1 | punctuation:) | punctuation:, | function:coalesce | punctuation:( | property:v | punctuation:, | number:1.5 | punctuation:) | keyword:from | property:t | keyword:limit | number:10",
    ],
    'jsx: a generic arrow function is not an element; an element with an extends attribute is' => [
        'jsx',
        'const a = <T,>(x: T) => x; const b = <T extends object>(x: T) => x; const c = <T = unknown>(x: T) => x; const d = <T extends>y</T>; const e = <Foo extends="a" />',
        'keyword:const | operator:= | operator:< | type:T | punctuation:, | operator:> | punctuation:( | parameter:x | operator:: | type:T | punctuation:) | operator:=> | punctuation:; | keyword:const | operator:= | operator:< | type:T | keyword:extends | type:object | operator:> | punctuation:( | parameter:x | operator:: | type:T | punctuation:) | operator:=> | punctuation:; | keyword:const | operator:= | operator:< | type:T | operator:= | type:unknown | operator:> | punctuation:( | parameter:x | operator:: | type:T | punctuation:) | operator:=> | punctuation:; | keyword:const | operator:= | punctuation:< | tag:T | attr-name:extends | punctuation:> | punctuation:</ | tag:T | punctuation:> | punctuation:; | keyword:const | operator:= | punctuation:< | tag:Foo | attr-name:extends | operator:= | attr-value:"a" | punctuation:/>',
    ],
    'rust: a raw string at the very start of the input' => [
        'rust',
        "r\"a\\\" + br#\"b\"#",
        "string:r\"a\\\" | operator:+ | punctuation:# | string:\"b\" | punctuation:#",
    ],
    'css: hex colors have 3, 4, 6 or 8 digits; an id at the start of the input is a selector' => [
        'css',
        '#fed, a { color: #abcd; b: #abcdef12 #abcde #ab; }',
        'punctuation:# | tag:fed | punctuation:, | tag:a | punctuation:{ | property:color | punctuation:: | number:#abcd | punctuation:; | property:b | punctuation:: | number:#abcdef12 | punctuation:# | punctuation:# | punctuation:; | punctuation:}',
    ],
    'css: a quoted url is an ordinary string, and an open url( at the end of input is harmless' => [
        'css',
        'a{b:url("x/*.png")} url(',
        'tag:a | punctuation:{ | property:b | punctuation:: | function:url | punctuation:( | string:"x/*.png" | punctuation:) | punctuation:} | function:url | punctuation:(',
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
    'python: match and case are keywords only at the head of their statement' => [
        'python',
        "match = ORDER.match(line)\nif match is None: pass\nname = match[\"c\"]\nmatch command:\n    case [\"go\", x]:  # move\n        case = 1\n    case _:\n        match(a, b)\nmatch (a, b):\n    pass\nmatch: int = 3",
        'operator:= | constant:ORDER | punctuation:. | function:match | punctuation:( | punctuation:) | keyword:if | keyword:is | constant:None | operator:: | keyword:pass | operator:= | punctuation:[ | string:"c" | punctuation:] | keyword:match | operator:: | keyword:case | punctuation:[ | string:"go" | punctuation:, | punctuation:] | operator:: | comment:# move | operator:= | number:1 | keyword:case | operator:: | function:match | punctuation:( | punctuation:, | punctuation:) | keyword:match | punctuation:( | punctuation:, | punctuation:) | operator:: | keyword:pass | operator:: | type:int | operator:= | number:3',
    ],
    'python: a name without a lowercase letter is a constant; a single capital is still a type' => [
        'python',
        "TAX_RATE = 0.25\nx = Path(A) + T + HTTP2_PORT + Foo.BAR + _PRIVATE",
        'constant:TAX_RATE | operator:= | number:0.25 | operator:= | type:Path | punctuation:( | type:A | punctuation:) | operator:+ | type:T | operator:+ | constant:HTTP2_PORT | operator:+ | type:Foo | punctuation:. | constant:BAR | operator:+',
    ],
    'python: a decorator may be dotted; an at sign after a value is the matrix operator' => [
        'python',
        "@app.route(\"/\")\n@property\ndef f(): return a @ b @c",
        'annotation:@app.route | punctuation:( | string:"/" | punctuation:) | annotation:@property | keyword:def | function-definition:f | punctuation:( | punctuation:) | operator:: | keyword:return | operator:@ | operator:@',
    ],
    'python: argument names before a single equals sign; members that are not called are properties' => [
        'python',
        "sorted(xs, key=len, reverse=True)\ndef f(a, b=2): x = 1; y=2\nf(a == b, c=d,\n  e=1)\nself.orders.append(o.total)",
        'function:sorted | punctuation:( | punctuation:, | variable:key | operator:= | function:len | punctuation:, | variable:reverse | operator:= | constant:True | punctuation:) | keyword:def | function-definition:f | punctuation:( | parameter:a | punctuation:, | parameter:b | operator:= | number:2 | punctuation:) | operator:: | operator:= | number:1 | punctuation:; | operator:= | number:2 | function:f | punctuation:( | operator:== | punctuation:, | variable:c | operator:= | punctuation:, | variable:e | operator:= | number:1 | punctuation:) | constant:self | punctuation:. | property:orders | punctuation:. | function:append | punctuation:( | punctuation:. | property:total | punctuation:)',
    ],
    'js: decorators, properties and optional chaining' => [
        'js',
        "@Component({a: 1}) class A { @Input() name; x = a.b.c(d?.e, f.g); h = i@j }\nobj\n  .prop",
        'annotation:@Component | punctuation:( | punctuation:{ | property:a | operator:: | number:1 | punctuation:} | punctuation:) | keyword:class | type:A | punctuation:{ | annotation:@Input | punctuation:( | punctuation:) | punctuation:; | operator:= | punctuation:. | property:b | punctuation:. | function:c | punctuation:( | operator:? | punctuation:. | property:e | punctuation:, | punctuation:. | property:g | punctuation:) | punctuation:; | operator:= | operator:@ | punctuation:} | punctuation:. | property:prop',
    ],
    'ts: a parameter decorator; a capitalized member is still a type' => [
        'ts',
        'constructor(@Inject(T) private x: X) { this.x.y = p.length; A.B.c }',
        'function-definition:constructor | punctuation:( | annotation:@Inject | punctuation:( | type:T | punctuation:) | keyword:private | parameter:x | operator:: | type:X | punctuation:) | punctuation:{ | keyword:this | punctuation:. | property:x | punctuation:. | property:y | operator:= | punctuation:. | property:length | punctuation:; | type:A | punctuation:. | type:B | punctuation:. | property:c | punctuation:}',
    ],
    'dart: annotations and properties' => [
        'dart',
        "@override\nWidget build(c) => w.child;",
        'annotation:@override | type:Widget | function:build | punctuation:( | punctuation:) | operator:=> | punctuation:. | property:child | punctuation:;',
    ],
    'go: a declared type is a type wherever it appears later, but not as a member or inside a comment' => [
        'go',
        "type entry struct { v int }\nvar e entry = entry{1}; m := map[string]entry{}; x.entry; type ID = string; var i ID\n// type of thing\nfunc (c *Cache) Get() { c.hits++; fmt.Println(c.mu) }",
        'keyword:type | type:entry | keyword:struct | punctuation:{ | type:int | punctuation:} | keyword:var | type:entry | operator:= | type:entry | punctuation:{ | number:1 | punctuation:} | punctuation:; | operator::= | keyword:map | punctuation:[ | type:string | punctuation:] | type:entry | punctuation:{ | punctuation:} | punctuation:; | punctuation:. | property:entry | punctuation:; | keyword:type | type:ID | operator:= | type:string | punctuation:; | keyword:var | type:ID | comment:// type of thing | keyword:func | punctuation:( | parameter:c | operator:* | punctuation:) | function-definition:Get | punctuation:( | punctuation:) | punctuation:{ | punctuation:. | property:hits | operator:++ | punctuation:; | punctuation:. | function:Println | punctuation:( | punctuation:. | property:mu | punctuation:) | punctuation:}',
    ],
    'go: every name in a grouped type declaration is a type' => [
        'go',
        "type (\n\tA int\n)\nvar a A",
        'keyword:type | punctuation:( | type:A | type:int | punctuation:) | keyword:var | type:A',
    ],
    'rust: screaming constants, fields, and await after a dot' => [
        'rust',
        'const MAX_LEN: usize = 8; let v: Vec<T> = self.items.iter().collect(); fut.await; A',
        'keyword:const | constant:MAX_LEN | operator:: | type:usize | operator:= | number:8 | punctuation:; | keyword:let | property:v | operator:: | type:Vec | operator:< | type:T | operator:> | operator:= | keyword:self | punctuation:. | property:items | punctuation:. | function:iter | punctuation:( | punctuation:) | punctuation:. | function:collect | punctuation:( | punctuation:) | punctuation:; | punctuation:. | keyword:await | punctuation:; | type:A',
    ],
    'sql: a dotted column stays plain' => [
        'sql',
        'select o.total from orders o',
        'keyword:select | type:o | punctuation:. | property:total | keyword:from | type:orders | type:o',
    ],
    'css: selectors, custom properties and unlisted property names' => [
        'css',
        ":root {\n  --accent: #4f9dff;\n}\n.card > .title, h1#main:hover::before, a:not(.x) {\n  scroll-behavior: smooth;\n  color: var(--accent);\n  &:focus-visible { outline: none }\n}\nbody{margin:0}\ninput[type=text], ul li { color:red }",
        'punctuation:: | tag:root | punctuation:{ | variable:--accent | punctuation:: | number:#4f9dff | punctuation:; | punctuation:} | punctuation:. | tag:card | operator:> | punctuation:. | tag:title | punctuation:, | tag:h1 | punctuation:# | tag:main | punctuation:: | tag:hover | punctuation:: | punctuation:: | tag:before | punctuation:, | tag:a | punctuation:: | tag:not | punctuation:( | punctuation:. | tag:x | punctuation:) | punctuation:{ | property:scroll-behavior | punctuation:: | punctuation:; | property:color | punctuation:: | function:var | punctuation:( | variable:--accent | punctuation:) | punctuation:; | punctuation:& | punctuation:: | tag:focus-visible | punctuation:{ | property:outline | punctuation:: | constant:none | punctuation:} | punctuation:} | tag:body | punctuation:{ | property:margin | punctuation:: | number:0 | punctuation:} | tag:input | attr-name:type | operator:= | constant:text | punctuation:, | tag:ul | tag:li | punctuation:{ | property:color | punctuation:: | constant:red | punctuation:}',
    ],
    'css: an at-rule prelude holds no selectors; the rules inside it do' => [
        'css',
        "@media (min-width: 768px) and (prefers-color-scheme: dark) { div { display: grid } }\n@keyframes spin { from { opacity: 0 } 50% { top: 1px } }\n@font-face { font-family: \"X\"; src: url(a.woff) }",
        'keyword:@media | punctuation:( | property:min-width | punctuation:: | number:768px | punctuation:) | type:and | punctuation:( | property:prefers-color-scheme | punctuation:: | punctuation:) | punctuation:{ | tag:div | punctuation:{ | property:display | punctuation:: | constant:grid | punctuation:} | punctuation:} | keyword:@keyframes | punctuation:{ | type:from | punctuation:{ | property:opacity | punctuation:: | number:0 | punctuation:} | number:50% | punctuation:{ | property:top | punctuation:: | number:1px | punctuation:} | punctuation:} | keyword:@font-face | punctuation:{ | property:font-family | punctuation:: | string:"X" | punctuation:; | property:src | punctuation:: | function:url | punctuation:( | string:a.woff | punctuation:) | punctuation:}',
    ],
    'css: a declaration left open at the end of input' => [
        'css',
        'a { color: red; b: c',
        'tag:a | punctuation:{ | property:color | punctuation:: | constant:red | punctuation:; | property:b | punctuation::',
    ],
    'ts: a name directly before a colon is a property in a member, parameter, key or index signature' => [
        'ts',
        "interface P {\n  readonly x: number\n  name?: string\n  [key: string]: T\n}\nconst o: P = { x: 0, type: 'a' };\nfunction describe<T extends P>(point: T): string {}",
        'keyword:interface | type:P | punctuation:{ | keyword:readonly | property:x | operator:: | type:number | property:name | operator:?: | type:string | punctuation:[ | property:key | operator:: | type:string | punctuation:] | operator:: | type:T | punctuation:} | keyword:const | property:o | operator:: | type:P | operator:= | punctuation:{ | property:x | operator:: | number:0 | punctuation:, | property:type | operator:: | string:\'a\' | punctuation:} | punctuation:; | keyword:function | function-definition:describe | operator:< | type:T | keyword:extends | type:P | operator:> | punctuation:( | parameter:point | operator:: | type:T | punctuation:) | operator:: | type:string | punctuation:{ | punctuation:}',
    ],
    'ts: a ternary branch, a case label, a capitalized key and default are not properties' => [
        'ts',
        "const v = a ? b : c; const w = cond ?\n  yes :\n  no;\nswitch (k) { case a: break; default: f() }\nlet t = ok ? { a: 1 } : [b]; o = { Foo: 2, default: 1 }",
        'keyword:const | operator:= | operator:? | operator:: | punctuation:; | keyword:const | operator:= | operator:? | operator:: | punctuation:; | keyword:switch | punctuation:( | punctuation:) | punctuation:{ | keyword:case | operator:: | keyword:break | punctuation:; | keyword:default | operator:: | function:f | punctuation:( | punctuation:) | punctuation:} | keyword:let | operator:= | operator:? | punctuation:{ | property:a | operator:: | number:1 | punctuation:} | operator:: | punctuation:[ | punctuation:] | punctuation:; | operator:= | punctuation:{ | property:Foo | operator:: | number:2 | punctuation:, | keyword:default | operator:: | number:1 | punctuation:}',
    ],
    'js: object keys, also when the key is a keyword; a shorthand key and a method are not' => [
        'js',
        "const o = {\n  a: 1,\n  b,\n  get: 3,\n  d() {},\n};",
        'keyword:const | operator:= | punctuation:{ | property:a | operator:: | number:1 | punctuation:, | punctuation:, | property:get | operator:: | number:3 | punctuation:, | function-definition:d | punctuation:( | punctuation:) | punctuation:{ | punctuation:} | punctuation:, | punctuation:} | punctuation:;',
    ],
    'dart: named arguments and map keys; a case label is not one' => [
        'dart',
        'Widget(key: null, child: Text(\'a\')); var m = {a: 1}; switch (x) { case y: break; default: z(); }',
        'type:Widget | punctuation:( | property:key | operator:: | constant:null | punctuation:, | property:child | operator:: | type:Text | punctuation:( | string:\'a\' | punctuation:) | punctuation:) | punctuation:; | keyword:var | operator:= | punctuation:{ | property:a | operator:: | number:1 | punctuation:} | punctuation:; | keyword:switch | punctuation:( | punctuation:) | punctuation:{ | keyword:case | operator:: | keyword:break | punctuation:; | keyword:default | operator:: | function:z | punctuation:( | punctuation:) | punctuation:; | punctuation:}',
    ],
    'rust: a generic function name, parameters and fields; a bound, a path and a called capital name are not' => [
        'rust',
        "pub fn tokenize<'src>(source: &'src str, n: usize) -> R where\n    T: Display,\n{ let p = Point { x: 1, y }; let mut q: i32 = a::b; HTTP::get(); URL(1); MAX }\nstruct S {\n    name: String,\n}",
        'keyword:pub | keyword:fn | function-definition:tokenize | operator:< | annotation:\'src | operator:> | punctuation:( | parameter:source | operator:: | operator:& | annotation:\'src | type:str | punctuation:, | parameter:n | operator:: | type:usize | punctuation:) | operator:-> | type:R | keyword:where | type:T | operator:: | type:Display | punctuation:, | punctuation:{ | keyword:let | operator:= | type:Point | punctuation:{ | property:x | operator:: | number:1 | punctuation:, | punctuation:} | punctuation:; | keyword:let | keyword:mut | property:q | operator:: | type:i32 | operator:= | type:a | operator::: | punctuation:; | type:HTTP | operator::: | function:get | punctuation:( | punctuation:) | punctuation:; | type:URL | punctuation:( | number:1 | punctuation:) | punctuation:; | constant:MAX | punctuation:} | keyword:struct | type:S | punctuation:{ | property:name | operator:: | type:String | punctuation:, | punctuation:}',
    ],
    'go: a generic function name; a type used above its declaration; names in a group, but not fields in a body' => [
        'go',
        "func New[K comparable]() *Cache[K] { return &Cache[K]{m: make(map[K]entry)} }\ntype (\n\tA int\n\tB struct {\n\t\tfield int\n\t}\n)\ntype Cache[K comparable] struct{}\ntype entry struct{}\nvar typed (\n\tnope int\n)",
        'keyword:func | function-definition:New | punctuation:[ | type:comparable | punctuation:] | punctuation:( | punctuation:) | operator:* | type:Cache | punctuation:[ | punctuation:] | punctuation:{ | keyword:return | operator:& | type:Cache | punctuation:[ | punctuation:] | punctuation:{ | property:m | operator:: | function:make | punctuation:( | keyword:map | punctuation:[ | punctuation:] | type:entry | punctuation:) | punctuation:} | punctuation:} | keyword:type | punctuation:( | type:A | type:int | type:B | keyword:struct | punctuation:{ | type:int | punctuation:} | punctuation:) | keyword:type | type:Cache | punctuation:[ | type:comparable | punctuation:] | keyword:struct | punctuation:{ | punctuation:} | keyword:type | type:entry | keyword:struct | punctuation:{ | punctuation:} | keyword:var | function:typed | punctuation:( | type:int | punctuation:)',
    ],
    'python: a called name in capitals is a type' => [
        'python',
        'x = URL(a) + MAX_LEN + API',
        'operator:= | type:URL | punctuation:( | punctuation:) | operator:+ | constant:MAX_LEN | operator:+ | constant:API',
    ],
    'sql: a table is a type where it is named, a qualifier is a type and its column a property; a column named like a table is not' => [
        'sql',
        "select o.total, count(*) as orders from orders o join customers c on c.id = o.customer_id where orders > 1;\nUPDATE Users SET a = 1; insert into logs values (1); create table t (id int references users (id));",
        'keyword:select | type:o | punctuation:. | property:total | punctuation:, | function:count | punctuation:( | operator:* | punctuation:) | keyword:as | property:orders | keyword:from | type:orders | type:o | keyword:join | type:customers | type:c | keyword:on | type:c | punctuation:. | property:id | operator:= | type:o | punctuation:. | property:customer_id | keyword:where | property:orders | operator:> | number:1 | punctuation:; | keyword:UPDATE | type:Users | keyword:SET | property:a | operator:= | number:1 | punctuation:; | keyword:insert | keyword:into | type:logs | keyword:values | punctuation:( | number:1 | punctuation:) | punctuation:; | keyword:create | keyword:table | type:t | punctuation:( | property:id | type:int | keyword:references | type:users | punctuation:( | property:id | punctuation:) | punctuation:) | punctuation:;',
    ],
    'sql: from inside a call declares nothing; a keyword after a declarator is not a table' => [
        'sql',
        'select extract(year from placed_at), substring(name from 2) from (select a from t) x join lateral (select 1) y on true',
        'keyword:select | function:extract | punctuation:( | property:year | keyword:from | property:placed_at | punctuation:) | punctuation:, | function:substring | punctuation:( | property:name | keyword:from | number:2 | punctuation:) | keyword:from | punctuation:( | keyword:select | property:a | keyword:from | type:t | punctuation:) | property:x | keyword:join | keyword:lateral | punctuation:( | keyword:select | number:1 | punctuation:) | property:y | keyword:on | constant:true',
    ],
    'ts: a label before a loop is not a property, on the same line or the next; a key before an object or a call is' => [
        'ts',
        "outer: for (;;) {}\nloop:\nwhile (x) {}\nconst o = { a: { b: 1 }, done: doIt(), format: 'x', dos: 1 }",
        'operator:: | keyword:for | punctuation:( | punctuation:; | punctuation:; | punctuation:) | punctuation:{ | punctuation:} | operator:: | keyword:while | punctuation:( | punctuation:) | punctuation:{ | punctuation:} | keyword:const | operator:= | punctuation:{ | property:a | operator:: | punctuation:{ | property:b | operator:: | number:1 | punctuation:} | punctuation:, | property:done | operator:: | function:doIt | punctuation:( | punctuation:) | punctuation:, | property:format | operator:: | string:\'x\' | punctuation:, | property:dos | operator:: | number:1 | punctuation:}',
    ],
    'go: a declaration inside a block comment declares nothing' => [
        'go',
        "/*\ntype fake struct\n*/\ntype real struct{}\nvar a fake; var b real\n/* type inline int */ type third int\nvar c third",
        "comment:/*\ntype fake struct\n*/ | keyword:type | type:real | keyword:struct | punctuation:{ | punctuation:} | keyword:var | punctuation:; | keyword:var | type:real | comment:/* type inline int */ | keyword:type | type:third | type:int | keyword:var | type:third",
    ],
    'js: a template literal: text, escapes, and each interpolation as code, also nested; an escaped dollar is text' => [
        'js',
        "const t = `a\n\${b} \\n \${f(`x\${y}`, {k: 1})} \\\${no} end`;",
        "keyword:const | operator:= | string:`a\n | punctuation:\${ | punctuation:} | string:  | string-escape:\\n | string:  | punctuation:\${ | function:f | punctuation:( | string:`x | punctuation:\${ | punctuation:} | string:` | punctuation:, | punctuation:{ | property:k | operator:: | number:1 | punctuation:} | punctuation:) | punctuation:} | string:  | string-escape:\\\$ | string:{no} end` | punctuation:;",
    ],
    'js: escape sequences in a single-line string; a backslash before the line break is not one' => [
        'js',
        "s = 'a\\tb\\u{1F600}\\x41\\é\\\n c'; `open \${ x",
        "operator:= | string:'a | string-escape:\\t | string:b | string-escape:\\u{1F600} | string-escape:\\x41 | string-escape:\\é | string:\\\n c' | punctuation:; | string:`open  | punctuation:\${",
    ],
    'python: string prefixes belong to the string; an f-string interpolates, doubled braces are text, r turns escapes off' => [
        'python',
        "print(f\"{r} {{lit}} {c.name:<12} {d['k']!r}\\n\", rb'\\d', F'''multi\n{x}''', u\"a\")\ny = b\"\\x00\"; fr'{a}\\d'; fb = f; rx(\"a\"); f'open {x\nself.z",
        "function:print | punctuation:( | string:f\" | punctuation:{ | punctuation:} | string: {{lit}}  | punctuation:{ | punctuation:. | property:name | operator::< | number:12 | punctuation:} | string:  | punctuation:{ | punctuation:[ | string:'k' | punctuation:] | operator:! | punctuation:} | string-escape:\\n | string:\" | punctuation:, | string:rb'\\d' | punctuation:, | string:F'''multi\n | punctuation:{ | punctuation:} | string:''' | punctuation:, | string:u\"a\" | punctuation:) | operator:= | string:b\" | string-escape:\\x00 | string:\" | punctuation:; | string:fr' | punctuation:{ | punctuation:} | string:\\d' | punctuation:; | operator:= | punctuation:; | function:rx | punctuation:( | string:\"a\" | punctuation:) | punctuation:; | string:f'open  | punctuation:{ | constant:self | punctuation:. | property:z",
    ],
    'go: keyed fields, also capitalized; not a short assignment, a label before a loop or a name in a case list' => [
        'go',
        "p := Point{X: 1, y: 2}; x:=1\nswitch x { case a, b: f() }\nLoop:\n\tfor {}\nselect { case v := <-ch: }",
        'operator::= | punctuation:{ | property:X | operator:: | number:1 | punctuation:, | property:y | operator:: | number:2 | punctuation:} | punctuation:; | operator::= | number:1 | keyword:switch | punctuation:{ | keyword:case | punctuation:, | operator:: | function:f | punctuation:( | punctuation:) | punctuation:} | operator:: | keyword:for | punctuation:{ | punctuation:} | keyword:select | punctuation:{ | keyword:case | operator::= | operator:<- | operator:: | punctuation:}',
    ],
    'go: a declaration inside a raw string or after a comment marker declares nothing; a marker inside a string is not a comment' => [
        'go',
        "s := `\ntype fake struct\n`\n// type nope x\nvar q = \"/* \"\ntype real struct{}\nvar a fake; var b real; var c nope",
        "operator::= | string:`\ntype fake struct\n` | comment:// type nope x | keyword:var | operator:= | string:\"/* \" | keyword:type | type:real | keyword:struct | punctuation:{ | punctuation:} | keyword:var | punctuation:; | keyword:var | type:real | punctuation:; | keyword:var",
    ],
    'rust: attributes are one annotation up to the matching bracket; an open one is punctuation' => [
        'rust',
        "#![allow(dead_code)]\n#[cfg(all(feature = \"a\", not(test)))]\nstruct S; #[ open\nlet a = [1];",
        'annotation:#![allow(dead_code)] | annotation:#[cfg(all(feature = "a", not(test)))] | keyword:struct | type:S | punctuation:; | punctuation:# | punctuation:[ | keyword:let | operator:= | punctuation:[ | number:1 | punctuation:] | punctuation:;',
    ],
    'sql: aliases where they are introduced, bare columns, calls, and an index table' => [
        'sql',
        "select u.id, n from users u join orders as o on o.uid = u.id where my_fn(a) > 1;\ncreate index i on orders (uid); insert into t (a) values (1) on conflict do nothing",
        'keyword:select | type:u | punctuation:. | property:id | punctuation:, | property:n | keyword:from | type:users | type:u | keyword:join | type:orders | keyword:as | type:o | keyword:on | type:o | punctuation:. | property:uid | operator:= | type:u | punctuation:. | property:id | keyword:where | function:my_fn | punctuation:( | property:a | punctuation:) | operator:> | number:1 | punctuation:; | keyword:create | keyword:index | property:i | keyword:on | type:orders | punctuation:( | property:uid | punctuation:) | punctuation:; | keyword:insert | keyword:into | type:t | punctuation:( | property:a | punctuation:) | keyword:values | punctuation:( | number:1 | punctuation:) | keyword:on | keyword:conflict | keyword:do | keyword:nothing',
    ],
    'ts: a capitalized key is a property; between case and its colon nothing is' => [
        'ts',
        "switch (k) { case a: case B: break }\nconst m = { GET: 1, post: 2 };",
        'keyword:switch | punctuation:( | punctuation:) | punctuation:{ | keyword:case | operator:: | keyword:case | type:B | operator:: | keyword:break | punctuation:} | keyword:const | operator:= | punctuation:{ | property:GET | operator:: | number:1 | punctuation:, | property:post | operator:: | number:2 | punctuation:} | punctuation:;',
    ],
    'java: annotations, text blocks, constants, generics and numeric suffixes' => [
        'java',
        "@Override\npublic final class Box<T extends Item> { static final int MAX = 0x40; long n = 10L; float f = 1.5f;\n  String s = \"\"\"\n    a\\tb\"\"\"; List<T> xs = new ArrayList<>(); char c = 'x'; /** doc */ }",
        "annotation:@Override | keyword:public | keyword:final | keyword:class | type:Box | operator:< | type:T | keyword:extends | type:Item | operator:> | punctuation:{ | keyword:static | keyword:final | type:int | constant:MAX | operator:= | number:0x40 | punctuation:; | type:long | operator:= | number:10L | punctuation:; | type:float | operator:= | number:1.5f | punctuation:; | type:String | operator:= | string:\"\"\"\n    a | string-escape:\\t | string:b\"\"\" | punctuation:; | type:List | operator:< | type:T | operator:> | operator:= | keyword:new | type:ArrayList | operator:<> | punctuation:( | punctuation:) | punctuation:; | type:char | operator:= | string:'x' | punctuation:; | doc-comment:/** doc */ | punctuation:}",
    ],
    'kotlin: typed names, a declared function, string templates and a raw string' => [
        'kotlin',
        "data class Line(val name: String, val price: Double = 1.0)\nfun total(lines: List<Line>): Double = lines.sumOf { it.price }\nval s = \"n: \${lines.size}\\n\"; val r = \"\"\"raw \${x}\"\"\"; when (x) { is Ok -> 1 }",
        'keyword:data | keyword:class | type:Line | punctuation:( | keyword:val | property:name | operator:: | type:String | punctuation:, | keyword:val | property:price | operator:: | type:Double | operator:= | number:1.0 | punctuation:) | keyword:fun | function-definition:total | punctuation:( | parameter:lines | operator:: | type:List | operator:< | type:Line | operator:> | punctuation:) | operator:: | type:Double | operator:= | punctuation:. | property:sumOf | punctuation:{ | punctuation:. | property:price | punctuation:} | keyword:val | operator:= | string:"n:  | punctuation:${ | punctuation:. | property:size | punctuation:} | string-escape:\\n | string:" | punctuation:; | keyword:val | operator:= | string:"""raw  | punctuation:${ | punctuation:} | string:""" | punctuation:; | keyword:when | punctuation:( | punctuation:) | punctuation:{ | keyword:is | type:Ok | operator:-> | number:1 | punctuation:}',
    ],
    'swift: labels, typed names, enum cases with and without a list, attributes' => [
        'swift',
        "struct Point: Equatable { var x: Double }\nenum Shape { case circle(center: Point, radius: Double)\n  case north, south }\n@MainActor func move(to point: Point) -> Double { switch s { case .north: return origin(x: 1) } }",
        'keyword:struct | type:Point | operator:: | type:Equatable | punctuation:{ | keyword:var | property:x | operator:: | type:Double | punctuation:} | keyword:enum | type:Shape | punctuation:{ | keyword:case | function:circle | punctuation:( | property:center | operator:: | type:Point | punctuation:, | property:radius | operator:: | type:Double | punctuation:) | keyword:case | punctuation:, | punctuation:} | annotation:@MainActor | keyword:func | function-definition:move | punctuation:( | parameter:point | operator:: | type:Point | punctuation:) | operator:-> | type:Double | punctuation:{ | keyword:switch | punctuation:{ | keyword:case | punctuation:. | property:north | operator:: | keyword:return | function:origin | punctuation:( | property:x | operator:: | number:1 | punctuation:) | punctuation:} | punctuation:}',
    ],
    'c: preprocessor lines, a header in angle brackets, arrow members, struct names and macros' => [
        'c',
        "#include <stdio.h>\n#include \"ring.h\"\n#define RING_SIZE 64\nstruct ring { uint8_t data[RING_SIZE]; };\nstatic int push(struct ring *r) { return r->count == 0UL ? -1 : r->data[0]; }",
        'keyword:#include | string:<stdio.h> | keyword:#include | string:"ring.h" | keyword:#define | constant:RING_SIZE | number:64 | keyword:struct | type:ring | punctuation:{ | type:uint8_t | punctuation:[ | constant:RING_SIZE | punctuation:] | punctuation:; | punctuation:} | punctuation:; | keyword:static | type:int | function-definition:push | punctuation:( | keyword:struct | type:ring | operator:* | parameter:r | punctuation:) | punctuation:{ | keyword:return | operator:-> | property:count | operator:== | number:0UL | operator:? | operator:- | number:1 | operator:: | operator:-> | property:data | punctuation:[ | number:0 | punctuation:] | punctuation:; | punctuation:}',
    ],
    'cpp: templates, namespaces and paths, classes, nullptr' => [
        'cpp',
        "namespace linalg { template <typename T> class Matrix { public: explicit Matrix(const std::vector<T>& v) noexcept; }; }\nauto* m = new linalg::Matrix<double>(); if (m == nullptr) throw std::runtime_error(\"x\");",
        'keyword:namespace | type:linalg | punctuation:{ | keyword:template | operator:< | keyword:typename | type:T | operator:> | keyword:class | type:Matrix | punctuation:{ | keyword:public | operator:: | keyword:explicit | type:Matrix | punctuation:( | keyword:const | type:std | operator::: | type:vector | operator:< | type:T | operator:>& | punctuation:) | keyword:noexcept | punctuation:; | punctuation:} | punctuation:; | punctuation:} | keyword:auto | operator:* | operator:= | keyword:new | type:linalg | operator::: | type:Matrix | operator:< | type:double | operator:> | punctuation:( | punctuation:) | punctuation:; | keyword:if | punctuation:( | operator:== | constant:nullptr | punctuation:) | keyword:throw | type:std | operator::: | function:runtime_error | punctuation:( | string:"x" | punctuation:) | punctuation:;',
    ],
    'csharp: capitalized methods are calls, new names a type, declared types, members and doc lines' => [
        'csharp',
        "/// <summary>x</summary>\npublic sealed record Invoice(string Number) { public decimal Total => _lines.Sum(l => l.Amount) * 1.25m; }\nvar i = new Invoice(\"1\"); Console.WriteLine(i.Total); return Compute(i);",
        'doc-comment:///  | doc-tag:<summary> | doc-comment:x | doc-tag:</summary> | keyword:public | keyword:sealed | keyword:record | type:Invoice | punctuation:( | type:string | type:Number | punctuation:) | punctuation:{ | keyword:public | type:decimal | type:Total | operator:=> | punctuation:. | function:Sum | punctuation:( | operator:=> | punctuation:. | property:Amount | punctuation:) | operator:* | number:1.25m | punctuation:; | punctuation:} | keyword:var | operator:= | keyword:new | type:Invoice | punctuation:( | string:"1" | punctuation:) | punctuation:; | type:Console | punctuation:. | function:WriteLine | punctuation:( | punctuation:. | property:Total | punctuation:) | punctuation:; | keyword:return | function:Compute | punctuation:( | punctuation:) | punctuation:;',
    ],
    'ruby: symbols, instance and global variables, interpolation, keyword arguments, a regex and a block comment' => [
        'ruby',
        "class Cart\n  attr_reader :items\n  def initialize(currency: :nok) = @items = []\n  def to_s = \"#{@items.size} items\\n\" + 'raw #{x}'\nend\n\$stdout.puts Shop::Cart.new(currency: :eur) if x =~ /^p/ && @@count > MAX\n=begin\nnotes\n=end",
        "keyword:class | type:Cart | keyword:attr_reader | constant::items | keyword:def | function-definition:initialize | punctuation:( | parameter:currency | operator:: | constant::nok | punctuation:) | operator:= | variable:@items | operator:= | punctuation:[ | punctuation:] | keyword:def | function-definition:to_s | operator:= | string:\" | punctuation:#{ | variable:@items | punctuation:. | property:size | punctuation:} | string: items | string-escape:\\n | string:\" | operator:+ | string:'raw #{x}' | keyword:end | variable:\$stdout | punctuation:. | property:puts | type:Shop | operator::: | type:Cart | punctuation:. | function:new | punctuation:( | property:currency | operator:: | constant::eur | punctuation:) | keyword:if | operator:=~ | string:/ | keyword:^ | string:/ | operator:&& | variable:@@count | operator:> | constant:MAX | comment:=begin\nnotes\n=end",
    ],
    'lua: long comments and long strings, methods, builtins and operators' => [
        'lua',
        "--[[ long\ncomment ]] local t = setmetatable({}, Cache) -- line\nfunction Cache:get(key) return self.values[key] ~= nil and #self.order end\nprint([[raw\ntext]], \"a\\n\", 0xFF)",
        "comment:--[[ long\ncomment ]] | keyword:local | operator:= | function:setmetatable | punctuation:( | punctuation:{ | punctuation:} | punctuation:, | punctuation:) | comment:-- line | keyword:function | operator:: | function-definition:get | punctuation:( | parameter:key | punctuation:) | keyword:return | punctuation:. | property:values | punctuation:[ | punctuation:] | operator:~= | constant:nil | keyword:and | operator:# | punctuation:. | property:order | keyword:end | function:print | punctuation:( | string:[[raw\ntext]] | punctuation:, | string:\"a | string-escape:\\n | string:\" | punctuation:, | number:0xFF | punctuation:)",
    ],
    'scss: variables, at-rules, a module function, a nested modifier and line comments' => [
        'scss',
        "// note\n\$accent: #4f9dff;\n@mixin variant(\$bg, \$text: white) { color: \$text; &:hover { color: color.adjust(\$bg, \$lightness: -8%); } }\n.button { @include variant(\$accent); &--ghost { border-color: \$accent !default; } }",
        'comment:// note | variable:$accent | punctuation:: | number:#4f9dff | punctuation:; | keyword:@mixin | function:variant | punctuation:( | variable:$bg | punctuation:, | variable:$text | punctuation:: | constant:white | punctuation:) | punctuation:{ | property:color | punctuation:: | variable:$text | punctuation:; | punctuation:& | punctuation:: | tag:hover | punctuation:{ | property:color | punctuation:: | property:color | punctuation:. | function:adjust | punctuation:( | variable:$bg | punctuation:, | variable:$lightness | punctuation:: | number:-8% | punctuation:) | punctuation:; | punctuation:} | punctuation:} | punctuation:. | tag:button | punctuation:{ | keyword:@include | function:variant | punctuation:( | variable:$accent | punctuation:) | punctuation:; | punctuation:& | tag:--ghost | punctuation:{ | property:border-color | punctuation:: | variable:$accent | keyword:!default | punctuation:; | punctuation:} | punctuation:}',
    ],
    'graphql: types, fields with arguments, variables, directives, non-null marks and a description' => [
        'graphql',
        "\"\"\"A product.\"\"\"\ntype Product implements Node { id: ID! price(currency: Currency = NOK): Float! }\nquery Q(\$id: ID!) { product(id: \$id) { ...Summary reviews @include(if: \$more) { rating } } } # c",
        'string:"""A product.""" | keyword:type | type:Product | keyword:implements | type:Node | punctuation:{ | property:id | operator:: | type:ID | operator:! | function:price | punctuation:( | property:currency | operator:: | type:Currency | operator:= | type:NOK | punctuation:) | operator:: | type:Float | operator:! | punctuation:} | keyword:query | type:Q | punctuation:( | variable:$id | operator:: | type:ID | operator:! | punctuation:) | punctuation:{ | function:product | punctuation:( | property:id | operator:: | variable:$id | punctuation:) | punctuation:{ | punctuation:. | punctuation:. | punctuation:. | type:Summary | annotation:@include | punctuation:( | property:if | operator:: | variable:$more | punctuation:) | punctuation:{ | punctuation:} | punctuation:} | punctuation:} | comment:# c',
    ],
    'hcl: blocks, attributes, interpolation, functions and both comment styles' => [
        'hcl',
        "variable \"env\" { type = list(string) } # c\nresource \"aws_s3_bucket\" \"assets\" {\n  bucket = \"\${local.prefix}-assets\" // d\n  tags   = merge(local.tags, { team = \"x\", count = 2 })\n  enabled = var.days > 0 ? true : false\n}",
        'keyword:variable | string:"env" | punctuation:{ | property:type | operator:= | type:list | punctuation:( | type:string | punctuation:) | punctuation:} | comment:# c | keyword:resource | string:"aws_s3_bucket" | string:"assets" | punctuation:{ | property:bucket | operator:= | string:" | punctuation:${ | punctuation:. | property:prefix | punctuation:} | string:-assets" | comment:// d | property:tags | operator:= | function:merge | punctuation:( | punctuation:. | property:tags | punctuation:, | punctuation:{ | property:team | operator:= | string:"x" | punctuation:, | property:count | operator:= | number:2 | punctuation:} | punctuation:) | property:enabled | operator:= | punctuation:. | property:days | operator:> | number:0 | operator:? | constant:true | operator:: | constant:false | punctuation:}',
    ],
    'dart: strings interpolate' => [
        'dart',
        'var s = \'total: ${order.total}\\n\'; var t = "a ${f(x)} b";',
        'keyword:var | operator:= | string:\'total:  | punctuation:${ | punctuation:. | property:total | punctuation:} | string-escape:\\n | string:\' | punctuation:; | keyword:var | operator:= | string:"a  | punctuation:${ | function:f | punctuation:( | punctuation:) | punctuation:} | string: b" | punctuation:;',
    ],
    'kotlin and dart: a name after the dollar sign is a variable, an escaped dollar is not' => [
        'kotlin',
        'val s = "Hi $name, ${user.age} costs \\$5 $"',
        'keyword:val | operator:= | string:"Hi  | variable:$name | string:,  | punctuation:${ | punctuation:. | property:age | punctuation:} | string: costs  | string-escape:\\$ | string:5 $"',
    ],
    'dart: simple interpolation in both quote styles' => [
        'dart',
        'var s = \'Hi $name.\'; var t = "$a$b";',
        'keyword:var | operator:= | string:\'Hi  | variable:$name | string:.\' | punctuation:; | keyword:var | operator:= | string:" | variable:$a | variable:$b | string:" | punctuation:;',
    ],
    'swift: interpolation in parentheses, nested parentheses, an escaped backslash' => [
        'swift',
        'let s = "Hi \\(name), \\(a + (b * 2)) \\\\(no)"',
        'keyword:let | operator:= | string:"Hi  | punctuation:\\( | punctuation:) | string:,  | punctuation:\\( | operator:+ | punctuation:( | operator:* | number:2 | punctuation:) | punctuation:) | string:  | string-escape:\\\\ | string:(no)"',
    ],
    'csharp: interpolated, verbatim and plain strings' => [
        'csharp',
        'var s = $"Total: {total} {{x}}"; var p = @"C:\\temp\\"; var q = $@"{a}\\b"; var n = "plain {x}";',
        'keyword:var | operator:= | string:$"Total:  | punctuation:{ | punctuation:} | string: {{x}}" | punctuation:; | keyword:var | operator:= | string:@"C:\\temp\\" | punctuation:; | keyword:var | operator:= | string:$@" | punctuation:{ | punctuation:} | string:\\b" | punctuation:; | keyword:var | operator:= | string:"plain {x}" | punctuation:;',
    ],
    'csharp: a verbatim string spans lines' => [
        'csharp',
        "var s = @\"a\nb\"; var t = 1;",
        "keyword:var | operator:= | string:@\"a\nb\" | punctuation:; | keyword:var | operator:= | number:1 | punctuation:;",
    ],
    'ruby: a heredoc body interpolates and ends at its identifier' => [
        'ruby',
        "sql = <<~SQL\n  select #{cols}\nSQL\nputs sql",
        "operator:= | string:<<~SQL | string:\n | keyword:select | punctuation:#{ | punctuation:} | string:SQL | function:puts",
    ],
    'ruby: two heredocs on a line, a quoted one is raw; a shift is not a heredoc' => [
        'ruby',
        "foo(<<~A, <<-'B', 1)\n  a #{x}\nA\n  b #{y}\n  B\nx << Y\na <<b",
        "function:foo | punctuation:( | string:<<~A | punctuation:, | string:<<-'B' | punctuation:, | number:1 | punctuation:) | string:\n  a  | punctuation:#{ | punctuation:} | string:\nA | string:\n  b #{y}\n  B | operator:<< | type:Y | operator:<<",
    ],
    'ruby: percent literals nest their brackets; a modulo is an operator' => [
        'ruby',
        "a = %w[one two] + %i(a b)\nb = x % y\nc = %q{a {b} c}; d = %r{^/a/}i; e = %(str)\nputs %w[a b], count%width",
        'operator:= | string:%w[one two] | operator:+ | string:%i(a b) | operator:= | operator:% | operator:= | string:%q{a {b} c} | punctuation:; | operator:= | string:%r{ | keyword:^ | string:}i | punctuation:; | operator:= | string:%(str) | function:puts | string:%w[a b] | punctuation:, | operator:%',
    ],
    'hcl: a heredoc interpolates' => [
        'hcl',
        "x = <<-EOT\n  hello \${var.a}\n  EOT\ny = 1",
        "property:x | operator:= | string:<<-EOT | string:\n  hello  | punctuation:\${ | punctuation:. | property:a | punctuation:} | string:\n  EOT | property:y | operator:= | number:1",
    ],
    'c: typedef names are types everywhere, also above; a comment declares nothing; the _t suffix' => [
        'c',
        "point origin;\ntypedef struct { int x; } point;\ntypedef unsigned long ulong, *ulongp;\ntypedef int (*handler)(int);\n// typedef int hidden;\nulong u; ulongp v; handler h; hidden z; my_t q; p.point;",
        'type:point | punctuation:; | keyword:typedef | keyword:struct | punctuation:{ | type:int | punctuation:; | punctuation:} | type:point | punctuation:; | keyword:typedef | type:unsigned | type:long | type:ulong | punctuation:, | operator:* | type:ulongp | punctuation:; | keyword:typedef | type:int | punctuation:( | operator:* | type:handler | punctuation:) | punctuation:( | type:int | punctuation:) | punctuation:; | comment:// typedef int hidden; | type:ulong | punctuation:; | type:ulongp | punctuation:; | type:handler | punctuation:; | punctuation:; | type:my_t | punctuation:; | punctuation:. | property:point | punctuation:;',
    ],
    'cpp: a using alias is a type' => [
        'cpp',
        "using size_type = std::size_t;\nsize_type n; using namespace std;",
        'keyword:using | type:size_type | operator:= | type:std | operator::: | type:size_t | punctuation:; | type:size_type | punctuation:; | keyword:using | keyword:namespace | type:std | punctuation:;',
    ],
    'rust, swift, kotlin and dart: block comments nest' => [
        'rust',
        '/* a /* b */ c */ fn x() {} /** d /* e */ f */ let y; /* open /* closed */',
        'comment:/* a /* b */ c */ | keyword:fn | function-definition:x | punctuation:( | punctuation:) | punctuation:{ | punctuation:} | doc-comment:/** d /* e */ f */ | keyword:let | punctuation:; | comment:/* open /* closed */',
    ],
    'cpp: a raw string is one string to its own delimiter, behind any encoding prefix; left open it runs to the end' => [
        'cpp',
        "auto s = R\"tag(a \"quoted\" )\" b)tag\"; int x;\nauto m = u8R\"(one\n\"two\")\"; auto w = LR\"-(z)-\"; auto n = R\"no space(x)\"; auto o = R\"(open",
        "keyword:auto | operator:= | string:R\"tag(a \"quoted\" )\" b)tag\" | punctuation:; | type:int | punctuation:; | keyword:auto | operator:= | string:u8R\"(one\n\"two\")\" | punctuation:; | keyword:auto | operator:= | string:LR\"-(z)-\" | punctuation:; | keyword:auto | operator:= | type:R | string:\"no space(x)\" | punctuation:; | keyword:auto | operator:= | string:R\"(open",
    ],
    'c: a raw string prefix is only C++' => [
        'c',
        'auto s = R"(a)";',
        'keyword:auto | operator:= | string:"(a)" | punctuation:;',
    ],
    'sql: a declared function, dollar-quoted strings with and without a tag, and positional parameters' => [
        'sql',
        "CREATE OR REPLACE FUNCTION public.total(a integer) RETURNS integer AS \$\$\n  SELECT a + 1;\n\$\$ LANGUAGE sql;\nselect \$q\$it's\$q\$ where id = \$1 and a\$b = \$2; do \$\$ open",
        "keyword:CREATE | keyword:OR | keyword:REPLACE | keyword:FUNCTION | type:public | punctuation:. | function-definition:total | punctuation:( | property:a | type:integer | punctuation:) | keyword:RETURNS | type:integer | keyword:AS | string:\$\$\n  SELECT a + 1;\n\$\$ | property:LANGUAGE | property:sql | punctuation:; | keyword:select | string:\$q\$it's\$q\$ | keyword:where | property:id | operator:= | variable:\$1 | keyword:and | property:a | property:b | operator:= | variable:\$2 | punctuation:; | keyword:do | string:\$\$ open",
    ],
    'sql: the dollar signs of MySQL\'s statement delimiter quote nothing' => [
        'sql',
        "DELIMITER \$\$\nCREATE PROCEDURE p() BEGIN SELECT 1; END \$\$\nDELIMITER ;",
        'property:DELIMITER | keyword:CREATE | keyword:PROCEDURE | function-definition:p | punctuation:( | punctuation:) | keyword:BEGIN | keyword:SELECT | number:1 | punctuation:; | keyword:END | property:DELIMITER | punctuation:;',
    ],
    'go: a hex float is one number; a regexp call\'s raw string is a pattern' => [
        'go',
        'x := 0x1.fp3; regexp.Match(`^a+$`, b)',
        'operator::= | number:0x1.fp3 | punctuation:; | punctuation:. | function:Match | punctuation:( | string:` | keyword:^ | operator:+ | keyword:$ | string:` | punctuation:, | punctuation:)',
    ],
    'zig: a hex float is one number' => [
        'zig',
        'const a = 0x1.8p3;',
        'keyword:const | operator:= | number:0x1.8p3 | punctuation:;',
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

test('a character no identifier takes stays whole in the plain text around it', function (string $language, string $code, array $expected) {
    $runs = [];
    foreach (new Highlighter()->tokens($code, $language) as $token) {
        expect(mb_check_encoding($token->text, 'UTF-8'))->toBeTrue();
        $runs[] = $token->kind->value . ':' . $token->text;
    }

    expect($runs)->toBe($expected);
})->with([
    'js: an arrow' => ['js', 'x → y', ['plain:x', 'plain: → ', 'plain:y']],
    'js: an em dash, an arrow between names, and an emoji' => [
        'js',
        'a — b; déjà→π 😀',
        ['plain:a', 'plain: — ', 'plain:b', 'punctuation:;', 'plain: ', 'plain:déjà', 'plain:→', 'plain:π', 'plain: 😀'],
    ],
    'go: an arrow between operands' => ['go', 'x := a → b', ['plain:x', 'plain: ', 'operator::=', 'plain: ', 'plain:a', 'plain: → ', 'plain:b']],
]);

test('definitions, calls and parameters are told apart', function (string $language, string $code, string $expected) {
    expect(tokens($language, $code))->toBe($expected);
})->with([
    'js: definition, default, rest and destructuring' => [
        'js',
        'function add(a, b = 1, ...rest) { return add(a, rest); }',
        'keyword:function | function-definition:add | punctuation:( | parameter:a | punctuation:, | parameter:b | operator:= | number:1 | punctuation:, | punctuation:. | punctuation:. | punctuation:. | parameter:rest | punctuation:) | punctuation:{ | keyword:return | function:add | punctuation:( | punctuation:, | punctuation:) | punctuation:; | punctuation:}',
    ],
    'js: destructured parameters with a default and a rename' => [
        'js',
        'function draw({ x, y: top = 0 }, [first, , third]) {}',
        'keyword:function | function-definition:draw | punctuation:( | punctuation:{ | parameter:x | punctuation:, | property:y | operator:: | parameter:top | operator:= | number:0 | punctuation:} | punctuation:, | punctuation:[ | parameter:first | punctuation:, | punctuation:, | parameter:third | punctuation:] | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'js: anonymous functions, generators and arrows' => [
        'js',
        'const f = function (x) {}; function* gen(n) {} items.map((item, i) => item + i).filter(x => x > 0); run(async (job) => job);',
        'keyword:const | operator:= | keyword:function | punctuation:( | parameter:x | punctuation:) | punctuation:{ | punctuation:} | punctuation:; | keyword:function | operator:* | function-definition:gen | punctuation:( | parameter:n | punctuation:) | punctuation:{ | punctuation:} | punctuation:. | function:map | punctuation:( | punctuation:( | parameter:item | punctuation:, | parameter:i | punctuation:) | operator:=> | operator:+ | punctuation:) | punctuation:. | function:filter | punctuation:( | parameter:x | operator:=> | operator:> | number:0 | punctuation:) | punctuation:; | function:run | punctuation:( | keyword:async | punctuation:( | parameter:job | punctuation:) | operator:=> | punctuation:) | punctuation:;',
    ],
    'js: a grouping parenthesis and a call hold no parameters' => [
        'js',
        'y = (a + b) * c; f(a, b); g((x)); if (ok) { (z) }',
        'operator:= | punctuation:( | operator:+ | punctuation:) | operator:* | punctuation:; | function:f | punctuation:( | punctuation:, | punctuation:) | punctuation:; | function:g | punctuation:( | punctuation:( | punctuation:) | punctuation:) | punctuation:; | keyword:if | punctuation:( | punctuation:) | punctuation:{ | punctuation:( | punctuation:) | punctuation:}',
    ],
    'js: a default holds an arrow of its own' => [
        'js',
        'function f(cb = (e) => e, n = g(h, i)) {}',
        'keyword:function | function-definition:f | punctuation:( | parameter:cb | operator:= | punctuation:( | parameter:e | punctuation:) | operator:=> | punctuation:, | parameter:n | operator:= | function:g | punctuation:( | punctuation:, | punctuation:) | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'ts: typed, optional and generic parameters, and a return type' => [
        'ts',
        'function first<T>(items: Array<T>, fallback?: T, ...more: T[]): T | undefined {}',
        'keyword:function | function-definition:first | operator:< | type:T | operator:> | punctuation:( | parameter:items | operator:: | type:Array | operator:< | type:T | operator:> | punctuation:, | parameter:fallback | operator:?: | type:T | punctuation:, | punctuation:. | punctuation:. | punctuation:. | parameter:more | operator:: | type:T | punctuation:[ | punctuation:] | punctuation:) | operator:: | type:T | operator:| | constant:undefined | punctuation:{ | punctuation:}',
    ],
    'ts: a typed arrow function with a return type' => [
        'ts',
        'const load = async (id: string, opts: Map<string, number> = new Map()): Promise<User> => fetch(id);',
        'keyword:const | operator:= | keyword:async | punctuation:( | parameter:id | operator:: | type:string | punctuation:, | parameter:opts | operator:: | type:Map | operator:< | type:string | punctuation:, | type:number | operator:> | operator:= | keyword:new | type:Map | punctuation:( | punctuation:) | punctuation:) | operator:: | type:Promise | operator:< | type:User | operator:> | operator:=> | function:fetch | punctuation:( | punctuation:) | punctuation:;',
    ],
    'ts: a type or a default is no parameter, though a function type names its own' => [
        'ts',
        'function f(a: Foo, b: (x: number) => void = noop) {}',
        'keyword:function | function-definition:f | punctuation:( | parameter:a | operator:: | type:Foo | punctuation:, | parameter:b | operator:: | punctuation:( | parameter:x | operator:: | type:number | punctuation:) | operator:=> | type:void | operator:= | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'python: positional, typed, defaulted, star and keyword parameters' => [
        'python',
        "def area(self, r: float = 1.0, *args, scale=2, **kwargs) -> float:\n    return area(r, scale=3)",
        'keyword:def | function-definition:area | punctuation:( | constant:self | punctuation:, | parameter:r | operator:: | type:float | operator:= | number:1.0 | punctuation:, | operator:* | parameter:args | punctuation:, | parameter:scale | operator:= | number:2 | punctuation:, | operator:** | parameter:kwargs | punctuation:) | operator:-> | type:float | operator:: | keyword:return | function:area | punctuation:( | punctuation:, | variable:scale | operator:= | number:3 | punctuation:)',
    ],
    'python: lambdas, and a keyword argument in a call is not a parameter' => [
        'python',
        "key = lambda item, n=0: item[n]\nsorted(xs, key=lambda x: -x, reverse=True)\nf = lambda: None",
        'operator:= | keyword:lambda | parameter:item | punctuation:, | parameter:n | operator:= | number:0 | operator:: | punctuation:[ | punctuation:] | function:sorted | punctuation:( | punctuation:, | variable:key | operator:= | keyword:lambda | parameter:x | operator:: | operator:- | punctuation:, | variable:reverse | operator:= | constant:True | punctuation:) | operator:= | keyword:lambda | operator:: | constant:None',
    ],
    'go: names before their types, receivers and variadics' => [
        'go',
        "func (s *Server) Handle(w http.ResponseWriter, a, b int, rest ...string) error {\n\treturn s.Handle(w, a, b)\n}",
        'keyword:func | punctuation:( | parameter:s | operator:* | punctuation:) | function-definition:Handle | punctuation:( | parameter:w | punctuation:. | property:ResponseWriter | punctuation:, | parameter:a | punctuation:, | parameter:b | type:int | punctuation:, | parameter:rest | punctuation:. | punctuation:. | punctuation:. | type:string | punctuation:) | type:error | punctuation:{ | keyword:return | punctuation:. | function:Handle | punctuation:( | punctuation:, | punctuation:, | punctuation:) | punctuation:}',
    ],
    'go: unnamed parameters, generics and function literals' => [
        'go',
        "type H func(http.Handler, int) error\nfunc Map[K comparable, V any](m map[K]V) {}\nf := func(x int) int { return x }",
        'keyword:type | type:H | keyword:func | punctuation:( | punctuation:. | property:Handler | punctuation:, | type:int | punctuation:) | type:error | keyword:func | function-definition:Map | punctuation:[ | type:comparable | punctuation:, | type:any | punctuation:] | punctuation:( | parameter:m | keyword:map | punctuation:[ | punctuation:] | punctuation:) | punctuation:{ | punctuation:} | operator::= | keyword:func | punctuation:( | parameter:x | type:int | punctuation:) | type:int | punctuation:{ | keyword:return | punctuation:}',
    ],
    'rust: patterns, mut, self and closures' => [
        'rust',
        'fn merge<T: Ord>(&mut self, mut left: Vec<T>, (a, b): (i32, i32)) -> Vec<T> { left.iter().map(|x| x * 2); let g = move |acc: i32, y| acc + y; merge(left) }',
        'keyword:fn | function-definition:merge | operator:< | type:T | operator:: | type:Ord | operator:> | punctuation:( | operator:& | keyword:mut | keyword:self | punctuation:, | keyword:mut | parameter:left | operator:: | type:Vec | operator:< | type:T | operator:> | punctuation:, | punctuation:( | parameter:a | punctuation:, | parameter:b | punctuation:) | operator:: | punctuation:( | type:i32 | punctuation:, | type:i32 | punctuation:) | punctuation:) | operator:-> | type:Vec | operator:< | type:T | operator:> | punctuation:{ | punctuation:. | function:iter | punctuation:( | punctuation:) | punctuation:. | function:map | punctuation:( | operator:| | parameter:x | operator:| | operator:* | number:2 | punctuation:) | punctuation:; | keyword:let | operator:= | keyword:move | operator:| | parameter:acc | operator:: | type:i32 | punctuation:, | parameter:y | operator:| | operator:+ | punctuation:; | function:merge | punctuation:( | punctuation:) | punctuation:}',
    ],
    'rust: a fn pointer type and a bitwise or hold no parameters' => [
        'rust',
        'fn apply(f: fn(i32) -> i32, n: i32) -> i32 { f(n) | 1 }',
        'keyword:fn | function-definition:apply | punctuation:( | parameter:f | operator:: | keyword:fn | punctuation:( | type:i32 | punctuation:) | operator:-> | type:i32 | punctuation:, | parameter:n | operator:: | type:i32 | punctuation:) | operator:-> | type:i32 | punctuation:{ | function:f | punctuation:( | punctuation:) | operator:| | number:1 | punctuation:}',
    ],
    'kotlin: typed, vararg and defaulted parameters, extensions and generics' => [
        'kotlin',
        'fun <T> List<T>.chunk(size: Int, vararg extra: T, step: Int = size): List<T> = chunk(size)',
        'keyword:fun | operator:< | type:T | operator:> | type:List | operator:< | type:T | operator:> | punctuation:. | function-definition:chunk | punctuation:( | parameter:size | operator:: | type:Int | punctuation:, | keyword:vararg | parameter:extra | operator:: | type:T | punctuation:, | parameter:step | operator:: | type:Int | operator:= | punctuation:) | operator:: | type:List | operator:< | type:T | operator:> | operator:= | function:chunk | punctuation:( | punctuation:)',
    ],
    'swift: argument labels are not parameters' => [
        'swift',
        'func move(to point: Point, by delta: Int = 1, _ animated: Bool) -> Bool { move(to: p, by: 2, true) }',
        'keyword:func | function-definition:move | punctuation:( | parameter:point | operator:: | type:Point | punctuation:, | parameter:delta | operator:: | type:Int | operator:= | number:1 | punctuation:, | parameter:animated | operator:: | type:Bool | punctuation:) | operator:-> | type:Bool | punctuation:{ | function:move | punctuation:( | property:to | operator:: | punctuation:, | property:by | operator:: | number:2 | punctuation:, | constant:true | punctuation:) | punctuation:}',
    ],
    'lua: tables, methods and varargs' => [
        'lua',
        "function M.load(path, ...) end\nfunction Cache:get(key) end\nlocal f = function(a, b) return a end",
        'keyword:function | punctuation:. | function-definition:load | punctuation:( | parameter:path | punctuation:, | punctuation:. | punctuation:. | punctuation:. | punctuation:) | keyword:end | keyword:function | operator:: | function-definition:get | punctuation:( | parameter:key | punctuation:) | keyword:end | keyword:local | operator:= | keyword:function | punctuation:( | parameter:a | punctuation:, | parameter:b | punctuation:) | keyword:return | keyword:end',
    ],
    'ruby: keyword, splat and block parameters, and blocks' => [
        'ruby',
        "def self.build(name, size = 1, *rest, key:, opt: 2, **o, &blk)\n  items.each { |item, i| puts item }\n  items.map do |x| x end\nend",
        'keyword:def | constant:self | punctuation:. | function-definition:build | punctuation:( | parameter:name | punctuation:, | parameter:size | operator:= | number:1 | punctuation:, | operator:* | parameter:rest | punctuation:, | parameter:key | operator:: | punctuation:, | parameter:opt | operator:: | number:2 | punctuation:, | operator:** | parameter:o | punctuation:, | operator:& | parameter:blk | punctuation:) | punctuation:. | property:each | punctuation:{ | operator:| | parameter:item | punctuation:, | parameter:i | operator:| | function:puts | punctuation:} | punctuation:. | property:map | keyword:do | operator:| | parameter:x | operator:| | keyword:end | keyword:end',
    ],
    'ruby: an or is not a block\'s parameters' => [
        'ruby',
        "a = b | c\nx ||= y",
        'operator:= | operator:| | operator:||=',
    ],
    'kotlin: a generic receiver is a type, the name after it the definition' => [
        'kotlin',
        'fun <T> List<T>.chunk(size: Int, vararg extra: T, step: Int = size): List<T> = chunk(size)',
        'keyword:fun | operator:< | type:T | operator:> | type:List | operator:< | type:T | operator:> | punctuation:. | function-definition:chunk | punctuation:( | parameter:size | operator:: | type:Int | punctuation:, | keyword:vararg | parameter:extra | operator:: | type:T | punctuation:, | parameter:step | operator:: | type:Int | operator:= | punctuation:) | operator:: | type:List | operator:< | type:T | operator:> | operator:= | function:chunk | punctuation:( | punctuation:)',
    ],
    'jsx: a component\'s destructured props and an event handler\'s parameter' => [
        'jsx',
        'const Card = ({ title, items = [] }) => <ul onClick={(e) => go(e)}>{items.map(i => <li>{i}</li>)}</ul>;',
        'keyword:const | type:Card | operator:= | punctuation:( | punctuation:{ | parameter:title | punctuation:, | parameter:items | operator:= | punctuation:[ | punctuation:] | punctuation:} | punctuation:) | operator:=> | punctuation:< | tag:ul | attr-name:onClick | operator:= | punctuation:{ | punctuation:( | parameter:e | punctuation:) | operator:=> | function:go | punctuation:( | punctuation:) | punctuation:} | punctuation:> | punctuation:{ | punctuation:. | function:map | punctuation:( | parameter:i | operator:=> | punctuation:< | tag:li | punctuation:> | punctuation:{ | punctuation:} | punctuation:</ | tag:li | punctuation:> | punctuation:) | punctuation:} | punctuation:</ | tag:ul | punctuation:> | punctuation:;',
    ],
    'js: a parenthesis that closes far away or not at all holds no parameters' => [
        'js',
        'x = (a, b',
        'operator:= | punctuation:( | punctuation:,',
    ],
    'ts: a ternary\'s branch in parentheses is not an arrow function' => [
        'ts',
        'v = ok ? (a) : b;',
        'operator:= | operator:? | punctuation:( | punctuation:) | operator:: | punctuation:;',
    ],
    'ts: a semicolon in a type\'s braces leaves the list a list' => [
        'ts',
        'function f(a: { x: number; y: number }, b: string) {}',
        'keyword:function | function-definition:f | punctuation:( | parameter:a | operator:: | punctuation:{ | property:x | operator:: | type:number | punctuation:; | property:y | operator:: | type:number | punctuation:} | punctuation:, | parameter:b | operator:: | type:string | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'tsx: an arrow function whose props type holds semicolons' => [
        'tsx',
        'const Comp = ({ a, b }: { a: string; b: number }) => a',
        'keyword:const | type:Comp | operator:= | punctuation:( | punctuation:{ | parameter:a | punctuation:, | parameter:b | punctuation:} | operator:: | punctuation:{ | property:a | operator:: | type:string | punctuation:; | property:b | operator:: | type:number | punctuation:} | punctuation:) | operator:=>',
    ],
    'ts: a semicolon in the parentheses themselves ends the list' => [
        'ts',
        "for (let i = 0; i < n; i++) {}\nx = (a; b) => c",
        'keyword:for | punctuation:( | keyword:let | operator:= | number:0 | punctuation:; | operator:< | punctuation:; | operator:++ | punctuation:) | punctuation:{ | punctuation:} | operator:= | punctuation:( | punctuation:; | punctuation:) | operator:=>',
    ],
    'rust: array types with a length' => [
        'rust',
        'fn hash(data: &[u8; 32], key: [u32; 4]) -> [u8; 32] {}',
        'keyword:fn | function-definition:hash | punctuation:( | parameter:data | operator:: | operator:& | punctuation:[ | type:u8 | punctuation:; | number:32 | punctuation:] | punctuation:, | parameter:key | operator:: | punctuation:[ | type:u32 | punctuation:; | number:4 | punctuation:] | punctuation:) | operator:-> | punctuation:[ | type:u8 | punctuation:; | number:32 | punctuation:] | punctuation:{ | punctuation:}',
    ],
    'ts: generic arrow functions, with a trailing comma, a constraint or after async' => [
        'ts',
        'const v = <T,>(x: T) => x; const w = <T extends object>(x: T, y: T): T => x; const a = async <T>(x: T) => x;',
        'keyword:const | operator:= | operator:< | type:T | punctuation:, | operator:> | punctuation:( | parameter:x | operator:: | type:T | punctuation:) | operator:=> | punctuation:; | keyword:const | operator:= | operator:< | type:T | keyword:extends | type:object | operator:> | punctuation:( | parameter:x | operator:: | type:T | punctuation:, | parameter:y | operator:: | type:T | punctuation:) | operator:: | type:T | operator:=> | punctuation:; | keyword:const | operator:= | keyword:async | operator:< | type:T | operator:> | punctuation:( | parameter:x | operator:: | type:T | punctuation:) | operator:=> | punctuation:;',
    ],
    'ts: a comparison before a parenthesis is no generic arrow function' => [
        'ts',
        'const c = a > (b) => d; const e = a < b > (f) => g;',
        'keyword:const | operator:= | operator:> | punctuation:( | punctuation:) | operator:=> | punctuation:; | keyword:const | operator:= | operator:< | operator:> | punctuation:( | punctuation:) | operator:=> | punctuation:;',
    ],
    'rust: a lone underscore is no parameter' => [
        'rust',
        'let g = |_| 2; let h = |_, x| x;',
        'keyword:let | operator:= | operator:| | operator:| | number:2 | punctuation:; | keyword:let | operator:= | operator:| | punctuation:, | parameter:x | operator:| | punctuation:;',
    ],
    'go: a blank name is no parameter, and its type stays a type' => [
        'go',
        'func f(_ int, b string) {}',
        'keyword:func | function-definition:f | punctuation:( | type:int | punctuation:, | parameter:b | type:string | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'go: a function type in a list names its parameters, a list of bare types none' => [
        'go',
        'func Apply(f func(a, b int) int, g func(int, string) bool) {}',
        'keyword:func | function-definition:Apply | punctuation:( | parameter:f | keyword:func | punctuation:( | parameter:a | punctuation:, | parameter:b | type:int | punctuation:) | type:int | punctuation:, | parameter:g | keyword:func | punctuation:( | type:int | punctuation:, | type:string | punctuation:) | type:bool | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'rust: a fn pointer type names its parameters' => [
        'rust',
        'fn apply(f: fn(x: i32) -> i32) {}',
        'keyword:fn | function-definition:apply | punctuation:( | parameter:f | operator:: | keyword:fn | punctuation:( | parameter:x | operator:: | type:i32 | punctuation:) | operator:-> | type:i32 | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'swift: closure parameters before in, bare, in parentheses and typed; their uses stay plain' => [
        'swift',
        'let f = { (a, b) in a + b }; let g = { a, b in a + b }; let h = { (a: Int, b: Int) -> Int in a + b }',
        'keyword:let | operator:= | punctuation:{ | punctuation:( | parameter:a | punctuation:, | parameter:b | punctuation:) | keyword:in | operator:+ | punctuation:} | punctuation:; | keyword:let | operator:= | punctuation:{ | parameter:a | punctuation:, | parameter:b | keyword:in | operator:+ | punctuation:} | punctuation:; | keyword:let | operator:= | punctuation:{ | punctuation:( | parameter:a | operator:: | type:Int | punctuation:, | parameter:b | operator:: | type:Int | punctuation:) | operator:-> | type:Int | keyword:in | operator:+ | punctuation:}',
    ],
    'swift: a capture list, a return type, a blank name, and a body that only uses in' => [
        'swift',
        'xs.map { [weak self] (item: Item) async throws -> result in item }; ys.map { [weak self] in self.go() }; zs.map { _, v in v }; for x in xs { run { print(x) } }',
        'punctuation:. | property:map | punctuation:{ | punctuation:[ | keyword:weak | keyword:self | punctuation:] | punctuation:( | parameter:item | operator:: | type:Item | punctuation:) | keyword:async | keyword:throws | operator:-> | keyword:in | punctuation:} | punctuation:; | punctuation:. | property:map | punctuation:{ | punctuation:[ | keyword:weak | keyword:self | punctuation:] | keyword:in | keyword:self | punctuation:. | function:go | punctuation:( | punctuation:) | punctuation:} | punctuation:; | punctuation:. | property:map | punctuation:{ | punctuation:, | parameter:v | keyword:in | punctuation:} | punctuation:; | keyword:for | keyword:in | punctuation:{ | punctuation:{ | function:print | punctuation:( | punctuation:) | punctuation:} | punctuation:}',
    ],
    'swift: a closure head on the line after its brace' => [
        'swift',
        "let f = {\n    (a: Int) -> Int in\n    return a\n}",
        'keyword:let | operator:= | punctuation:{ | punctuation:( | parameter:a | operator:: | type:Int | punctuation:) | operator:-> | type:Int | keyword:in | keyword:return | punctuation:}',
    ],
    'kotlin: lambda parameters before the arrow, typed, bare and destructured' => [
        'kotlin',
        'val f = { x: Int, y: Int -> x + y }; val g = { x -> x * 2 }; m.forEach { (k, v), i -> k }',
        'keyword:val | operator:= | punctuation:{ | parameter:x | operator:: | type:Int | punctuation:, | parameter:y | operator:: | type:Int | operator:-> | operator:+ | punctuation:} | punctuation:; | keyword:val | operator:= | punctuation:{ | parameter:x | operator:-> | operator:* | number:2 | punctuation:} | punctuation:; | punctuation:. | property:forEach | punctuation:{ | punctuation:( | parameter:k | punctuation:, | parameter:v | punctuation:) | punctuation:, | parameter:i | operator:-> | punctuation:}',
    ],
    'kotlin: when branches, named arguments and a lambda without parameters hold none' => [
        'kotlin',
        'when (x) { a -> "a"; 1 -> "b" }; when { flag -> 1 }; foo(a = 1) { it }; val m = mapOf(a to 1)',
        'keyword:when | punctuation:( | punctuation:) | punctuation:{ | operator:-> | string:"a" | punctuation:; | number:1 | operator:-> | string:"b" | punctuation:} | punctuation:; | keyword:when | punctuation:{ | operator:-> | number:1 | punctuation:} | punctuation:; | function:foo | punctuation:( | operator:= | number:1 | punctuation:) | punctuation:{ | punctuation:} | punctuation:; | keyword:val | operator:= | function:mapOf | punctuation:( | number:1 | punctuation:)',
    ],
    'js: a class method is a definition without a keyword' => [
        'js',
        'class User { greet(name) { return name } }',
        'keyword:class | type:User | punctuation:{ | function-definition:greet | punctuation:( | parameter:name | punctuation:) | punctuation:{ | keyword:return | punctuation:} | punctuation:}',
    ],
    'ts: a typed class method with a return type' => [
        'ts',
        'class U { load(path: string): void {} }',
        'keyword:class | type:U | punctuation:{ | function-definition:load | punctuation:( | parameter:path | operator:: | type:string | punctuation:) | operator:: | type:void | punctuation:{ | punctuation:} | punctuation:}',
    ],
    'c: a function definition; a call and a condition are none' => [
        'c',
        'int add(int a, int b) { return a + b; } foo(a, b); if (x) { }',
        'type:int | function-definition:add | punctuation:( | type:int | parameter:a | punctuation:, | type:int | parameter:b | punctuation:) | punctuation:{ | keyword:return | operator:+ | punctuation:; | punctuation:} | function:foo | punctuation:( | punctuation:, | punctuation:) | punctuation:; | keyword:if | punctuation:( | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'cpp: a function definition; a call and a condition are none' => [
        'cpp',
        'int add(int a, int b) { return a + b; } foo(a, b); if (x) { }',
        'type:int | function-definition:add | punctuation:( | type:int | parameter:a | punctuation:, | type:int | parameter:b | punctuation:) | punctuation:{ | keyword:return | operator:+ | punctuation:; | punctuation:} | function:foo | punctuation:( | punctuation:, | punctuation:) | punctuation:; | keyword:if | punctuation:( | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'java: a method definition; a call and a condition are none' => [
        'java',
        'int add(int a, int b) { return a + b; } foo(a, b); if (x) { }',
        'type:int | function-definition:add | punctuation:( | type:int | parameter:a | punctuation:, | type:int | parameter:b | punctuation:) | punctuation:{ | keyword:return | operator:+ | punctuation:; | punctuation:} | function:foo | punctuation:( | punctuation:, | punctuation:) | punctuation:; | keyword:if | punctuation:( | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'csharp: a method definition; a call and a condition are none' => [
        'csharp',
        'int add(int a, int b) { return a + b; } foo(a, b); if (x) { }',
        'type:int | function-definition:add | punctuation:( | type:int | parameter:a | punctuation:, | type:int | parameter:b | punctuation:) | punctuation:{ | keyword:return | operator:+ | punctuation:; | punctuation:} | function:foo | punctuation:( | punctuation:, | punctuation:) | punctuation:; | keyword:if | punctuation:( | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'dart: a function definition; a call and a condition are none' => [
        'dart',
        'int add(int a, int b) { return a + b; } foo(a, b); if (x) { }',
        'type:int | function-definition:add | punctuation:( | type:int | parameter:a | punctuation:, | type:int | parameter:b | punctuation:) | punctuation:{ | keyword:return | operator:+ | punctuation:; | punctuation:} | function:foo | punctuation:( | punctuation:, | punctuation:) | punctuation:; | keyword:if | punctuation:( | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'rust and go: a call before a block in a condition is no definition' => [
        'rust',
        'while check(x) { } match f(x) { }',
        'keyword:while | function:check | punctuation:( | punctuation:) | punctuation:{ | punctuation:} | keyword:match | function:f | punctuation:( | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'go: a call in a condition is no definition' => [
        'go',
        'if ok(x) { }',
        'keyword:if | function:ok | punctuation:( | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'ruby: a call with a block is no definition' => [
        'ruby',
        'foo(a) { |x| x }',
        'function:foo | punctuation:( | punctuation:) | punctuation:{ | operator:| | parameter:x | operator:| | punctuation:}',
    ],
    'swift: a call with a trailing closure is no definition' => [
        'swift',
        'foo(a) { x in x }',
        'function:foo | punctuation:( | punctuation:) | punctuation:{ | parameter:x | keyword:in | punctuation:}',
    ],
    'kotlin: a call with a trailing lambda is no definition' => [
        'kotlin',
        'run(a) { x -> x }',
        'function:run | punctuation:( | punctuation:) | punctuation:{ | parameter:x | operator:-> | punctuation:}',
    ],
    'ruby: parameters without parentheses' => [
        'ruby',
        "def greet name\n  puts name\nend",
        'keyword:def | function-definition:greet | parameter:name | function:puts | keyword:end',
    ],
    'js: a name with letters outside ASCII is one name' => [
        'js',
        'function déjà(x) {}',
        'keyword:function | function-definition:déjà | punctuation:( | parameter:x | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'python: a parameter with a letter outside ASCII' => [
        'python',
        'def test(π): return π',
        'keyword:def | function-definition:test | punctuation:( | parameter:π | punctuation:) | operator:: | keyword:return',
    ],
    'rust: a definition and a parameter with letters outside ASCII' => [
        'rust',
        'fn café(π: i32) -> i32 { π }',
        'keyword:fn | function-definition:café | punctuation:( | parameter:π | operator:: | type:i32 | punctuation:) | operator:-> | type:i32 | punctuation:{ | punctuation:}',
    ],
]);

test('a stretch of lists that never close delays the parameters after it, and never turns them off', function () {
    $hostile = str_repeat(str_repeat('(a, ', 30) . str_repeat('x ', 1000) . str_repeat(')', 30) . "\n", 64);
    $legit = str_repeat("const f = (a, b) => a + b\n", 1000);
    $collector = new class implements Renderer {
        public int $parameters = 0;

        public function open(): void {}

        public function write(TokenKind $kind, string $text): void
        {
            $this->parameters += $kind === TokenKind::Parameter ? 1 : 0;
        }

        public function flush(): string
        {
            return '';
        }
    };
    new KeywordGrammar(Configs::typescript())->tokenize($hostile . $legit, $collector);

    // The first few hundred bytes after the hostile stretch may wait for the budget to catch up.
    expect($collector->parameters)->toBeGreaterThanOrEqual(1998);
});

/**
 * The non-plain runs a grammar built from $spec writes for $code, as "kind:text" joined by " | ".
 *
 * @param array<string, mixed> $spec
 */
function config_tokens(array $spec, string $code): string
{
    $collector = new class implements Renderer {
        /** @var list<string> */
        public array $runs = [];

        public function open(): void {}

        public function write(TokenKind $kind, string $text): void
        {
            if ($kind !== TokenKind::Plain) {
                $this->runs[] = $kind->value . ':' . $text;
            }
        }

        public function flush(): string
        {
            return '';
        }
    };
    new KeywordGrammar(GrammarConfig::fromArray($spec))->tokenize($code, $collector);

    return implode(' | ', $collector->runs);
}

test('each shared option does what it documents, and nothing of it happens when it is off', function (array $option, string $code, string $on, string $off) {
    $base = ['keywords' => ['val', 'break', 'while'], 'stringDelimiters' => ['"']];

    expect(config_tokens([...$base, ...$option], $code))->toBe($on)->and(config_tokens($base, $code))->toBe($off);
})->with([
    'interpolatorPrefixes: a name glued to a quote interpolates, a bare string does not' => [
        ['interpolatorPrefixes' => true, 'interpolation' => ['${', '}'], 'interpolatedNames' => true],
        's"a $x ${y}" "b $z"',
        'string:"a  | variable:$x | string:  | punctuation:${ | punctuation:} | string:" | string:"b $z"',
        'string:"a $x ${y}" | string:"b $z"',
    ],
    'interpolatorPrefixes: raw has no escapes, and $$ and $" escape themselves' => [
        ['interpolatorPrefixes' => true, 'interpolation' => ['${', '}'], 'interpolatedNames' => true],
        'raw"\d$$ $"" s"\n"',
        'string:"\d | string-escape:$$ | string:  | string-escape:$" | string:" | string:" | string-escape:\n | string:"',
        'string:" | string-escape:\d | string:$$ $" | string:" s" | string:"',
    ],
    'backtickNames: a backticked name is one token and never a keyword' => [
        ['backtickNames' => true, 'extraIdentifierChars' => '`'],
        'val `val` = `a b`(1)',
        'keyword:val | operator:= | function:`a b` | punctuation:( | number:1 | punctuation:)',
        'keyword:val | keyword:val | operator:= | punctuation:( | number:1 | punctuation:)',
    ],
    'blockCalls: a member before a brace is a call, a bare name is not' => [
        ['blockCalls' => true],
        'xs.map { x } map { y }',
        'punctuation:. | function:map | punctuation:{ | punctuation:} | punctuation:{ | punctuation:}',
        'punctuation:. | property:map | punctuation:{ | punctuation:} | punctuation:{ | punctuation:}',
    ],
    'lineDocComments: the listed opener is a doc comment, four slashes are not' => [
        ['lineComments' => ['///', '//'], 'lineDocComments' => ['///']],
        "/// d\n//// p\n// c",
        'doc-comment:/// d | comment://// p | comment:// c',
        'comment:/// d | comment://// p | comment:// c',
    ],
    'colonLabels: a label before a block or a loop, and after break' => [
        ['colonLabels' => true, 'colonNames' => true],
        'blk: { break :blk; } outer: while (x) {} a: 1',
        'annotation:blk | operator:: | punctuation:{ | keyword:break | operator:: | annotation:blk | punctuation:; | punctuation:} | annotation:outer | operator:: | keyword:while | punctuation:( | punctuation:) | punctuation:{ | punctuation:} | operator:: | number:1',
        'operator:: | punctuation:{ | keyword:break | operator:: | punctuation:; | punctuation:} | operator:: | keyword:while | punctuation:( | punctuation:) | punctuation:{ | punctuation:} | operator:: | number:1',
    ],
    'quotedIdentifiers: the byte and a string closed on its line are one name' => [
        ['quotedIdentifiers' => '@'],
        "@\"a b\" + @\"open\nx",
        'variable:@"a b" | operator:+ | operator:@ | string:"open',
        'operator:@ | string:"a b" | operator:+ | operator:@ | string:"open',
    ],
    'functionDeclarators: the name after the keyword is a definition, through a receiver to the member' => [
        ['keywords' => ['def'], 'functionDeclarators' => ['def']],
        'def a() def b.c d()',
        'keyword:def | function-definition:a | punctuation:( | punctuation:) | keyword:def | punctuation:. | function-definition:c | function:d | punctuation:( | punctuation:)',
        'function:a | punctuation:( | punctuation:) | punctuation:. | property:c | function:d | punctuation:( | punctuation:)',
    ],
    'parameterNames last: the name that ends a slot\'s pattern, before its type or default' => [
        ['keywords' => ['def'], 'functionDeclarators' => ['def'], 'parameterNames' => 'last', 'colonNames' => true],
        'def f(a, b: T = c, [d, e]) f(a)',
        'keyword:def | function-definition:f | punctuation:( | parameter:a | punctuation:, | parameter:b | operator:: | operator:= | punctuation:, | punctuation:[ | parameter:d | punctuation:, | parameter:e | punctuation:] | punctuation:) | function:f | punctuation:( | punctuation:)',
        'function:f | punctuation:( | punctuation:, | operator:: | operator:= | punctuation:, | punctuation:[ | punctuation:, | punctuation:] | punctuation:) | function:f | punctuation:( | punctuation:)',
    ],
    'parameterNames colon: the name before the slot\'s colon, not a label before it' => [
        ['keywords' => ['fn'], 'functionDeclarators' => ['fn'], 'parameterNames' => 'colon'],
        'fn f(to x: T, (a, b): P, U)',
        'keyword:fn | function-definition:f | punctuation:( | parameter:x | operator:: | punctuation:, | punctuation:( | parameter:a | punctuation:, | parameter:b | punctuation:) | operator:: | punctuation:, | punctuation:)',
        'function:f | punctuation:( | operator:: | punctuation:, | punctuation:( | punctuation:, | punctuation:) | operator:: | punctuation:, | punctuation:)',
    ],
    'parameterNames first: the slot\'s first name, followed by its type' => [
        ['keywords' => ['func'], 'functionDeclarators' => ['func'], 'parameterNames' => 'first'],
        'func f(a, b T, c *U) func g(T, U)',
        'keyword:func | function-definition:f | punctuation:( | parameter:a | punctuation:, | parameter:b | punctuation:, | parameter:c | operator:* | punctuation:) | keyword:func | function-definition:g | punctuation:( | punctuation:, | punctuation:)',
        'function:f | punctuation:( | punctuation:, | punctuation:, | operator:* | punctuation:) | function:g | punctuation:( | punctuation:, | punctuation:)',
    ],
    'arrowParameters =>: a name or a parenthesis before the arrow, not a grouping' => [
        ['arrowParameters' => '=>'],
        'f((a, b) => a, c => c, (d + e))',
        'function:f | punctuation:( | punctuation:( | parameter:a | punctuation:, | parameter:b | punctuation:) | operator:=> | punctuation:, | parameter:c | operator:=> | punctuation:, | punctuation:( | operator:+ | punctuation:) | punctuation:)',
        'function:f | punctuation:( | punctuation:( | punctuation:, | punctuation:) | operator:=> | punctuation:, | operator:=> | punctuation:, | punctuation:( | operator:+ | punctuation:) | punctuation:)',
    ],
    'arrowParameters ->: the same with a thin arrow' => [
        ['arrowParameters' => '->'],
        'f((a, b) -> a, c -> c)',
        'function:f | punctuation:( | punctuation:( | parameter:a | punctuation:, | parameter:b | punctuation:) | operator:-> | punctuation:, | parameter:c | operator:-> | punctuation:)',
        'function:f | punctuation:( | punctuation:( | punctuation:, | punctuation:) | operator:-> | punctuation:, | operator:-> | punctuation:)',
    ],
    'lambdaKeywords: the names up to the colon' => [
        ['keywords' => ['lambda'], 'lambdaKeywords' => ['lambda']],
        'lambda a, b=c: a',
        'keyword:lambda | parameter:a | punctuation:, | parameter:b | operator:= | operator::',
        'punctuation:, | operator:= | operator::',
    ],
    'pipeParameters: a block\'s names between bars where a value starts, not a bitwise or' => [
        ['pipeParameters' => true],
        '{ |a, b| a } x | y',
        'punctuation:{ | operator:| | parameter:a | punctuation:, | parameter:b | operator:| | punctuation:} | operator:|',
        'punctuation:{ | operator:| | punctuation:, | operator:| | punctuation:} | operator:|',
    ],
    'closureParameters in: the names at the head of a closure, up to in' => [
        ['keywords' => ['in'], 'closureParameters' => 'in'],
        '{ a, b in a } { (c) in c } { d }',
        'punctuation:{ | parameter:a | punctuation:, | parameter:b | keyword:in | punctuation:} | punctuation:{ | punctuation:( | parameter:c | punctuation:) | keyword:in | punctuation:} | punctuation:{ | punctuation:}',
        'punctuation:{ | punctuation:, | punctuation:} | punctuation:{ | punctuation:( | punctuation:) | punctuation:} | punctuation:{ | punctuation:}',
    ],
    'closureParameters ->: the names at the head of a closure, up to the arrow, not in a when' => [
        ['keywords' => ['when'], 'closureParameters' => '->'],
        '{ a, b -> a } when (x) { c -> c }',
        'punctuation:{ | parameter:a | punctuation:, | parameter:b | operator:-> | punctuation:} | keyword:when | punctuation:( | punctuation:) | punctuation:{ | operator:-> | punctuation:}',
        'punctuation:{ | punctuation:, | operator:-> | punctuation:} | function:when | punctuation:( | punctuation:) | punctuation:{ | operator:-> | punctuation:}',
    ],
    'delimitedRawStrings: a raw string ends at its own delimiter' => [
        ['delimitedRawStrings' => true],
        'R"x(a ")" b)x" + 1',
        'string:R"x(a ")" b)x" | operator:+ | number:1',
        'string:"x(a " | punctuation:) | string:" b)x" | operator:+ | number:1',
    ],
    'dollarQuotes: dollar-quoted strings and positional parameters' => [
        ['dollarQuotes' => true],
        "\$\$a\nb\$\$ \$t\$c\$t\$ \$1",
        "string:\$\$a\nb\$\$ | string:\$t\$c\$t\$ | variable:\$1",
        'number:1',
    ],
    'braceDefinitions: a called name whose list a brace follows is a definition' => [
        ['braceDefinitions' => true, 'parameterNames' => 'last'],
        'add(a, b) { } add(a, b);',
        'function-definition:add | punctuation:( | parameter:a | punctuation:, | parameter:b | punctuation:) | punctuation:{ | punctuation:} | function:add | punctuation:( | punctuation:, | punctuation:) | punctuation:;',
        'function:add | punctuation:( | punctuation:, | punctuation:) | punctuation:{ | punctuation:} | function:add | punctuation:( | punctuation:, | punctuation:) | punctuation:;',
    ],
    'rawStrings: a closer of three equal bytes ends at the last of a longer run' => [
        ['rawStrings' => ['"""']],
        '"""a "b"""" + 1',
        'string:"""a "b"""" | operator:+ | number:1',
        'string:"" | string:"a " | string:"" | string:"" | operator:+ | number:1',
    ],
]);

test('a one-byte raw string closer does not swallow the next string', function () {
    expect(config_tokens(['rawStrings' => ['`']], '`a``b`'))->toBe('string:`a` | string:`b`');
});

test('parameter lists that never close, nest or repeat scale linearly', function (string $method, string $unit) {
    $grammar = new KeywordGrammar(Configs::{$method}());
    $discard = new class implements Renderer {
        public function open(): void {}

        public function write(TokenKind $kind, string $text): void {}

        public function flush(): string
        {
            return '';
        }
    };
    $time = static function (string $input) use ($grammar, $discard): float {
        $start = hrtime(true);
        $grammar->tokenize($input, $discard);

        return (hrtime(true) - $start) / 1e6;
    };

    // A list is read ahead when it opens; a read that ran to the end from every opener would be quadratic.
    $small = INF;
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $small = min($small, $time(str_repeat($unit, (int) (32_768 / strlen($unit)))));
    }
    $large = INF;
    for ($attempt = 0; $attempt < 6 && $large >= ($small * 12); $attempt++) {
        $large = min($large, $time(str_repeat($unit, (int) (262_144 / strlen($unit)))));
    }

    expect($large)->toBeLessThan($small * 12, "{$method}: {$small} ms at 32 KB, {$large} ms at 256 KB");
})->with([
    'js: definitions that never close' => ['javascript', 'function f('],
    'js: a list that never closes' => ['javascript', 'function f(a, '],
    'js: arrow functions nested in defaults' => ['javascript', '(a = (b) => '],
    'js: parentheses before an arrow that never close' => ['javascript', '(a, (b, c) => '],
    'ts: generics in types that never close' => ['typescript', 'function f(a: Map<'],
    'python: definitions that never close' => ['python', 'def a(a, '],
    'python: lambdas without a colon' => ['python', 'lambda a, '],
    'go: receivers that never close' => ['go', 'func (a '],
    'go: unnamed parameters' => ['go', 'func f(a, '],
    'rust: generics that never close' => ['rust', 'fn f<'],
    'rust: closures that never close' => ['rust', '= |a, '],
    'ruby: blocks that never close' => ['ruby', '{ |a, '],
    'kotlin: generics before the name' => ['kotlin', 'fun <'],
    'scala: lists that follow each other' => ['scala', 'def f(a: A)('],
    'ts: lists whose type braces hold a semicolon' => ['typescript', 'function f(a: { x: number; '],
    'ts: arrow lists whose type holds a semicolon' => ['typescript', '({ a }: { a: string; '],
    'ts: generic arrow functions' => ['typescript', '<T,>('],
    'ts: arrows in generics before a parenthesis' => ['typescript', '<T = () => '],
    'go: function types in a list' => ['go', 'func f(g func(a, b '],
    'rust: array types in a list' => ['rust', 'fn f(a: [u8; '],
    'rust: closures of blank names' => ['rust', '= |_| '],
    'swift: closure heads that never reach in' => ['swift', '{ a, '],
    'swift: closure heads in parentheses that never close' => ['swift', '{ (a, '],
    'swift: capture lists that never close' => ['swift', '{ [a '],
    'kotlin: lambda heads that never reach the arrow' => ['kotlin', '{ a: Int, '],
    'kotlin: when branches' => ['kotlin', 'when (x) { a -> '],
]);

test('names before colons, case lists, interpolations, heredocs and equals names scale linearly at sizes where a search to the end shows', function (string $method, string $unit) {
    $grammar = new KeywordGrammar(Configs::{$method}());
    $discard = new class implements Renderer {
        public function open(): void {}

        public function write(TokenKind $kind, string $text): void {}

        public function flush(): string
        {
            return '';
        }
    };
    $time = static function (string $input) use ($grammar, $discard): float {
        $start = hrtime(true);
        $grammar->tokenize($input, $discard);

        return (hrtime(true) - $start) / 1e6;
    };

    // A search for the next line break runs at memchr speed, so a quadratic one hides
    // below 64 KB behind the linear work. 8x the input: linear ~8x, quadratic 17x and up.
    $small = INF;
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $small = min($small, $time(str_repeat($unit, (int) (32_768 / strlen($unit)))));
    }
    $large = INF;
    for ($attempt = 0; $attempt < 6 && $large >= ($small * 12); $attempt++) {
        $large = min($large, $time(str_repeat($unit, (int) (262_144 / strlen($unit)))));
    }

    expect($large)->toBeLessThan($small * 12, "{$method}: {$small} ms at 32 KB, {$large} ms at 256 KB");
})->with([
    'scala: names before colons' => ['scala', 'a: '],
    'zig: labels before colons' => ['zig', 'blk: '],
    'rust: names before colons' => ['rust', 'a: '],
    'go: case lists' => ['go', 'case '],
    'scala: interpolations on one line' => ['scala', 's"${}'],
    'python: f-string fields on one line' => ['python', 'f"{}'],
    'ruby: heredoc openers on a last line' => ['ruby', '<<A '],
    'hcl: names before equals signs' => ['hcl', 'x = '],
    'cpp: raw string prefixes without a delimiter' => ['cpp', 'R"abc '],
    'cpp: unclosed raw strings' => ['cpp', 'R"x('],
    'sql: dollar quotes with distinct tags' => ['sql', '$a$ $b$ '],
    'sql: unclosed dollar quotes' => ['sql', '$$ '],
    'sql: positional parameters and lone dollar signs' => ['sql', '$1 $ '],
    'js: characters no identifier takes' => ['javascript', 'a → b — '],
]);
