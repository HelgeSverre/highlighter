<?php

declare(strict_types=1);

test('yaml tokenizes', function (string $code, string $expected) {
    expect(tokens('yaml', $code))->toBe($expected);
})->with([
    'a comment starts a line or follows white space; inside a scalar or a quote # is text' => [
        "# top\nkey: a#b # note\nurl: \"x # y\"\n\t# tabbed",
        'comment:# top | property:key | punctuation:: | string:a#b | comment:# note | property:url | punctuation:: | string:"x # y" | comment:# tabbed',
    ],
    'plain and quoted keys; a colon separates only before white space or the end' => [
        "name: app\n\"a b\": 1\n'c': 2\nurl: http://x:80/p\ntime: 12:30\nlast:",
        'property:name | punctuation:: | string:app | property:"a b" | punctuation:: | number:1 | property:\'c\' | punctuation:: | number:2 | property:url | punctuation:: | string:http://x:80/p | property:time | punctuation:: | string:12:30 | property:last | punctuation::',
    ],
    'a key keeps its inner spaces and loses the ones before the colon; a number as a key is a key' => [
        "first name : x\n8080: http\ntrue: y",
        'property:first name | punctuation:: | string:x | property:8080 | punctuation:: | string:http | property:true | punctuation:: | string:y',
    ],
    'double quotes split out their escapes; single quotes only the doubled quote' => [
        '- "a\\n\\x41\\u00e9\\U0001F600\\"b\\q"' . "\n- 'it''s \\n'",
        'punctuation:- | string:"a | string-escape:\\n | string-escape:\\x41 | string-escape:\\u00e9 | string-escape:\\U0001F600 | string-escape:\\" | string:b | string-escape:\\q | string:" | punctuation:- | string:\'it | string-escape:\'\' | string:s \\n\'',
    ],
    'a short hex escape is two bytes; a backslash before a non-ASCII character is text' => [
        '"\\xZ \\u12 \\é"',
        'string:" | string-escape:\\x | string:Z  | string-escape:\\u | string:12 \\é"',
    ],
    'quoted scalars span lines; a backslash at the end of a line is an escape of its own' => [
        "a: \"one\\\n  two\"\nb: 'three\n  four'\nc: 1",
        "property:a | punctuation:: | string:\"one | string-escape:\\ | string:\n  two\" | property:b | punctuation:: | string:'three\n  four' | property:c | punctuation:: | number:1",
    ],
    'numbers in every form' => [
        '[0, 42, -17, +3, 3.14, -0.5, .5, 1., 1e3, 1.5E-3, 0x1F, 0o17, .inf, -.Inf, +.INF, .nan, .NaN]',
        'punctuation:[ | number:0 | punctuation:, | number:42 | punctuation:, | number:-17 | punctuation:, | number:+3 | punctuation:, | number:3.14 | punctuation:, | number:-0.5 | punctuation:, | number:.5 | punctuation:, | number:1. | punctuation:, | number:1e3 | punctuation:, | number:1.5E-3 | punctuation:, | number:0x1F | punctuation:, | number:0o17 | punctuation:, | number:.inf | punctuation:, | number:-.Inf | punctuation:, | number:+.INF | punctuation:, | number:.nan | punctuation:, | number:.NaN | punctuation:]',
    ],
    'a scalar is a number only if all of it is one' => [
        '[1.2.3, 1e, 0x, 0xG, 0o8, 12px, -, ., -.nan, 2024-01-01, 1 2, .info]',
        'punctuation:[ | string:1.2.3 | punctuation:, | string:1e | punctuation:, | string:0x | punctuation:, | string:0xG | punctuation:, | string:0o8 | punctuation:, | string:12px | punctuation:, | string:- | punctuation:, | string:. | punctuation:, | string:-.nan | punctuation:, | string:2024-01-01 | punctuation:, | string:1 2 | punctuation:, | string:.info | punctuation:]',
    ],
    'constants in their accepted casings, and only as a whole scalar' => [
        "- true\n- False\n- YES\n- no\n- On\n- off\n- null\n- NULL\n- ~\n- true story\n- tRUE\n- nope\n- y",
        'punctuation:- | constant:true | punctuation:- | constant:False | punctuation:- | constant:YES | punctuation:- | constant:no | punctuation:- | constant:On | punctuation:- | constant:off | punctuation:- | constant:null | punctuation:- | constant:NULL | punctuation:- | constant:~ | punctuation:- | string:true story | punctuation:- | string:tRUE | punctuation:- | string:nope | punctuation:- | string:y',
    ],
    'a literal block scalar runs to the first line indented no deeper than its key' => [
        "run: |\n  echo # not a comment\n\n    key: not a key\nnext: 1",
        "property:run | punctuation:: | operator:| | string:  echo # not a comment\n\n    key: not a key | property:next | punctuation:: | number:1",
    ],
    'block scalar indicators, a comment on the header, and a body under a dash' => [
        "a: >-\n  folded\nb: |+ # keep\n  kept\nc: |2\n    two\n- >\n one\n- x",
        'property:a | punctuation:: | operator:>- | string:  folded | property:b | punctuation:: | operator:|+ | comment:# keep | string:  kept | property:c | punctuation:: | operator:|2 | string:    two | punctuation:- | operator:> | string: one | punctuation:- | string:x',
    ],
    'the body under "- key: |" must be deeper than the key, not than the dash' => [
        "- run: |\n    body\n  env: prod",
        'punctuation:- | property:run | punctuation:: | operator:| | string:    body | property:env | punctuation:: | string:prod',
    ],
    'a block scalar after a document marker may sit in the first column, up to the next marker' => [
        "--- |\ntext: here\n...\n--- >\n",
        'keyword:--- | operator:| | string:text: here | keyword:... | keyword:--- | operator:>',
    ],
    'a | or > that is not a block header is scalar text' => [
        "a: | b\nc: >x\nd: [|, >]",
        'property:a | punctuation:: | string:| b | property:c | punctuation:: | string:>x | property:d | punctuation:: | punctuation:[ | string:| | punctuation:, | string:> | punctuation:]',
    ],
    'sequence dashes nest; a dash needs white space after it' => [
        "- - a\n  - -1\n- -x\n-",
        'punctuation:- | punctuation:- | string:a | punctuation:- | number:-1 | punctuation:- | string:-x | punctuation:-',
    ],
    'flow collections: keys, nested values, and a colon right after a quoted key' => [
        '{a: 1, "b":2, c: [x, {d: ~}], e:3, f:, g}',
        'punctuation:{ | property:a | punctuation:: | number:1 | punctuation:, | property:"b" | punctuation:: | number:2 | punctuation:, | property:c | punctuation:: | punctuation:[ | string:x | punctuation:, | punctuation:{ | property:d | punctuation:: | constant:~ | punctuation:} | punctuation:] | punctuation:, | string:e:3 | punctuation:, | property:f | punctuation:: | punctuation:, | string:g | punctuation:}',
    ],
    'outside a flow collection the flow indicators are scalar text' => [
        'k: a, b [c] {d}',
        'property:k | punctuation:: | string:a, b [c] {d}',
    ],
    'anchors, aliases and the merge key' => [
        "base: &base-1 {a: 1}\nuse:\n  <<: *base-1\n  list: [*x, &y z]\n  not: <<\n  glob: * x",
        'property:base | punctuation:: | variable:&base-1 | punctuation:{ | property:a | punctuation:: | number:1 | punctuation:} | property:use | punctuation:: | operator:<< | punctuation:: | variable:*base-1 | property:list | punctuation:: | punctuation:[ | variable:*x | punctuation:, | variable:&y | string:z | punctuation:] | property:not | punctuation:: | string:<< | property:glob | punctuation:: | string:* x',
    ],
    'tags: secondary, local, named handle, verbatim and the bare !' => [
        "a: !!str 1\nb: !custom {x: 1}\nc: !e!tag v\nd: !<tag:yaml.org,2002:int> 2\ne: ! x\nf: [!!int 3]",
        'property:a | punctuation:: | type:!!str | number:1 | property:b | punctuation:: | type:!custom | punctuation:{ | property:x | punctuation:: | number:1 | punctuation:} | property:c | punctuation:: | type:!e!tag | string:v | property:d | punctuation:: | type:!<tag:yaml.org,2002:int> | number:2 | property:e | punctuation:: | type:! | string:x | property:f | punctuation:: | punctuation:[ | type:!!int | number:3 | punctuation:]',
    ],
    'directives and document markers belong to the first column' => [
        "%YAML 1.2\n%TAG !e! tag:example.com,2000:\n---\na: 50%\n  --- x\n...\n---x\n--- # doc",
        'annotation:%YAML 1.2 | annotation:%TAG !e! tag:example.com,2000: | keyword:--- | property:a | punctuation:: | string:50% | string:--- x | keyword:... | string:---x | keyword:--- | comment:# doc',
    ],
    'an explicit key is a key without a colon after it; so is the scalar after ? in a flow mapping' => [
        "? plain\n: value\n? \"quoted\"\n: [1]\n? - a\n?x: 1\n{? k, ? j: 1}",
        'punctuation:? | property:plain | punctuation:: | string:value | punctuation:? | property:"quoted" | punctuation:: | punctuation:[ | number:1 | punctuation:] | punctuation:? | punctuation:- | string:a | property:?x | punctuation:: | number:1 | punctuation:{ | punctuation:? | property:k | punctuation:, | punctuation:? | property:j | punctuation:: | number:1 | punctuation:}',
    ],
    'the continuation lines of a multi-line plain scalar are strings line by line' => [
        "text: first line\n  second line\n  third # c",
        'property:text | punctuation:: | string:first line | string:second line | string:third | comment:# c',
    ],
    'broken input: an unterminated quote runs to the end, as it does for a parser' => [
        "a: \"open \\n\nb: 1\\",
        "property:a | punctuation:: | string:\"open  | string-escape:\\n | string:\nb: 1\\",
    ],
    'broken input: an unterminated single quote, with a doubled quote at the very end' => [
        "k: 'it''s\n''",
        "property:k | punctuation:: | string:'it | string-escape:'' | string:s\n | string-escape:''",
    ],
    'broken input: an unclosed flow collection ends at the next document marker; stray closers are punctuation' => [
        "a: [1, {b: 2\n- x\n---\n- y ] }\n!<open tag",
        'property:a | punctuation:: | punctuation:[ | number:1 | punctuation:, | punctuation:{ | property:b | punctuation:: | number:2 | string:- x | keyword:--- | punctuation:- | string:y ] } | type:!<open | string:tag',
    ],
    'broken input: tabs separate like spaces, but do not count as indentation' => [
        "a:\t1\t# c\n-\tb\nk: |\n\ttext\nm: |\t\n  body",
        'property:a | punctuation:: | number:1 | comment:# c | punctuation:- | string:b | property:k | punctuation:: | operator:| | string:text | property:m | punctuation:: | operator:| | string:  body',
    ],
    'broken input: block scalars at the end of the input' => [
        "a: |\n  x\n\n\nb: >-",
        'property:a | punctuation:: | operator:| | string:  x | property:b | punctuation:: | operator:>-',
    ],
    'broken input: lone indicators' => [
        '& * ! : ? - , ] } | > % @ `',
        'property:& * ! | punctuation:: | punctuation:? | punctuation:- | punctuation:, | punctuation:] | punctuation:} | string:| > % @ `',
    ],
    'the special floats, with signs and in each casing, and near misses' => [
        '[.inf, -.INF, +.Inf, .nan, .NaN, .NAN, -.nan, .infx, .5, +.5, .5x, 1e3, 1e, 0x, 0o8]',
        'punctuation:[ | number:.inf | punctuation:, | number:-.INF | punctuation:, | number:+.Inf | punctuation:, | number:.nan | punctuation:, | number:.NaN | punctuation:, | number:.NAN | punctuation:, | string:-.nan | punctuation:, | string:.infx | punctuation:, | number:.5 | punctuation:, | number:+.5 | punctuation:, | string:.5x | punctuation:, | number:1e3 | punctuation:, | string:1e | punctuation:, | string:0x | punctuation:, | string:0o8 | punctuation:]',
    ],
]);

