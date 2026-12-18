<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Exception\InvalidGrammarConfigException;
use HelgeSverre\Highlighter\Grammar\CommentScan;
use HelgeSverre\Highlighter\Grammar\DocDialect;
use HelgeSverre\Highlighter\Grammar\GrammarConfig;
use HelgeSverre\Highlighter\Grammar\KeywordGrammar;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run the scanner writes for one comment, as [kind, text].
 *
 * @return list<array{TokenKind, string}>
 */
function comment_runs(string $text, TokenKind $kind = TokenKind::Comment, ?DocDialect $dialect = null): array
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
    CommentScan::write($collector, $text, $kind, $dialect);

    return $collector->runs;
}

/** The runs of one comment as "kind:text" joined by " | ". */
function comment_tokens(string $text, TokenKind $kind = TokenKind::Comment, ?DocDialect $dialect = null): string
{
    return implode(' | ', array_map(static fn (array $run): string => $run[0]->value . ':' . $run[1], comment_runs($text, $kind, $dialect)));
}

test('task markers are marked in comments of every kind, and nowhere else', function (string $language, string $code, string $expected) {
    expect(tokens($language, $code))->toBe($expected);
})->with([
    'js: each marker, alone, with a name and with a colon' => [
        'js',
        '// TODO: a FIXME(alice): b HACK XXX NOTE: c BUG(#12)',
        'comment://  | comment-marker:TODO: | comment: a  | comment-marker:FIXME(alice): | comment: b  | comment-marker:HACK | comment:  | comment-marker:XXX | comment:  | comment-marker:NOTE: | comment: c  | comment-marker:BUG(#12)',
    ],
    'js: a marker only as a whole word in capitals' => [
        'js',
        '// TODOS todo ToDo aTODO TODO_LIST TODO2 XXXX NOTES BUGGY',
        'comment:// TODOS todo ToDo aTODO TODO_LIST TODO2 XXXX NOTES BUGGY',
    ],
    'js: an unclosed or empty name is not part of the marker' => [
        'js',
        "// TODO(alice\n// FIXME(): x",
        'comment://  | comment-marker:TODO | comment:(alice | comment://  | comment-marker:FIXME | comment:(): x',
    ],
    'js: a marker in a doc comment, and not in a string' => [
        'js',
        "/** NOTE: cached */ s = 'TODO: no'",
        "doc-comment:/**  | comment-marker:NOTE: | doc-comment: cached */ | operator:= | string:'TODO: no'",
    ],
    'python: a docstring is a string, not a comment' => [
        'python',
        "# TODO: yes\n\"\"\"TODO: no\"\"\"",
        'comment:#  | comment-marker:TODO: | comment: yes | string:"""TODO: no"""',
    ],
    'php: markers in each comment form' => [
        'php',
        "<?php // TODO: a\n# HACK: b\n/* XXX c */\n/** FIXME d */",
        'annotation:<?php  | comment://  | comment-marker:TODO: | comment: a | comment:#  | comment-marker:HACK: | comment: b | comment:/*  | comment-marker:XXX | comment: c */ | doc-comment:/**  | comment-marker:FIXME | doc-comment: d */',
    ],
    'html: markers in markup comments and in the script inside' => [
        'html',
        "<!-- TODO: a -->\n<script>// FIXME: b\n</script>",
        'comment:<!--  | comment-marker:TODO: | comment: a --> | punctuation:< | tag:script | punctuation:> | comment://  | comment-marker:FIXME: | comment: b | punctuation:< | punctuation:/ | tag:script | punctuation:>',
    ],
    'blade: markers in a Blade comment and in the PHP inside' => [
        'blade',
        "{{-- TODO: a --}}\n@php /** NOTE: b */ @endphp",
        'comment:{{--  | comment-marker:TODO: | comment: a --}} | keyword:@php | doc-comment:/**  | comment-marker:NOTE: | doc-comment: b */ | keyword:@endphp',
    ],
    'markdown: markers in the code of a fence' => [
        'markdown',
        "```sql\n-- BUG: a\n```",
        'punctuation:``` | type:sql | comment:--  | comment-marker:BUG: | comment: a | punctuation:```',
    ],
    'js: a segment of a path or URL is no marker, a marker right after an opener is' => [
        'js',
        "// see https://x.com/TODO/page, a/TODO and TODO/FIXME\n//TODO: x\n/*FIXME*/ // then //NOTE",
        'comment:// see https://x.com/TODO/page, a/TODO and TODO/FIXME | comment:// | comment-marker:TODO: | comment: x | comment:/* | comment-marker:FIXME | comment:*/ | comment:// then // | comment-marker:NOTE',
    ],
    'python: a URL whose host is a marker is no marker' => [
        'python',
        '# https://TODO/x and https://NOTE.example/',
        'comment:# https://TODO/x and https://NOTE.example/',
    ],
]);

