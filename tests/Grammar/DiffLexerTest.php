<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\DiffLexer;
use HelgeSverre\Highlighter\Grammar\InlineDiff;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\DiffRenderer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run the lexer writes for $code, plain ones included, as [kind, text] —
 * straight from the lexer, without the registry.
 *
 * @return list<array{TokenKind, string}>
 */
function diff_runs(string $code): array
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
    new DiffLexer()->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ". */
function diff_tokens(string $code): string
{
    $out = [];
    foreach (diff_runs($code) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

/**
 * A renderer that draws line states (or says it does not), recording every run, and
 * `[` and `]` where an inline change opens and closes.
 */
function diff_rich_collector(bool $drawsLineStates = true): DiffRenderer
{
    return new class($drawsLineStates) implements DiffRenderer {
        /** @var list<array{TokenKind|string, string}> */
        public array $runs = [];

        public function __construct(
            private readonly bool $drawsLineStates,
        ) {}

        public function open(): void {}

        public function write(TokenKind $kind, string $text): void
        {
            $this->runs[] = [$kind, $text];
        }

        public function flush(): string
        {
            return '';
        }

        public function drawsLineStates(): bool
        {
            return $this->drawsLineStates;
        }

        public function openInlineChange(): void
        {
            $this->runs[] = ['[', ''];
        }

        public function closeInlineChange(): void
        {
            $this->runs[] = [']', ''];
        }
    };
}

/**
 * What $lexer writes for $code to a renderer that draws line states: every run as
 * [kind, text], with ['[', ''] and [']', ''] around inline changes.
 *
 * @return list<array{TokenKind|string, string}>
 */
function diff_rich_runs(string $code, DiffLexer $lexer = new DiffLexer()): array
{
    $collector = diff_rich_collector();
    $lexer->tokenize($code, $collector);

    /** @var list<array{TokenKind|string, string}> */
    return $collector->runs;
}

/** Like {@see diff_tokens()}, for a renderer that draws line states; `[` and `]` bracket inline changes. */
function diff_rich_tokens(string $code, DiffLexer $lexer = new DiffLexer()): string
{
    $out = [];
    foreach (diff_rich_runs($code, $lexer) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }
        $out[] = is_string($kind) ? $kind : $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

/** A diff lexer that looks languages up in a fresh registry, for $language or by file header. */
function diff_lexer(?string $language = null): DiffLexer
{
    return new DiffLexer(new LanguageRegistry(), $language);
}

test('diff tokenizes', function (string $code, string $expected) {
    expect(diff_tokens($code))->toBe($expected);
})->with([
    'git metadata lines are file header lines, whole' => [
        "diff --git a/x b/x\nindex 83db48f..bf2a1c3 100644\nnew file mode 100644\ndeleted file mode 100644\nold mode 100644\nnew mode 100755\nsimilarity index 90%\nrename from a.txt\nrename to b.txt\nBinary files a/i.png and b/i.png differ",
        'diff-header:diff --git a/x b/x | diff-header:index 83db48f..bf2a1c3 100644 | diff-header:new file mode 100644 | diff-header:deleted file mode 100644 | diff-header:old mode 100644 | diff-header:new mode 100755 | diff-header:similarity index 90% | diff-header:rename from a.txt | diff-header:rename to b.txt | diff-header:Binary files a/i.png and b/i.png differ',
    ],
    'a metadata word must be followed by its space' => [
        "different\nindexes\nrename",
        '',
    ],
    'the path of a --- or +++ line is a token of its own' => [
        "diff --git a/x b/x\nindex 1..2 100644\n--- a/x\n+++ b/x",
        'diff-header:diff --git a/x b/x | diff-header:index 1..2 100644 | diff-header:---  | diff-path:a/x | diff-header:+++  | diff-path:b/x',
    ],
    'the path ends at the tab before a timestamp; a header that is just the marker has no path' => [
        "--- a/x\t2024-01-01\n+++ b/x\n---\n+++\n--- \t2024",
        "diff-header:---  | diff-path:a/x | diff-header:\t2024-01-01 | diff-header:+++  | diff-path:b/x | diff-header:--- | diff-header:+++ | diff-header:--- \t2024",
    ],
    'a path may have spaces and non-ASCII bytes' => [
        "--- a/my file.php\n+++ b/træ.php",
        'diff-header:---  | diff-path:a/my file.php | diff-header:+++  | diff-path:b/træ.php',
    ],
    'a marker glued to its text is a change, not a file header' => [
        "---x\n+++y\n----\n++++",
        'deleted:---x | inserted:+++y | deleted:---- | inserted:++++',
    ],
    'a hunk header range is a token up to its closing marker; the section text is plain' => [
        "@@ -1,5 +1,7 @@ function main()\n@@ -3 +3 @@\n",
        'diff-range:@@ -1,5 +1,7 @@ | diff-range:@@ -3 +3 @@',
    ],
    'a combined-diff hunk header has three markers' => [
        "@@@ -1,2 -1,2 +1,3 @@@ fn\n+ a\n -b\n++c",
        'diff-range:@@@ -1,2 -1,2 +1,3 @@@ | inserted:+ a | inserted:++c',
    ],
    'insertions, deletions and context' => [
        "@@ -1,3 +1,3 @@\n context\n-old\n+new\n\tcontext\nplain",
        'diff-range:@@ -1,3 +1,3 @@ | deleted:-old | inserted:+new',
    ],
    'inside a hunk a line starting with --- or +++ is a change' => [
        "--- a/x\n+++ b/x\n@@ -1,2 +1,2 @@\n--- old comment\n+++ new comment\n same",
        'diff-header:---  | diff-path:a/x | diff-header:+++  | diff-path:b/x | diff-range:@@ -1,2 +1,2 @@ | deleted:--- old comment | inserted:+++ new comment',
    ],
    'inside a hunk without line counts too, until the next metadata line' => [
        "@@@ -1 -1 +1 @@@\n--- x\n+++ y\ndiff --cc z\n--- a/z\n+++ b/z",
        'diff-range:@@@ -1 -1 +1 @@@ | deleted:--- x | inserted:+++ y | diff-header:diff --cc z | diff-header:---  | diff-path:a/z | diff-header:+++  | diff-path:b/z',
    ],
    'a hunk ends after the lines its header counted, so the next file header is one' => [
        "--- a/x\n+++ b/x\n@@ -1,2 +1,2 @@\n same\n-old\n+new\n--- a/y\n+++ b/y\n@@ -1 +1 @@\n--- old\n+++ new\n--- a/z",
        'diff-header:---  | diff-path:a/x | diff-header:+++  | diff-path:b/x | diff-range:@@ -1,2 +1,2 @@ | deleted:-old | inserted:+new | diff-header:---  | diff-path:a/y | diff-header:+++  | diff-path:b/y | diff-range:@@ -1 +1 @@ | deleted:--- old | inserted:+++ new | diff-header:---  | diff-path:a/z',
    ],
    'a hunk that only adds lines counts no old ones' => [
        "@@ -0,0 +1,2 @@\n+one\n+two\n+++ b/next",
        'diff-range:@@ -0,0 +1,2 @@ | inserted:+one | inserted:+two | diff-header:+++  | diff-path:b/next',
    ],
    'the no-newline marker is a comment and counts for neither file' => [
        "@@ -1 +1 @@\n-old\n\\ No newline at end of file\n+new\n\\ No newline at end of file\n--- a/next",
        'diff-range:@@ -1 +1 @@ | deleted:-old | comment:\\ No newline at end of file | inserted:+new | comment:\\ No newline at end of file | diff-header:---  | diff-path:a/next',
    ],
    'an @ line without a closing marker is plain' => [
        "@@ -1,5 +1,7\n@\n@@\n@ x @\n+a",
        'inserted:+a',
    ],
]);

test('the line break is a plain run of its own after a token, and part of a context line', function () {
    $runs = array_map(static fn (array $run): string => $run[0]->value . ':' . $run[1], diff_runs("+a\r\n b\n\n@@ -1 +1 @@ x\n-c"));

    expect($runs)->toBe(['inserted:+a', "plain:\r\n", "plain: b\n", "plain:\n", 'diff-range:@@ -1 +1 @@', "plain: x\n", 'deleted:-c']);
});

test('a renderer that does not draw line states gets the plain diff, even with a language', function () {
    $code = "--- a/x.php\n+++ b/x.php\n@@ -1 +1 @@ f()\n-\$a = 1;\n+\$a = 2;";
    $collector = diff_rich_collector(drawsLineStates: false);
    diff_lexer()->tokenize($code, $collector);
    $tokens = array_map(static fn (array $run): string => (is_string($run[0]) ? $run[0] : $run[0]->value) . ':' . $run[1], $collector->runs);

    expect($tokens)->toBe([
        'diff-header:--- ',
        'diff-path:a/x.php',
        "plain:\n",
        'diff-header:+++ ',
        'diff-path:b/x.php',
        "plain:\n",
        'diff-range:@@ -1 +1 @@',
        "plain: f()\n",
        'deleted:-$a = 1;',
        "plain:\n",
        'inserted:+$a = 2;',
    ]);
});

test('drawing line states, paired lines bracket the words that changed', function (string $code, string $expected) {
    expect(diff_rich_tokens($code))->toBe($expected);
})->with([
    'one word changed' => [
        "@@ -1 +1 @@\n-foo(1, 2)\n+foo(1, 3)",
        'diff-range:@@ -1 +1 @@ | deleted:- | deleted:foo(1,  | [ | deleted:2 | ] | deleted:) | inserted:+ | inserted:foo(1,  | [ | inserted:3 | ] | inserted:)',
    ],
    'a word added: only the new line has a change' => [
        "@@ -1 +1 @@\n-return a;\n+return a + b;",
        'diff-range:@@ -1 +1 @@ | deleted:- | deleted:return a; | inserted:+ | inserted:return a | [ | inserted: + b | ] | inserted:;',
    ],
    'changed words that only whitespace separates are one change' => [
        "@@ -1 +1 @@\n-let total = old value here;\n+let total = new figure here;",
        'diff-range:@@ -1 +1 @@ | deleted:- | deleted:let total =  | [ | deleted:old value | ] | deleted: here; | inserted:+ | inserted:let total =  | [ | inserted:new figure | ] | inserted: here;',
    ],
    'the first deleted line pairs with the first inserted one, and a third inserted line with none' => [
        "@@ -1,2 +1,3 @@\n-a = 1\n-b = 2\n+a = 9\n+b = 8\n+c = 3",
        'diff-range:@@ -1,2 +1,3 @@ | deleted:- | deleted:a =  | [ | deleted:1 | ] | deleted:- | deleted:b =  | [ | deleted:2 | ] | inserted:+ | inserted:a =  | [ | inserted:9 | ] | inserted:+ | inserted:b =  | [ | inserted:8 | ] | inserted:+ | inserted:c = 3',
    ],
    'the no-newline marker between the runs does not part them' => [
        "@@ -1 +1 @@\n-x = 1\n\\ No newline at end of file\n+x = 2\n",
        'diff-range:@@ -1 +1 @@ | deleted:- | deleted:x =  | [ | deleted:1 | ] | comment:\\ No newline at end of file | inserted:+ | inserted:x =  | [ | inserted:2 | ]',
    ],
    'leading whitespace that changed is a change' => [
        "@@ -1 +1 @@\n-  call();\n+    call();",
        'diff-range:@@ -1 +1 @@ | deleted:- | [ | deleted:   | ] | deleted:call(); | inserted:+ | [ | inserted:     | ] | inserted:call();',
    ],
]);

test('drawing line states, lines that are not an edit of each other get no inline changes', function (string $code, string $expected) {
    expect(diff_rich_tokens($code))->toBe($expected);
})->with([
    'deleted lines with context after them, then inserted lines' => [
        "@@ -1,2 +1,2 @@\n-a = 1\n same\n+a = 2",
        'diff-range:@@ -1,2 +1,2 @@ | deleted:- | deleted:a = 1 | inserted:+ | inserted:a = 2',
    ],
    'inserted lines before deleted ones' => [
        "@@ -1 +1 @@\n+a = 2\n-a = 1",
        'diff-range:@@ -1 +1 @@ | inserted:+ | inserted:a = 2 | deleted:- | deleted:a = 1',
    ],
    'a rewrite that shares little' => [
        "@@ -1 +1 @@\n-return \$cache[\$key];\n+throw new Missing(\$id);",
        'diff-range:@@ -1 +1 @@ | deleted:- | deleted:return $cache[$key]; | inserted:+ | inserted:throw new Missing($id);',
    ],
    'equal lines' => [
        "@@ -1 +1 @@\n-same\n+same",
        'diff-range:@@ -1 +1 @@ | deleted:- | deleted:same | inserted:+ | inserted:same',
    ],
    'a hunk without line counts is written line by line' => [
        "@@@ -1 -1 +1 @@@\n-a = 1\n+a = 2",
        'diff-range:@@@ -1 -1 +1 @@@ | deleted:-a = 1 | inserted:+a = 2',
    ],
]);

test('inline changes stay inside the content, and a line too long to compare gets none', function () {
    $long = str_repeat('word ', 201);

    expect(diff_rich_tokens("@@ -1 +1 @@\n-{$long}1\r\n+{$long}2\r\n"))
        ->toBe("diff-range:@@ -1 +1 @@ | deleted:- | deleted:{$long}1 | inserted:+ | inserted:{$long}2")
        ->and(InlineDiff::ranges('a 1', 'a 2'))
        ->toBe([[[2, 3]], [[2, 3]]])
        ->and(InlineDiff::ranges('aé 1', 'aé 2'))
        ->toBe([[[4, 5]], [[4, 5]]])
        ->and(InlineDiff::ranges('é', 'è'))
        ->toBe([[], []]);
});

test('with a language, each line is its marker and then the tokens of the file', function () {
    $code = "@@ -1,2 +1,2 @@ function f()\n-    \$a = 1;\n+    \$a = 2;\n     return \$a;";

    expect(diff_rich_tokens($code, diff_lexer('php')))
        ->toBe(
            'diff-range:@@ -1,2 +1,2 @@ | keyword:function | function-definition:f | punctuation:( | punctuation:) | '
            . 'deleted:- | variable:$a | operator:= | [ | number:1 | ] | punctuation:; | '
            . 'inserted:+ | variable:$a | operator:= | [ | number:2 | ] | punctuation:; | '
            . 'keyword:return | variable:$a | punctuation:;',
        );
});

test('the old and the new side are each read as a whole, so a comment spans lines', function () {
    // The new side opens a comment that runs through the context line; the old side has none.
    $code = "@@ -1,3 +1,3 @@\n \$a = 1;\n+/* off\n \$b = 2; */\n-\$c = 3;";

    expect(diff_rich_tokens($code, diff_lexer('php')))
        ->toBe(
            'diff-range:@@ -1,3 +1,3 @@ | variable:$a | operator:= | number:1 | punctuation:; | '
            . "inserted:+ | comment:/* off\n | comment:\$b = 2; */ | "
            . 'deleted:- | variable:$c | operator:= | number:3 | punctuation:;',
        );
});

test('the language of each file comes from its header paths', function (string $code, string $expected) {
    expect(diff_rich_tokens($code, diff_lexer()))->toBe($expected);
})->with([
    'from the +++ path' => [
        "--- a/x.txt\n+++ b/x.php\n@@ -1 +1 @@\n-\$a",
        'diff-header:---  | diff-path:a/x.txt | diff-header:+++  | diff-path:b/x.php | diff-range:@@ -1 +1 @@ | deleted:- | variable:$a',
    ],
    'from the --- path when the new one is /dev/null' => [
        "--- a/x.php\n+++ /dev/null\n@@ -1 +0,0 @@\n-\$a",
        'diff-header:---  | diff-path:a/x.php | diff-header:+++  | diff-path:/dev/null | diff-range:@@ -1 +0,0 @@ | deleted:- | variable:$a',
    ],
    'from a quoted path' => [
        "--- \"a/x y.php\"\n+++ \"b/x y.php\"\n@@ -1 +1 @@\n-\$a",
        'diff-header:---  | diff-path:"a/x y.php" | diff-header:+++  | diff-path:"b/x y.php" | diff-range:@@ -1 +1 @@ | deleted:- | variable:$a',
    ],
    'no known language: the plain diff, with inline changes' => [
        "--- a/x.unknown\n+++ b/x.unknown\n@@ -1 +1 @@\n-\$a",
        'diff-header:---  | diff-path:a/x.unknown | diff-header:+++  | diff-path:b/x.unknown | diff-range:@@ -1 +1 @@ | deleted:- | deleted:$a',
    ],
    'each file of a diff in its own language, and none for one without --- and +++' => [
        "diff --git a/x.php b/x.php\n--- a/x.php\n+++ b/x.php\n@@ -1 +1 @@\n-\$a\ndiff --git a/y.json b/y.json\n--- a/y.json\n+++ b/y.json\n@@ -1 +1 @@\n-1\ndiff --git a/z.php b/z.php\n@@ -1 +1 @@\n-\$a",
        'diff-header:diff --git a/x.php b/x.php | diff-header:---  | diff-path:a/x.php | diff-header:+++  | diff-path:b/x.php | diff-range:@@ -1 +1 @@ | deleted:- | variable:$a | '
            . 'diff-header:diff --git a/y.json b/y.json | diff-header:---  | diff-path:a/y.json | diff-header:+++  | diff-path:b/y.json | diff-range:@@ -1 +1 @@ | deleted:- | number:1 | '
            . 'diff-header:diff --git a/z.php b/z.php | diff-range:@@ -1 +1 @@ | deleted:- | deleted:$a',
    ],
]);

test('drawing line states, a diff with no file or hunk header is read as one hunk', function (string $code, ?string $language, string $expected) {
    expect(diff_rich_tokens($code, diff_lexer($language)))->toBe($expected);
})->with([
    'inline changes in a plain diff' => [
        " keep\n-foo(1, 2)\n+foo(1, 3)",
        null,
        'deleted:- | deleted:foo(1,  | [ | deleted:2 | ] | deleted:) | inserted:+ | inserted:foo(1,  | [ | inserted:3 | ] | inserted:)',
    ],
    'php without an open tag, read as code' => [
        " function f(): int\n-    return 1;\n+    return 2;",
        'php',
        'keyword:function | function-definition:f | punctuation:( | punctuation:) | operator:: | type:int | '
            . 'deleted:- | keyword:return | [ | number:1 | ] | punctuation:; | '
            . 'inserted:+ | keyword:return | [ | number:2 | ] | punctuation:;',
    ],
    'a blank line between the changes is context' => [
        "-\$a = 1;\n\n+\$a = 2;",
        'php',
        'deleted:- | variable:$a | operator:= | number:1 | punctuation:; | inserted:+ | variable:$a | operator:= | number:2 | punctuation:;',
    ],
]);

test('a diff whose first line is a file header is not read as headerless', function () {
    expect(diff_rich_tokens("--- a/x.php\n+++ b/x.php\n-\$a\n+\$b", diff_lexer()))
        ->toBe('diff-header:---  | diff-path:a/x.php | diff-header:+++  | diff-path:b/x.php | deleted:-$a | inserted:+$b');
});

test('a diff with no header keeps the plain diff for a renderer that does not draw line states', function () {
    expect(diff_tokens("-foo(1)\n+foo(2)"))->toBe('deleted:-foo(1) | inserted:+foo(2)');
});

test('a diff with no header, drawing line states, scales linearly', function (string $unit) {
    $lexer = diff_lexer('php');
    $time = static function (string $input) use ($lexer): float {
        $best = INF;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $collector = diff_rich_collector();
            $start = hrtime(true);
            $lexer->tokenize($input, $collector);
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    };

    $small = $time(str_repeat($unit, (int) (8_192 / strlen($unit))));
    $large = $time(str_repeat($unit, (int) (32_768 / strlen($unit))));

    expect($large)->toBeLessThan(max(1.0, $small * 10), "{$small} ms at 8 KB, {$large} ms at 32 KB");
})->with([
    'pairs of edited lines' => ["-\$a = f(1, 2, 3);\n+\$a = f(1, 4, 3);\n"],
    'context lines' => [" \$a = 1;\n"],
    'comment openers' => ["+/*\n"],
    'at signs that open no hunk' => ["-@\n"],
]);

test('a language given to the lexer wins over the header paths', function () {
    expect(diff_rich_tokens("--- a/x.json\n+++ b/x.json\n@@ -1 +1 @@\n-\$a", diff_lexer('php')))
        ->toEndWith('deleted:- | variable:$a')
        ->and(diff_rich_tokens("@@ -1 +1 @@\n-\$a", diff_lexer('no-such-language')))
        ->toEndWith('deleted:- | deleted:$a')
        ->and(diff_rich_tokens("--- a/x.php\n+++ b/x.php\n@@ -1 +1 @@\n-\$a", new DiffLexer(language: 'php')))
        ->toEndWith('deleted:- | deleted:$a');
});

test('blank and malformed lines in a hunk count as context and keep every byte', function () {
    $code = "@@ -1,3 +1,3 @@\n\nnot a marker\n-\$a\r\n+\$b\r\n";
    $runs = diff_rich_runs($code, diff_lexer('php'));

    expect(implode('', array_column($runs, 1)))
        ->toBe($code)
        ->and(diff_rich_tokens($code, diff_lexer('php')))
        ->toBe('diff-range:@@ -1,3 +1,3 @@ | deleted:- | variable:$a | inserted:+ | variable:$b');
});

test('every byte is emitted exactly once and no run is empty', function () {
    $openers = [
        '@',
        '@@',
        '@@ ',
        '@@@ ',
        '@@ -1 +1 @@',
        '@@ -1,3 +1,3 @@ x',
        '+',
        '-',
        ' ',
        '---',
        '+++',
        '--- ',
        '+++ ',
        '--- a/x.php',
        '+++ b/x.php',
        '\\',
        'diff ',
        'index ',
        'Binary files ',
        "\r",
        "\r\n",
        '/*',
        '"',
        '$a = 1;',
    ];
    $inputs = ['', "\n", "\n\n", "\xff\xfe", "+\xff\xfe\n-\xff", "\x00", "+\x00\n-\x00\n@@\x00 @@", "@@ -1 +1 @@\xff", '日本語', "+a\r\n-b\r\n", "@@ -1 +1 @@\n-é 1\n+é 2"];
    foreach ($openers as $opener) {
        $inputs[] = $opener;
        $inputs[] = $opener . "\n";
        $inputs[] = str_repeat($opener, 50);
        $inputs[] = str_repeat($opener . "\n", 50);
        $inputs[] = "--- a/x.php\n+++ b/x.php\n@@ -1,40 +1,40 @@\n" . str_repeat("-{$opener}\n+{$opener}x\n", 20);
    }

    foreach ($inputs as $input) {
        $runs = diff_runs($input);

        expect(implode('', array_column($runs, 1)))->toBe($input);
        expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);

        foreach ([new DiffLexer(), diff_lexer()] as $lexer) {
            $rich = diff_rich_runs($input, $lexer);
            expect(implode('', array_column($rich, 1)))->toBe($input);
            expect(array_filter($rich, static fn (array $run): bool => $run[1] === '' && ! is_string($run[0])))->toBe([]);
        }
    }
});

test('adversarial input scales linearly', function (string $unit, bool $rich) {
    $lexer = diff_lexer();
    $discard = $rich
        ? null
        : new class implements Renderer {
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
            $renderer = $discard ?? diff_rich_collector();
            $start = hrtime(true);
            $lexer->tokenize($input, $renderer);
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    };

    // A hunk header that counts enough lines for any of the inputs, so they are all one hunk body.
    $header = $rich ? "--- a/x.php\n+++ b/x.php\n@@ -1,99999 +1,99999 @@\n" : '';

    // 4x the input: linear work takes ~4x the time, quadratic ~16x.
    $small = $time($header . str_repeat($unit, (int) (8_192 / strlen($unit))));
    $large = $time($header . str_repeat($unit, (int) (32_768 / strlen($unit))));

    expect($large)->toBeLessThan(max(1.0, $small * 10), "{$small} ms at 8 KB, {$large} ms at 32 KB");
})->with([
    'at signs on one line' => ['@', false],
    'hunk openers on one line' => ['@@ ', false],
    'hunk openers, a line each' => ["@@ -1 +1\n", false],
    'hunk headers, a line each' => ["@@ -1 +1 @@\n", false],
    'file headers, a line each' => ["--- \n", false],
    'dashes on one line' => ['-', false],
    'insertions, a line each' => ["+\n", false],
    'metadata words on one line' => ['diff ', false],
    'backslashes, a line each' => ["\\\n", false],
    'drawing line states: hunk headers with a section, a line each' => ["@@ -1 +1 @@ f(\$a)\n", true],
    'drawing line states: deletions, a line each' => ["-\$a = 1;\n", true],
    'drawing line states: comment openers, a line each' => ["+/*\n", true],
    'drawing line states: string openers on one line' => ['"', true],
    'drawing line states: pairs of edited lines' => ["-\$a = f(1, 2, 3);\n+\$a = f(1, 4, 3);\n", true],
    'drawing line states: pairs of lines with every word changed' => ['-' . str_repeat('a ', 25) . "\n+" . str_repeat('b ', 25) . "\n", true],
    'drawing line states: pairs with the most words aligned' => ['-x' . str_repeat(' a', 24) . " y\n+z" . str_repeat(' a', 24) . " w\n", true],
]);

test('a run of deleted lines and a run of inserted ones as long as the input stays linear', function () {
    $lexer = diff_lexer();
    $time = static function (int $lines) use ($lexer): float {
        $code = "@@ -1,{$lines} +1,{$lines} @@\n" . str_repeat("-\$a = f(1, 2, 3, 4);\n", $lines) . str_repeat("+\$a = f(1, 2, 9, 4);\n", $lines);
        $best = INF;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $collector = diff_rich_collector();
            $start = hrtime(true);
            $lexer->tokenize($code, $collector);
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    };

    $small = $time(500);
    $large = $time(2_000);

    expect($large)->toBeLessThan(max(1.0, $small * 10), "{$small} ms for 500 pairs, {$large} ms for 2000");
});
