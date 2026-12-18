# JSON Implementation Reference

This document describes how JSON syntax highlighting was implemented in the highlighter library, serving as a concrete example of adding a language with a hand-written lexer.

## Overview

JSON (JavaScript Object Notation) was added as a new language because its syntax presents a unique challenge: **object keys and string values are syntactically identical** (both are double-quoted strings), yet they must be highlighted differently:

- Object keys → `Property` token kind (highlighted as property names)
- String values → `String` token kind (highlighted as string literals)

This context-dependency cannot be expressed with the declarative `GrammarConfig` approach, so a custom lexer (`JsonLexer`) was created.

## Files Changed

| File                                | Change                                 |
| ----------------------------------- | -------------------------------------- |
| `src/Grammar/JsonLexer.php`         | New file: Custom lexer for JSON        |
| `src/Language/LanguageRegistry.php` | Added import and registration for JSON |
| `examples/sample.json`              | New file: Sample JSON for testing      |
| `tests/Grammar/JsonLexerTest.php`   | New file: Tests for JSON lexer         |

## Implementation Details

### JsonLexer Class

The `JsonLexer` class implements the `Grammar` interface with a single `tokenize()` method:

```php
final class JsonLexer implements Grammar
{
    public function tokenize(string $code, Renderer $out): void
    {
        // Tokenization logic
    }
}
```

### Context Tracking

The key challenge in JSON is distinguishing between property keys and string values. The lexer uses two pieces of state:

1. **`$stack`**: An array tracking nesting context (`true` for an object, `false` for an array)
2. **`$expectKey`**: A boolean flag indicating whether we're expecting a property key

```php
$expectKey = false;  // Are we expecting a property key?
$stack = [];         // Track nesting: true = object, false = array
```

### State Transitions

The lexer updates its state as it encounters different tokens:

| Token   | Current Context      | Action                                                   |
| ------- | -------------------- | -------------------------------------------------------- |
| `{`     | Any                  | Push `true` to stack, set `$expectKey = true`            |
| `}`     | In object            | Pop from stack, set `$expectKey = false` (a `,` sets it) |
| `[`     | Any                  | Push `false` to stack, set `$expectKey = false`          |
| `]`     | In array             | Pop from stack, set `$expectKey = false` (a `,` sets it) |
| `,`     | In object            | Set `$expectKey = true`                                  |
| `,`     | In array             | Set `$expectKey = false`                                 |
| `:`     | Any                  | Set `$expectKey = false` (expecting a value)             |
| `"..."` | `$expectKey = true`  | Emit as `Property`                                       |
| `"..."` | `$expectKey = false` | Emit as `String`                                         |

### Token Classification

JSON has a simple set of tokens:

| Syntax                  | TokenKind      | Notes                                                    |
| ----------------------- | -------------- | -------------------------------------------------------- |
| `{`, `}`                | `Punctuation`  | Object delimiters                                        |
| `[`, `]`                | `Punctuation`  | Array delimiters                                         |
| `:`                     | `Operator`     | Key-value separator                                      |
| `,`                     | `Punctuation`  | Element separator                                        |
| `"..."` (as key)        | `Property`     | Object property name                                     |
| `"..."` (as value)      | `String`       | String literal                                           |
| `true`, `false`, `null` | `Constant`     | JSON literals                                            |
| Numbers                 | `Number`       | Integers, floats, scientific notation                    |
| Whitespace              | `Plain`        | Spaces, tabs, newlines                                   |
| Escape sequences        | `StringEscape` | `\"`, `\\`, `\/`, `\b`, `\f`, `\n`, `\r`, `\t`, `\uXXXX` |

### String Handling

JSON only allows double-quoted strings. The `consumeString()` method:

1. Finds the opening `"`
2. Jumps with `strcspn` to the next of:
   - Closing `"` → end of string
   - Backslash `\` → escape sequence
   - Newline → unterminated string (stop here for safety)
3. Handles escape sequences:
   - Simple escapes (`\"`, `\\`, etc.) → emit as `StringEscape`
   - Unicode escapes (`\uXXXX`) → emit as `StringEscape`