test('every grammar passes its comments through the scanner, so each marks its markers', function (string $language, string $code) {
    $markers = 0;
    $text = '';
    foreach (runs($language, $code) as $run) {
        $text .= substr($run, (int) strpos($run, ':') + 1);
        $markers += str_starts_with($run, 'comment-marker:TODO') ? 1 : 0;
    }

    expect($text)->toBe($code)->and($markers)->toBe(substr_count($code, 'TODO'));
})->with([
    'php' => ['php', "<?php // TODO: a\n# TODO: b\n/* TODO: c */"],
    'blade' => ['blade', '{{-- TODO: a --}}'],
    'twig' => ['twig', '{# TODO: a #}'],
    'html' => ['html', '<!-- TODO: a -->'],
    'xml' => ['xml', '<!-- TODO: a -->'],
    'css' => ['css', '/* TODO: a */'],
    'scss' => ['scss', "// TODO: a\n/* TODO: b */"],
    'js' => ['js', "// TODO: a\n/* TODO: b */"],
    'ts' => ['ts', '// TODO: a'],
    'jsx: in an expression' => ['jsx', 'const a = <div>{/* TODO: a */}</div>;'],
    'json5' => ['json5', "// TODO: a\n{}"],
    'jsonc' => ['jsonc', '/* TODO: a */ {}'],
    'yaml' => ['yaml', '# TODO: a'],
    'toml' => ['toml', '# TODO: a'],
    'ini' => ['ini', '; TODO: a'],
    'env' => ['env', '# TODO: a'],
    'python' => ['python', '# TODO: a'],
    'ruby' => ['ruby', "# TODO: a\n=begin\nTODO: b\n=end"],
    'go' => ['go', '// TODO: a'],
    'rust' => ['rust', "// TODO: a\n/* TODO: b */"],
    'java' => ['java', '// TODO: a'],
    'kotlin' => ['kotlin', '// TODO: a'],
    'swift' => ['swift', '// TODO: a'],
    'c' => ['c', '// TODO: a'],
    'cpp' => ['cpp', '// TODO: a'],
    'csharp' => ['csharp', '// TODO: a'],
    'lua' => ['lua', "-- TODO: a\n--[[ TODO: b ]]"],
    'sql' => ['sql', '-- TODO: a'],
    'graphql' => ['graphql', '# TODO: a'],
    'bash' => ['bash', '# TODO: a'],
    'dockerfile: a comment line and a comment in the shell of a RUN' => ['dockerfile', "# TODO: a\nRUN echo # TODO: b"],
    'makefile' => ['makefile', '# TODO: a'],
    'hcl' => ['hcl', "# TODO: a\n// TODO: b"],
    'dart' => ['dart', '// TODO: a'],
    'fsharp' => ['fsharp', "// TODO: a\n(* TODO: b *)"],
    'sema' => ['sema', "; TODO: a\n#| TODO: b |#"],
    'elixir' => ['elixir', '# TODO: a'],
    'zig' => ['zig', '// TODO: a'],
    'haskell' => ['haskell', "-- TODO: a\n{- TODO: b -}"],
    'r' => ['r', '# TODO: a'],
    'powershell' => ['powershell', "# TODO: a\n<# TODO: b #>"],
    'protobuf' => ['protobuf', '// TODO: a'],
    'regex' => ['regex', '(?#TODO: a)'],
    'nginx' => ['nginx', '# TODO: a'],
    'apache' => ['apache', '# TODO: a'],
    'http: before and after the request line' => ['http', "# TODO: a\nGET /x\n# TODO: b"],
    'scala' => ['scala', '// TODO: a'],
    'nix' => ['nix', "# TODO: a\n/* TODO: b */"],
    'latex' => ['latex', '% TODO: a'],
    'vue' => ['vue', "<!-- TODO: a -->\n<script>// TODO: b\n</script>"],
    'svelte' => ['svelte', '<!-- TODO: a -->'],
    'astro' => ['astro', "---\n// TODO: a\n---\n<!-- TODO: b -->"],
    'markdown: in a fence' => ['markdown', "```py\n# TODO: a\n```"],
    'mdx: in an expression' => ['mdx', '{/* TODO: a */}'],
]);

