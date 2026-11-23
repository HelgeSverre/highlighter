<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\Grammar;
use HelgeSverre\Highlighter\Grammar\MakefileLexer;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run the Makefile lexer emits for $code, plain ones included, as "kind:text".
 *
 * @return list<string>
 */
function makefile_runs(string $code, ?LanguageRegistry $languages): array
{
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
    new MakefileLexer($languages)->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ", with shell text tokenized as bash. */
function makefile_tokens(string $code): string
{
    $runs = makefile_runs($code, new LanguageRegistry());

    return implode(' | ', array_filter($runs, static fn (string $run): bool => ! str_starts_with($run, 'plain:')));
}

test('makefile tokenizes', function (string $code, string $expected) {
    expect(makefile_tokens($code))->toBe($expected);
})->with([
    'a comment runs to the end of its line, and on when the line ends in a backslash' => [
        "# top \\\ncontinued\nCC = gcc # trailing\n  # indented",
        "comment:# top \\\ncontinued | variable:CC | operator:= | comment:# trailing | comment:# indented",
    ],
    'every assignment operator names a variable' => [
        "A = 1\nB := 2\nC ::= 3\nD ?= 4\nE += 5\nF != date\nG=7",
        'variable:A | operator:= | variable:B | operator::= | variable:C | operator:::= | variable:D | operator:?= | variable:E | operator:+= | variable:F | operator:!= | variable:G | operator:=',
    ],
    'export, override and private in front of an assignment are keywords' => [
        "export PATH := /bin\noverride CFLAGS += -g\nprivate X = 1\nexport override Y ?= 2\nexport\nexport A B\nunexport A",
        'keyword:export | variable:PATH | operator::= | keyword:override | variable:CFLAGS | operator:+= | keyword:private | variable:X | operator:= | keyword:export | keyword:override | variable:Y | operator:?= | keyword:export | keyword:export | keyword:unexport',
    ],
    'values: references are variables, function calls have a name and arguments scanned the same way' => [
        "SRC = \$(wildcard src/*.c) \${HOME}/x \$(SRC:.c=.o)\nOBJ := \$(patsubst %.c,%.o,\$(SRC))\nNOW != \$(shell date +%s)\nX = \$(\$(A)_\$(B)) \$\$ \$@ \$(subst (a),x,y) \${strip \$(V) }",
        'variable:SRC | operator:= | punctuation:$( | function:wildcard | punctuation:) | variable:${HOME} | variable:$(SRC:.c=.o) | variable:OBJ | operator::= | punctuation:$( | function:patsubst | variable:$(SRC) | punctuation:) | variable:NOW | operator:!= | punctuation:$( | function:shell | punctuation:) | variable:X | operator:= | variable:$( | variable:$(A) | variable:$(B) | variable:) | variable:$$ | variable:$@ | punctuation:$( | function:subst | punctuation:) | punctuation:${ | function:strip | variable:$(V) | punctuation:}',
    ],
    'rules: targets are functions, the colon and the order-only bar are operators' => [
        "all: build test\nprog lib.a: main.o | dirs\n%.o: %.c\nclean::\n\$(BIN)/app: \$(OBJ)\n\$(OBJS): %.o: %.c",
        'function:all | operator:: | function:prog | function:lib.a | operator:: | operator:| | function:%.o | operator:: | function:clean | operator::: | variable:$(BIN) | function:/app | operator:: | variable:$(OBJ) | variable:$(OBJS) | operator:: | operator::',
    ],
    'special targets, a dot followed by capitals, are keywords; other dotted names are not' => [
        ".PHONY: all clean\n.DEFAULT_GOAL := all\n.SUFFIXES:\n.ONESHELL:\n.c.o:\n.hidden: x",
        'keyword:.PHONY | operator:: | variable:.DEFAULT_GOAL | operator::= | keyword:.SUFFIXES | operator:: | keyword:.ONESHELL | operator:: | function:.c.o | operator:: | function:.hidden | operator::',
    ],
    'a recipe line starts with a tab: its prefixes are operators, the rest is shell' => [
        "all:\n\t@echo hi\n\t-rm -f x\n\t+\$(MAKE) -C sub\n\t@-true\n\t  @ls",
        'function:all | operator:: | operator:@ | function:echo | operator:- | function:rm | property:-f | operator:+ | variable:$(MAKE) | property:-C | operator:@- | function:true | operator:@ | function:ls',
    ],
    'make references in a recipe are variables, also inside a shell string' => [
        "%.o: %.c\n\t\$(CC) \$(CFLAGS) -c \$< -o \$@ \"\$(DIR)/x\"\n\techo \$^ \$* \$? \${V} \$(@D)",
        'function:%.o | operator:: | variable:$(CC) | variable:$(CFLAGS) | property:-c | variable:$< | property:-o | variable:$@ | string:" | variable:$(DIR) | string:/x" | function:echo | variable:$^ | variable:$* | variable:$? | variable:${V} | variable:$(@D)',
    ],
    'a doubled dollar is a variable; what the shell expands after it is read by the shell' => [
        "a:\n\techo \$\$HOME \$\${x} \$\$(pwd) \$\$\$\$ \$\$ '\$\$1'",
        "function:a | operator:: | function:echo | variable:\$ | variable:\$HOME | variable:\$ | variable:\${x} | variable:\$ | punctuation:\$( | function:pwd | punctuation:) | variable:\$\$ | variable:\$\$ | variable:\$\$ | string:' | variable:\$ | string:\$1'",
    ],
    'a recipe continued with a backslash is one shell command' => [
        "t:\n\t@for f in a b; do \\\n\t\techo \$\$f; \\\n\tdone\nnext: x",
        "function:t | operator:: | operator:@ | keyword:for | variable:f | keyword:in | operator:; | keyword:do | string-escape:\\\n | function:echo | variable:\$ | variable:\$f | operator:; | string-escape:\\\n | keyword:done | function:next | operator::",
    ],
    'a recipe on the rule line after a semicolon is shell' => [
        "all: dep ; @echo \$@ done\nx: ; ",
        'function:all | operator:: | operator:; | operator:@ | function:echo | variable:$@ | function:x | operator:: | operator:;',
    ],
    'function calls in a recipe are make syntax, not shell' => [
        "a:\n\t\$(call log,\$(X),done)\n\t\$(foreach f,\$(S),echo \$(f);) && ls",
        'function:a | operator:: | punctuation:$( | function:call | variable:$(X) | punctuation:) | punctuation:$( | function:foreach | variable:$(S) | variable:$(f) | punctuation:) | operator:&& | function:ls',
    ],
    'directives at the start of a line are keywords; their arguments are text with references' => [
        "include a.mk \$(wildcard *.d)\n-include b.mk\nsinclude c.mk\nifeq (\$(OS),Linux)\nelse ifneq (\$(A),)\nelse\nendif # done\nifdef X\n  ifndef Y\nvpath %.c src\nundefine Z",
        'keyword:include | punctuation:$( | function:wildcard | punctuation:) | keyword:-include | keyword:sinclude | keyword:ifeq | variable:$(OS) | keyword:else | keyword:ifneq | variable:$(A) | keyword:else | keyword:endif | comment:# done | keyword:ifdef | keyword:ifndef | keyword:vpath | keyword:undefine',
    ],
    'the body of define is plain text with references, up to its own endef; a nested define has its own' => [
        "define HELP =\nall: not a rule \$(X) # not a comment\n\t@echo \$(1)\nendef\nall: x\ndefine A\ndefine B\nendef\n  endef # end\ny = 1",
        'keyword:define | variable:HELP | operator:= | variable:$(X) | variable:$(1) | keyword:endef | function:all | operator:: | keyword:define | variable:A | keyword:endef | keyword:endef | comment:# end | variable:y | operator:=',
    ],
    'a directive word that is assigned to, or is a target, is a name' => [
        "include = x\nexport: all\nelse:\ndefine := 1",
        'variable:include | operator:= | function:export | operator:: | function:else | operator:: | variable:define | operator::=',
    ],
    'assignment or rule: whichever operator comes first outside a reference decides' => [
        "a: b = c\nx = y: z\nt: \$(if \$(A),b=c)\nv = \$(a:b=c)\n\$(foreach x,a:b,\$(x)) := 1",
        'function:a | operator:: | variable:b | operator:= | variable:x | operator:= | function:t | operator:: | punctuation:$( | function:if | variable:$(A) | punctuation:) | variable:v | operator:= | variable:$(a:b=c) | variable:$(foreach x,a:b,$(x)) | operator::=',
    ],
    'a target-specific assignment: after the colon, the line is read as an assignment' => [
        "a: b = c\nprog: CFLAGS += -g \$(X) # why\n%.o: private override X := y\nlib.a x:: export V ?= 1\nc: Y ::= 2\nd: Z :::= 3\ne: W != date\nf: V=\$(x)\ng: \$(N) = 1",
        'function:a | operator:: | variable:b | operator:= | function:prog | operator:: | variable:CFLAGS | operator:+= | variable:$(X) | comment:# why | function:%.o | operator:: | keyword:private | keyword:override | variable:X | operator::= | function:lib.a | function:x | operator::: | keyword:export | variable:V | operator:?= | function:c | operator:: | variable:Y | operator:::= | function:d | operator:: | variable:Z | operator::::= | function:e | operator:: | variable:W | operator:!= | function:f | operator:: | variable:V | operator:= | variable:$(x) | function:g | operator:: | variable:$(N) | operator:=',
    ],
    'a modifier word that is assigned to after the colon is the name' => [
        "a: export = 1\nb: private override := 2",
        'function:a | operator:: | variable:export | operator:= | function:b | operator:: | keyword:private | variable:override | operator::=',
    ],
    'prerequisites stay prerequisites: no single name before an operator' => [
        "a: b\n\$(OBJS): %.o: %.c\na: b c = d\na: = c\na: export\na: export b\na: ; x=1\na: b ; x=1\nt: \$(if \$(A),b=c)",
        'function:a | operator:: | variable:$(OBJS) | operator:: | operator:: | function:a | operator:: | function:a | operator:: | function:a | operator:: | function:a | operator:: | function:a | operator:: | operator:; | variable:x | operator:= | number:1 | function:a | operator:: | operator:; | variable:x | operator:= | number:1 | function:t | operator:: | punctuation:$( | function:if | variable:$(A) | punctuation:)',
    ],
    'an escaped number sign is text; after an escaped backslash it starts a comment' => [
        "A = a \\# b # c\n\\# not a comment\nx\\#y: p \\# q # r\nB = \\\\# c\nt: V = \\# # d\ninclude a\\#b # e",
        'variable:A | operator:= | comment:# c | function:x\\#y | operator:: | comment:# r | variable:B | operator:= | comment:# c | function:t | operator:: | variable:V | operator:= | comment:# d | keyword:include | comment:# e',
    ],
    'a number sign inside a reference or a function call is not a comment' => [
        "X = \$(shell echo #hi) \${Y#z} # c\na\$(x #): \$(b #) # c\nifeq (\$(X #),) # c\nexport \$(x #y) # c\nA#B = \$(x)\nY = (#)",
        'variable:X | operator:= | punctuation:$( | function:shell | punctuation:) | variable:${Y | variable:} | comment:# c | function:a | punctuation:$( | function:x | punctuation:) | operator:: | punctuation:$( | function:b | punctuation:) | comment:# c | keyword:ifeq | punctuation:$( | function:X | punctuation:) | comment:# c | keyword:export | punctuation:$( | function:x | punctuation:) | comment:# c | comment:#B = $(x) | variable:Y | operator:= | comment:#)',
    ],
    'the name after define may hold a reference and an escaped number sign' => [
        "define a\$(x #)b\\#c # d\nendef\ndefine \$(n:a=b) = # e\nendef",
        'keyword:define | variable:a$(x #)b\\#c | comment:# d | keyword:endef | keyword:define | variable:$(n:a=b) | operator:= | comment:# e | keyword:endef',
    ],
    'a line that is neither is plain' => [
        "just words\n  indented words\n\xff\xfe",
        '',
    ],
    'broken input: an open reference ends with its line, a lone dollar is plain' => [
        "\t\$(\nA = \$(unclosed\nB = \${x\nt: \$(\n\techo \$\n\$\nx = \$\nC = \$(a b\nD = 1",
        'variable:$( | variable:A | operator:= | variable:$(unclosed | variable:B | operator:= | variable:${x | function:t | operator:: | variable:$( | function:echo | variable:x | operator:= | variable:C | operator:= | punctuation:$( | function:a | variable:D | operator:=',
    ],
]);

test('without a registry the shell text is plain and the make references are still variables', function () {
    $runs = makefile_runs("a: b ; ls\n\t@cc -o \$@ \$< \\\n\t\t\$(LIBS)\n\techo", null);

    expect($runs)->toBe([
        'function:a',
        'operator::',
        'plain: b ',
        'operator:;',
        'plain: ',
        'plain:ls',
        "plain:\n",
        "plain:\t",
        'operator:@',
        'plain:cc -o ',
        'variable:$@',
        'plain: ',
        'variable:$<',
        "plain: \\\n\t\t",
        'variable:$(LIBS)',
        "plain:\n",
        "plain:\t",
        'plain:echo',
    ]);
});

test('the shell grammar is given one whole recipe line at a time, with the make references blanked out', function () {
    $spy = new class implements Grammar {
        /** @var list<string> */
        public array $commands = [];

        public function tokenize(string $code, Renderer $out): void
        {
            $this->commands[] = $code;
            $out->write(TokenKind::Plain, $code);
        }
    };
    $languages = new LanguageRegistry();
    $languages->register('bash', $spy);

    $runs = makefile_runs("CC = cc\nall: x ; @echo a\n\tfor f in a; do \\\n\t\techo b; \\\n\tdone\n\t-\$(CC) -o \$@ \$\$HOME", $languages);

    expect($spy->commands)->toBe(['echo a', "for f in a; do \\\n\t\techo b; \\\n\tdone", "\x1A\x1A\x1A\x1A\x1A -o \x1A\x1A \x1A\$HOME"]);
    expect(array_slice($runs, -7))->toBe(['operator:-', 'variable:$(CC)', 'plain: -o ', 'variable:$@', 'plain: ', 'variable:$', 'plain:$HOME']);
});

test('the sample is lossless and uses the whole vocabulary of a Makefile', function () {
    $sample = (string) file_get_contents(dirname(__DIR__, 2) . '/examples/sample.mk');
    $runs = makefile_runs($sample, new LanguageRegistry());
    $kinds = array_unique(array_map(static fn (string $run): string => substr($run, 0, (int) strpos($run, ':')), $runs));
    sort($kinds);

    expect(implode('', array_map(static fn (string $run): string => substr($run, strpos($run, ':') + 1), $runs)))->toBe($sample);
    expect($kinds)->toBe(['comment', 'function', 'keyword', 'number', 'operator', 'plain', 'property', 'punctuation', 'string', 'string-escape', 'variable']);
});

test('makefile is lossless on hostile input, with and without a registry', function () {
    set_error_handler(static fn (int $no, string $message, string $file, int $line) => throw new ErrorException($message, 0, $no, $file, $line));

    try {
        $openers = [
            '#',
            "# \\",
            '$',
            '$(',
            '${',
            '$(a ',
            '$(a:',
            '$($(',
            '$$',
            "\t",
            "\t$",
            "\t$(",
            "\t\${",
            "\t$(a ",
            "\t$$",
            "\t$$(",
            "\t@",
            "\t@-+",
            "\t\"\$(",
            "\t'",
            "\techo \\",
            "\tcat <<EOF",
            'a:',
            'a::',
            'a: ;',
            "a: b\n\t$(",
            'a: $(',
            'a |',
            'a =',
            'a :=',
            'a ::=',
            'a != $(',
            'a: b =',
            'a: b = $(',
            'a: export',
            'a: private override x :=',
            '\\#',
            'a = \\\\#',
            '$(a #',
            'define $(a #',
            'define \\#',
            '=',
            ':',
            ':=',
            '?=',
            ';',
            '|',
            '(',
            ')',
            'define',
            "define a\n",
            "define a\nendef",
            'endef',
            'export',
            'export override private else',
            'ifeq (',
            'ifeq ($(',
            'else',
            '-include',
            '.PHONY',
            '.PHONY:',
            '\\',
            "a \\",
        ];
        $inputs = [
            '',
            ' ',
            "\n\n",
            "\xff\xfe",
            "\x00",
            "\t\x00\xff \$(\xfe) \$\xff \$\x00",
            "\xff = \xfe \$(\x00 \xff)",
            "a\xff: \xfe\r\n\t\$@\r\n",
            "# \xff\x00",
            "\$\xc3\xa9 \t\$\xc3\xa9",
        ];
        foreach ($openers as $opener) {
            array_push($inputs, $opener, str_repeat($opener, 40), str_repeat($opener . "\n", 40), str_repeat($opener . ' ', 40) . "\xff");
        }
        // Every prefix of the sample: each construct cut off at every byte.
        $sample = (string) file_get_contents(dirname(__DIR__, 2) . '/examples/sample.mk');
        for ($length = 1; $length <= strlen($sample); $length++) {
            $inputs[] = substr($sample, 0, $length);
        }

        foreach ($inputs as $input) {
            foreach ([new LanguageRegistry(), null] as $languages) {
                $text = '';
                foreach (makefile_runs($input, $languages) as $run) {
                    $run = substr($run, strpos($run, ':') + 1);
                    if ($run === '') {
                        $this->fail('empty run on: ' . json_encode($input, JSON_INVALID_UTF8_SUBSTITUTE));
                    }
                    $text .= $run;
                }
                if ($text !== $input) {
                    $this->fail('lossy on: ' . json_encode($input, JSON_INVALID_UTF8_SUBSTITUTE));
                }
            }
        }

        expect(count($inputs))->toBeGreaterThan(200);
    } finally {
        restore_error_handler();
    }
});

test('makefile scales linearly on adversarial input', function (string $unit) {
    $discard = new class implements Renderer {
        public function open(): void {}

        public function write(TokenKind $kind, string $text): void {}

        public function flush(): string
        {
            return '';
        }
    };
    $lexer = new MakefileLexer(new LanguageRegistry());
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
    'reference openers in a recipe' => ["\t$("],
    'function calls that never close' => ['$(a '],
    'recipes that open a reference, one per rule' => ["a: b\n\t$("],
    'one logical line continued forever' => ["a \\\n"],
    'a recipe continued forever' => ["\t@echo $@ \\\n"],
    'doubled dollars in a recipe' => ["\t$$"],
    'many references in one recipe' => ['	$(A) $@ '],
    'open braces in a value' => ['a = ${'],
    'substitution references that never close' => ['$(a:'],
    'computed names nested ever deeper' => ['$($('],
    'calls nested in a recipe' => ["\t$(a $(b) "],
    'bare brackets inside a call' => ['$(a (('],
    'colons on one line' => ['a:b:'],
    'rules with a recipe after the semicolon' => ["a: ; $(\n"],
    'define blocks that never end' => ["define a\n"],
    'directive prefixes' => ['export '],
    'comments' => ["# \\\n"],
    'target-specific assignments' => ["a: b = c\n"],
    'modifier words after a colon' => ['a: export '],
    'colons and assignments on one line' => ['a: b = '],
    'escaped number signs' => ['\\# '],
    'backslashes before a number sign' => ['\\\\#'],
    'number signs after backslashes in a value' => ['a = \\\\\\# '],
    'number signs inside an open reference' => ['$(a # '],
    'references in the name after define' => ['define $(a #) \\#'],
]);
