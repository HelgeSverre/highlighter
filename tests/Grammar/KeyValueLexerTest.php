<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\KeyValueFlavor;
use HelgeSverre\Highlighter\Grammar\KeyValueLexer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run the lexer writes for $code, plain ones included, as [kind, text] —
 * straight from the lexer, without the registry.
 *
 * @return list<array{TokenKind, string}>
 */
function kv_runs(KeyValueFlavor $flavor, string $code): array
{
    $collector = new class implements Renderer {
        /** @var list<array{TokenKind, string}> */
        public array $runs = [];

        public function open(): void {}

        public function write(TokenKind $kind, string $text): void
        {
            $this->runs[] = [$kind, $text];
        }

        public function flush(): string
        {
            return '';
        }
    };
    new KeyValueLexer($flavor)->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ". */
function kv_tokens(KeyValueFlavor $flavor, string $code): string
{
    $out = [];
    foreach (kv_runs($flavor, $code) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

test('toml tokenizes', function (string $code, string $expected) {
    expect(kv_tokens(KeyValueFlavor::Toml, $code))->toBe($expected);
})->with([
    'a comment starts a line or follows a value, but not inside a string' => [
        "# top\na = 1 # one\nb = \"x # y\" # two\nc = 'p # q'",
        'comment:# top | property:a | operator:= | number:1 | comment:# one | property:b | operator:= | string:"x # y" | comment:# two | property:c | operator:= | string:\'p # q\'',
    ],
    'table and array-of-tables headers: brackets and dots are punctuation, names are types' => [
        "[server]\n[a.b]\n[[fruit.variety]] # c\n[ \"x y\" . z ]",
        'punctuation:[ | type:server | punctuation:] | punctuation:[ | type:a | punctuation:. | type:b | punctuation:] | punctuation:[[ | type:fruit | punctuation:. | type:variety | punctuation:]] | comment:# c | punctuation:[ | type:"x y" | punctuation:. | type:z | punctuation:]',
    ],
    'dotted and quoted keys; a dot inside a quoted key is part of it' => [
        "a.b = 1\n\"a b\" = 2\n'c'.d = 3\nsite.\"x.y\" = 4",
        'property:a | punctuation:. | property:b | operator:= | number:1 | property:"a b" | operator:= | number:2 | property:\'c\' | punctuation:. | property:d | operator:= | number:3 | property:site | punctuation:. | property:"x.y" | operator:= | number:4',
    ],
    'a basic string splits out its escapes' => [
        'a = "x\n\t\u00e9\U0001F600\"y\q"',
        'property:a | operator:= | string:"x | string-escape:\n | string-escape:\t | string-escape:\u00e9 | string-escape:\U0001F600 | string-escape:\" | string:y | string-escape:\q | string:"',
    ],
    'a short unicode escape is two bytes; a backslash before a non-ASCII character is text' => [
        'a = "\u12 \é"',
        'property:a | operator:= | string:" | string-escape:\u | string:12 \é"',
    ],
    'a literal string is raw' => [
        'a = \'C:\n\x\\\'',
        'property:a | operator:= | string:\'C:\n\x\\\'',
    ],
    'multi-line strings span lines; a backslash that ends a line is an escape of its own' => [
        "a = \"\"\"\none\\\n  two\\n\"\"\"\nb = '''\nraw \\n\n'''\nc = 1",
        "property:a | operator:= | string:\"\"\"\none | string-escape:\\ | string:\n  two | string-escape:\\n | string:\"\"\" | property:b | operator:= | string:'''\nraw \\n\n''' | property:c | operator:= | number:1",
    ],
    'one or two quotes inside a multi-line string, and right before its end, are text' => [
        "a = \"\"\"x \"\" y\"\"\"\"\"\nb = '''it's''''\nc = 1",
        "property:a | operator:= | string:\"\"\"x \"\" y\"\"\"\"\" | property:b | operator:= | string:'''it's'''' | property:c | operator:= | number:1",
    ],
    'integers and floats: signs, underscores, prefixes, exponents, inf and nan' => [
        'a = [0, +42, -17, 1_000, 3.14, -0.01, 5e+22, 6.26E-34, 0xDEAD_beef, 0o755, 0b1101, inf, -inf, +nan]',
        'property:a | operator:= | punctuation:[ | number:0 | punctuation:, | number:+42 | punctuation:, | number:-17 | punctuation:, | number:1_000 | punctuation:, | number:3.14 | punctuation:, | number:-0.01 | punctuation:, | number:5e+22 | punctuation:, | number:6.26E-34 | punctuation:, | number:0xDEAD_beef | punctuation:, | number:0o755 | punctuation:, | number:0b1101 | punctuation:, | number:inf | punctuation:, | number:-inf | punctuation:, | number:+nan | punctuation:]',
    ],
    'a word is a number only if all of it is one' => [
        'a = [1.2.3, 0xZZ, 12px, 0o8, 1e, info]',
        'property:a | operator:= | punctuation:[ | punctuation:, | punctuation:, | punctuation:, | punctuation:, | punctuation:, | punctuation:]',
    ],
    'dates and times are numbers' => [
        "a = 1979-05-27T07:32:00Z\nb = 1979-05-27 07:32:00.999-07:00\nc = 1979-05-27\nd = 07:32:00",
        'property:a | operator:= | number:1979-05-27T07:32:00Z | property:b | operator:= | number:1979-05-27 | number:07:32:00.999-07:00 | property:c | operator:= | number:1979-05-27 | property:d | operator:= | number:07:32:00',
    ],
    'true and false are constants, in lower case only' => [
        "a = true\nb = false\nc = True",
        'property:a | operator:= | constant:true | property:b | operator:= | constant:false | property:c | operator:=',
    ],
    'an array spans lines and may hold comments' => [
        "a = [\n  1, # one\n  \"two\",\n  [3, 4],\n]\nb = 2",
        'property:a | operator:= | punctuation:[ | number:1 | punctuation:, | comment:# one | string:"two" | punctuation:, | punctuation:[ | number:3 | punctuation:, | number:4 | punctuation:] | punctuation:, | punctuation:] | property:b | operator:= | number:2',
    ],
    'an inline table has keys, bare, dotted and quoted; a table inside an array too' => [
        "a = { x = 1, y.z = \"s\", \"q\" = [true] }\nb = [{ k = 'v' }, { k = 2 }]",
        'property:a | operator:= | punctuation:{ | property:x | operator:= | number:1 | punctuation:, | property:y | punctuation:. | property:z | operator:= | string:"s" | punctuation:, | property:"q" | operator:= | punctuation:[ | constant:true | punctuation:] | punctuation:} | property:b | operator:= | punctuation:[ | punctuation:{ | property:k | operator:= | string:\'v\' | punctuation:} | punctuation:, | punctuation:{ | property:k | operator:= | number:2 | punctuation:} | punctuation:]',
    ],
    'an unterminated string ends at the line break' => [
        "a = \"open\nb = 'open\nc = 1",
        'property:a | operator:= | string:"open | property:b | operator:= | string:\'open | property:c | operator:= | number:1',
    ],
    'an unterminated multi-line basic string runs to the end of the input' => [
        "a = \"\"\"x\nb = 1",
        "property:a | operator:= | string:\"\"\"x\nb = 1",
    ],
    'an unterminated multi-line literal string runs to the end of the input' => [
        "a = '''x\nb = 1",
        "property:a | operator:= | string:'''x\nb = 1",
    ],
    'a lone bracket, an unclosed header, an equals sign with no key and a bare word are plain lines' => [
        "[\n[a\n[[a]\n= 5\nword\n\"open = 1\n[ok]",
        'punctuation:[ | type:ok | punctuation:]',
    ],
    'a key with no value is still a key' => [
        "a =\nb = 1",
        'property:a | operator:= | property:b | operator:= | number:1',
    ],
    'an unclosed array ends at the next line that starts with a key and an equals sign' => [
        "a = [\n  1, # one\n  # two\nb = 2\nc = [ 1,\n  d.e = 3\nf = [\n\"q k\" = [\ntrue = 4",
        'property:a | operator:= | punctuation:[ | number:1 | punctuation:, | comment:# one | comment:# two | property:b | operator:= | number:2 | property:c | operator:= | punctuation:[ | number:1 | punctuation:, | property:d | punctuation:. | property:e | operator:= | number:3 | property:f | operator:= | punctuation:[ | property:"q k" | operator:= | punctuation:[ | property:true | operator:= | number:4',
    ],
    'an unclosed array ends at a table header alone on its line' => [
        "a = [\n  1,\n[server]\nb = [\n[[fruit.variety]] # c\nc = [\n  [ x.\"y z\" ]\r\nd = { k = [\n[t]\ne = 5",
        'property:a | operator:= | punctuation:[ | number:1 | punctuation:, | punctuation:[ | type:server | punctuation:] | property:b | operator:= | punctuation:[ | punctuation:[[ | type:fruit | punctuation:. | type:variety | punctuation:]] | comment:# c | property:c | operator:= | punctuation:[ | punctuation:[ | type:x | punctuation:. | type:"y z" | punctuation:] | property:d | operator:= | punctuation:{ | property:k | operator:= | punctuation:[ | punctuation:[ | type:t | punctuation:] | property:e | operator:= | number:5',
    ],
    'a bracketed value alone on its line is an element, not a header' => [
        "a = [\n[true]\n,\n[false]\n,\n[inf]\n,\n[nan]\n,\n[1]\n,\n[-1.5e3] # c\n,\n[1979-05-27]\n,\n[\"s\"]\n,\n['s']\n,\n[[2]]\n,\n[[\"t\"]]\n,\n[]\n]\nb = 1",
        'property:a | operator:= | punctuation:[ | punctuation:[ | constant:true | punctuation:] | punctuation:, | punctuation:[ | constant:false | punctuation:] | punctuation:, | punctuation:[ | number:inf | punctuation:] | punctuation:, | punctuation:[ | number:nan | punctuation:] | punctuation:, | punctuation:[ | number:1 | punctuation:] | punctuation:, | punctuation:[ | number:-1.5e3 | punctuation:] | comment:# c | punctuation:, | punctuation:[ | number:1979-05-27 | punctuation:] | punctuation:, | punctuation:[ | string:"s" | punctuation:] | punctuation:, | punctuation:[ | string:\'s\' | punctuation:] | punctuation:, | punctuation:[ | punctuation:[ | number:2 | punctuation:] | punctuation:] | punctuation:, | punctuation:[ | punctuation:[ | string:"t" | punctuation:] | punctuation:] | punctuation:, | punctuation:[ | punctuation:] | punctuation:] | property:b | operator:= | number:1',
    ],
    'closed arrays are read as before: nested over lines, inline tables, a header followed by more' => [
        "a = [[1, 2],\n  [3]]\nb = [\n  { k = 1 },\n  { \"k\" = 2 }\n]\nc = [\n  [x] ,\n  [y], [z]\n]\nd = 1",
        'property:a | operator:= | punctuation:[ | punctuation:[ | number:1 | punctuation:, | number:2 | punctuation:] | punctuation:, | punctuation:[ | number:3 | punctuation:] | punctuation:] | property:b | operator:= | punctuation:[ | punctuation:{ | property:k | operator:= | number:1 | punctuation:} | punctuation:, | punctuation:{ | property:"k" | operator:= | number:2 | punctuation:} | punctuation:] | property:c | operator:= | punctuation:[ | punctuation:[ | punctuation:] | punctuation:, | punctuation:[ | punctuation:] | punctuation:, | punctuation:[ | punctuation:] | punctuation:] | property:d | operator:= | number:1',
    ],
    'an inline table left open inside an array still reads on: its keys may start a line' => [
        "a = [ {\n  k = 1 }\n]\nb = 2",
        'property:a | operator:= | punctuation:[ | punctuation:{ | property:k | operator:= | number:1 | punctuation:} | punctuation:] | property:b | operator:= | number:2',
    ],
]);

test('ini tokenizes', function (string $code, string $expected) {
    expect(kv_tokens(KeyValueFlavor::Ini, $code))->toBe($expected);
})->with([
    'a comment starts a line with ; or #, or follows a value after a blank' => [
        "; one\n  # two\nkey = a ; b # c",
        'comment:; one | comment:# two | property:key | operator:= | string:a | comment:; b # c',
    ],
    'a section header: brackets are punctuation, the name is a type' => [
        "[database]\n[a b.c]",
        'punctuation:[ | type:database | punctuation:] | punctuation:[ | type:a b.c | punctuation:]',
    ],
    'a key is separated from its value by = or by :' => [
        "name = app\nhost: localhost\nfirst name=x\nurl = http://x:80/?a=b",
        'property:name | operator:= | string:app | property:host | operator:: | string:localhost | property:first name | operator:= | string:x | property:url | operator:= | string:http://x:80/?a=b',
    ],
    'a quoted value is a string; a value is a number only if all of it is one' => [
        "a = \"q s\"\nb = 42\nc = -1.5\nd = 0x1F\ne = 1.2.3\nf = 8080 tcp\ng = 1e3",
        'property:a | operator:= | string:"q s" | property:b | operator:= | number:42 | property:c | operator:= | number:-1.5 | property:d | operator:= | number:0x1F | property:e | operator:= | string:1.2.3 | property:f | operator:= | string:8080 tcp | property:g | operator:= | number:1e3',
    ],
    'boolean and null words are constants in any casing, and only as a whole value' => [
        "a = true\nb = OFF\nc = Yes\nd = no\ne = null\nf = on\ng = False\nh = nope\ni = true story",
        'property:a | operator:= | constant:true | property:b | operator:= | constant:OFF | property:c | operator:= | constant:Yes | property:d | operator:= | constant:no | property:e | operator:= | constant:null | property:f | operator:= | constant:on | property:g | operator:= | constant:False | property:h | operator:= | string:nope | property:i | operator:= | string:true story',
    ],
    'an unclosed section, a separator with no key and a line of several words are plain lines' => [
        "[open\n= x\n: y\ntwo words\n[ok]",
        'punctuation:[ | type:ok | punctuation:]',
    ],
    'a key with no value, and an unterminated quote, which is still a string' => [
        "key =\nk = 'open",
        'property:key | operator:= | property:k | operator:= | string:\'open',
    ],
    'a quoted string keeps its comment characters; an escaped quote or backslash in double quotes is an escape' => [
        "name = \"a ; b\" ; note\npath = 'x # y'\ns = \"say \\\"hi\\\" ; ok\" tail\nn = \"5\" 7\ne = \"\"",
        'property:name | operator:= | string:"a ; b" | comment:; note | property:path | operator:= | string:\'x # y\' | property:s | operator:= | string:"say  | string-escape:\" | string:hi | string-escape:\" | string: ; ok" tail | property:n | operator:= | string:"5" 7 | property:e | operator:= | string:""',
    ],
    'a quote that is not closed on its line is value text; a Windows path in quotes has no escapes' => [
        "a = \"open ; x\nb = 'open # y\nc = x \"q ; r\" z\nd = \"C:\\dir\\\"",
        'property:a | operator:= | string:"open | comment:; x | property:b | operator:= | string:\'open | comment:# y | property:c | operator:= | string:x "q ; r" z | property:d | operator:= | string:"C:\dir\"',
    ],
    'an inline comment needs a blank before it; a hash also needs one after it' => [
        "a = b;c\nb = x ;c\nc = #fff\nd = x #y\ne = x # y\nf = ; none\ng = # none\nh = a;b # c",
        'property:a | operator:= | string:b;c | property:b | operator:= | string:x | comment:;c | property:c | operator:= | string:#fff | property:d | operator:= | string:x #y | property:e | operator:= | string:x | comment:# y | property:f | operator:= | comment:; none | property:g | operator:= | comment:# none | property:h | operator:= | string:a;b | comment:# c',
    ],
    'numbers with a size, time or percent unit; a constant expression; a single constant with an underscore' => [
        "a = 128M\nb = 1.5GB\nc = 30s\nd = 5 min\ne = 50%\nf = 12 monkeys\ng = E_ALL & ~E_NOTICE\nh = LC_ALL\ni = README\nj = (A | B) ^ C\nk = none",
        'property:a | operator:= | number:128M | property:b | operator:= | number:1.5GB | property:c | operator:= | number:30s | property:d | operator:= | number:5 min | property:e | operator:= | number:50% | property:f | operator:= | string:12 monkeys | property:g | operator:= | constant:E_ALL | operator:& | operator:~ | constant:E_NOTICE | property:h | operator:= | constant:LC_ALL | property:i | operator:= | string:README | property:j | operator:= | punctuation:( | constant:A | operator:| | constant:B | punctuation:) | operator:^ | constant:C | property:k | operator:= | constant:none',
    ],
    'references in value text and double quotes, not in single quotes' => [
        "a = \${HOME}/x\nb = %(base)s/lib\nc = \"\$USER \${a.b}\"\nd = '\${raw}'\ne = pa\$word 100% \$x",
        'property:a | operator:= | variable:${HOME} | string:/x | property:b | operator:= | variable:%(base)s | string:/lib | property:c | operator:= | string:" | variable:$USER | string:  | variable:${a.b} | string:" | property:d | operator:= | string:\'${raw}\' | property:e | operator:= | string:pa$word 100% $x',
    ],
    'section headers: a subsection, a glob with brackets, a comment after it' => [
        "[remote \"origin\"]\n[*.[ch]]\n[*.{js,ts}]\n[core] ; c\n[a] tail\n[\"q\"]",
        'punctuation:[ | type:remote | string:"origin" | punctuation:] | punctuation:[ | type:*.[ch] | punctuation:] | punctuation:[ | type:*.{js,ts} | punctuation:] | punctuation:[ | type:core | punctuation:] | comment:; c | punctuation:[ | type:a | punctuation:] | punctuation:[ | type:"q" | punctuation:]',
    ],
    'a key without a value, alone or before a comment; my.cnf includes; a properties comment' => [
        "skip-networking\nquick # fast\n!include /etc/my.cnf.d\n!includedir /etc/conf.d ; all\n! a comment",
        'property:skip-networking | property:quick | comment:# fast | keyword:!include | string:/etc/my.cnf.d | keyword:!includedir | string:/etc/conf.d | comment:; all | comment:! a comment',
    ],
    'a colon inside a key gives way to the equals sign after it' => [
        "core:name = x\na:b=c\nhost: a=b\ncmd:run --a=b\nport:587",
        'property:core:name | operator:= | string:x | property:a:b | operator:= | string:c | property:host | operator:: | string:a=b | property:cmd | operator:: | string:run --a=b | property:port | operator:: | number:587',
    ],
    'deeper-indented lines continue a value; a line that reads as a key ends a value that is not empty' => [
        "deps =\n    requests>=2.0\n    name==1.0  # pinned\n    # note\n    key = value\nnext = 1\ntext = one\n  two\n  three = 3\n[s]\n\ta = 1\n\tb = 2",
        'property:deps | operator:= | string:requests>=2.0 | string:name==1.0 | comment:# pinned | comment:# note | string:key = value | property:next | operator:= | number:1 | property:text | operator:= | string:one | string:two | property:three | operator:= | number:3 | punctuation:[ | type:s | punctuation:] | property:a | operator:= | number:1 | property:b | operator:= | number:2',
    ],
    'a backslash at the end of a line continues the value when the next line is indented' => [
        "run = a \\\n    b \\\n    c\ndir = C:\\logs\\\nnext = 1\nesc = a \\\\\n  b",
        'property:run | operator:= | string:a  | string-escape:\\ | string:b  | string-escape:\\ | string:c | property:dir | operator:= | string:C:\\logs\\ | property:next | operator:= | number:1 | property:esc | operator:= | string:a \\\\ | string:b',
    ],
]);

test('env tokenizes', function (string $code, string $expected) {
    expect(kv_tokens(KeyValueFlavor::Env, $code))->toBe($expected);
})->with([
    'a comment line, an assignment, and export as a keyword' => [
        "# c\nexport APP_ENV=production\nDEBUG=false\nexport\tNAME",
        'comment:# c | keyword:export | variable:APP_ENV | operator:= | string:production | variable:DEBUG | operator:= | string:false | keyword:export | variable:NAME',
    ],
    'a key named like export is a key' => [
        "export=1\nexported=2",
        'variable:export | operator:= | string:1 | variable:exported | operator:= | string:2',
    ],
    'a single-quoted value is raw' => [
        'A=\'raw $HOME ${X} \n # no\'',
        'variable:A | operator:= | string:\'raw $HOME ${X} \n # no\'',
    ],
    'a double-quoted value splits out escapes and variables' => [
        'A="hi\n$USER and ${HOME}/x \$Y"',
        'variable:A | operator:= | string:"hi | string-escape:\n | variable:$USER | string: and  | variable:${HOME} | string:/x  | string-escape:\$ | string:Y"',
    ],
    'an unquoted value is a string with its variables' => [
        "URL=http://\$HOST:\${PORT}/p\nHOME_DIR=\$HOME",
        'variable:URL | operator:= | string:http:// | variable:$HOST | string:: | variable:${PORT} | string:/p | variable:HOME_DIR | operator:= | variable:$HOME',
    ],
    'a dollar sign that names nothing is text' => [
        'PRICE=$5 $ ${x ${} "$"',
        'variable:PRICE | operator:= | string:$5 $ ${x ${} "$"',
    ],
    'a comment after a value needs a blank before it, and is not one inside quotes' => [
        "A=b # one\nCOLOR=#fff\nB=\"x # y\" # two\nC='p # q'\t# three\nD= # four",
        'variable:A | operator:= | string:b | comment:# one | variable:COLOR | operator:= | string:#fff | variable:B | operator:= | string:"x # y" | comment:# two | variable:C | operator:= | string:\'p # q\' | comment:# three | variable:D | operator:= | comment:# four',
    ],
    'an empty value; blanks around the equals sign' => [
        "EMPTY=\nA = b",
        'variable:EMPTY | operator:= | variable:A | operator:= | string:b',
    ],
    'an equals sign with no key, a bare export and a sentence are plain lines' => [
        "=x\nexport\nnot a pair\nexport = 1\nOK=1",
        'variable:OK | operator:= | string:1',
    ],
    'an unterminated quote ends at the line break' => [
        "A=\"open \$X\nB='open\nC=1",
        'variable:A | operator:= | string:"open  | variable:$X | variable:B | operator:= | string:\'open | variable:C | operator:= | string:1',
    ],
]);

test('blanks at the end of a value stay outside its token', function () {
    $texts = static fn (KeyValueFlavor $flavor, string $code): array => array_map(
        static fn (array $run): string => $run[0]->value . ':' . $run[1],
        kv_runs($flavor, $code),
    );

    expect($texts(KeyValueFlavor::Ini, "a = b c \r\n"))->toBe(['property:a', 'plain: ', 'operator:=', 'plain: ', 'string:b c', "plain: \r", "plain:\n"]);
    expect($texts(KeyValueFlavor::Ini, "a = \"b ; c\"  ; d \r\n"))->toBe([
        'property:a',
        'plain: ',
        'operator:=',
        'plain: ',
        'string:"b ; c"',
        'plain:  ',
        "comment:; d \r",
        "plain:\n",
    ]);
    expect($texts(KeyValueFlavor::Ini, "a = 'b' \r\n"))->toBe(['property:a', 'plain: ', 'operator:=', 'plain: ', "string:'b'", "plain: \r", "plain:\n"]);
    expect($texts(KeyValueFlavor::Env, "A=b c \r\n"))->toBe(['variable:A', 'operator:=', 'string:b c', "plain: \r", "plain:\n"]);
    expect($texts(KeyValueFlavor::Env, 'A=b  # c'))->toBe(['variable:A', 'operator:=', 'string:b', 'plain:  ', 'comment:# c']);
});

test('every byte is emitted exactly once and no run is empty', function (KeyValueFlavor $flavor) {
    $openers = [
        '[',
        '[[',
        ']',
        '{',
        '}',
        '"',
        "'",
        '"""',
        "'''",
        '=',
        '.',
        '#',
        ';',
        ':',
        '$',
        '${',
        '\\',
        'a = [',
        'a = {',
        'a = "',
        "a = '",
        'a = """',
        "a = '''",
        'a = "\\',
        "a = [\n[x]",
        "a = [\n[[x]]",
        "a = [\nb =",
        "a = [\n\"b",
        "a = [\n[\"b\"",
        'a = "x" ;',
        "a = 'x' '",
        'A="${',
        'A=$',
        'export ',
        'a.',
        'a."',
        "\r",
        "\r\n",
    ];
    $inputs = [
        '',
        ' ',
        "\n",
        "\n\n",
        "\t",
        "\xff\xfe",
        "a = \xff\xfe",
        "[\xff]",
        "\x00",
        "a\x00 = \x00",
        "a = \"\x00\\",
        "A=\"\xff\$\xfe",
        '日本語 = "café"',
        'a = """' . "\n\\",
        "a = 1\r\nb = 2\r\n",
    ];
    foreach ($openers as $opener) {
        $inputs[] = $opener;
        $inputs[] = $opener . "\n";
        $inputs[] = str_repeat($opener, 50);
        $inputs[] = str_repeat($opener . "\n", 50);
        $inputs[] = 'key = ' . str_repeat($opener, 50);
    }

    foreach ($inputs as $input) {
        $runs = kv_runs($flavor, $input);

        expect(implode('', array_column($runs, 1)))->toBe($input);
        expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
    }
})->with(KeyValueFlavor::cases());

test('adversarial input scales linearly', function (KeyValueFlavor $flavor, string $unit, string $prefix = '') {
    $lexer = new KeyValueLexer($flavor);
    $discard = new class implements Renderer {
        public function open(): void {}

        public function write(TokenKind $kind, string $text): void {}

        public function flush(): string
        {
            return '';
        }
    };

    // Best of three, so a busy machine does not turn into a false alarm.
    $time = static function (string $input) use ($lexer, $discard): float {
        $best = INF;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $start = hrtime(true);
            $lexer->tokenize($input, $discard);
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    };

    // 4x the input: linear work takes ~4x the time, quadratic ~16x.
    $small = $time($prefix . str_repeat($unit, (int) (8_192 / strlen($unit))));
    $large = $time($prefix . str_repeat($unit, (int) (32_768 / strlen($unit))));

    expect($large)->toBeLessThan(max(1.0, $small * 10), "{$flavor->value}: {$small} ms at 8 KB, {$large} ms at 32 KB");
})->with([
    'toml: open brackets on one line' => [KeyValueFlavor::Toml, '['],
    'toml: open brackets, a line each' => [KeyValueFlavor::Toml, "[\n"],
    'toml: unclosed headers' => [KeyValueFlavor::Toml, '[a.'],
    'toml: double quotes' => [KeyValueFlavor::Toml, '"'],
    'toml: unclosed quoted keys' => [KeyValueFlavor::Toml, '"a.'],
    'toml: dotted key parts with no equals sign' => [KeyValueFlavor::Toml, 'a . '],
    'toml: equals signs' => [KeyValueFlavor::Toml, '= '],
    'toml: nested arrays' => [KeyValueFlavor::Toml, 'a = ['],
    'toml: unclosed arrays, a line each' => [KeyValueFlavor::Toml, "a = [\n"],
    'toml: unclosed arrays before a header' => [KeyValueFlavor::Toml, "a = [\n[t]\n"],
    'toml: open brackets, a line each, in one array' => [KeyValueFlavor::Toml, "[\n", 'a = '],
    'toml: open brackets on one line, in one array' => [KeyValueFlavor::Toml, '[', 'a = '],
    'toml: elements that look like headers, in one array' => [KeyValueFlavor::Toml, "[1]\n,", 'a = ['],
    'toml: unclosed headers, a line each, in one array' => [KeyValueFlavor::Toml, "[a.\n", 'a = ['],
    'toml: dotted key parts, a line each, in one array' => [KeyValueFlavor::Toml, "a . b\n", 'a = ['],
    'toml: dotted key parts on one line, in one array' => [KeyValueFlavor::Toml, 'a . ', "a = [\n"],
    'toml: unclosed quoted keys, a line each, in one array' => [KeyValueFlavor::Toml, "\"a\n", 'a = ['],
    'toml: nested inline tables' => [KeyValueFlavor::Toml, 'a = { '],
    'toml: unterminated strings, a line each' => [KeyValueFlavor::Toml, "a = \"x\n"],
    'toml: multi-line basic string openers' => [KeyValueFlavor::Toml, 'a = """ '],
    'toml: multi-line literal string openers' => [KeyValueFlavor::Toml, "a = ''' "],
    'toml: pairs of quotes in a multi-line string' => [KeyValueFlavor::Toml, '"" '],
    'toml: backslashes in a string' => [KeyValueFlavor::Toml, '"\\u'],
    'toml: one long word as a value' => [KeyValueFlavor::Toml, '1_'],
    'ini: open brackets' => [KeyValueFlavor::Ini, '['],
    'ini: separators' => [KeyValueFlavor::Ini, '=:'],
    'ini: quotes in a value' => [KeyValueFlavor::Ini, 'a="'],
    'ini: quoted values, a line each' => [KeyValueFlavor::Ini, "a=\"x\" ; y\n"],
    'ini: escaped quotes in a quoted value' => [KeyValueFlavor::Ini, '\\"', 'a="'],
    'ini: unclosed quotes of both kinds' => [KeyValueFlavor::Ini, '"\'', 'a='],
    'ini: unclosed references' => [KeyValueFlavor::Ini, '${', 'a='],
    'ini: unclosed percent references' => [KeyValueFlavor::Ini, '%(a', 'a='],
    'ini: comment candidates without a blank' => [KeyValueFlavor::Ini, ';#', 'a=x'],
    'ini: continuation lines' => [KeyValueFlavor::Ini, "\n  x", 'a='],
    'ini: backslash continuations' => [KeyValueFlavor::Ini, "x \\\n  ", 'a='],
    'ini: indented keys' => [KeyValueFlavor::Ini, "\n  a = b"],
    'ini: brackets in a header' => [KeyValueFlavor::Ini, '[]'],
    'ini: colons before an equals sign' => [KeyValueFlavor::Ini, 'a:'],
    'ini: constant expressions' => [KeyValueFlavor::Ini, 'A & ', 'a='],
    'env: unclosed variable braces' => [KeyValueFlavor::Env, '${a'],
    'env: unclosed variable braces in a quoted value' => [KeyValueFlavor::Env, 'A="${a'],
    'env: dollar signs' => [KeyValueFlavor::Env, 'A=$'],
    'env: export without a name' => [KeyValueFlavor::Env, 'export '],
    'env: hashes in a value' => [KeyValueFlavor::Env, 'A= #'],
    'env: unterminated quotes, a line each' => [KeyValueFlavor::Env, "A=\"\\\n"],
]);