test('doc comments mark their tags, and the types and names the tags introduce', function (string $language, string $code, string $expected) {
    expect(tokens($language, $code))->toBe($expected);
})->with([
    'php: PHPDoc types, names and inline tags' => [
        'php',
        "<?php\n/**\n * Find a user. {@see UserRepository::find()}\n *\n * @param int|null \$id the id\n * @param array<string, int> ...\$rest\n * @return static\n * @throws \\RuntimeException when missing\n */",
        "annotation:<?php\n | doc-comment:/**\n * Find a user. { | doc-tag:@see | doc-comment:  | type:UserRepository | doc-comment:::find()}\n *\n *  | doc-tag:@param | doc-comment:  | type:int|null | doc-comment:  | parameter:\$id | doc-comment: the id\n *  | doc-tag:@param | doc-comment:  | type:array<string, int> | doc-comment: ... | parameter:\$rest | doc-comment:\n *  | doc-tag:@return | doc-comment:  | type:static | doc-comment:\n *  | doc-tag:@throws | doc-comment:  | type:\\RuntimeException | doc-comment: when missing\n */",
    ],
    'php: Psalm tags read as the tags they prefix' => [
        'php',
        "<?php\n/**\n * @psalm-param int \$a\n * @psalm-return list<int>\n * @psalm-var array<string, int> \$map\n */",
        "annotation:<?php\n | doc-comment:/**\n *  | doc-tag:@psalm-param | doc-comment:  | type:int | doc-comment:  | parameter:\$a | doc-comment:\n *  | doc-tag:@psalm-return | doc-comment:  | type:list<int> | doc-comment:\n *  | doc-tag:@psalm-var | doc-comment:  | type:array<string, int> | doc-comment:  | variable:\$map | doc-comment:\n */",
    ],
    'php: property, var, template and tool-prefixed tags' => [
        'php',
        "<?php\n/**\n * @template T of Model\n * @property-read string \$name\n * @phpstan-param list<T> \$items\n * @var Collection<int, T> \$all\n * @ORM\\Column(type=\"string\")\n */",
        "annotation:<?php\n | doc-comment:/**\n *  | doc-tag:@template | doc-comment:  | type:T | doc-comment: of Model\n *  | doc-tag:@property-read | doc-comment:  | type:string | doc-comment:  | property:\$name | doc-comment:\n *  | doc-tag:@phpstan-param | doc-comment:  | type:list<T> | doc-comment:  | parameter:\$items | doc-comment:\n *  | doc-tag:@var | doc-comment:  | type:Collection<int, T> | doc-comment:  | variable:\$all | doc-comment:\n *  | doc-tag:@ORM\\Column | doc-comment:(type=\"string\")\n */",
    ],
    'php: tags in a plain comment, mid-line and in an e-mail address are not tags' => [
        'php',
        "<?php\n// @param int \$x\n/* @return int */\n/** Mail admin@example.com, see @param below. */",
        "annotation:<?php\n | comment:// @param int \$x | comment:/* @return int */ | doc-comment:/** Mail admin@example.com, see @param below. */",
    ],
    'js: JSDoc types in braces, optional names and links' => [
        'js',
        "/**\n * @param {string} name - the name\n * @param {number} [count=1] how many\n * @param {Object} options.timeout\n * @returns {Promise<void>} {@link Loader}\n * @typedef {Object} Point\n */",
        "doc-comment:/**\n *  | doc-tag:@param | doc-comment: { | type:string | doc-comment:}  | parameter:name | doc-comment: - the name\n *  | doc-tag:@param | doc-comment: { | type:number | doc-comment:} [ | parameter:count | doc-comment:=1] how many\n *  | doc-tag:@param | doc-comment: { | type:Object | doc-comment:}  | parameter:options.timeout | doc-comment:\n *  | doc-tag:@returns | doc-comment: { | type:Promise<void> | doc-comment:} { | doc-tag:@link | doc-comment:  | type:Loader | doc-comment:}\n *  | doc-tag:@typedef | doc-comment: { | type:Object | doc-comment:}  | type:Point | doc-comment:\n */",
    ],
    'ts: TSDoc without types' => [
        'ts',
        "/**\n * @param name - the name\n * @returns the greeting\n * @template T\n */",
        "doc-comment:/**\n *  | doc-tag:@param | doc-comment:  | parameter:name | doc-comment: - the name\n *  | doc-tag:@returns | doc-comment: the greeting\n *  | doc-tag:@template | doc-comment:  | type:T | doc-comment:\n */",
    ],
    'js: a tag in a line comment is not a tag' => [
        'js',
        "// @param {string} name\n/* @returns {void} */",
        'comment:// @param {string} name | comment:/* @returns {void} */',
    ],
    'java: Javadoc names, exceptions and links' => [
        'java',
        "/**\n * Loads it. {@link java.util.List#get(int) get}\n * @param path the path\n * @param <T> the element type\n * @return the value\n * @throws IOException if unreadable\n * @see Files\n */",
        "doc-comment:/**\n * Loads it. { | doc-tag:@link | doc-comment:  | type:java.util.List | doc-comment:#get(int) get}\n *  | doc-tag:@param | doc-comment:  | parameter:path | doc-comment: the path\n *  | doc-tag:@param | doc-comment: < | type:T | doc-comment:> the element type\n *  | doc-tag:@return | doc-comment: the value\n *  | doc-tag:@throws | doc-comment:  | type:IOException | doc-comment: if unreadable\n *  | doc-tag:@see | doc-comment:  | type:Files | doc-comment:\n */",
    ],
    'kotlin: KDoc parameters and properties' => [
        'kotlin',
        "/**\n * @param count the count\n * @property name the name\n * @throws IllegalStateException when closed\n */",
        "doc-comment:/**\n *  | doc-tag:@param | doc-comment:  | parameter:count | doc-comment: the count\n *  | doc-tag:@property | doc-comment:  | property:name | doc-comment: the name\n *  | doc-tag:@throws | doc-comment:  | type:IllegalStateException | doc-comment: when closed\n */",
    ],
    'scala: Scaladoc type parameters' => [
        'scala',
        "/** @tparam A the element\n *  @param xs the list\n */",
        "doc-comment:/**  | doc-tag:@tparam | doc-comment:  | type:A | doc-comment: the element\n *   | doc-tag:@param | doc-comment:  | parameter:xs | doc-comment: the list\n */",
    ],
    "r: roxygen2 tags in #' lines only" => [
        'r',
        "#' @param x A number.\n#' @return The sum.\n# @param y not documentation",
        "doc-comment:#'  | doc-tag:@param | doc-comment:  | parameter:x | doc-comment: A number. | doc-comment:#'  | doc-tag:@return | doc-comment: The sum. | comment:# @param y not documentation",
    ],
    'c: Doxygen commands with a backslash or an at sign, and directions' => [
        'c',
        "/**\n * \\brief Adds.\n * \\param[in] a the first\n * @param[out] b the second\n * \\return the sum\n */",
        "doc-comment:/**\n *  | doc-tag:\\brief | doc-comment: Adds.\n *  | doc-tag:\\param | doc-comment:[in]  | parameter:a | doc-comment: the first\n *  | doc-tag:@param | doc-comment:[out]  | parameter:b | doc-comment: the second\n *  | doc-tag:\\return | doc-comment: the sum\n */",
    ],
    'cpp: Doxygen line doc comments and exceptions' => [
        'cpp',
        "/// \\tparam T the type\n//! @throws std::bad_alloc on failure\n//// \\param not a doc comment\n// \\param not a doc comment",
        'doc-comment:///  | doc-tag:\\tparam | doc-comment:  | type:T | doc-comment: the type | doc-comment://!  | doc-tag:@throws | doc-comment:  | type:std::bad_alloc | doc-comment: on failure | comment://// \\param not a doc comment | comment:// \\param not a doc comment',
    ],
    'c: a backslash in the middle of a line is not a command' => [
        'c',
        '/** Reads C:\\temp and \\n escapes. */',
        'doc-comment:/** Reads C:\\temp and \\n escapes. */',
    ],
    'ruby: YARD tags in any comment, with types before or after the name' => [
        'ruby',
        "# @param name [String] the name\n# @param [Integer] count\n# @return [Array<String>, nil]\n# @raise [ArgumentError]\n# @!attribute [r] size",
        'comment:#  | doc-tag:@param | comment:  | parameter:name | comment: [ | type:String | comment:] the name | comment:#  | doc-tag:@param | comment: [ | type:Integer | comment:]  | parameter:count | comment:#  | doc-tag:@return | comment: [ | type:Array<String>, nil | comment:] | comment:#  | doc-tag:@raise | comment: [ | type:ArgumentError | comment:] | comment:#  | doc-tag:@!attribute | comment: [r] size',
    ],
    'ruby: an instance variable is not a tag' => [
        'ruby',
        "# @name holds it\n# see @param",
        'comment:# @name holds it | comment:# see @param',
    ],
    'csharp: XML documentation tags, parameter names and references' => [
        'csharp',
        "/// <summary>Adds <paramref name=\"a\"/>.</summary>\n/// <param name=\"a\">The first.</param>\n/// <typeparam name=\"T\">The type.</typeparam>\n/// <exception cref=\"ArgumentException\">When bad.</exception>",
        'doc-comment:///  | doc-tag:<summary> | doc-comment:Adds  | doc-tag:<paramref name=" | parameter:a | doc-tag:"/> | doc-comment:. | doc-tag:</summary> | doc-comment:///  | doc-tag:<param name=" | parameter:a | doc-tag:"> | doc-comment:The first. | doc-tag:</param> | doc-comment:///  | doc-tag:<typeparam name=" | type:T | doc-tag:"> | doc-comment:The type. | doc-tag:</typeparam> | doc-comment:///  | doc-tag:<exception cref=" | type:ArgumentException | doc-tag:"> | doc-comment:When bad. | doc-tag:</exception>',
    ],
    'csharp: generics and plain comments hold no XML tags' => [
        'csharp',
        "/// Returns a List<T> or a <b\n// <summary>not documentation</summary>\n//// <param name=\"x\">",
        'doc-comment:/// Returns a List<T> or a <b | comment:// <summary>not documentation</summary> | comment://// <param name="x">',
    ],
    'fsharp: XML documentation in triple-slash comments' => [
        'fsharp',
        "/// <summary>Adds.</summary>\n/// <param name=\"x\">The x.</param>\n//// <summary>not documentation</summary>",
        'doc-comment:///  | doc-tag:<summary> | doc-comment:Adds. | doc-tag:</summary> | doc-comment:///  | doc-tag:<param name=" | parameter:x | doc-tag:"> | doc-comment:The x. | doc-tag:</param> | comment://// <summary>not documentation</summary>',
    ],
    'swift: Swift Markup callouts' => [
        'swift',
        "/// Adds.\n/// - Parameter count: the count\n/// - Returns: the sum\n/// - throws: when full\n/**\n * - Note: block\n */",
        "doc-comment:/// Adds. | doc-comment:/// -  | doc-tag:Parameter | doc-comment:  | parameter:count | doc-comment:: the count | doc-comment:/// -  | doc-tag:Returns | doc-comment:: the sum | doc-comment:/// -  | doc-tag:throws | doc-comment:: when full | doc-comment:/**\n * -  | doc-tag:Note | doc-comment:: block\n */",
    ],
    "swift: a list item without a callout's colon is text" => [
        'swift',
        "/// - Note that it adds\n/// - Parameter: missing name\n// - Returns: not documentation",
        'doc-comment:/// - Note that it adds | doc-comment:/// -  | doc-tag:Parameter | doc-comment:: missing name | comment:// - Returns: not documentation',
    ],
    'rust, go, python and zig mark no doc tags' => [
        'rust',
        "/// @param x\n/// - Returns: y\n//! @return z",
        'doc-comment:/// @param x | doc-comment:/// - Returns: y | doc-comment://! @return z',
    ],
    'lua: LuaLS annotations name parameters, fields and types; a plain -- comment has no tags' => [
        'lua',
        "---@param name string the name\n---@field id integer\n---@return number\n-- @param x not a doc line",
        'doc-comment:--- | doc-tag:@param | doc-comment:  | parameter:name | doc-comment:  | type:string | doc-comment: the name | doc-comment:--- | doc-tag:@field | doc-comment:  | property:id | doc-comment:  | type:integer | doc-comment:--- | doc-tag:@return | doc-comment:  | type:number | comment:-- @param x not a doc line',
    ],
    'powershell: comment-based help keywords start a line, in block and line comments' => [
        'powershell',
        "<#\n.SYNOPSIS\nGreets.\n.PARAMETER Name\nWho.\n.EXAMPLE\nGreet -Name x\n#>\n# .PARAMETER Path\n# see .NET docs",
        "comment:<#\n | doc-tag:.SYNOPSIS | comment:\nGreets.\n | doc-tag:.PARAMETER | comment:  | parameter:Name | comment:\nWho.\n | doc-tag:.EXAMPLE | comment:\nGreet -Name x\n#> | comment:#  | doc-tag:.PARAMETER | comment:  | parameter:Path | comment:# see .NET docs",
    ],
]);

