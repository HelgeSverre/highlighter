<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\PhpLexer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

test('php tokenizes', function (string $code, string $expected) {
    expect(tokens('php', $code))->toBe($expected);
})->with([
    'keywords, types and variables' => [
        '<?php function f(int $a): ?string { return $a; }',
        'annotation:<?php  | keyword:function | function-definition:f | punctuation:( | type:int | parameter:$a | punctuation:) | operator:: | operator:? | type:string | punctuation:{ | keyword:return | variable:$a | punctuation:; | punctuation:}',
    ],
    'a bare snippet needs no open tag, and none is emitted' => ['$total = 1 + 2.5;', 'variable:$total | operator:= | number:1 | operator:+ | number:2.5 | punctuation:;'],
    'comments and doc comments' => [
        "<?php\n// line\n# hash\n/* block */\n/** doc */",
        "annotation:<?php\n | comment:// line | comment:# hash | comment:/* block */ | doc-comment:/** doc */",
    ],
    'class names are types, also when a paren follows' => [
        '<?php #[Route("/")] final class Widget extends Base implements Shape { } new Foo(1);',
        'annotation:<?php  | annotation:#[ | type:Route | punctuation:( | string:"/" | punctuation:) | punctuation:] | keyword:final | keyword:class | type:Widget | keyword:extends | type:Base | keyword:implements | type:Shape | punctuation:{ | punctuation:} | keyword:new | type:Foo | punctuation:( | number:1 | punctuation:) | punctuation:;',
    ],
    'calls are functions; members are not types even when named like one' => [
        '<?php strlen($s); $q->string("n"); Foo::bar(); $o->int;',
        'annotation:<?php  | function:strlen | punctuation:( | variable:$s | punctuation:) | punctuation:; | variable:$q | operator:-> | function:string | punctuation:( | string:"n" | punctuation:) | punctuation:; | type:Foo | operator::: | function:bar | punctuation:( | punctuation:) | punctuation:; | variable:$o | operator:-> | property:int | punctuation:;',
    ],
    'interpolation inside a double-quoted string' => [
        '<?php $m = "hi $name {$a[0]}";',
        'annotation:<?php  | variable:$m | operator:= | string:" | string:hi  | variable:$name | string:  | punctuation:{ | variable:$a | punctuation:[ | number:0 | punctuation:] | punctuation:} | string:" | punctuation:;',
    ],
    'a heredoc is a string from opener to closing label' => [
        "<?php \$h = <<<EOT\nHi\nEOT;",
        "annotation:<?php  | variable:\$h | operator:= | string:<<<EOT\n | string:Hi\n | string:EOT | punctuation:;",
    ],
    'only a real open tag switches off snippet mode' => [
        '$x = \'<?xml?>\'; $y = true ? null : false;',
        "variable:\$x | operator:= | string:'<?xml?>' | punctuation:; | variable:\$y | operator:= | constant:true | operator:? | constant:null | operator:: | constant:false | punctuation:;",
    ],
    'constants and enum cases after ::, ::class, nullsafe calls, qualified names' => [
        '<?php Foo::BAR; Foo::class; $a?->b(); \\strlen ($s); App\\Foo::make();',
        'annotation:<?php  | type:Foo | operator::: | constant:BAR | punctuation:; | type:Foo | operator::: | keyword:class | punctuation:; | variable:$a | operator:?-> | function:b | punctuation:( | punctuation:) | punctuation:; | function:\\strlen | punctuation:( | variable:$s | punctuation:) | punctuation:; | type:App\\Foo | operator::: | function:make | punctuation:( | punctuation:) | punctuation:;',
    ],
    'braced and indexed interpolation, without an empty run' => [
        '<?PHP "${name} $a[ 1]";',
        'annotation:<?PHP  | string:" | punctuation:${ | variable:name | punctuation:} | string:  | variable:$a | punctuation:[ | string: 1] | string:" | punctuation:;',
    ],
    'members named like types are members; qualified names classify by their last segment' => [
        '<?php "$a[0]"; Foo::string(); $a?->int; \\App\\int $x; namespace\\Foo::A;',
        'annotation:<?php  | string:" | variable:$a | punctuation:[ | number:0 | punctuation:] | string:" | punctuation:; | type:Foo | operator::: | function:string | punctuation:( | punctuation:) | punctuation:; | variable:$a | operator:?-> | property:int | punctuation:; | type:\\App\\int | variable:$x | punctuation:; | type:namespace\\Foo | operator::: | type:A | punctuation:;',
    ],
    'an open tag inside a string or comment does not end snippet mode' => [
        'echo "<?php"; // <?= x',
        'keyword:echo | string:"<?php" | punctuation:; | comment:// <?= x',
    ],
    'a template that starts with markup is not a snippet' => [
        '<h1>Hi</h1> <?php echo $x ?>',
        'punctuation:< | tag:h1 | punctuation:> | punctuation:< | punctuation:/ | tag:h1 | punctuation:> | annotation:<?php  | keyword:echo | variable:$x | annotation:?>',
    ],
    'php embedded in html' => [
        '<p><?= $v ?></p>',
        'punctuation:< | tag:p | punctuation:> | annotation:<?= | variable:$v | annotation:?> | punctuation:< | punctuation:/ | tag:p | punctuation:>',
    ],
    'php echo inside a quoted html attribute' => [
        '<a href="<?= htmlspecialchars($url) ?>">',
        'punctuation:< | tag:a | attr-name:href | operator:= | attr-value:" | annotation:<?= | function:htmlspecialchars | punctuation:( | variable:$url | punctuation:) | annotation:?> | attr-value:" | punctuation:>',
    ],
    'every attribute of a group names a class; a list or call argument does not' => [
        '<?php #[Route("/x"), Cache(3600)] #[A, B([1, 2]), C] function f() {} f($a, B); [$x, Y];',
        'annotation:<?php  | annotation:#[ | type:Route | punctuation:( | string:"/x" | punctuation:) | punctuation:, | type:Cache | punctuation:( | number:3600 | punctuation:) | punctuation:] | annotation:#[ | type:A | punctuation:, | type:B | punctuation:( | punctuation:[ | number:1 | punctuation:, | number:2 | punctuation:] | punctuation:) | punctuation:, | type:C | punctuation:] | keyword:function | function-definition:f | punctuation:( | punctuation:) | punctuation:{ | punctuation:} | function:f | punctuation:( | variable:$a | punctuation:, | type:B | punctuation:) | punctuation:; | punctuation:[ | variable:$x | punctuation:, | type:Y | punctuation:] | punctuation:;',
    ],
    'property hooks are keywords; a method named set, an array key and a named argument are not' => [
        '<?php class A { public int $x { get => 1; final set(int $v) { $this->x = $v; } } public $y { &get => 2; #[B] get {} } public function set(int $v) {} } $o->get(); $a = [get => 1]; f(get: 1);',
        'annotation:<?php  | keyword:class | type:A | punctuation:{ | keyword:public | type:int | variable:$x | punctuation:{ | keyword:get | operator:=> | number:1 | punctuation:; | keyword:final | keyword:set | punctuation:( | type:int | variable:$v | punctuation:) | punctuation:{ | variable:$this | operator:-> | property:x | operator:= | variable:$v | punctuation:; | punctuation:} | punctuation:} | keyword:public | variable:$y | punctuation:{ | operator:& | keyword:get | operator:=> | number:2 | punctuation:; | annotation:#[ | type:B | punctuation:] | keyword:get | punctuation:{ | punctuation:} | punctuation:} | keyword:public | keyword:function | function-definition:set | punctuation:( | type:int | parameter:$v | punctuation:) | punctuation:{ | punctuation:} | punctuation:} | variable:$o | operator:-> | function:get | punctuation:( | punctuation:) | punctuation:; | variable:$a | operator:= | punctuation:[ | operator:=> | number:1 | punctuation:] | punctuation:; | function:f | punctuation:( | variable:get | operator:: | number:1 | punctuation:) | punctuation:;',
    ],
    'escapes in double-quoted strings and heredocs; single quotes take only two' => [
        '<?php $a = "x\\n\\u{1F600}\\x41\\101\\\\"; $b = \'a\\n\\\'\'; $c = b\'\\\\\'; $d = "\\q"; $e = <<<TXT
x \\t {$y}
TXT;
',
        'annotation:<?php  | variable:$a | operator:= | string:"x | string-escape:\\n | string-escape:\\u{1F600} | string-escape:\\x41 | string-escape:\\101 | string-escape:\\\\ | string:" | punctuation:; | variable:$b | operator:= | string:\'a\\n | string-escape:\\\' | string:\' | punctuation:; | variable:$c | operator:= | string:b\' | string-escape:\\\\ | string:\' | punctuation:; | variable:$d | operator:= | string:"\\q" | punctuation:; | variable:$e | operator:= | string:<<<TXT
 | string:x  | string-escape:\\t | string:  | punctuation:{ | variable:$y | punctuation:} | string:
 | string:TXT | punctuation:;',
    ],
    'a nowdoc has no escapes' => [
        '<?php $a = <<<\'TXT\'
raw \\n
TXT;
',
        'annotation:<?php  | variable:$a | operator:= | string:<<<\'TXT\'
 | string:raw \\n
 | string:TXT | punctuation:;',
    ],
    'a pattern after whitespace or as the named pattern argument' => [
        '<?php preg_match(
  \'/a+/\', $s); preg_match(subject: $s, pattern: \'/b+/\'); foo(pattern: \'/c/\');',
        'annotation:<?php  | function:preg_match | punctuation:( | string:\'/ | operator:+ | string:/\' | punctuation:, | variable:$s | punctuation:) | punctuation:; | function:preg_match | punctuation:( | variable:subject | operator:: | variable:$s | punctuation:, | variable:pattern | operator:: | string:\'/ | operator:+ | string:/\' | punctuation:) | punctuation:; | function:foo | punctuation:( | variable:pattern | operator:: | string:\'/c/\' | punctuation:) | punctuation:;',
    ],
    'a PHPDoc callable type keeps its return type' => [
        '<?php /** @param callable(int): void $cb */',
        'annotation:<?php  | doc-comment:/**  | doc-tag:@param | doc-comment:  | type:callable(int): void | doc-comment:  | parameter:$cb | doc-comment: */',
    ],
    'class names after ::, new, instanceof, extends and implements — with comments in between' => [
        '<?php class A extends B implements C, D {} $x = new /* c */ Foo(); $x instanceof Bar; Baz::QUX; qux::quux; #[Attr] fn () => Foo::make();',
        'annotation:<?php  | keyword:class | type:A | keyword:extends | type:B | keyword:implements | type:C | punctuation:, | type:D | punctuation:{ | punctuation:} | variable:$x | operator:= | keyword:new | comment:/* c */ | type:Foo | punctuation:( | punctuation:) | punctuation:; | variable:$x | keyword:instanceof | type:Bar | punctuation:; | type:Baz | operator::: | constant:QUX | punctuation:; | operator::: | punctuation:; | annotation:#[ | type:Attr | punctuation:] | keyword:fn | punctuation:( | punctuation:) | operator:=> | type:Foo | operator::: | function:make | punctuation:( | punctuation:) | punctuation:;',
    ],
    'properties: after an arrow, nullsafe, inside a string, and through an index' => [
        '<?php $order->amount; $a?->b->c(); "x $o->p y"; Foo::$bar; $x::y; $o->{$k}; $this->items[0]->name;',
        'annotation:<?php  | variable:$order | operator:-> | property:amount | punctuation:; | variable:$a | operator:?-> | property:b | operator:-> | function:c | punctuation:( | punctuation:) | punctuation:; | string:" | string:x  | variable:$o | operator:-> | property:p | string: y | string:" | punctuation:; | type:Foo | operator::: | variable:$bar | punctuation:; | variable:$x | operator::: | punctuation:; | variable:$o | operator:-> | punctuation:{ | variable:$k | punctuation:} | punctuation:; | variable:$this | operator:-> | property:items | punctuation:[ | number:0 | punctuation:] | operator:-> | property:name | punctuation:;',
    ],
    'named arguments: a name before a single colon, after a parenthesis or comma; not a ternary, case or label' => [
        '<?php new Circle(radius: 2.5, /* c */ name : "x"); f($a ? FOO : BAR); switch ($x) { case FOO: break; } end: goto end; A::b(c: 1);',
        'annotation:<?php  | keyword:new | type:Circle | punctuation:( | variable:radius | operator:: | number:2.5 | punctuation:, | comment:/* c */ | variable:name | operator:: | string:"x" | punctuation:) | punctuation:; | function:f | punctuation:( | variable:$a | operator:? | type:FOO | operator:: | type:BAR | punctuation:) | punctuation:; | keyword:switch | punctuation:( | variable:$x | punctuation:) | punctuation:{ | keyword:case | type:FOO | operator:: | keyword:break | punctuation:; | punctuation:} | operator:: | keyword:goto | punctuation:; | type:A | operator::: | function:b | punctuation:( | variable:c | operator:: | number:1 | punctuation:) | punctuation:;',
    ],
    'constants: capitals with an underscore, and capitals after a double colon; an enum case and a class in capitals are types' => [
        '<?php echo PHP_EOL, E_ALL & ~E_NOTICE, self::MAX_LEN, Suit::Hearts, DEBUG, PDO::FETCH_ASSOC; function f(PDO $p) {}',
        'annotation:<?php  | keyword:echo | constant:PHP_EOL | punctuation:, | constant:E_ALL | operator:& | operator:~ | constant:E_NOTICE | punctuation:, | type:self | operator::: | constant:MAX_LEN | punctuation:, | type:Suit | operator::: | type:Hearts | punctuation:, | type:DEBUG | punctuation:, | type:PDO | operator::: | constant:FETCH_ASSOC | punctuation:; | keyword:function | function-definition:f | punctuation:( | type:PDO | parameter:$p | punctuation:) | punctuation:{ | punctuation:}',
    ],
]);

