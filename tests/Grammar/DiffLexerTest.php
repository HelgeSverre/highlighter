<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\DiffLexer;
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

test('diff tokenizes', function (string $code, string $expected) {
    expect(diff_tokens($code))->toBe($expected);
})->with([
    'git metadata lines are comments, whole' => [
        "diff --git a/x b/x\nindex 83db48f..bf2a1c3 100644\nnew file mode 100644\ndeleted file mode 100644\nold mode 100644\nnew mode 100755\nsimilarity index 90%\nrename from a.txt\nrename to b.txt\nBinary files a/i.png and b/i.png differ",
        'comment:diff --git a/x b/x | comment:index 83db48f..bf2a1c3 100644 | comment:new file mode 100644 | comment:deleted file mode 100644 | comment:old mode 100644 | comment:new mode 100755 | comment:similarity index 90% | comment:rename from a.txt | comment:rename to b.txt | comment:Binary files a/i.png and b/i.png differ',
    ],
    'a metadata word must be followed by its space' => [
        "different\nindexes\nrename",
        '',
    ],
    'file headers after metadata are keywords' => [
        "diff --git a/x b/x\nindex 1..2 100644\n--- a/x\n+++ b/x",
        'comment:diff --git a/x b/x | comment:index 1..2 100644 | keyword:--- a/x | keyword:+++ b/x',
    ],
    'file headers at the start of the input, and one that is just the marker' => [
        "--- a/x\t2024-01-01\n+++ b/x\n---\n+++",
        "keyword:--- a/x\t2024-01-01 | keyword:+++ b/x | keyword:--- | keyword:+++",
    ],
    'a marker glued to its text is a change, not a file header' => [
        "---x\n+++y\n----\n++++",
        'deleted:---x | inserted:+++y | deleted:---- | inserted:++++',
    ],
    'a hunk header is an annotation up to its closing marker; the section text is plain' => [
        "@@ -1,5 +1,7 @@ function main()\n@@ -3 +3 @@\n",
        'annotation:@@ -1,5 +1,7 @@ | annotation:@@ -3 +3 @@',
    ],
    'a combined-diff hunk header has three markers' => [
        "@@@ -1,2 -1,2 +1,3 @@@ fn\n+ a\n -b\n++c",
        'annotation:@@@ -1,2 -1,2 +1,3 @@@ | inserted:+ a | inserted:++c',
    ],
    'insertions, deletions and context' => [
        "@@ -1,3 +1,3 @@\n context\n-old\n+new\n\tcontext\nplain",
        'annotation:@@ -1,3 +1,3 @@ | deleted:-old | inserted:+new',
    ],
    'inside a hunk a line starting with --- or +++ is a change' => [
        "--- a/x\n+++ b/x\n@@ -1,2 +1,2 @@\n--- old comment\n+++ new comment\n same",
        'keyword:--- a/x | keyword:+++ b/x | annotation:@@ -1,2 +1,2 @@ | deleted:--- old comment | inserted:+++ new comment',
    ],
    'inside a hunk without line counts too, until the next metadata line' => [
        "@@@ -1 -1 +1 @@@\n--- x\n+++ y\ndiff --cc z\n--- a/z\n+++ b/z",
        'annotation:@@@ -1 -1 +1 @@@ | deleted:--- x | inserted:+++ y | comment:diff --cc z | keyword:--- a/z | keyword:+++ b/z',
    ],
    'a hunk ends after the lines its header counted, so the next file header is one' => [
        "--- a/x\n+++ b/x\n@@ -1,2 +1,2 @@\n same\n-old\n+new\n--- a/y\n+++ b/y\n@@ -1 +1 @@\n--- old\n+++ new\n--- a/z",
        'keyword:--- a/x | keyword:+++ b/x | annotation:@@ -1,2 +1,2 @@ | deleted:-old | inserted:+new | keyword:--- a/y | keyword:+++ b/y | annotation:@@ -1 +1 @@ | deleted:--- old | inserted:+++ new | keyword:--- a/z',
    ],
    'a hunk that only adds lines counts no old ones' => [
        "@@ -0,0 +1,2 @@\n+one\n+two\n+++ b/next",
        'annotation:@@ -0,0 +1,2 @@ | inserted:+one | inserted:+two | keyword:+++ b/next',
    ],
    'the no-newline marker is a comment and counts for neither file' => [
        "@@ -1 +1 @@\n-old\n\\ No newline at end of file\n+new\n\\ No newline at end of file\n--- a/next",
        'annotation:@@ -1 +1 @@ | deleted:-old | comment:\\ No newline at end of file | inserted:+new | comment:\\ No newline at end of file | keyword:--- a/next',
    ],
    'an @ line without a closing marker is plain' => [
        "@@ -1,5 +1,7\n@\n@@\n@ x @\n+a",
        'inserted:+a',
    ],
]);

test('the line break is a plain run of its own after a token, and part of a context line', function () {
    $runs = array_map(static fn (array $run): string => $run[0]->value . ':' . $run[1], diff_runs("+a\r\n b\n\n@@ -1 +1 @@ x\n-c"));

    expect($runs)->toBe(['inserted:+a', "plain:\r\n", "plain: b\n", "plain:\n", 'annotation:@@ -1 +1 @@', "plain: x\n", 'deleted:-c']);
});

test('every byte is emitted exactly once and no run is empty', function () {
    $openers = ['@', '@@', '@@ ', '@@@ ', '@@ -1 +1 @@', '+', '-', '---', '+++', '--- ', '+++ ', '\\', 'diff ', 'index ', 'Binary files ', ' ', "\r", "\r\n"];
    $inputs = ['', "\n", "\n\n", "\xff\xfe", "+\xff\xfe\n-\xff", "\x00", "+\x00\n-\x00\n@@\x00 @@", "@@ -1 +1 @@\xff", '日本語', "+a\r\n-b\r\n"];
    foreach ($openers as $opener) {
        $inputs[] = $opener;
        $inputs[] = $opener . "\n";
        $inputs[] = str_repeat($opener, 50);
        $inputs[] = str_repeat($opener . "\n", 50);
    }

    foreach ($inputs as $input) {
        $runs = diff_runs($input);

        expect(implode('', array_column($runs, 1)))->toBe($input);
        expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
    }
});

test('adversarial input scales linearly', function (string $unit) {
    $lexer = new DiffLexer();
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
    $small = $time(str_repeat($unit, (int) (8_192 / strlen($unit))));
    $large = $time(str_repeat($unit, (int) (32_768 / strlen($unit))));

    expect($large)->toBeLessThan(max(1.0, $small * 10), "{$small} ms at 8 KB, {$large} ms at 32 KB");
})->with([
    'at signs on one line' => ['@'],
    'hunk openers on one line' => ['@@ '],
    'hunk openers, a line each' => ["@@ -1 +1\n"],
    'hunk headers, a line each' => ["@@ -1 +1 @@\n"],
    'file headers, a line each' => ["--- \n"],
    'dashes on one line' => ['-'],
    'insertions, a line each' => ["+\n"],
    'metadata words on one line' => ['diff '],
    'backslashes, a line each' => ["\\\n"],
]);