test('a comment with nothing to mark is written as one run', function (string $text, TokenKind $kind, ?DocDialect $dialect) {
    expect(comment_runs($text, $kind, $dialect))->toBe([[$kind, $text]]);
})->with([
    'no marker letters' => ['// increment the counter', TokenKind::Comment, null],
    'capitals that begin no marker' => ['// The Final Hour Begins', TokenKind::Comment, null],
    'an at sign in a plain comment' => ['// see @param', TokenKind::Comment, DocDialect::JsDoc],
    'an at sign mid-line in a doc comment' => ['/** mail a@b.c or see @param */', TokenKind::DocComment, DocDialect::PhpDoc],
    'an unknown XML tag' => ['/// a <T> and a <b', TokenKind::DocComment, DocDialect::XmlDoc],
]);

test('a marker next to bytes of a multi-byte character is part of a word', function () {
    expect(comment_tokens("// \u{e9}TODO TODO\u{e9} TODO"))->toBe("comment:// \u{e9}TODO TODO\u{e9}  | comment-marker:TODO");
});

test('a tag at the end of the comment, or a type that never closes, leaves the rest as the comment', function (DocDialect $dialect, string $text, string $expected) {
    expect(comment_tokens($text, TokenKind::DocComment, $dialect))->toBe($expected);
})->with([
    'jsdoc: an unclosed type' => [DocDialect::JsDoc, '/** @param {string name', 'doc-comment:/**  | doc-tag:@param | doc-comment: {string name'],
    'jsdoc: a type that closes on the next line' => [DocDialect::JsDoc, "/** @param {\n string} name */", "doc-comment:/**  | doc-tag:@param | doc-comment: {\n string} name */"],
    'phpdoc: a tag that ends the comment' => [DocDialect::PhpDoc, '/** @param', 'doc-comment:/**  | doc-tag:@param'],
    'yard: an unclosed type' => [DocDialect::Yard, '# @return [String', 'doc-comment:#  | doc-tag:@return | doc-comment: [String'],
    'doxygen: an unclosed direction' => [DocDialect::Doxygen, '/// \param[in a', 'doc-comment:///  | doc-tag:\param | doc-comment:[in a'],
    'xmldoc: a tag that does not close on its line' => [DocDialect::XmlDoc, "/// <param name=\"a\"\n/// >", "doc-comment:/// <param name=\"a\"\n/// >"],
]);

