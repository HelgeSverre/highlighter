<?php

declare(strict_types=1);

test('php tokenizes', function (string $code, string $expected) {
    expect(tokens('php', $code))->toBe($expected);
})->with([
    'keywords, types and variables' => [
        '<?php function f(int $a): ?string { return $a; }',
        'annotation:<?php  | keyword:function | function:f | punctuation:( | type:int | variable:$a | punctuation:) | operator:: | operator:? | type:string | punctuation:{ | keyword:return | variable:$a | punctuation:; | punctuation:}',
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
        'annotation:<?php  | function:strlen | punctuation:( | variable:$s | punctuation:) | punctuation:; | variable:$q | operator:-> | function:string | punctuation:( | string:"n" | punctuation:) | punctuation:; | type:Foo | operator::: | function:bar | punctuation:( | punctuation:) | punctuation:; | variable:$o | operator:-> | punctuation:;',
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
        'annotation:<?php  | type:Foo | operator::: | type:BAR | punctuation:; | type:Foo | operator::: | keyword:class | punctuation:; | variable:$a | operator:?-> | function:b | punctuation:( | punctuation:) | punctuation:; | function:\\strlen | punctuation:( | variable:$s | punctuation:) | punctuation:; | type:App\\Foo | operator::: | function:make | punctuation:( | punctuation:) | punctuation:;',
    ],
    'braced and indexed interpolation, without an empty run' => [
        '<?PHP "${name} $a[ 1]";',
        'annotation:<?PHP  | string:" | punctuation:${ | variable:name | punctuation:} | string:  | variable:$a | punctuation:[ | string: 1] | string:" | punctuation:;',
    ],
    'members named like types are members; qualified names classify by their last segment' => [
        '<?php "$a[0]"; Foo::string(); $a?->int; \\App\\int $x; namespace\\Foo::A;',
        'annotation:<?php  | string:" | variable:$a | punctuation:[ | number:0 | punctuation:] | string:" | punctuation:; | type:Foo | operator::: | function:string | punctuation:( | punctuation:) | punctuation:; | variable:$a | operator:?-> | punctuation:; | type:\\App\\int | variable:$x | punctuation:; | type:namespace\\Foo | operator::: | type:A | punctuation:;',
    ],
    'an open tag inside a string or comment does not end snippet mode' => [
        'echo "<?php"; // <?= x',
        'keyword:echo | string:"<?php" | punctuation:; | comment:// <?= x',
    ],
    'a template that starts with markup is not a snippet' => ['<h1>Hi</h1> <?php echo $x ?>', 'annotation:<?php  | keyword:echo | variable:$x | annotation:?>'],
    'php embedded in html' => ['<p><?= $v ?></p>', 'annotation:<?= | variable:$v | annotation:?>'],
]);
