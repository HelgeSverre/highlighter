<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Grammar;

/**
 * The key-value formats {@see KeyValueLexer} reads. They share lines of
 * `key = value`, sections and comments, and differ in what a value may be.
 */
enum KeyValueFlavor: string
{
    /** TOML: typed values, dotted keys, arrays, inline tables, multi-line strings. */
    case Toml = 'toml';

    /** INI: `[section]` headers, and everything after the separator is the value. */
    case Ini = 'ini';

    /** dotenv: shell-style `NAME=value` with `$NAME` interpolation. */
    case Env = 'env';
}
