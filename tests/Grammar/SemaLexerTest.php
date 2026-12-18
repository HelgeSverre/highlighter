<?php

declare(strict_types=1);

test('sema tokenizes', function (string $code, string $expected) {
    expect(tokens('sema', $code))->toBe($expected);
})->with([
    'the head of a list is a special form, an operator or a call; other symbols are data' => [
        '(if (> n 1) (string/upper name) x)',
        'punctuation:( | keyword:if | punctuation:( | operator:> | number:1 | punctuation:) | punctuation:( | function:string/upper | punctuation:) | punctuation:)',
    ],
    'comments, and a shebang on the first line only' => [
        "#!/usr/bin/env sema\n; note\n(f) ; trailing\n#!x",
        'comment:#!/usr/bin/env sema | comment:; note | punctuation:( | function:f | punctuation:) | comment:; trailing',
    ],
    'keywords, booleans, nil, characters and numbers in every form' => [
        '[:max-turns #t #false true nil #\\a #\\space #\\( 42 -1.5e3 1/3 .5 #xFF #e#b101 - +]',
        'punctuation:[ | property::max-turns | constant:#t | constant:#false | constant:true | constant:nil | string:#\\a | string:#\\space | string:#\\( | number:42 | number:-1.5e3 | number:1/3 | number:.5 | number:#xFF | number:#e#b101 | punctuation:]',
    ],
    'strings split out their escapes and may span lines' => [
        "(print \"a\\n\\\"b\\\"\nc\")",
        "punctuation:( | function:print | string:\"a | string-escape:\\n | string-escape:\\\" | string:b | string-escape:\\\" | string:\nc\" | punctuation:)",
    ],
    'an f-string hands each interpolation back to the lexer; a lone dollar is text' => [
        '(log f"$5 for ${name}: ${(+ 1 (f "}"))}!")',
        'punctuation:( | function:log | string:f"$5 for  | punctuation:${ | punctuation:} | string::  | punctuation:${ | punctuation:( | operator:+ | number:1 | punctuation:( | function:f | string:"}" | punctuation:) | punctuation:) | punctuation:} | string:!" | punctuation:)',
    ],
    'a regex literal is raw: a backslash takes the next character, even a quote or another backslash' => [
        '(regex/match? #"\\d+\\"\\\\" s) :after',
        'punctuation:( | function:regex/match? | string:#" | string-escape:\\d | operator:+ | string-escape:\\" | string-escape:\\\\ | string:" | punctuation:) | property::after',
    ],
    'a regex literal\'s pattern is read by the regex grammar' => [
        '(re #"^\\d+$") #"[a-z]{2,}" #""',
        'punctuation:( | function:re | string:#" | keyword:^ | string-escape:\\d | operator:+ | keyword:$ | string:" | punctuation:) | string:#" | punctuation:[ | operator:- | punctuation:] | operator:{2,} | string:" | string:#" | string:"',
    ],
    'an unclosed regex literal stays a string' => [
        '#"open \\d',
        'string:#"open \\d',
    ],
    'definition forms name what they define' => [
        '(define limit 10) (define (area w h) (* w h)) (defn urgent? [t] (:p t)) (deftool get-weather "doc" {:city 1})',
        'punctuation:( | keyword:define | variable:limit | number:10 | punctuation:) | punctuation:( | keyword:define | punctuation:( | function-definition:area | parameter:w | parameter:h | punctuation:) | punctuation:( | operator:* | punctuation:) | punctuation:) | punctuation:( | keyword:defn | function-definition:urgent? | punctuation:[ | parameter:t | punctuation:] | punctuation:( | property::p | punctuation:) | punctuation:) | punctuation:( | keyword:deftool | function-definition:get-weather | string:"doc" | punctuation:{ | property::city | number:1 | punctuation:} | punctuation:)',
    ],
    'parameters are parameters and let bindings variables; the values they are bound to are code' => [
        '(lambda (a & rest) (let* ((x (f a)) (y 2)) (when-let (z (g x)) (list x y z))))',
        'punctuation:( | keyword:lambda | punctuation:( | parameter:a | operator:& | parameter:rest | punctuation:) | punctuation:( | keyword:let* | punctuation:( | punctuation:( | variable:x | punctuation:( | function:f | punctuation:) | punctuation:) | punctuation:( | variable:y | number:2 | punctuation:) | punctuation:) | punctuation:( | keyword:when-let | punctuation:( | variable:z | punctuation:( | function:g | punctuation:) | punctuation:) | punctuation:( | function:list | punctuation:) | punctuation:) | punctuation:) | punctuation:)',
    ],
    'the short lambda and its arguments; % at the head of a list is modulo' => [
        '(map #(+ % %2 (% %1 2)) xs) #(apply f %&)',
        'punctuation:( | function:map | punctuation:#( | operator:+ | variable:% | variable:%2 | punctuation:( | operator:% | variable:%1 | number:2 | punctuation:) | punctuation:) | punctuation:) | punctuation:#( | function:apply | variable:%& | punctuation:)',
    ],
    'quoted lists and typed arrays are data; an unquote inside a quasiquote is code again' => [
        "'(if a (b c)) `(x ,(f y) ,@(g z) (h)) #u8(1 2) #f64(1.5) (k)",
        "operator:' | punctuation:( | punctuation:( | punctuation:) | punctuation:) | operator:` | punctuation:( | operator:, | punctuation:( | function:f | punctuation:) | operator:,@ | punctuation:( | function:g | punctuation:) | punctuation:( | punctuation:) | punctuation:) | punctuation:#u8( | number:1 | number:2 | punctuation:) | punctuation:#f64( | number:1.5 | punctuation:) | punctuation:( | function:k | punctuation:)",
    ],
    'match and case read a subject, then clauses that start with a pattern; cond clauses start with a test' => [
        '(match (len xs) (0 (a)) (n (b n))) (case x ((1 2) (c))) (cond ((> x 1) (d)) (else (e)))',
        'punctuation:( | keyword:match | punctuation:( | function:len | punctuation:) | punctuation:( | number:0 | punctuation:( | function:a | punctuation:) | punctuation:) | punctuation:( | punctuation:( | function:b | punctuation:) | punctuation:) | punctuation:) | punctuation:( | keyword:case | punctuation:( | punctuation:( | number:1 | number:2 | punctuation:) | punctuation:( | function:c | punctuation:) | punctuation:) | punctuation:) | punctuation:( | keyword:cond | punctuation:( | punctuation:( | operator:> | number:1 | punctuation:) | punctuation:( | function:d | punctuation:) | punctuation:) | punctuation:( | punctuation:( | function:e | punctuation:) | punctuation:) | punctuation:)',
    ],
    'threading macros and non-ASCII symbols' => [
        '(->> xs (map größe) (filter ok?))',
        'punctuation:( | keyword:->> | punctuation:( | function:map | punctuation:) | punctuation:( | function:filter | punctuation:) | punctuation:)',
    ],
    'broken input: unterminated string, interpolation and list, stray closers' => [
        ')) (f f"a ${b',
        'punctuation:) | punctuation:) | punctuation:( | function:f | string:f"a  | string:${b',
    ],
    'nested block comments' => [
        '#| a #| b |# c |# (f) #| open (g)',
        'comment:#| a #| b |# c |# | punctuation:( | function:f | punctuation:) | comment:#| open (g)',
    ],
    'do loops and multiple-value forms bind variables' => [
        '(do ((i 0 (+ i 1))) ((= i 5)) (f i)) (let-values (((a b) (g 1)) ((c) (h))) (k a)) (define-values (q r) (div 7 2))',
        'punctuation:( | keyword:do | punctuation:( | punctuation:( | variable:i | number:0 | punctuation:( | operator:+ | number:1 | punctuation:) | punctuation:) | punctuation:) | punctuation:( | punctuation:( | operator:= | number:5 | punctuation:) | punctuation:) | punctuation:( | function:f | punctuation:) | punctuation:) | punctuation:( | keyword:let-values | punctuation:( | punctuation:( | punctuation:( | variable:a | variable:b | punctuation:) | punctuation:( | function:g | number:1 | punctuation:) | punctuation:) | punctuation:( | punctuation:( | variable:c | punctuation:) | punctuation:( | function:h | punctuation:) | punctuation:) | punctuation:) | punctuation:( | function:k | punctuation:) | punctuation:) | punctuation:( | keyword:define-values | punctuation:( | variable:q | variable:r | punctuation:) | punctuation:( | function:div | number:7 | number:2 | punctuation:) | punctuation:)',
    ],
    'fn and a function definition name their parameters; a call names nothing' => [
        '(fn (x) (g x)) (defn add (a b . more) (+ a b)) (defun h () 1) (add 1 2)',
        'punctuation:( | keyword:fn | punctuation:( | parameter:x | punctuation:) | punctuation:( | function:g | punctuation:) | punctuation:) | punctuation:( | keyword:defn | function-definition:add | punctuation:( | parameter:a | parameter:b | operator:. | parameter:more | punctuation:) | punctuation:( | operator:+ | punctuation:) | punctuation:) | punctuation:( | keyword:defun | function-definition:h | punctuation:( | punctuation:) | number:1 | punctuation:) | punctuation:( | function:add | number:1 | number:2 | punctuation:)',
    ],
    'a let inside a lambda binds variables, not parameters' => [
        '(lambda (x) (let ((y x)) y))',
        'punctuation:( | keyword:lambda | punctuation:( | parameter:x | punctuation:) | punctuation:( | keyword:let | punctuation:( | punctuation:( | variable:y | punctuation:) | punctuation:) | punctuation:) | punctuation:)',
    ],
    'a quoted list after lambda is data, not a parameter list' => [
        "(list 'lambda '(a b))",
        "punctuation:( | function:list | operator:' | operator:' | punctuation:( | punctuation:) | punctuation:)",
    ],
    'imaginary units are numbers' => [
        '(* +i -i 3+4i)',
        'punctuation:( | operator:* | number:+i | number:-i | number:3+4i | punctuation:)',
    ],
    'a definition whose target is not a name defines nothing; a bare symbol in a binding list is not a call' => [
        '(def [a] 1) (let (x) (f)) (let-values (y) (g))',
        'punctuation:( | keyword:def | punctuation:[ | punctuation:] | number:1 | punctuation:) | punctuation:( | keyword:let | punctuation:( | punctuation:) | punctuation:( | function:f | punctuation:) | punctuation:) | punctuation:( | keyword:let-values | punctuation:( | punctuation:) | punctuation:( | function:g | punctuation:) | punctuation:)',
    ],
    'only %, %N and %& are short-lambda arguments' => [
        '#(list % %12 %& %x %1a)',
        'punctuation:#( | function:list | variable:% | variable:%12 | variable:%& | punctuation:)',
    ],
    'a string or regex cut off after a backslash' => [
        "(f \"a\\",
        "punctuation:( | function:f | string:\"a\\",
    ],
    'a regex cut off after a backslash' => [
        "#\"a\\",
        "string:#\"a\\",
    ],
    'an interpolation cut off inside a nested string' => [
        'f"${(g "x',
        'string:f" | string:${(g "x',
    ],
]);

