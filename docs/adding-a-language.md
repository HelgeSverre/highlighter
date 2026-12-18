# Adding a New Language

This guide explains how to add syntax highlighting support for a new language to the highlighter library. There are two primary approaches, depending on the complexity of the language.

## Overview

The highlighter supports two strategies for implementing language grammars:

1. **Keyword-based (GrammarConfig)** — For languages whose tokens can be described declaratively with word lists, comment delimiters, and string rules. This is the simpler and more common approach.

2. **Hand-written lexer** — For languages whose token structure cannot be expressed with a keyword table (e.g., PHP with its complex `<?php` tags, F# with its type variables, HTML/XML with tag structure, JSON with its context-dependent keys).

A language that is a dialect of one already here is often a flavour of that lexer rather than a new one: Vue, Svelte and Astro are `MarkupLexer` with a `MarkupFlavor`, MDX is `MarkdownLexer` with `mdx: true`, JSON5 is `JsonLexer` with `relaxed: true`, TSV is `CsvLexer` with a tab delimiter, and TOML, INI and dotenv share `KeyValueLexer` through `KeyValueFlavor`.

Whichever you choose, a grammar must keep the contract the test suite checks: the runs it emits concatenate to the input byte for byte for any input, it emits no empty runs, raises no warnings and never throws on content, it classifies bytes the same in every locale (by its own byte lists, never `ctype_*`), and its time grows linearly (an unclosed opener repeated thousands of times must not make it rescan to the end of the input from every position).

## Approach 1: Keyword-Based Grammar (Recommended for Most Languages)

Most programming languages can be highlighted using the `KeywordGrammar` with a `GrammarConfig`. This approach requires only declaring the language's keywords, types, constants, and other token rules — no imperative code.

### Step 1: Add a Config Method

Edit `src/Language/Configs.php` and add a new static method that returns a `GrammarConfig`:

```php
public static function yourlanguage(): GrammarConfig
{
    return new GrammarConfig(
        keywords: self::words('
            if else for while switch case break continue
            function return class new this
        '),
        types: self::words('
            int float string bool array object void
        '),
        constants: self::words('true false null'),
        // Optional: customize as needed
        stringDelimiters: ['"', "'"],
        lineComments: ['//'],
        blockComments: [['/*', '*/']],
        capitalizedTypes: true,
    );
}
```

The `words()` helper splits a string into an array of words.

### Step 2: Register the Language

Edit `src/Language/LanguageRegistry.php`:

1. `KeywordGrammar` and `Configs` are already imported there.

2. Register your language in the constructor. The built-ins register a factory, so the grammar is built only when a request uses it:
   ```php
   $this->register(
       'yourlanguage',
       static fn () => new KeywordGrammar(Configs::yourlanguage()),
       ['ylang'],                          // aliases
       ['yl', 'ylang']                     // file extensions
   );
   ```

### Step 3: Test It

Languages added since the first batch each have their own test file under `tests/Grammar/Languages/` (for example `ZigTest.php`, `ScalaTest.php`). Such a file pins whole token streams as one `kind:text | kind:text` string with plain runs left out, and ends with the lossless, hostile-input and scaling tests (see Testing Tips). The existing files tokenize with a grammar instance through a small local helper; once the language is registered, `tokens()` from `tests/Pest.php` does the same through the registry:

```php
<?php

declare(strict_types=1);

test('yourlanguage tokenizes', function (string $code, string $expected) {
    expect(tokens('yourlanguage', $code))->toBe($expected);
})->with([
    'a function' => [
        'function example() { return 42; }',
        'keyword:function | function:example | punctuation:( | punctuation:) | punctuation:{ | keyword:return | number:42 | punctuation:; | punctuation:}',
    ],
]);
```

Run it with `vendor/bin/pest tests/Grammar/Languages/YourLanguageTest.php` on PHP 8.5, or `just test tests/Grammar/Languages/YourLanguageTest.php` with `PHP` naming the binary (`PHP=php85`).

### Example: CSS

CSS is a good example of a language that uses `KeywordGrammar`:

```php
// In Configs.php (css() and scss() share this config through stylesheet())
public static function css(): GrammarConfig
{
    return new GrammarConfig(
        keywords: self::words('@media @import @keyframes ...'),
        types: self::words('from to and or not only'),
        properties: self::words('color margin padding border ...'),
        constants: self::words('none block inline red blue ...'),
        lineComments: [],
        blockComments: [['/*', '*/']],
        docComment: null,
        stringDelimiters: ['"', "'"],
        operatorChars: '>+~*=/%',
        punctuationChars: '(){}:;,.#&',
        extraIdentifierChars: '-@!',
        numberSuffixes: 'abc…xyzABC…XYZ%',   // units belong to the number: 8px, 50%
        hexColors: true,                     // #1e90ff is one number
        rawArguments: ['url'],               // url(img/*.png) is one string
        functionCalls: true,
        selectors: true,                     // selectors, --custom properties
    );
}
```

## Approach 2: Hand-Written Lexer (For Complex Languages)

Some languages require a custom lexer because their token structure cannot be expressed with a keyword table:

- **JSON**: Object keys and string values are syntactically identical (both are double-quoted strings), but must be highlighted differently
- **HTML/XML**: Tag names, attribute names, and attribute values have different semantics
- **PHP**: Uses PHP's own `token_get_all()` lexer for accuracy
- **F#**: Has complex token rules like `'a'` (character) vs `'a` (type variable)

### Step 1: Create a Lexer Class

Create a new file in `src/Grammar/` (e.g., `YourLanguageLexer.php`):

```php
<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

final class YourLanguageLexer implements Grammar
{
    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;

        while ($pos < $len) {
            // Your tokenization logic here
            // Use $out->write(TokenKind::SomeKind, $text) to emit tokens

            // Example: a whole run of whitespace in one call (strspn, not strcspn)
            $ws = strspn($code, " \t\r\n", $pos);
            if ($ws > 0) {
                $out->write(TokenKind::Plain, substr($code, $pos, $ws));
                $pos += $ws;
                continue;
            }

            // Example: identifiers. Compare bytes yourself — the ctype_* functions
            // follow the process locale and can accept bytes your strspn mask does not.
            $identLen = strspn($code, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ_', $pos);
            if ($identLen > 0) {
                $word = substr($code, $pos, $identLen);
                $out->write($this->classify($word), $word);
                $pos += $identLen;
                continue;
            }

            // ... handle other token types

            // Always end with a fallback that consumes at least one byte, so the loop
            // advances on any input and every byte is emitted exactly once.
            $out->write(TokenKind::Plain, $code[$pos]);
            $pos++;
        }
    }

    private function classify(string $word): TokenKind
    {
        // Return the appropriate TokenKind based on the word
        return match ($word) {
            'if', 'else', 'for', 'while' => TokenKind::Keyword,
            'int', 'string', 'bool' => TokenKind::Type,
            'true', 'false', 'null' => TokenKind::Constant,
            default => TokenKind::Plain,
        };
    }
}
```

### Step 2: Register the Language

Edit `src/Language/LanguageRegistry.php`:

1. Add the import:

   ```php
   use HelgeSverre\Highlighter\Grammar\YourLanguageLexer;
   ```

2. Register your language:
   ```php
   $this->register(
       'yourlanguage',
       static fn () => new YourLanguageLexer(),
       ['ylang'],                          // aliases
       ['yl', 'ylang']                     // file extensions
   );
   ```

A lexer that embeds another language (a shell command, a script body, an HTTP body) takes `?LanguageRegistry $languages = null` in its constructor and looks the language up with `$this->languages?->tryGet('bash')`, so it still works, without the embedded colours, when built on its own. Register it with a non-static closure that passes the registry: `fn () => new YourLanguageLexer($this)`. `DockerfileLexer` and `MakefileLexer` show how to splice an embedded grammar's runs back in through `RegionSplicer`.

### Key Considerations for Hand-Written Lexers

1. **Single Pass**: Your lexer must scan the code in a single pass, streaming tokens to the renderer. Do not build an intermediate token array.

2. **Use C-level functions**: Prefer `strcspn`, `strspn`, `substr_compare`, `strpos` for performance. These are used throughout the codebase for efficiency.

3. **Context Tracking**: For languages like JSON where the same syntax has different semantics in different contexts, track state:
   - Use a stack to track nesting (objects, arrays, etc.)
   - Use flags to track expected token types

4. **Error Handling**: Be lenient — partial or invalid code should still highlight. Don't throw on syntax errors.

5. **Comments**: Write each whole comment with `CommentScan::write($out, $text, $kind, $dialect)` instead of `$out->write()`, so its markers and doc tags are marked the way every other grammar marks them; see [Comments](#comments-markers-and-doc-tags).

### Example: JSON Lexer

The JSON lexer tracks whether we're expecting a property key (after `{` or `,` in an object) or a value:

```php
final class JsonLexer implements Grammar
{
    public function tokenize(string $code, Renderer $out): void
    {
        $len = strlen($code);
        $pos = 0;
        $expectKey = false;  // Are we expecting a property key?
        $stack = [];         // Track nesting: true = object, false = array

        while ($pos < $len) {
            $char = $code[$pos];

            if ($char === '"') {
                // Strings: keys vs values based on context
                $kind = $expectKey ? TokenKind::Property : TokenKind::String;
                $pos = $this->consumeString($code, $pos, $len, $out, $kind);
                if ($expectKey) $expectKey = false;
                continue;
            }

            // ... handle other tokens, updating $expectKey and $stack
        }
    }
}
```

## GrammarConfig Reference

The `GrammarConfig` constructor accepts these parameters:

| Parameter                | Type                         | Description                                                                                                                                                                                                                                                                                                                                                 | Default             |
| ------------------------ | ---------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------- |
| `keywords`               | `list<string>`               | Reserved keywords                                                                                                                                                                                                                                                                                                                                           | `[]`                |
| `types`                  | `list<string>`               | Type names                                                                                                                                                                                                                                                                                                                                                  | `[]`                |
| `constants`              | `list<string>`               | Literal constants                                                                                                                                                                                                                                                                                                                                           | `[]`                |
| `builtins`               | `list<string>`               | Built-in functions                                                                                                                                                                                                                                                                                                                                          | `[]`                |
| `properties`             | `list<string>`               | Property/attribute names                                                                                                                                                                                                                                                                                                                                    | `[]`                |
| `lineComments`           | `list<string>`               | Line comment starters                                                                                                                                                                                                                                                                                                                                       | `['//']`            |
| `blockComments`          | `list<array{string,string}>` | Block comment pairs                                                                                                                                                                                                                                                                                                                                         | `[['/*', '*/']]`    |
| `docComment`             | `array{string,string}\|null` | Doc comment pair                                                                                                                                                                                                                                                                                                                                            | `['/**', '*/']`     |
| `stringDelimiters`       | `list<string>`               | String quote chars                                                                                                                                                                                                                                                                                                                                          | `['"', "'"]`        |
| `multilineStrings`       | `list<string>`               | Delimiters of strings spanning lines                                                                                                                                                                                                                                                                                                                        | `[]`                |
| `rawStrings`             | `list<string>`               | Delimiters of multi-line strings without escapes                                                                                                                                                                                                                                                                                                            | `[]`                |
| `escape`                 | `string`                     | Escape byte, `''` for none                                                                                                                                                                                                                                                                                                                                  | `'\\'`              |
| `operatorChars`          | `string`                     | Operator characters                                                                                                                                                                                                                                                                                                                                         | `+-*/%=<>!&\|^~?:@` |
| `punctuationChars`       | `string`                     | Punctuation characters                                                                                                                                                                                                                                                                                                                                      | `(){}[];,.`         |
| `extraIdentifierChars`   | `string`                     | Extra valid identifier chars                                                                                                                                                                                                                                                                                                                                | `''`                |
| `numberSuffixes`         | `string`                     | Bytes that may trail a number                                                                                                                                                                                                                                                                                                                               | `fFdDlLn`           |
| `caseSensitive`          | `bool`                       | Are keywords case-sensitive?                                                                                                                                                                                                                                                                                                                                | `true`              |
| `numbers`                | `bool`                       | Recognize numbers?                                                                                                                                                                                                                                                                                                                                          | `true`              |
| `functionCalls`          | `bool`                       | Detect function calls?                                                                                                                                                                                                                                                                                                                                      | `true`              |
| `capitalizedTypes`       | `bool`                       | Capitalized identifiers are types?                                                                                                                                                                                                                                                                                                                          | `false`             |
| `regexLiterals`          | `bool`                       | Recognize `/…/flags` in value position?                                                                                                                                                                                                                                                                                                                     | `false`             |
| `hexColors`              | `bool`                       | `#` + 3/4/6/8 hex digits is a number?                                                                                                                                                                                                                                                                                                                       | `false`             |
| `rawArguments`           | `list<string>`               | Functions whose unquoted argument is one string (`url`)                                                                                                                                                                                                                                                                                                     | `[]`                |
| `jsx`                    | `bool`                       | Recognize JSX elements in value position?                                                                                                                                                                                                                                                                                                                   | `false`             |
| `lifetimes`              | `bool`                       | `'a` is a label unless it closes as a character `'a'` (Rust)?                                                                                                                                                                                                                                                                                               | `false`             |
| `rawStringPrefix`        | `string`                     | Letter before a raw string: `r"…"`, `r#"…"#`                                                                                                                                                                                                                                                                                                                | `''`                |
| `macroBang`              | `bool`                       | A name followed by `!` and a bracket is a call (`vec![…]`)?                                                                                                                                                                                                                                                                                                 | `false`             |
| `softKeywords`           | `list<string>`               | Keywords only when first on a line that ends with `:` (Python `match`, `case`)                                                                                                                                                                                                                                                                              | `[]`                |
| `upperCaseConstants`     | `bool`                       | With `capitalizedTypes`: a name of two or more bytes with no lowercase letter is a constant (`TAX_RATE`)?                                                                                                                                                                                                                                                   | `false`             |
| `memberProperties`       | `bool`                       | A name after a single dot that is not called is a property (`point.x`)?                                                                                                                                                                                                                                                                                     | `true`              |
| `memberKeywords`         | `list<string>`               | Keywords that stay keywords after a dot (Rust `.await`)                                                                                                                                                                                                                                                                                                     | `[]`                |
| `decorators`             | `bool`                       | `@name` and `@a.b` are annotations where no value precedes them on the line?                                                                                                                                                                                                                                                                                | `false`             |
| `keywordArguments`       | `bool`                       | A name directly before a single `=`, after `(` or `,`, is an argument name (`key=len`)?                                                                                                                                                                                                                                                                     | `false`             |
| `typeDeclarators`        | `list<string>`               | Keywords after which the next name is a type (Go `type`, SQL `from`, `join`); not directly inside a call's parentheses (`extract(year from d)`)                                                                                                                                                                                                             | `[]`                |
| `hoistedTypes`           | `bool`                       | A declared type is a type wherever it appears, also above its declaration and in a `( … )` group (Go)?                                                                                                                                                                                                                                                      | `false`             |
| `qualifierTypes`         | `bool`                       | A name directly before a dot is a type (SQL `o.total`)?                                                                                                                                                                                                                                                                                                     | `false`             |
| `functionDeclarators`    | `list<string>`               | Keywords after which the next name is a function definition, even without a parenthesis (`fn parse<T>(…)`); through a receiver to the member (`fun String.trim`, `def self.build`, `function M.load`)                                                                                                                                                       | `[]`                |
| `colonNames`             | `bool`                       | A name directly before a single colon is a property where a field, parameter or key can stand (`readonly x: number`, `{ x: 0 }`, `Point{X: 1}`)? Not between `case` and its colon, nor a label before a loop                                                                                                                                                | `false`             |
| `interpolation`          | `array{string,string}\|null` | Delimiters of code inside a string (`['${', '}']`, `['\\(', ')']`); applies to `multilineStrings` and `interpolatedStrings`, to `f`-prefixed strings when `stringPrefixes` is set, and to strings behind a name with `interpolatorPrefixes`                                                                                                                 | `null`              |
| `stringPrefixes`         | `string`                     | Letters that may stand directly before a quote and belong to the string (Python `rRbBuUfF`): `r` turns escapes off, `f` turns interpolation on; `$` and `@` may be listed too (C# `$"…"` interpolates, `@"…"` has no escapes)                                                                                                                               | `''`                |
| `attributeOpeners`       | `list<string>`               | Openers of a bracketed attribute that is one annotation up to its matching `]` (Rust `#![`, `#[`)                                                                                                                                                                                                                                                           | `[]`                |
| `bareNamesAreProperties` | `bool`                       | A name nothing else classifies is a property (SQL columns)?                                                                                                                                                                                                                                                                                                 | `false`             |
| `sigils`                 | `array<string,string>`       | A byte that joins the name after it into one token of the given kind: `['$' => 'variable', ':' => 'constant']` (Ruby), `['#' => 'keyword']` (C `#include`)                                                                                                                                                                                                  | `[]`                |
| `interpolatedStrings`    | `list<string>`               | The `stringDelimiters` whose strings interpolate (Kotlin, Dart, HCL `"`)                                                                                                                                                                                                                                                                                    | `[]`                |
| `longStrings`            | `list<array{string,string}>` | `[open, close]` pairs of multi-line strings without escapes (Lua `[[ … ]]`)                                                                                                                                                                                                                                                                                 | `[]`                |
| `capitalizedCalls`       | `bool`                       | A capitalized name that is called is a function unless it follows `new`, and a capitalized member is a property (C#)?                                                                                                                                                                                                                                       | `false`             |
| `equalsNames`            | `bool`                       | A name before a single `=` is a property when it opens its line or follows `{` or `,` (HCL attributes)?                                                                                                                                                                                                                                                     | `false`             |
| `pathQualifiers`         | `bool`                       | A name directly before `::` is a type (C++ `std::`, Rust `fs::`)?                                                                                                                                                                                                                                                                                           | `false`             |
| `interpolatedNames`      | `bool`                       | Inside an interpolating string, is `$name` a variable (Kotlin, Dart)?                                                                                                                                                                                                                                                                                       | `false`             |
| `heredocs`               | `bool`                       | Do `<<ID`, `<<-ID` and `<<~ID` open a string that ends at a line reading `ID` (Ruby, HCL)?                                                                                                                                                                                                                                                                  | `false`             |
| `percentLiterals`        | `bool`                       | Are `%w[…]`, `%i(…)`, `%q{…}`, `%r{…}` and `%(…)` strings (Ruby)?                                                                                                                                                                                                                                                                                           | `false`             |
| `typedefs`               | `bool`                       | Are names declared by `typedef …;` and `using name = …;` types wherever they appear (C, C++)?                                                                                                                                                                                                                                                               | `false`             |
| `typeSuffixes`           | `list<string>`               | Suffixes that make a name a type, e.g. `['_t']`                                                                                                                                                                                                                                                                                                             | `[]`                |
| `nestedComments`         | `bool`                       | Do block comments nest (Rust, Swift, Kotlin, Dart)?                                                                                                                                                                                                                                                                                                         | `false`             |
| `selectors`              | `bool`                       | CSS: selectors before a rule's `{`, `--custom` properties, unlisted property names?                                                                                                                                                                                                                                                                         | `false`             |
| `lineDocComments`        | `list<string>`               | The `lineComments` openers whose comments are doc comments; an opener ending in `/` followed by another `/` stays a plain comment (`////`) (Rust, Zig `['///', '//!']`)                                                                                                                                                                                     | `[]`                |
| `colonLabels`            | `bool`                       | With `colonNames`: `name:` before `{`, `while`, `for`, `switch` or `inline`, and the name after `break :` or `continue :`, are annotations (Zig `blk: { break :blk 1; }`)?                                                                                                                                                                                  | `false`             |
| `quotedIdentifiers`      | `string`                     | One byte that, directly before a `"…"` closed on the same line, makes the two one variable token (Zig `@"weird name"`); `''` for none                                                                                                                                                                                                                       | `''`                |
| `interpolatorPrefixes`   | `bool`                       | A name glued to `"` or `"""` makes the string interpolate (Scala `s"$x"`, `sql"""…"""`), with escapes off after `raw`; `$$` and `$"` are escapes; a string with no name before it never interpolates. Needs `interpolation`                                                                                                                                 | `false`             |
| `backtickNames`          | `bool`                       | A backticked name is one token up to its closing backtick on the line, spaces included, and never a keyword (Scala `` `type` ``)? Needs the backtick in `extraIdentifierChars`                                                                                                                                                                              | `false`             |
| `blockCalls`             | `bool`                       | With `functionCalls`: a member name directly before `{` is a call (Scala `xs.map { x => x }`)?                                                                                                                                                                                                                                                              | `false`             |
| `parameterNames`         | `string`                     | How a definition's list names its parameters: `last` (the name that ends a slot's pattern: `a`, `a = 1`, `a: T`, `T a`), `colon` (the name before the slot's colon: `x: i32`, `to point: Point`), `first` (Go `a, b int`), `''` for none                                                                                                                    | `''`                |
| `arrowParameters`        | `string`                     | The arrow of an arrow function, `=>` or `->`: `x => …`, `(a, b) => …` and `(a: T): R => …` name parameters                                                                                                                                                                                                                                                  | `''`                |
| `lambdaKeywords`         | `list<string>`               | Keywords followed by parameters without brackets, up to a colon (Python `lambda a, b=1: …`)                                                                                                                                                                                                                                                                 | `[]`                |
| `pipeParameters`         | `bool`                       | `\|a, b\|` names a block's or closure's parameters where a value can start (Ruby `do \|x\|`, Rust `\|acc, x\| acc + x`)?                                                                                                                                                                                                                                    | `false`             |
| `docTags`                | `string`                     | The tag convention of the doc comments, a `DocDialect` value: `phpdoc`, `jsdoc`, `javadoc`, `doxygen`, `yard`, `xmldoc`, `swift`, `luadoc`, `powershell`, or `''` for none. See [Comments](#comments-markers-and-doc-tags)                                                                                                                                                          | `''`                |
| `templateTags`           | `array<string, string>`      | Tag => language id: a template string directly after the tag is code in that language (JS `` sql`…` ``, Scala `sql"…"` with `interpolatorPrefixes`). A tag is a name, which may stand as a member (`Prisma.sql`); `name.` matches any member of the name (`styled.div`), `name(` any call of it (`styled(Button)`). See [Code in strings](#code-in-strings) | `[]`                |
| `templateComments`       | `bool`                       | A block comment holding only a language id or alias, directly before a template string, makes it code in that language (`` /* html */ `…` ``)?                                                                                                                                                                                                              | `false`             |
| `languageComments`       | `bool`                       | A comment reading `language=ID` (IntelliJ's `// language=SQL`) makes the first string that opens after it, on its line or the next, code in that language?                                                                                                                                                                                                  | `false`             |
| `regexCalls`             | `list<string>`               | Calls whose first argument, a string that is the first thing after the `(`, is a regular expression: `re.compile` (Python), `regexp.MustCompile` (Go), `Regex::new` (Rust)                                                                                                                                                                                  | `[]`                |
| `closureParameters`      | `string`                     | What ends a closure's parameters at the head of its braces, on the line they start: `in` (Swift `{ a, b in …}`) or `->` (Kotlin `{ x: Int, y -> …}`), `''` for none; never the braces of a `when` | `''` |
| `braceDefinitions`       | `bool`                       | With `parameterNames`: a called name whose parameter list is followed by `{` is a definition without a keyword (C-family `int add(int a) {`, class methods `greet(name) {`); not for languages whose calls take a trailing block | `false` |
| `delimitedRawStrings`    | `bool`                       | `R"tag(…)tag"` is one string without escapes that may span lines, behind an encoding prefix too (`u8R`, `LR`); the tag is at most 16 bytes (C++) | `false` |
| `dollarQuotes`           | `bool`                       | `$$…$$` and `$tag$…$tag$` are strings without escapes that span lines, and `$1` is a variable (PostgreSQL) | `false` |

## TokenKind Reference

These are the semantic token types the highlighter recognizes:

| TokenKind            | Description                           | CSS Class                |
| -------------------- | ------------------------------------- | ------------------------ |
| `Plain`              | Regular text/whitespace               | none (emitted bare)      |
| `Keyword`            | Reserved keywords                     | `hl-keyword`             |
| `Type`               | Type names                            | `hl-type`                |
| `Function`           | Function and method calls             | `hl-function`            |
| `FunctionDefinition` | A function's name where it is defined | `hl-function-definition` |
| `Parameter`          | Names a parameter list introduces     | `hl-parameter`           |
| `Variable`           | Variables                             | `hl-variable`            |
| `String`             | String literals                       | `hl-string`              |
| `StringEscape`       | Escape sequences in strings           | `hl-string-escape`       |
| `Number`             | Numeric literals                      | `hl-number`              |
| `Comment`            | Comments                              | `hl-comment`             |
| `DocComment`         | Documentation comments                | `hl-doc-comment`         |
| `DocTag`             | A tag in a doc comment                | `hl-doc-tag`             |
| `CommentMarker`      | A task marker in a comment            | `hl-comment-marker`      |
| `Operator`           | Operators                             | `hl-operator`            |
| `Punctuation`        | Punctuation                           | `hl-punctuation`         |
| `Tag`                | HTML/XML tags                         | `hl-tag`                 |
| `AttributeName`      | Attribute names                       | `hl-attr-name`           |
| `AttributeValue`     | Attribute values                      | `hl-attr-value`          |
| `Property`           | Object properties/keys                | `hl-property`            |
| `Constant`           | Constants                             | `hl-constant`            |
| `Annotation`         | Annotations                           | `hl-annotation`          |
| `Inserted`           | Added lines in a diff                 | `hl-inserted`            |
| `Deleted`            | Removed lines in a diff               | `hl-deleted`             |
| `DiffHeader`         | Diff file header text                 | `hl-diff-header`         |
| `DiffPath`           | Path in a diff file header            | `hl-diff-path`           |
| `DiffRange`          | Hunk range in a diff                  | `hl-diff-range`          |

## Definitions and parameters

A grammar tells where a function is defined (`FunctionDefinition`) from where it is called (`Function`), and marks the names a definition's parameter list introduces (`Parameter`), not their types, defaults or annotations. The names in the list of a function type are parameter names too, and are marked wherever that list is read: TypeScript `cb: (err: Error) => void`, Go `f func(a, b int)`, Rust `f: fn(x: i32)`, Zig `*const fn (a: i32) void`. A lone `_` binds nothing and is never a parameter. In `KeywordGrammar` a language opts in with `functionDeclarators` for its definition keywords and `parameterNames` for the shape of its lists; `arrowParameters`, `lambdaKeywords` and `pipeParameters` add the lists that have no keyword. A list is read ahead once, when its bracket opens, up to 2 KB; the reads that start before any offset together read at most a few times as many bytes as lie before it, so hostile input stays linear, and a stretch of lists that never close delays the lists after it by a few hundred bytes rather than turning them off for the rest of the input. `PhpLexer` reads its lists the same way, counted in tokens, up to 512 tokens each.

| Language                        | Definitions                                                              | Parameters                                                                                                                                                      |
| ------------------------------- | ------------------------------------------------------------------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| PHP                             | `function name(`, methods, any word after `function` (`function list()`) | `$a` in `function`, method, closure and `fn` lists, promoted constructor parameters; not `use ($b)` captures                                                    |
| JavaScript, TypeScript, JSX/TSX | `function name`, `function* name`, class and object methods (`greet(name) {`, `get x() {`) | definitions, anonymous functions, arrow functions (`x =>`, `(a, b) =>`, `async (a) =>`, `(a: T): R =>`, `<T,>(x: T) =>`), with defaults, rest and destructuring |
| Python                          | `def name`                                                               | `def` lists (typed, defaulted, `*args`, `**kwargs`) and `lambda a, b=1:`                                                                                        |
| Go                              | `func name`, `func (r R) Name`, `func Name[T any]`                       | names before their types, receivers, function literals and function types; a list of bare types (`func(io.Reader, int)`) names none                             |
| Rust                            | `fn name`                                                                | `name: Type` slots, tuple and struct patterns, closures `\|a, b\|`                                                                                              |
| Kotlin                          | `fun name`, `fun Type.name`, `fun <T> List<T>.name`                      | `name: Type` slots, `vararg`, lambdas (`{ x: Int, y -> …}`, `{ x -> …}`) |
| Swift                           | `func name`                                                              | the name before the colon, not the argument label (`to point: Point`), closures (`{ a, b in …}`, `{ (a: Int) -> Int in …}`, after a capture list) |
| Scala                           | `def name`                                                               | `name: Type` slots, each of a curried definition's lists, `using`; lambdas `(a, b) =>` and `x =>`                                                               |
| Zig                             | `fn name`                                                                | `name: Type` slots, `comptime T: type`                                                                                                                          |
| Lua                             | `function name`, `function M.name`, `function obj:name`                  | definitions and anonymous functions                                                                                                                             |
| Ruby                            | `def name`, `def self.name`, `def valid?(`, `def name=(`                 | definitions (`*rest`, `key:`, `**opts`, `&block`), `def name a, b` without parentheses, and blocks `{ \|a, b\| }`, `do \|x\|`                                                                         |
| C, C++, Java, C#, Dart          | a name whose parameter list is followed by `{` (`int add(int a, int b) {`, past a return type or qualifiers) | the names that list introduces (`int a`) |
| Protocol Buffers                | `rpc Name`                                                               | none: a request is a type                                                                                                                                       |
| Elixir                          | `def`, `defp`, `defmacro`, `defguard` names                              | names bound in their `( … )` patterns and in a `fn` head before `->`; not defaults after `\\`, `::` types, `^pins` or `when` guards                             |
| Haskell                         | signature names, and the name that starts an equation (`f x = …`)        | an equation's argument names, lambda `\x ->` names                                                                                                              |
| R                               | a name assigned `function(…)` or `\(…)`                                  | its formals, `...` too; not their defaults                                                                                                                      |
| PowerShell                      | `function`, `filter`, `workflow` names                                   | the `$` variables in `param(…)` or the function's own `(…)`; not types, attributes or defaults                                                                  |
| Nix                             | none                                                                     | lambda arguments `x:`, `{ a, b ? 1, ... }:` names, `@args`                                                                                                      |
| Sema                            | the names `defn`, `define (name …)`, `deftool` and the like introduce    | a definition's, `lambda`'s or `fn`'s parameter list; `let` bindings stay variables                                                                              |
| Bash                            | `name()` and `function name`                                             | none: shell functions take no named parameters                                                                                                                  |

Known limits, as inputs that read wrong:

- A parameter is marked where the list introduces it; its uses in the body are not: `return a + b` keeps `a` and `b` as they were.
- C, C++, C#, Java and Dart define functions without a keyword, so only a list followed by `{` counts: a prototype (`int add(int a);`) and a constructor call (C++ `std::string s(10, 'x');`) mark nothing, and neither does a definition with a comment between its list and its `{` (`int add(int a) /* sum */ {`) or whose `{` comes more than 128 bytes after its list. F#, GraphQL, HCL, CSS and SCSS mark no definitions or parameters; SQL marks the name after `create function` unless it is a keyword (`add`).
- A Kotlin or Swift closure head must sit on one line, the line of its `{` or the first one after it with code, and no comment may stand before it: in `{ a,⏎ b in …}` and `{ // sum⏎ a, b in …}` nothing is a parameter. Swift's `init(…)` and Kotlin's primary constructor (`class A(val x: Int)`, where `x` is a property) are not read.
- Python's `self` and `cls` stay constants, and Rust's `self` a keyword.
- An arrow function's list must start with a name, a pattern, a spread or its end, and close within 2 KB: `(/* id */ a) => a` is not read. A parenthesised branch of a conditional before an arrow on the same line reads as one: in `ok ? (a) : b => c`, `a` is a parameter.
- A string or comment that holds a lone bracket confuses a list read with another grammar's quotes (a JavaScript regex `/[)]/` as a default value).
- A `;` ends a list read unless it stands in braces or brackets inside the list (`{ x: number; }`, `[u8; 32]`); an arrow function whose type holds one is read only when a `{` or `[` opens within 256 bytes of its `(` and its arrow follows within 2 KB.
- A generic arrow function's type parameters are looked for on its line, within 256 bytes before the `(`.
- Kotlin and Swift function types (`(x: Int) -> Unit`, `(_ x: Int) -> Void`) are not read, so their names stay plain.
- PHP: a list that reaches a `;` or a closing tag before its `)` was cut off and marks no parameters; one that reaches the body's `{` marks those before it.
- In Go, a function type's list of bare type names separated by commas is read as types only when no slot names its type: `func(T, U)` names none, `func(a, b int)` names `a` and `b`.

## Comments: markers and doc tags

Every grammar writes its comments through `CommentScan::write($out, $text, $kind, $dialect)` rather than as one run, once it has found where a comment ends. `$kind` is `TokenKind::Comment` or `TokenKind::DocComment`, and `$dialect` the language's `DocDialect`, or null. The scanner marks:

- task markers in any comment: `TODO`, `FIXME`, `HACK`, `XXX`, `NOTE` and `BUG`, as a whole word in capitals, with a `(name)` and a colon when they follow it (`FIXME(alice):`), as `comment-marker`;
- in a doc comment, the tags of the dialect as `doc-tag`, and where the dialect is regular enough the type after a tag as `type` and the name as `parameter` (or `variable` after PHPDoc `@var`, `property` after `@property`).

A comment without a byte that could begin a marker or tag costs one `strcspn` and is written as one run; one with such bytes but nothing to mark is still one run. A hand-written lexer calls it wherever it would write a comment, and a lexer that embeds another language gets the embedded comments marked for free, since they go through that language's grammar: PHP in Blade, JavaScript in HTML and Vue, code in Markdown fences, PHP in a diff in line mode. In `KeywordGrammar` a language sets `docTags`; its doc comments are the `docComment` pair and the `lineDocComments`.

| Dialect   | Languages                                    | Marks                                                                                                                                                                        |
| --------- | -------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `phpdoc`  | PHP                                          | `@param int\|null $id`, `@var`, `@property`, `@return static`, `@throws \RuntimeException`, `@template T`, `{@see Foo::bar()}`; `@psalm-` and `@phpstan-` tags read the same |
| `jsdoc`   | JavaScript, TypeScript, JSX/TSX              | `@param {string} name`, `[name]`, `options.timeout`, `@returns {Promise<void>}`, `@typedef {Object} Point`, `@template T`, `{@link Foo}`; TSDoc's untyped `@param name` too  |
| `javadoc` | Java, Kotlin, Scala, R (roxygen2 `#'` lines) | `@param name`, `@param <T>`, `@tparam A`, `@property name`, `@throws IOException`, `@see Files`, `{@link java.util.List#get}`                                                |
| `doxygen` | C, C++ (`/** */`, `///`, `//!`)              | `\brief`, `@param`, `\param[in] a`, `\tparam T`, `\throws std::bad_alloc`                                                                                                    |
| `yard`    | Ruby, in every comment                       | the YARD tags (`@param name [String]`, `@param [Integer] count`, `@return [Array<String>, nil]`, `@raise`, `@!attribute`); other `@words` stay text                          |
| `xmldoc`  | C#, F# (`///`)                               | `<summary>`, `<param name="a">` with `a` a parameter, `<typeparam name="T">`, `<see cref="Foo"/>` with `Foo` a type                                                          |
| `swift`   | Swift (`/** */`, `///`)                      | Swift Markup callouts in a list item: `- Parameter count:`, `- Returns:`, `- Throws:`, `- Note:`                                                                             |
| `luadoc`  | Lua (`---`)                                  | LuaLS and EmmyLua annotations: `---@param name string`, `---@field id integer`, `---@return number`, `---@class`, `---@alias`; the type follows the name                      |
| `powershell` | PowerShell, in every comment              | comment-based help keywords first on their line: `.SYNOPSIS`, `.DESCRIPTION`, `.PARAMETER Name` with `Name` a parameter, `.EXAMPLE`, `.NOTES`, `.LINK`                       |

Markers apply in every language, comments embedded in other languages included. No language marks tags in a comment that is not a doc comment, except Ruby and PowerShell, where YARD and comment-based help read any comment. Languages left without tags, and why:

- Python, Elixir and GraphQL document with strings (docstrings, `@doc """…"""`, descriptions), which are not comments: neither markers nor tags are marked in them.
- Go has no tag convention. Rust, Zig and Dart doc comments are Markdown; a code span or an intra-doc link `[Foo]` has no token kind, so they mark nothing. Neither do KDoc's `[Foo]` links.
- SCSS's SassDoc (`/// @param {Number} $x`) is written in comments the grammar does not treat as doc comments, and Haskell's Haddock markup is not read.

Known limits, as inputs that read wrong:

- A block tag counts only first on its line, after indentation, the opener and the stars that lead its lines; an inline tag only right after `{`. In `/** see @param below */` and `/** Adds \p a to \p b */` nothing is a tag.
- What follows a tag is read on its line and within 256 bytes. A PHPDoc type ends at a space outside brackets, except after the `):` of a callable: `@param callable(int): void $cb` marks `callable(int): void` as the type and `$cb` as the name. A JSDoc type in braces that closes on the next line is not read, nor is `employees[].name` past `employees`. `@method` signatures are not read.
- Javadoc's `@return` takes no type, so `@return the value` marks the tag only; `@see "text"` and `@see <a href="…">` mark no type.
- YARD's `@option opts [Type] :key` marks the tag only. Doxygen's Qt-style `/*! … */` is a plain block comment.
- An XML documentation tag must be one of C#'s documentation tags and close on its line within 200 bytes: `List<T>` and a `<para>` split over two lines stay text.
- Swift's `- Parameters:` list marks the callout, not the `- name:` items nested under it.
- A marker's `(name)` must close on its line within 64 bytes: in `TODO(alice` only `TODO` is the marker. `todo:`, `Todo` and `TODOS` are not markers; PHPDoc's `@todo` is a tag.
- A marker is no segment of a path: in `https://x.com/TODO/page` and `a/TODO` nothing is marked, while `//TODO` after a comment's opener is a marker. So is neither half of `TODO/FIXME`.
- A marker in a doc comment is `comment-marker` like any other; a theme that gives `comment-marker` no style shows it as `comment`, not in its doc comment's colour, since a kind cannot say which comment it is in.

## Code in strings

Where a string says, by an explicit signal, that it holds code in another registered language, its content is tokenized with that language's grammar and its delimiters stay `string` runs. Content is never sniffed: a string that looks like SQL but carries no signal stays a string, and so does one whose signal names no registered language (`<<<EOT`, `` foo`…` ``, `<<-'EOF'`). A label or tag is resolved like a language id: case-insensitively, against ids and aliases (`SQL`, `html`, `GQL`, `PY`, `SH`, `JSON`), so `<<<MD` is Markdown and `<<CONF` is INI.

| Language            | Signal                                                                                                                                                                                                                                                                                                                                                                                    |
| ------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| PHP                 | A heredoc or nowdoc label (`<<<SQL`, `<<<"JSON"`, `<<<'HTML'`). The pattern in the first argument of `preg_match`, `preg_match_all`, `preg_replace`, `preg_replace_callback`, `preg_filter`, `preg_split` and `preg_grep`, when it is a quoted string without interpolation, after the `(` (whitespace and comments between allowed) or as the named `pattern:` argument, of the delimited form `'/…/flags'` (any delimiter, `{…}` and the other brackets too) |
| Ruby, HCL           | A heredoc label (`<<~SQL`, `<<-'SQL'`, `<<JSON`); Ruby regex literals (`/…/`) and `%r{…}`                                                                                                                                                                                                                                                                                                 |
| Bash                | A heredoc delimiter (`<<SQL`, `<<-SQL`, `<<'PY'`, `<<"PY"`), and so in a Dockerfile `RUN python3 <<PY`                                                                                                                                                                                                                                                                                    |
| Dockerfile          | A `COPY` or `ADD` heredoc whose tag names a language (`COPY <<JSON /etc/app.json`), when it is the instruction's only heredoc                                                                                                                                                                                                                                                             |
| JavaScript, TS, JSX | A tagged template: `sql`, `html`, `svg` (as XML), `css`, `keyframes`, `createGlobalStyle`, `injectGlobal`, `gql`, `graphql`, `md`, `markdown`, any member of `styled` (`styled.div`) and any call of it (`styled(Button)`), and those names as members (`Prisma.sql`); a block comment naming a language before a template (`` /* html */ `…` ``); regex literals                         |
| Scala               | The interpolators `sql`, `fr` (SQL) and `json`                                                                                                                                                                                                                                                                                                                                            |
| Kotlin, Java        | A comment `// language=SQL` (or `/* language=SQL */`) before a string or text block that opens on its line or the next                                                                                                                                                                                                                                                                    |
| Python              | The first argument of `re.compile`, `re.match`, `re.fullmatch`, `re.search`, `re.sub`, `re.subn`, `re.split`, `re.findall` and `re.finditer`, also on the next line (`re.compile(⏎    r"…")`)                                                                                                                                                                                             |
| Go                  | The first argument of `regexp.MustCompile`, `regexp.Compile`, their `POSIX` forms, `regexp.Match` and `regexp.MatchString`                                                                                                                                                                                                                                                                                  |
| Rust                | The first argument of `Regex::new` and `RegexBuilder::new`, also behind a path (`regex::Regex::new`)                                                                                                                                                                                                                                                                                      |
| Elixir              | The body of a `~r` or `~R` sigil, with any delimiter and as `~r"""…"""`; a `~r` body holding `#{…}` stays a string with its interpolation                                                                                                                                                                                                                                            |
| Sema                | The body of a regex literal `#"…"`                                                                                                                                                                                                                                                                                                                                                        |
| LaTeX               | `\begin{minted}[opts]{lang}`, `\begin{lstlisting}[language=X]` and `\mintinline{lang}{code}` (or `\mintinline{lang}\|code\|`) on one line                                                                                                                                                                                                                                                 |

Interpolations stay the host's code: `{$id}` in a PHP heredoc, `#{id}` in Ruby, `$TABLE` and `$(cmd)` in shell, `${id}` in a template, `$id` in Scala. The embedded grammar reads the content with each interpolation replaced by filler of the same length (the [`RegionSplicer`](../src/Grammar/RegionSplicer.php) mechanism the template languages use), so the code around it keeps its context: in `` html`<a href="${url}">` `` the attribute value goes on after the interpolation. A host escape is passed through as written (`\$` in a heredoc, `\\d` in a plain Python string), which keeps every byte but may read differently from what the host makes of it; raw strings (`r"…"`, Go backticks, nowdocs) have no such difference.

Embedding goes two levels deep: code embedded in a string may itself embed code once more (a heredoc of SQL in a heredoc of Ruby in PHP), and deeper than that every string stays a string. Interpolations are counted apart from that: a tagged string inside an interpolation of a tagged string is code too (`` sql`${cond ? sql`a` : sql`b`}` ``), and one more level of that, but a third stays a string, since each level keeps the runs of all those inside it. A language may embed itself (`<<RUBY` in Ruby, `<<'PHP'` in PHP); each embedded region is read by a copy of its grammar, so no grammar's state is disturbed.

A grammar declares its signals in `GrammarConfig` (`templateTags`, `templateComments`, `languageComments`, `regexCalls`; heredoc labels and regex literals need no option) and gets them only when it is given the registry: `new KeywordGrammar($config, $registry)`. A hand-written lexer resolves a name with `EmbeddedCode::grammar($registry, $name)`, which returns null for an unknown name and past the nesting limit, and writes the content with `EmbeddedCode::write($grammar, $code, $from, $to, $out, $holes)`, where each hole is `[start, end, runs]`: the host's own runs for an interpolation. `RunRecorder` collects a host's runs for a string whose holes are known only once it is read. Names are resolved once per registry and cached, unknown ones included; a language registered or replaced after its name was first looked up for a string is not seen.

The fast path: a string with no signal pays one check where the signal would be. A heredoc label is looked up once per heredoc; a template string looks at the bytes before its opening backtick; a regex literal and a `preg_*` pattern look up the regex grammar; a comment is checked for `language=` only where `languageComments` is set; and a called name is checked against the last segments of `regexCalls`.

Left out, with the reason:

- Python strings that hold SQL have no explicit signal; nothing is guessed.
- PHP `preg_*` patterns with interpolation (`"/$x/"`), patterns built by concatenation or passed through a variable, and later arguments. Java `Pattern.compile`, Kotlin `Regex`, C# `Regex` and JavaScript `new RegExp` take ordinary strings whose escapes are doubled (`"\\d+"`), so the bytes are not the pattern; they stay strings.
- Elixir's `~H"""…"""`: there is no HEEx grammar.
- Java and Kotlin's `@Language("SQL")` annotation, and Swift regex literals (`/…/`, `#/…/#`).

Known limits, as inputs that read wrong:

- An interpolation is filler to the embedded language, never a name or a value of its own: in `<<<SQL` with `SELECT * FROM {$table} t`, SQL sees no table, so the alias `t` reads as a column. Each string is read on its own, so two templates that make one statement between them are two fragments.
- `` styled.div.attrs({…})`…` ``, `` styled(Button).attrs(…)`…` `` and TypeScript's `` styled.div<Props>`…` `` stay template strings: only a member or a call of `styled` directly before the backtick tags it. A call tag is looked for on its line within 256 bytes, a comment tag within 48.
- A heredoc inside a command substitution in an embedded shell heredoc (a line `$(cat <<EOF` in the body of `psql <<SQL`) stays a string, and so does a Dockerfile `COPY` with two heredocs.
- A Kotlin or Java language comment reaches the first string that opens on its line or the next only: with a blank line between, or `@Language` on the declaration, the string stays a string.
- A regex literal's own interpolation (Ruby `/#{x}/`) is read by the regex grammar as literal text.
- An unterminated heredoc with a language label runs to the end of the input as that language, as an unterminated string runs to the end as a string.

## Testing Tips

1. **Start simple**: Test with basic code first, then add complexity.

2. **Use the existing helper**: `tokens('yourlanguage', $code)` (in `tests/Pest.php`) returns the whole non-plain token stream as one `kind:text | kind:text` string. Assert it with `toBe()` so every classification is pinned.

3. **Test edge cases**: Empty strings, unterminated strings, nested structures, etc.

4. **Test what must stay uncoloured**: negative cases (a keyword used as a name, an apostrophe that is not a quote) matter as much as positive ones.

5. **Add a sample**: add `examples/sample.<ext>` and list it in `samples()` in `tests/Pest.php`, in the same position as the language in the registry: `tests/Grammar/LosslessTest.php` checks that `ids()` equals the sample keys. It then checks your grammar against every sample and a set of hostile inputs: it must emit every input byte exactly once, emit no empty runs, raise no warnings, and terminate.

6. **Prove it stays linear**: a scaling test tokenizes a construct opener (an unclosed string, comment or bracket) repeated to 8 KB and to 32 KB, best of three, and fails when the larger takes more than 10 times as long. `tests/Grammar/Languages/ZigTest.php` shows the pattern. The shared scanner has a second test at 32 KB against 256 KB for constructs that can go quadratic on one very long line. Where a construct looks for the end of its line, also repeat it with no line break in the unit at all, and compare sizes large enough that a quadratic shows past the noise: 64 KB against 512 KB, under 8 times plus some slack.

## File Extensions and Aliases

When registering a language, provide:

- **Aliases**: Alternative names for the language (e.g., `'javascript'` for `'js'`)
- **Extensions**: File extensions that should map to this language (e.g., `['js', 'mjs', 'cjs']`)
- **Filenames** (optional fifth argument): names that identify the language without an extension (e.g., `['dockerfile']` matches `Dockerfile` and `Dockerfile.dev`)

This allows highlighting by:

- Language ID: `$highlighter->highlight($code, 'js')`
- Alias: `$highlighter->highlight($code, 'javascript')`
- File extension: `$highlighter->languages()->detect('script.js')` returns `'js'`
- File name: `$highlighter->languages()->detect('Dockerfile.dev')` returns `'dockerfile'`

An extension may contain dots, and the longest registered one wins: `detect('view.blade.php')` returns `'blade'`, not `'php'`. A registered extension wins over a file name stem: `detect('httpd.dev.conf')` returns `'ini'`, because `conf` is an INI extension. To claim one exact file ahead of its extension, register the whole name: `'nginx.conf'`, `'httpd.conf'` and `'tsconfig.json'` are registered that way, so `detect('nginx.conf')` returns `'nginx'`.

Every registered language except `diff` also gets a derived id, `diff-<id>` (for example `diff-php`): a diff whose lines are read as that language. It needs no registration, and `ids()` does not list it.

## Performance Considerations

1. **Avoid regex**: Use `strcspn`, `strspn`, `substr_compare` for token scanning.

2. **Stream tokens**: Write tokens to the renderer as you find them; don't buffer.

3. **Precompute per-grammar tables in the constructor**: `KeywordGrammar` builds its stop-byte mask and first-byte lookup once, not per call.

4. **Minimize object creation**: The lexer should create minimal temporary objects.

## See Also

- [JSON Implementation](json-implementation.md) — Detailed walkthrough of the JSON lexer
- [README](../README.md) — Main library documentation