test('php marks where a function is defined and the parameters it takes', function (string $code, string $expected) {
    expect(tokens('php', $code))->toBe($expected);
})->with([
    'a function: typed, defaulted, by-reference and variadic parameters' => [
        '<?php function add(int $a, ?Foo &$b = null, string ...$rest): int { return add($a, $b); }',
        'annotation:<?php  | keyword:function | function-definition:add | punctuation:( | type:int | parameter:$a | punctuation:, | operator:? | type:Foo | operator:& | parameter:$b | operator:= | constant:null | punctuation:, | type:string | operator:... | parameter:$rest | punctuation:) | operator:: | type:int | punctuation:{ | keyword:return | function:add | punctuation:( | variable:$a | punctuation:, | variable:$b | punctuation:) | punctuation:; | punctuation:}',
    ],
    'a method named like a keyword' => [
        '<?php class A { public static function list(array $items = [1, 2]) {} }',
        'annotation:<?php  | keyword:class | type:A | punctuation:{ | keyword:public | keyword:static | keyword:function | function-definition:list | punctuation:( | keyword:array | parameter:$items | operator:= | punctuation:[ | number:1 | punctuation:, | number:2 | punctuation:] | punctuation:) | punctuation:{ | punctuation:} | punctuation:}',
    ],
    'promoted constructor parameters, attributes and a string default' => [
        '<?php class P { public function __construct(private readonly int $x = 0, #[Sensitive] string $p = "a{$q}") {} }',
        'annotation:<?php  | keyword:class | type:P | punctuation:{ | keyword:public | keyword:function | function-definition:__construct | punctuation:( | keyword:private | keyword:readonly | type:int | parameter:$x | operator:= | number:0 | punctuation:, | annotation:#[ | type:Sensitive | punctuation:] | type:string | parameter:$p | operator:= | string:" | string:a | punctuation:{ | variable:$q | punctuation:} | string:" | punctuation:) | punctuation:{ | punctuation:} | punctuation:}',
    ],
    'a reference-returning method' => [
        '<?php function &ref(array &$a) {}',
        'annotation:<?php  | keyword:function | operator:& | function-definition:ref | punctuation:( | keyword:array | operator:& | parameter:$a | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'closures and arrow functions; captured variables are not parameters' => [
        '<?php $f = function ($a, $b = PHP_EOL) use ($c) { return $a; }; $g = fn(int $x): int => $x + $y; $h = static fn($v) => $v;',
        'annotation:<?php  | variable:$f | operator:= | keyword:function | punctuation:( | parameter:$a | punctuation:, | parameter:$b | operator:= | constant:PHP_EOL | punctuation:) | keyword:use | punctuation:( | variable:$c | punctuation:) | punctuation:{ | keyword:return | variable:$a | punctuation:; | punctuation:} | punctuation:; | variable:$g | operator:= | keyword:fn | punctuation:( | type:int | parameter:$x | punctuation:) | operator:: | type:int | operator:=> | variable:$x | operator:+ | variable:$y | punctuation:; | variable:$h | operator:= | keyword:static | keyword:fn | punctuation:( | parameter:$v | punctuation:) | operator:=> | variable:$v | punctuation:;',
    ],
    'a default that calls or builds holds no parameters' => [
        '<?php function f($a = new Foo($b), $c = [$d, $e]) {}',
        'annotation:<?php  | keyword:function | function-definition:f | punctuation:( | parameter:$a | operator:= | keyword:new | type:Foo | punctuation:( | variable:$b | punctuation:) | punctuation:, | parameter:$c | operator:= | punctuation:[ | variable:$d | punctuation:, | variable:$e | punctuation:] | punctuation:) | punctuation:{ | punctuation:}',
    ],
    'an imported function is no definition' => [
        '<?php use function App\\helper; helper($z);',
        'annotation:<?php  | keyword:use | keyword:function | punctuation:; | function:helper | punctuation:( | variable:$z | punctuation:) | punctuation:;',
    ],
    'a list cut off by a semicolon marks nothing, not the variables after it' => [
        "<?php function foo(\$a, \$b\n\n\$x = 1;\necho \$x;",
        'annotation:<?php  | keyword:function | function-definition:foo | punctuation:( | variable:$a | punctuation:, | variable:$b | variable:$x | operator:= | number:1 | punctuation:; | keyword:echo | variable:$x | punctuation:;',
    ],
    'a list cut off by the body\'s brace marks what stands before it' => [
        "<?php function foo(\$a, \$b\n{ return \$a; }",
        'annotation:<?php  | keyword:function | function-definition:foo | punctuation:( | parameter:$a | punctuation:, | parameter:$b | punctuation:{ | keyword:return | variable:$a | punctuation:; | punctuation:}',
    ],
    'a list cut off by a closing tag marks nothing' => [
        "<?php function foo(\$a ?>\n<?php \$b = 1;",
        "annotation:<?php  | keyword:function | function-definition:foo | punctuation:( | variable:\$a | annotation:?>\n | annotation:<?php  | variable:\$b | operator:= | number:1 | punctuation:;",
    ],
    'a bare snippet' => [
        'function greet(string $name): string { return "Hi $name"; }',
        'keyword:function | function-definition:greet | punctuation:( | type:string | parameter:$name | punctuation:) | operator:: | type:string | punctuation:{ | keyword:return | string:" | string:Hi  | variable:$name | string:" | punctuation:; | punctuation:}',
    ],
]);