test('a file with the .sema extension is detected, and the bundled sample uses every token kind sema has', function () {
    $highlighter = new HelgeSverre\Highlighter\Highlighter();
    $kinds = array_unique(array_map(static fn (HelgeSverre\Highlighter\Token $run) => $run->kind->value, $highlighter->tokens(samples()['sema'], 'sema')));
    sort($kinds);

    expect($highlighter->languages()->detect('agents/triage.sema'))
        ->toBe('sema')
        ->and($kinds)
        ->toBe([
            'comment',
            'constant',
            'function',
            'function-definition',
            'keyword',
            'number',
            'operator',
            'parameter',
            'plain',
            'property',
            'punctuation',
            'string',
            'string-escape',
            'variable',
        ]);
});

test('sema scales linearly on unclosed definitions, parameter lists and regex literals', function (string $unit) {
    $lexer = new HelgeSverre\Highlighter\Grammar\SemaLexer(new HelgeSverre\Highlighter\Language\LanguageRegistry());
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
    'unclosed definitions' => ['(defn f ('],
    'unclosed function defines' => ['(define (f '],
    'unclosed lambdas' => ['(lambda (a '],
    'unclosed lets' => ['(let ((a '],
    'unclosed regex literals' => ['#"'],
    'regex literals' => ['#"\\d+" '],
    'regex literals with escaped quotes' => ['#"\\"'],
]);
