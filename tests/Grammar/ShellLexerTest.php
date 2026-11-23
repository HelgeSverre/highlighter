<?php

declare(strict_types=1);

test('shell tokenizes', function (string $code, string $expected) {
    expect(tokens('bash', $code))->toBe($expected);
})->with([
    'a comment starts only at the start of a word; a shebang is a comment' => [
        "#!/bin/bash\n# note\necho a#b \$# \${#x} # trailing\nx=#no",
        'comment:#!/bin/bash | comment:# note | function:echo | variable:$# | variable:${#x} | comment:# trailing | variable:x | operator:=',
    ],
    'single quotes are raw and may span lines' => [
        "echo 'it''s\n\$x \\' done",
        "function:echo | string:'it' | string:'s\n\$x \\'",
    ],
    'double quotes span lines, with escapes and expansions inside' => [
        "echo \"a\\n \$x \${y} \$(pwd) `id` \\\" \$\nb\"",
        "function:echo | string:\"a | string-escape:\\n | string:  | variable:\$x | string:  | variable:\${y} | string:  | punctuation:\$( | function:pwd | punctuation:) | string:  | punctuation:` | function:id | punctuation:` | string:  | string-escape:\\\" | string: \$\nb\"",
    ],
    'ANSI-C strings have C escapes; a translated string is an ordinary string after its dollar' => [
        "printf \$'a\\tb\\x41\\u00e9\\'c' \$\"loc\"",
        "function:printf | string:\$'a | string-escape:\\t | string:b | string-escape:\\x41 | string-escape:\\u00e9 | string-escape:\\' | string:c' | string:\"loc\"",
    ],
    'variables, special parameters and a lone dollar' => [
        'echo $name $1 $@ $? $# $$ $! $* $- $ ${name} ${#arr[@]} ${!ref}',
        'function:echo | variable:$name | variable:$1 | variable:$@ | variable:$? | variable:$# | variable:$$ | variable:$! | variable:$* | variable:$- | variable:${name} | variable:${#arr[@]} | variable:${!ref}',
    ],
    'a parameter expansion with an operator opens a word that is tokenized in turn' => [
        'echo ${x:-default} ${path##*/} ${v/a/"$b"} ${arr[$i]} "${x:-it\'s}" ${y:-\'q}\'}',
        'function:echo | variable:${x | operator::- | string:default | variable:} | variable:${path | operator:## | string:*/ | variable:} | variable:${v | operator:/ | string:a/ | string:" | variable:$b | string:" | variable:} | variable:${arr | string:[ | variable:$i | string:] | variable:} | string:" | variable:${x | operator::- | string:it | string:s | variable:} | string:" | variable:${y | operator::- | string:\'q}\' | variable:}',
    ],
    'assignments name the variable, also in front of a command and after export and local' => [
        "NAME=value COUNT+=1 LANG=C sort file\nexport PATH=\"\$HOME/bin:\$PATH\" EDITOR\nlocal -r x=5 y\narr[0]=a list=(one two) n=42",
        'variable:NAME | operator:= | variable:COUNT | operator:+= | number:1 | variable:LANG | operator:= | function:sort | function:export | variable:PATH | operator:= | string:" | variable:$HOME | string:/bin: | variable:$PATH | string:" | variable:EDITOR | function:local | property:-r | variable:x | operator:= | number:5 | variable:y | variable:arr | operator:= | variable:list | operator:= | punctuation:( | punctuation:) | variable:n | operator:= | number:42',
    ],
    'command substitution is code; arithmetic has variables, numbers and operators' => [
        'now=$(date +%s); echo $((now + 2 * (x - 1))) ; (( i++ )); x=$(( 16#ff ))',
        'variable:now | operator:= | punctuation:$( | function:date | punctuation:) | operator:; | function:echo | punctuation:$(( | variable:now | operator:+ | number:2 | operator:* | punctuation:( | variable:x | operator:- | number:1 | punctuation:) | punctuation:)) | operator:; | punctuation:(( | variable:i | operator:++ | punctuation:)) | operator:; | variable:x | operator:= | punctuation:$(( | number:16#ff | punctuation:))',
    ],
    'nested quoting: each level is closed by its own closer' => [
        'echo "$(echo "${a:-"$(b)"}")" `echo \\`x\\``',
        'function:echo | string:" | punctuation:$( | function:echo | string:" | variable:${a | operator::- | string:" | punctuation:$( | function:b | punctuation:) | string:" | variable:} | string:" | punctuation:) | string:" | punctuation:` | function:echo | string-escape:\\` | string-escape:\\` | punctuation:`',
    ],
    'keywords where a command may start; the same words as arguments are not keywords' => [
        "if true; then echo done; elif ! false; then :; else exit 1; fi\nwhile read -r line; do echo \"\$line\"; done < in.txt\ntime { ls; }\necho { if } ! in",
        'keyword:if | function:true | operator:; | keyword:then | function:echo | operator:; | keyword:elif | keyword:! | function:false | operator:; | keyword:then | function:: | operator:; | keyword:else | function:exit | number:1 | operator:; | keyword:fi | keyword:while | function:read | property:-r | operator:; | keyword:do | function:echo | string:" | variable:$line | string:" | operator:; | keyword:done | operator:< | keyword:time | keyword:{ | function:ls | operator:; | keyword:} | function:echo',
    ],
    'a test: [[ ]] are keywords, comparisons are operators, nothing inside is a command' => [
        '[ "$a" = b ] && [[ ! -d $d || ( $x != y ) ]]; until [[ -f $f && $a == b ]]; do sleep 1; done',
        'function:[ | string:" | variable:$a | string:" | operator:= | operator:&& | keyword:[[ | operator:! | property:-d | variable:$d | operator:|| | punctuation:( | variable:$x | operator:!= | punctuation:) | keyword:]] | operator:; | keyword:until | keyword:[[ | property:-f | variable:$f | operator:&& | variable:$a | operator:== | keyword:]] | operator:; | keyword:do | function:sleep | number:1 | operator:; | keyword:done',
    ],
    'loops name their variable; in and do are keywords after it' => [
        "for f in *.txt done; do echo \$f; done\nfor ((i = 0; i < 3; i++)); do :; done\nselect opt in a b; do break; done",
        'keyword:for | variable:f | keyword:in | operator:; | keyword:do | function:echo | variable:$f | operator:; | keyword:done | keyword:for | punctuation:(( | variable:i | operator:= | number:0 | operator:; | variable:i | operator:< | number:3 | operator:; | variable:i | operator:++ | punctuation:)) | operator:; | keyword:do | function:: | operator:; | keyword:done | keyword:select | variable:opt | keyword:in | operator:; | keyword:do | function:break | operator:; | keyword:done',
    ],
    'function definitions in all three spellings, a subshell body and a call' => [
        "greet() { echo hi; }\nfunction deploy { run; }\nfunction old () { :; }\nf() ( cd /; ls )\ngreet world",
        'function-definition:greet | punctuation:( | punctuation:) | keyword:{ | function:echo | operator:; | keyword:} | keyword:function | function-definition:deploy | keyword:{ | function:run | operator:; | keyword:} | keyword:function | function-definition:old | punctuation:( | punctuation:) | keyword:{ | function:: | operator:; | keyword:} | function-definition:f | punctuation:( | punctuation:) | punctuation:( | function:cd | operator:; | function:ls | punctuation:) | function:greet',
    ],
    'options are properties; a word of digits is a number' => [
        'ls -la --color=auto --sort size -- -1 - 42 3.5 a1',
        'function:ls | property:-la | property:--color | property:--sort | property:-- | property:-1 | number:42',
    ],
    'heredocs: expansions in an unquoted body, a raw quoted one, tab-stripped and stacked terminators' => [
        "cat <<EOF\nhi \$USER \${x} \$(id) \\\$no\nEOF\ncat <<-'END' | wc -l\n\t\$raw\n\tEND\ncat <<\"A\" <<B\na\nA\nb\nB\necho ok",
        "function:cat | operator:<< | string:EOF | string:hi  | variable:\$USER | string:  | variable:\${x} | string:  | punctuation:\$( | function:id | punctuation:) | string:  | string-escape:\\\$ | string:no\nEOF | function:cat | operator:<<- | string:'END' | operator:| | function:wc | property:-l | string:\t\$raw\n\tEND | function:cat | operator:<< | string:\"A\" | operator:<< | string:B | string:a\nA | string:b\nB | function:echo",
    ],
    'a heredoc inside a command substitution, a backslashed delimiter and a here-string' => [
        "x=\$(cat << EOF >out\nin \$y\nEOF\n)\ny <<\\E\n\$a\nE\ngrep x <<< \"\$s\"",
        "variable:x | operator:= | punctuation:\$( | function:cat | operator:<< | string:EOF | operator:> | string:in  | variable:\$y | string:\nEOF | punctuation:) | function:y | operator:<< | string:\\E | string:\$a\nE | function:grep | operator:<<< | string:\" | variable:\$s | string:\"",
    ],
    'operators and redirections; a file descriptor belongs to its redirection' => [
        'a | b || c && d; e & f 2>&1 >out.log >>log <in 2>/dev/null >&2 3<&- &>all |& g; diff <(a) >(b)',
        'function:a | operator:| | function:b | operator:|| | function:c | operator:&& | function:d | operator:; | function:e | operator:& | function:f | operator:2>&1 | operator:> | operator:>> | operator:< | operator:2> | operator:>&2 | operator:3<&- | operator:&> | operator:|& | function:g | operator:; | function:diff | punctuation:<( | function:a | punctuation:) | punctuation:>( | function:b | punctuation:)',
    ],
    'case patterns are not commands; ;; returns to a pattern and esac closes' => [
        "case \"\$1\" in\n  start|up) run --now ;;\n  (stop) halt;;\n  -h|--help) usage ;&\n  *) echo \"?\" ;;\nesac\necho esac",
        'keyword:case | string:" | variable:$1 | string:" | keyword:in | string:start | operator:| | string:up | punctuation:) | function:run | property:--now | operator:;; | punctuation:( | string:stop | punctuation:) | function:halt | operator:;; | property:-h | operator:| | property:--help | punctuation:) | function:usage | operator:;& | string:* | punctuation:) | function:echo | string:"?" | operator:;; | keyword:esac | function:echo',
    ],
    'nested case, and case inside a command substitution' => [
        'case a in b) case c in d) e;; esac;; f) g; esac; v=$(case $x in a) echo 1;; esac)',
        'keyword:case | keyword:in | string:b | punctuation:) | keyword:case | keyword:in | string:d | punctuation:) | function:e | operator:;; | keyword:esac | operator:;; | string:f | punctuation:) | function:g | operator:; | keyword:esac | operator:; | variable:v | operator:= | punctuation:$( | keyword:case | variable:$x | keyword:in | string:a | punctuation:) | function:echo | number:1 | operator:;; | keyword:esac | punctuation:)',
    ],
    'backslash escapes and line continuation' => [
        "find . -name \\*.txt -exec rm {} \\; \\\n  -print",
        "function:find | property:-name | string-escape:\\* | property:-exec | string-escape:\\; | string-escape:\\\n | property:-print",
    ],
    'a subshell, and a comment inside backticks that ends at the backtick' => [
        '(cd /tmp && ls) > out; x=`ls # c` y',
        'punctuation:( | function:cd | operator:&& | function:ls | punctuation:) | operator:> | operator:; | variable:x | operator:= | punctuation:` | function:ls | comment:# c | punctuation:` | function:y',
    ],
    'a definition may space its parentheses; a call with arguments in parentheses is not one' => [
        "f ( ) { :; }\ng (x)",
        'function-definition:f | punctuation:( | punctuation:) | keyword:{ | function:: | operator:; | keyword:} | function:g | punctuation:( | punctuation:)',
    ],
    'a name after function is a definition even inside a command substitution' => [
        'x=$(function inner { :; })',
        'variable:x | operator:= | punctuation:$( | keyword:function | function-definition:inner | keyword:{ | function:: | operator:; | keyword:} | punctuation:)',
    ],
    'broken input: unterminated double-quoted string' => [
        "echo \"abc \$x\nfi",
        "function:echo | string:\"abc  | variable:\$x | string:\nfi",
    ],
    'broken input: unterminated single-quoted string runs to the end' => [
        "echo 'abc\nfi done ))) }",
        "function:echo | string:'abc\nfi done ))) }",
    ],
    'broken input: heredoc without a terminator' => [
        "cat <<EOF\nbody \$x\ndone",
        "function:cat | operator:<< | string:EOF | string:body  | variable:\$x | string:\ndone",
    ],
    'broken input: unclosed substitutions and stray closers' => [
        "echo \$(ls \"\${x\n)) } ]] fi; echo \$((1+2)\necho ok",
        "function:echo | punctuation:\$( | function:ls | string:\" | variable:\${x | string:\n))  | variable:} | string: ]] fi; echo  | punctuation:\$(( | number:1 | operator:+ | number:2 | punctuation:) | string:\necho ok",
    ],
]);