test('yaml keeps white space, and the blank lines around a block scalar, out of the tokens', function () {
    expect(runs('yaml', "k: |-  \n\n  a\n   b\n\n\nn:  v  # c\n"))->toBe([
        'property:k',
        'punctuation::',
        'plain: ',
        'operator:|-',
        'plain:  ',
        "plain:\n\n",
        "string:  a\n   b",
        "plain:\n\n\n",
        'property:n',
        'punctuation::',
        'plain:  ',
        'string:v',
        'plain:  ',
        'comment:# c',
        "plain:\n",
    ]);
});

test('yaml tokenizes its sample without leaving structure unrecognized', function () {
    $code = (string) file_get_contents(dirname(__DIR__, 2) . '/examples/sample.yaml');
    $kinds = array_unique(array_map(static fn (string $run): string => explode(':', $run, 2)[0], runs('yaml', $code)));
    sort($kinds);

    expect(implode('', array_map(static fn (string $run): string => explode(':', $run, 2)[1], runs('yaml', $code))))
        ->toBe($code)
        ->and($kinds)
        ->toBe([
            'annotation',
            'comment',
            'constant',
            'keyword',
            'number',
            'operator',
            'plain',
            'property',
            'punctuation',
            'string',
            'string-escape',
            'type',
            'variable',
        ]);
});