test('a doc dialect is a grammar option, validated like the others', function () {
    expect(new GrammarConfig(docTags: 'jsdoc')->docDialect)
        ->toBe(DocDialect::JsDoc)
        ->and(new GrammarConfig()->docDialect)
        ->toBeNull()
        ->and(GrammarConfig::fromArray(['docTags' => 'yard'])->docDialect)
        ->toBe(DocDialect::Yard)
        ->and(static fn () => new GrammarConfig(docTags: 'rdoc'))
        ->toThrow(InvalidGrammarConfigException::class, 'docTags')
        ->and(static fn () => GrammarConfig::fromArray(['docTags' => true]))
        ->toThrow(InvalidGrammarConfigException::class);
});

test('a dialect given to a declarative grammar applies to its doc comments only', function () {
    $grammar = new KeywordGrammar(new GrammarConfig(lineComments: ['--', '//'], docComment: ['/**', '*/'], docTags: 'javadoc'));
    $out = [];
    $collector = new class implements Renderer {
        /** @var list<string> */
        public array $runs = [];

        public function open(): void {}

        public function write(TokenKind $kind, string $text): void
        {
            if ($kind !== TokenKind::Plain) {
                $this->runs[] = $kind->value . ':' . $text;
            }
        }

        public function flush(): string
        {
            return '';
        }
    };
    $grammar->tokenize("/** @param a */\n-- @param b TODO", $collector);

    expect(implode(' | ', $collector->runs))
        ->toBe('doc-comment:/**  | doc-tag:@param | doc-comment:  | parameter:a | doc-comment: */ | comment:-- @param b  | comment-marker:TODO');
});