See `JsonLexer::consumeString()` in `src/Grammar/JsonLexer.php` for the current code. It jumps between quotes, backslashes and line breaks with `strcspn`, and writes one run per string segment and one per escape.

### Number Handling

JSON supports several number formats:

- Integer: `42`, `-10`
- Float: `3.14`, `-0.5`, `.123`
- Scientific: `1e5`, `2.5e-3`, `1E+10`

The `scanNumber()` method handles all these cases:

See `JsonLexer::scanNumber()` in `src/Grammar/JsonLexer.php`. It is lenient: a dangling `.` or `e` is left out of the number (`1.` is the number `1` followed by plain text), so no input makes it fail.

### Performance Considerations

The JSON lexer follows the same performance principles as the rest of the highlighter:

1. **Single pass**: The entire code is scanned once
2. **C-level functions**: Uses `strspn`, `strcspn` and `substr_compare` to consume whole runs
3. **Streaming**: Tokens are written to the renderer immediately, no buffering
4. **Minimal allocations**: Only creates strings for actual tokens

## Registration

The JSON language is registered in `LanguageRegistry::__construct()`:

```php
$this->register(
    'json',           // Canonical ID
    static fn () => new JsonLexer(),  // Grammar factory, built on first use
    [],               // No aliases
    ['json']          // File extension
);
```

This allows JSON to be highlighted by:

- Language ID: `$highlighter->highlight($code, 'json')`
- File extension: `$highlighter->languages()->detect('data.json')` returns `'json'`

## Testing

The test file `tests/Grammar/JsonLexerTest.php` covers:

- Object keys highlighted as properties
- String values highlighted as strings
- Booleans and null as constants
- Numbers (integers, floats, negative, scientific)
- Punctuation and operators
- Arrays
- Nested objects
- Escaped characters
- Unicode escapes
- Mixed array values
- Broken input: unterminated strings, mismatched closers, dangling dots and exponents, text that is not JSON

`tests/Grammar/Languages/Json5Test.php` covers the relaxed mode.

## Sample Code

A sample JSON file is provided in `examples/sample.json`:

```json
{
  "name": "John Doe",
  "age": 30,
  "isActive": true,
  "balance": 1234.56,
  "address": {
    "street": "123 Main St",
    "city": "New York",
    "zip": "10001"
  },
  "tags": ["developer", "php", "json"],
  "metadata": null,
  "scores": [95.5, 87.3, 92.1],
  "escaped": "He said \"Hello\"",
  "unicode": "\u0041\u0042\u0043"
}
```

## Why Not GrammarConfig?

Initially, one might think JSON could use `KeywordGrammar` with a `GrammarConfig`. However, this approach fails because:

1. **No distinguishing syntax**: Both keys and string values are `"..."`
2. **No position rule for strings**: `colonNames` makes a bare name before a colon a property, but a string is a string wherever it stands
3. **No nesting**: `KeywordGrammar` does not track whether it is inside an object or an array

The hand-written lexer solves this by:

1. Tracking nesting context with a stack
2. Using a flag to indicate when a string should be a key vs. a value
3. Updating the flag based on the structure (after `{`, `,`, `:`)

## JSON5 and JSONC

`new JsonLexer(relaxed: true)` reads JSON5 and JSONC with its own loop, so the strict loop stays as it is. It is registered as `json5` (alias `jsonc`, extensions `.json5` and `.jsonc`, and the files `tsconfig.json`, `jsconfig.json`, `.babelrc`, `.eslintrc.json` and `devcontainer.json`). On top of JSON it reads:

- `//` and `/* */` comments, through `CommentScan`
- single-quoted strings and keys
- bare identifier keys as `Property`
- hex numbers, signs, leading and trailing decimal points
- `Infinity` and `NaN`, signed or not, as `Constant`
- `\x` escapes and a backslash before a line break as a continuation

Trailing commas need no rule in either mode: a `,` before `}` or `]` is punctuation, and the closer pops the nesting as usual.

## See Also

- [Adding a New Language](adding-a-language.md) — General guide for adding languages
- [GrammarConfig API](../src/Grammar/GrammarConfig.php) — Reference for the declarative approach
- [KeywordGrammar](../src/Grammar/KeywordGrammar.php) — The generic keyword-based lexer
