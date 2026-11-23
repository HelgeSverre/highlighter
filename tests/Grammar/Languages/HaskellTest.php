<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\HaskellLexer;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run the lexer writes for $code, plain ones included, as [kind, text].
 *
 * @return list<array{TokenKind, string}>
 */
function haskell_runs(string $code): array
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
    new HaskellLexer()->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ". */
function haskell_tokens(string $code): string
{
    $out = [];
    foreach (haskell_runs($code) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

test('haskell tokenizes', function (string $code, string $expected) {
    expect(haskell_tokens($code))->toBe($expected);
})->with([
    'keywords' => [
        'module M where',
        'keyword:module | type:M | keyword:where',
    ],
    'declaration keywords' => [
        'data T = A | B deriving Show',
        'keyword:data | type:T | operator:= | type:A | operator:| | type:B | keyword:deriving | type:Show',
    ],
    'control keywords' => [
        'if a then b else case c of d -> let e = 1 in e',
        'keyword:if | keyword:then | keyword:else | keyword:case | keyword:of | operator:-> | keyword:let | operator:= | number:1 | keyword:in',
    ],
    'a keyword inside a longer name is not one' => [
        'letter inner doNot data_ in\' where_',
        '',
    ],
    'qualified, as and hiding are keywords only on import lines' => [
        "import qualified Data.Map as M\nimport Prelude hiding (lookup)\nas = qualified + hiding",
        'keyword:import | keyword:qualified | type:Data.Map | keyword:as | type:M | keyword:import | type:Prelude | keyword:hiding | punctuation:( | punctuation:) | function-definition:as | operator:= | operator:+',
    ],
    'an import ends at the next line that starts in column zero' => [
        "import A\n  as B\nas x",
        'keyword:import | type:A | keyword:as | type:B',
    ],
    'a line comment' => [
        'x = 1 -- one',
        'function-definition:x | operator:= | number:1 | comment:-- one',
    ],
    'a comment of only dashes, and one at the end of input' => [
        "---\n--",
        'comment:--- | comment:--',
    ],
    'operators that contain dashes are not comments' => [
        'a --> b |-- c --| d <-- e',
        'operator:--> | operator:|-- | operator:--| | operator:<--',
    ],
    'a comment starts after a name with no space' => [
        'x--y',
        'comment:--y',
    ],
    'haddock comments' => [
        "-- | doc\n-- ^ doc\n--| not doc\n{-| block -}\n{- | block -}\n{- plain -}",
        'doc-comment:-- | doc | doc-comment:-- ^ doc | operator:--| | doc-comment:{-| block -} | doc-comment:{- | block -} | comment:{- plain -}',
    ],
    'block comments nest' => [
        'a {- one {- two -} still -} b',
        'comment:{- one {- two -} still -}',
    ],
    'a block comment may span lines and an unclosed one runs to the end' => [
        "{- a\nb -} x {- open\n-- no",
        "comment:{- a\nb -} | comment:{- open\n-- no",
    ],
    'a close with no open is not a comment' => [
        '-} x',
        'operator:- | punctuation:}',
    ],
    'pragmas are annotations' => [
        "{-# LANGUAGE GADTs #-}\n{-# INLINE f #-}",
        'annotation:{-# LANGUAGE GADTs #-} | annotation:{-# INLINE f #-}',
    ],
    'an unclosed pragma is a comment' => [
        '{-# LANGUAGE',
        'comment:{-# LANGUAGE',
    ],
    'strings with escapes' => [
        '"a\nb\"c\\\\d\x41\1234\&\SOH\^Z"',
        'string:"a | string-escape:\n | string:b | string-escape:\" | string:c | string-escape:\\\\ | string:d | string-escape:\x41 | string-escape:\1234 | string-escape:\& | string-escape:\SOH | string-escape:\^Z | string:"',
    ],
    'a string gap is one escape' => [
        "\"ab\\\n   \\cd\"",
        "string:\"ab | string-escape:\\\n   \\ | string:cd\"",
    ],
    'a string stops at a line break' => [
        "\"open\nx = 1",
        'string:"open | function-definition:x | operator:= | number:1',
    ],
    'a backslash that ends a string is an escape of its own' => [
        '"a\\',
        'string:"a | string-escape:\\',
    ],
    'character literals' => [
        "'a' '\\n' '\\'' '\\x41' '\\NUL' '\"' ' ' 'é'",
        "string:'a' | string:' | string-escape:\\n | string:' | string:' | string-escape:\\' | string:' | string:' | string-escape:\\x41 | string:' | string:' | string-escape:\\NUL | string:' | string:'\"' | string:' ' | string:'é'",
    ],
    'primes belong to names' => [
        "foldl' f x' = x'' + 1",
        "function-definition:foldl' | parameter:f | parameter:x' | operator:= | operator:+ | number:1",
    ],
    'a prime in front of a constructor is not a character' => [
        "'Just 'a 'x",
        'type:Just',
    ],
    'a quote with no closing quote is plain' => [
        "'a",
        '',
    ],
    'an empty character and one with a line break are not characters' => [
        "''\n'\n'",
        '',
    ],
    'numbers' => [
        '0 42 3.14 1e10 2.5e-3 0xFF 0o17 0b101 1_000_000',
        'number:0 | number:42 | number:3.14 | number:1e10 | number:2.5e-3 | number:0xFF | number:0o17 | number:0b101 | number:1_000_000',
    ],
    'a range is not a float' => [
        '[1..10]',
        'punctuation:[ | number:1 | operator:.. | number:10 | punctuation:]',
    ],
    'a digit inside a name is not a number' => [
        'x1 y2z',
        '',
    ],
    'operators and backtick infix' => [
        'a >>= f <$> g `div` h `M.mod` i',
        'operator:>>= | operator:<$> | operator:`div` | operator:`M.mod`',
    ],
    'a lone or unclosed backtick is an operator of one byte' => [
        'a ` b `c d',
        'operator:` | operator:`',
    ],
    'constructors and qualified names are types' => [
        'Just Nothing Data.Map.Strict.Map M.empty',
        'type:Just | type:Nothing | type:Data.Map.Strict.Map | type:M.',
    ],
    'a signature makes the name a function' => [
        'main :: IO ()',
        'function-definition:main | operator::: | type:IO | punctuation:( | punctuation:)',
    ],
    'a signature with a prime and one with no space before the colons' => [
        "go' ::Int\nf::Int",
        "function-definition:go' | operator::: | type:Int | function-definition:f | operator::: | type:Int",
    ],
    'a signature in an indented block' => [
        "  where\n    helper :: Int -> Int",
        'keyword:where | function-definition:helper | operator::: | type:Int | operator:-> | type:Int',
    ],
    'several names share a signature' => [
        'a, b, c :: Int',
        'function-definition:a | punctuation:, | function-definition:b | punctuation:, | function-definition:c | operator::: | type:Int',
    ],
    'a list of names with no signature is not one' => [
        "xs = a, b\na, b = c",
        'function-definition:xs | operator:= | punctuation:, | punctuation:, | operator:=',
    ],
    'an operator signature' => [
        '(<+>) :: A -> A',
        'punctuation:( | function-definition:<+> | punctuation:) | operator::: | type:A | operator:-> | type:A',
    ],
    'an operator in parentheses with no signature is plain' => [
        '(<+>) a b',
        'punctuation:( | operator:<+> | punctuation:)',
    ],
    'a type annotation inside parentheses or brackets is not a signature' => [
        '(x :: Int) [y :: Int]',
        'punctuation:( | operator::: | type:Int | punctuation:) | punctuation:[ | operator::: | type:Int | punctuation:]',
    ],
    'record fields are properties' => [
        'data P = P { name :: String, age :: Int }',
        'keyword:data | type:P | operator:= | type:P | punctuation:{ | property:name | operator::: | type:String | punctuation:, | property:age | operator::: | type:Int | punctuation:}',
    ],
    'a name followed by a double colon operator is not a signature' => [
        'x ::: y',
        'operator::::',
    ],
    'a binding at the left margin is a definition, and the names it uses are plain' => [
        'main = putStrLn greeting',
        'function-definition:main | operator:=',
    ],
]);

test('equations and lambdas bind parameters', function (string $code, string $expected) {
    expect(haskell_tokens($code))->toBe($expected);
})->with([
    'the arguments of an equation are parameters, the right-hand side is not' => [
        'add x y = x + y',
        'function-definition:add | parameter:x | parameter:y | operator:= | operator:+',
    ],
    'patterns bind the names inside them, constructors stay types' => [
        "go acc (x:xs) = go acc xs\nget (Just v) [] = v",
        'function-definition:go | parameter:acc | punctuation:( | parameter:x | operator:: | parameter:xs | punctuation:) | operator:= | function-definition:get | punctuation:( | type:Just | parameter:v | punctuation:) | punctuation:[ | punctuation:] | operator:=',
    ],
    'as, lazy and bang patterns, a wildcard and a tuple' => [
        'f all@(x:_) !y ~(a, b) = x',
        'function-definition:f | parameter:all | operator:@ | punctuation:( | parameter:x | operator:: | punctuation:) | operator:! | parameter:y | operator:~ | punctuation:( | parameter:a | punctuation:, | parameter:b | punctuation:) | operator:=',
    ],
    'a record pattern binds its field values' => [
        'name P{pname = n} = n',
        'function-definition:name | type:P | punctuation:{ | property:pname | operator:= | parameter:n | punctuation:} | operator:=',
    ],
    'literal patterns are not parameters' => [
        "f \"a=b\" 'x' 0 = 1",
        "function-definition:f | string:\"a=b\" | string:'x' | number:0 | operator:= | number:1",
    ],
    'a guard on the same line ends the arguments' => [
        'sign n | n < 0 = -1',
        'function-definition:sign | parameter:n | operator:| | operator:< | number:0 | operator:= | operator:- | number:1',
    ],
    'guards on the following lines' => [
        "abs' n\n  | n < 0 = negate n\n  | otherwise = n",
        "function-definition:abs' | parameter:n | operator:| | operator:< | number:0 | operator:= | operator:| | operator:=",
    ],
    'a local function in where and let is a definition, a local value is not' => [
        "f = g 1\n  where g n = n\n        total = 2\nh = let k a = a in k",
        'function-definition:f | operator:= | number:1 | keyword:where | function-definition:g | parameter:n | operator:= | operator:= | number:2 | function-definition:h | operator:= | keyword:let | function-definition:k | parameter:a | operator:= | keyword:in',
    ],
    'a statement in a do block is not an equation' => [
        "main = do\n  x <- getLine\n  print (f x)\n  let y = 1\n  pure y",
        'function-definition:main | operator:= | keyword:do | operator:<- | punctuation:( | punctuation:) | keyword:let | operator:= | number:1',
    ],
    'a comparison is not an equation' => [
        'x == y',
        'operator:==',
    ],
    'an infix definition is not read' => [
        'a `op` b = a',
        'operator:`op` | operator:=',
    ],
    'the arguments of a lambda are parameters up to the arrow' => [
        'map (\\x y -> x + y) xs',
        'punctuation:( | operator:\\ | parameter:x | parameter:y | operator:-> | operator:+ | punctuation:)',
    ],
    'a lambda may take patterns' => [
        'foldr (\\(a, _) acc -> a) 0',
        'punctuation:( | operator:\\ | punctuation:( | parameter:a | punctuation:, | punctuation:) | parameter:acc | operator:-> | punctuation:) | number:0',
    ],
    'a lambda case has no parameters' => [
        '\\case Just x -> x',
        'operator:\\ | keyword:case | type:Just | operator:->',
    ],
    'a double backslash is an operator, not a lambda' => [
        'xs \\\\ ys',
        'operator:\\\\',
    ],
]);

test('the sample is reproduced byte for byte and has no empty runs', function () {
    $code = (string) file_get_contents(__DIR__ . '/../../../examples/sample.hs');
    $runs = haskell_runs($code);

    expect(implode('', array_column($runs, 1)))->toBe($code);
    expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
});

test('the sample colours its constructs', function () {
    $tokens = haskell_tokens((string) file_get_contents(__DIR__ . '/../../../examples/sample.hs'));

    expect($tokens)
        ->toContain('annotation:{-# LANGUAGE NumericUnderscores #-}')
        ->toContain('doc-comment:-- | A small inventory report.')
        ->toContain('keyword:qualified | type:Data.Map.Strict | keyword:as')
        ->toContain('comment:{- A stock maps item names to counts.')
        ->toContain('property:itemName')
        ->toContain('function-definition:restock')
        ->toContain('function-definition:total | punctuation:, | function-definition:count')
        ->toContain('punctuation:( | function-definition:<+> | punctuation:)')
        ->toContain('operator:-->')
        ->toContain("string:'x'")
        ->toContain('string-escape:\\x41')
        ->toContain('operator:`elem`')
        ->toContain('number:1_000')
        ->not->toContain("keyword:foldl'");
});

test('every byte is emitted exactly once on hostile input and no run is empty', function () {
    $sample = (string) file_get_contents(__DIR__ . '/../../../examples/sample.hs');
    $openers = [
        '{-',
        '{-#',
        '-}',
        '#-}',
        '--',
        '-- |',
        '"',
        '"\\',
        '\\',
        "'",
        "'\\",
        "'\\x",
        '`',
        '(',
        ')',
        '{',
        '}',
        '[',
        ']',
        '::',
        ', ',
        '0x',
        '1e',
        "\xc3",
        "\xff",
        "'\xc3",
        "\n",
        ' ',
        'M.',
        'a, b ::',
        '(<+>) ::',
        'import ',
    ];
    $inputs = [$sample, substr($sample, 0, 777), '', "\n", "\xff\xfe", "\x00", '日本語 = "日本" -- 日本', "'日'", "x = '\xe6\x97'", "\"a\\\n \\"];
    foreach ($openers as $opener) {
        $inputs[] = $opener;
        $inputs[] = $opener . "\n";
        $inputs[] = str_repeat($opener, 50);
        $inputs[] = str_repeat($opener . "\n", 50);
        $inputs[] = 'x ' . $opener . ' y';
    }

    foreach ($inputs as $input) {
        $runs = haskell_runs($input);

        expect(implode('', array_column($runs, 1)))->toBe($input);
        expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
    }
});

test('adversarial input scales linearly', function (string $unit) {
    $lexer = new HaskellLexer();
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
    'block comment openers' => ['{-'],
    'block comment closers' => ['-}'],
    'nested openers and closers' => ['{--}{-'],
    'pragma openers' => ['{-# '],
    'pragma openers, a line each' => ["{-# x\n"],
    'string openers' => ['"'],
    'string openers, a line each' => ["\"\n"],
    'unclosed escapes' => ['"\\ '],
    'string gaps that never close' => ["\"\\ \n"],
    'character openers' => ["'"],
    'character escapes without a closing quote' => ["'\\x"],
    'backticks' => ['`'],
    'backticked names without a closing one' => ['`a'],
    'open parentheses' => ['('],
    'close parentheses' => [')'],
    'open braces' => ['{'],
    'operator signatures that never match' => ["(<+>)\n"],
    'operator signatures with no line break' => ['(<+>) '],
    'name lists with no line break' => ['a, b, c '],
    'string gaps with no line break' => ['"\\ \\ '],
    'name lists that never reach the colons' => ["a, b, c\n"],
    'one long name list' => ['a, '],
    'equation heads that never reach an equals sign' => ['f a (b '],
    'equation heads, a line each' => ["f x (y\n"],
    'let bindings that never reach an equals sign' => ['let a '],
    'lambda openers' => ['\\x '],
    'lambdas in parentheses that never reach the arrow' => ['(\\x '],
    'qualified names' => ['A.'],
    'dashes' => ['-'],
    'symbols' => ['<'],
    'digits' => ['1'],
    'backslashes' => ['\\'],
]);