test('hostile comments stay linear in their length', function (?DocDialect $dialect, string $unit) {
    $kind = $dialect === null ? TokenKind::Comment : TokenKind::DocComment;
    $discard = new class implements Renderer {
        public function open(): void {}

        public function write(TokenKind $kind, string $text): void {}

        public function flush(): string
        {
            return '';
        }
    };
    $time = static function (string $text) use ($discard, $kind, $dialect): float {
        $start = hrtime(true);
        CommentScan::write($discard, $text, $kind, $dialect);

        return (hrtime(true) - $start) / 1e6;
    };

    // One comment on one line, 8x longer: linear ~8x, a rescan from every candidate 17x and up.
    $small = INF;
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $small = min($small, $time(str_repeat($unit, (int) (32_768 / strlen($unit)))));
    }
    $large = INF;
    for ($attempt = 0; $attempt < 6 && $large >= ($small * 12); $attempt++) {
        $large = min($large, $time(str_repeat($unit, (int) (262_144 / strlen($unit)))));
    }

    expect($large)->toBeLessThan($small * 12, "{$small} ms at 32 KB, {$large} ms at 256 KB");
})->with([
    'at signs' => [DocDialect::PhpDoc, '@'],
    'inline tag openers' => [DocDialect::JsDoc, '{@'],
    'tags with types that never close' => [DocDialect::JsDoc, '@param {{{{'],
    'tags on lines of their own' => [DocDialect::PhpDoc, "* @param array<int, \$a\n"],
    'markers with names that never close' => [null, 'TODO('],
    'markers glued together' => [null, 'TODOTODO '],
    'capitals' => [null, 'TT'],
    'doxygen backslashes' => [DocDialect::Doxygen, '\\'],
    'doxygen directions that never close' => [DocDialect::Doxygen, "\\param[in\n"],
    'yard types that never close' => [DocDialect::Yard, "# @param [a\n"],
    'xml tags that never close' => [DocDialect::XmlDoc, '<summary '],
    'swift bullets' => [DocDialect::SwiftMarkup, "- Parameter a\n"],
    'tags with no line break at all' => [DocDialect::PhpDoc, '* @param array<int, $a '],
    'doxygen directions with no line break at all' => [DocDialect::Doxygen, '\\param[in '],
    'yard types with no line break at all' => [DocDialect::Yard, '# @param [a '],
    'swift bullets with no line break at all' => [DocDialect::SwiftMarkup, '- Parameter a '],
    'markers in paths' => [null, '/TODO/'],
    'markers after slashes' => [null, '//TODO '],
    'luadoc tags' => [DocDialect::LuaDoc, '---@param a '],
    'luadoc tags with no line break at all' => [DocDialect::LuaDoc, '@param a b '],
    'powershell help keywords' => [DocDialect::PowerShell, "\n.PARAMETER "],
    'powershell dots' => [DocDialect::PowerShell, '.'],
]);