test('parameter lists that never close or nest deeply stay linear', function (string $unit) {
    $lexer = new PhpLexer();
    $discard = new class implements Renderer {
        public function open(): void {}

        public function write(TokenKind $kind, string $text): void {}

        public function flush(): string
        {
            return '';
        }
    };
    $time = static function (string $code) use ($lexer, $discard): float {
        $best = INF;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $start = hrtime(true);
            $lexer->tokenize($code, $discard);
            $best = min($best, hrtime(true) - $start);
        }

        return $best;
    };
    $small = $time('<?php ' . str_repeat($unit, (int) (8_192 / strlen($unit))));
    $large = $time('<?php ' . str_repeat($unit, (int) (32_768 / strlen($unit))));

    expect($large)->toBeLessThan($small * 10);
})->with([
    'unclosed definitions' => ['function f('],
    'unclosed lists' => ['function f($a = ['],
    'arrow functions in defaults' => ['fn($a = fn($b) => '],
    'lists cut off by a semicolon' => ['function f($a; '],
    'lists cut off by a brace' => ['function f($a { '],
]);

test('lists that never close near the top leave the parameters of the rest of the file marked', function () {
    $code = "<?php\n" . str_repeat("function x(\n", 5) . str_repeat("function f(int \$a, array \$b = [1, 2], ?Foo \$c = null): int { return \$a; }\n", 5_000);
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
    new PhpLexer()->tokenize($code, $collector);

    expect($collector->parameters)->toBe(15_000);
});

test('a bare short tag is never a tag, whatever short_open_tag says', function (string $code) {
    $run = static fn (string $ini): array => cli(['-', '--lang=php', '--renderer=json'], $code, php: ['-d', "short_open_tag={$ini}"]);
    $on = $run('1');

    expect($on[0])
        ->toBe(0)
        ->and($on[2])
        ->toBe('')
        ->and($on)
        ->toBe($run('0'))
        ->and(implode('', array_column(json_decode($on[1], true), 'text')))
        ->toBe($code);
})->with([
    'short tags around a full tag' => ['<p><? echo 1 ?></p><?php echo 2 ?> <? x ?> <?= $y ?> <?'],
    'a short tag before the first full tag' => ["<?xml version=\"1.0\"?>\n<? a ?><?php if (\$a) { ?><? b ?><?php } ?>"],
    'a snippet that closes php and reopens with a short tag' => ['$x = 1; ?> html <? y ?> more'],
    'many short tags' => [str_repeat('<? a ?> <?php b ?> ', 40) . 'end'],
    'a bare tag sequence inside php code and strings' => ['<?php function f(array<?int> $a) { return "<?" . $a <?? 1; } ?><? z'],
]);
