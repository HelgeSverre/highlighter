<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\PhpLexer;

test('variables, keywords and types', function () {
    $runs = collect(new PhpLexer(), '<?php function f(int $a): string { return $a; }');
    $sig = significant($runs);

    expect($sig)
        ->toContain('keyword:function')
        ->and($sig)
        ->toContain('type:int')
        ->and($sig)
        ->toContain('type:string')
        ->and($sig)
        ->toContain('variable:$a')
        ->and($sig)
        ->toContain('keyword:return');
});

test('a bare snippet without an open tag still highlights', function () {
    $runs = collect(new PhpLexer(), '$total = 1 + 2;');

    expect(has_token($runs, 'variable', '$total'))
        ->toBeTrue()
        ->and(has_token($runs, 'number', '1'))
        ->toBeTrue()
        ->and(has_token($runs, 'operator', '+'))
        ->toBeTrue();
});

test('comments and doc comments are distinguished', function () {
    $code = "<?php\n// line\n# hash\n/* block */\n/** doc */\n\$x = 1;";
    $runs = collect(new PhpLexer(), $code);

    expect(has_token($runs, 'comment', '// line'))
        ->toBeTrue()
        ->and(has_token($runs, 'comment', '# hash'))
        ->toBeTrue()
        ->and(has_token($runs, 'comment', '/* block */'))
        ->toBeTrue()
        ->and(has_token($runs, 'doc-comment', '/** doc */'))
        ->toBeTrue();
});

test('attributes are annotations and class names are types', function () {
    $runs = collect(new PhpLexer(), '<?php #[Route] class Widget extends Base {}');
    $sig = significant($runs);

    expect($sig)
        ->toContain('annotation:#[')
        ->and($sig)
        ->toContain('type:Route')
        ->and($sig)
        ->toContain('keyword:class')
        ->and($sig)
        ->toContain('type:Widget')
        ->and($sig)
        ->toContain('type:Base');
});

test('function calls are detected by the following paren', function () {
    $runs = collect(new PhpLexer(), '<?php strlen($s);');

    expect(has_token($runs, 'function', 'strlen'))->toBeTrue();
});

test('strings keep their quotes and interpolated variables are variables', function () {
    $runs = collect(new PhpLexer(), '<?php $m = "hi $name";');
    // Double-quoted strings tokenize as quote + encapsed text + variable + quote.
    expect(has_token($runs, 'variable', '$name'))
        ->toBeTrue()
        ->and(collect(new PhpLexer(), "<?php \$s = 'plain';"))
        ->and(has_token(collect(new PhpLexer(), "<?php \$s = 'plain';"), 'string', "'plain'"))
        ->toBeTrue();
});
