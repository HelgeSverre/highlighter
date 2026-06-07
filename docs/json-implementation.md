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
| `tests/JsonLexerTest.php`           | New file: Tests for JSON lexer         |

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

1. **`$stack`**: An array tracking nesting context (`'object'` or `'array'`)
2. **`$expectKey`**: A boolean flag indicating whether we're expecting a property key

```php
$expectKey = false;  // Are we expecting a property key?
$stack = [];         // Track nesting: 'object' or 'array'
```

### State Transitions

The lexer updates its state as it encounters different tokens:

| Token   | Current Context      | Action                                                     |
| ------- | -------------------- | ---------------------------------------------------------- |
| `{`     | Any                  | Push `'object'` to stack, set `$expectKey = true`          |
| `}`     | In object            | Pop from stack, set `$expectKey` based on new top of stack |
| `[`     | Any                  | Push `'array'` to stack, set `$expectKey = false`          |
| `]`     | In array             | Pop from stack, set `$expectKey` based on new top of stack |
| `,`     | In object            | Set `$expectKey = true`                                    |
| `,`     | In array             | Set `$expectKey = false`                                   |
| `:`     | Any                  | Set `$expectKey = false` (expecting a value)               |
| `"..."` | `$expectKey = true`  | Emit as `Property`                                         |
| `"..."` | `$expectKey = false` | Emit as `String`                                           |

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
2. Scans character by character looking for:
   - Closing `"` → end of string
   - Backslash `\` → escape sequence
   - Newline → unterminated string (stop here for safety)
3. Handles escape sequences:
   - Simple escapes (`\"`, `\\`, etc.) → emit as `StringEscape`
   - Unicode escapes (`\uXXXX`) → emit as `StringEscape`

```php
private function consumeString(
    string $code,
    int $pos,
    int $len,
    Renderer $out,
    TokenKind $kind
): int {
    $i = $pos + 1;
    while ($i < $len) {
        $char = $code[$i];

        if ($char === '\\') {
            // Handle escape sequences
            if ($i + 1 < $len && $code[$i + 1] === 'u') {
                // Unicode escape \uXXXX
                $hexStart = $i + 2;
                if ($hexStart + 4 <= $len) {
                    $hex = substr($code, $hexStart, 4);
                    if (ctype_xdigit($hex)) {
                        $out->write($kind, substr($code, $pos, $hexStart - $pos));
                        $out->write(TokenKind::StringEscape, '\\u' . $hex);
                        $i = $hexStart + 4;
                        continue;
                    }
                }
            }
            // Simple escape
            $esc = substr($code, $i, 2);
            $out->write($kind, substr($code, $pos, $i - $pos));
            $out->write(TokenKind::StringEscape, $esc);
            $i += 2;
            continue;
        }

        if ($char === '"') {
            $i++;
            break;
        }

        if ($char === "\n" || $char === "\r") {
            // Unterminated string
            break;
        }

        $i++;
    }

    $out->write($kind, substr($code, $pos, $i - $pos));
    return $i;
}
```

### Number Handling

JSON supports several number formats:

- Integer: `42`, `-10`
- Float: `3.14`, `-0.5`, `.123`
- Scientific: `1e5`, `2.5e-3`, `1E+10`

The `scanNumber()` method handles all these cases:

```php
private function scanNumber(string $code, int $pos, int $len): int
{
    $i = $pos;
    $first = $code[$i];

    // Handle optional negative sign
    if ($first === '-') {
        $i++;
        $first = $code[$i] ?? '';
    }

    // Integer part (including leading zero)
    if ($first === '0') {
        $i++;
        // Check for fractional part
        if ($i < $len && $code[$i] === '.') {
            $i++;
            if ($i < $len && ctype_digit($code[$i])) {
                $i += strspn($code, '0123456789', $i);
            } else {
                return 0; // Invalid: "0." without digits
            }
        }
    } elseif (ctype_digit($first)) {
        $i += strspn($code, '0123456789', $i);
        // Check for fractional part
        if ($i < $len && $code[$i] === '.') {
            $i++;
            if ($i < $len && ctype_digit($code[$i])) {
                $i += strspn($code, '0123456789', $i);
            } else {
                return 0; // Invalid: digit followed by "." but no more digits
            }
        }
    } elseif ($first === '.') {
        // Leading decimal point
        $i++;
        if ($i < $len && ctype_digit($code[$i])) {
            $i += strspn($code, '0123456789', $i);
        } else {
            return 0; // Invalid: just "."
        }
    } else {
        return 0; // Not a number
    }

    // Exponent part
    if ($i < $len && ($code[$i] === 'e' || $code[$i] === 'E')) {
        $i++;
        if ($i < $len && ($code[$i] === '+' || $code[$i] === '-')) {
            $i++;
        }
        if ($i < $len && ctype_digit($code[$i])) {
            $i += strspn($code, '0123456789', $i);
        } else {
            return 0; // Invalid: 'e' without digits
        }
    }

    return $i - $pos;
}
```

### Performance Considerations

The JSON lexer follows the same performance principles as the rest of the highlighter:

1. **Single pass**: The entire code is scanned once
2. **C-level functions**: Uses `strcspn`, `strspn`, `substr_compare`, `strpos`
3. **Streaming**: Tokens are written to the renderer immediately, no buffering
4. **Minimal allocations**: Only creates strings for actual tokens

## Registration

The JSON language is registered in `LanguageRegistry::__construct()`:

```php
$this->register(
    'json',           // Canonical ID
    new JsonLexer(),  // Grammar implementation
    [],               // No aliases
    ['json']          // File extension
);
```

This allows JSON to be highlighted by:

- Language ID: `$highlighter->highlight($code, 'json')`
- File extension: `$highlighter->languages()->forFilename('data.json')`

## Testing

The test file `tests/JsonLexerTest.php` covers:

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
2. **No position-based rules**: `GrammarConfig` has no concept of "this string is a key because it's before a colon"
3. **No context tracking**: `KeywordGrammar` is stateless; it classifies each identifier independently

The hand-written lexer solves this by:

1. Tracking nesting context with a stack
2. Using a flag to indicate when a string should be a key vs. a value
3. Updating the flag based on the structure (after `{`, `,`, `:`)

## Future Enhancements

Potential improvements to the JSON lexer:

1. **Comment support**: Some JSON parsers accept `//` and `/* */` comments (non-standard)
2. **Trailing commas**: Some parsers accept trailing commas in objects/arrays
3. **Single-quoted strings**: Some JSON variants allow single-quoted strings
4. **Date literals**: Some extensions support ISO date strings as a special type

These would require additional configuration options or a more complex state machine.

## See Also

- [Adding a New Language](adding-a-language.md) — General guide for adding languages
- [GrammarConfig API](../src/Grammar/GrammarConfig.php) — Reference for the declarative approach
- [KeywordGrammar](../src/Grammar/KeywordGrammar.php) — The generic keyword-based lexer