test('shell emits every byte once, plain runs included', function () {
    expect(runs('bash', "echo  a/b \\\n 'x'\"y\$z 5\$\" >f"))->toBe([
        'function:echo',
        'plain:  ',
        'plain:a/b',
        'plain: ',
        "string-escape:\\\n",
        'plain: ',
        "string:'x'",
        'string:"y',
        'variable:$z',
        'string: 5$"',
        'plain: ',
        'operator:>',
        'plain:f',
    ]);
});

test('shell scales linearly on unfinished function definitions', function (string $unit) {
    $lexer = new HelgeSverre\Highlighter\Grammar\ShellLexer();
    $discard = new class implements HelgeSverre\Highlighter\Renderer\Renderer {
        public function open(): void {}

        public function write(HelgeSverre\Highlighter\TokenKind $kind, string $text): void {}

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
    $small = $time(str_repeat($unit, (int) (8_192 / strlen($unit))));
    $large = $time(str_repeat($unit, (int) (32_768 / strlen($unit))));

    expect($large)->toBeLessThan(max(1.0, $small * 10), "{$small} ms at 8 KB, {$large} ms at 32 KB");
})->with([
    'names before an open parenthesis' => ['f ( '],
    'function keywords' => ['function '],
    'definitions' => ["f() {\n"],
]);

test('shell stops opening constructs past the nesting limit and stays lossless', function (string $unit) {
    $code = str_repeat($unit, 500) . ' echo done';

    expect(implode('', array_map(static fn (string $run): string => substr($run, strpos($run, ':') + 1), runs('bash', $code))))->toBe($code);
})->with(['$(', '"$(', '${x:-', '$((', '`"', '(', "<<A\n\$("]);
