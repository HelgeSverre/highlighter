<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\EmbeddedCode;
use HelgeSverre\Highlighter\Grammar\Grammar;
use HelgeSverre\Highlighter\Grammar\KeywordGrammar;
use HelgeSverre\Highlighter\Grammar\PhpLexer;
use HelgeSverre\Highlighter\Grammar\PlainLexer;
use HelgeSverre\Highlighter\Grammar\ShellLexer;
use HelgeSverre\Highlighter\Language\Configs;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run $grammar writes for $code, plain ones included, as [kind, text].
 *
 * @return list<array{TokenKind, string}>
 */
function embedded_runs(Grammar $grammar, string $code): array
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
    $grammar->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain runs $grammar writes for $code as "kind:text" joined by " | ". */
function embedded_tokens(Grammar $grammar, string $code): string
{
    $out = [];
    foreach (embedded_runs($grammar, $code) as [$kind, $text]) {
        if ($kind === TokenKind::Plain) {
            continue;
        }

        $out[] = $kind->value . ':' . $text;
    }

    return implode(' | ', $out);
}

test('a string that says what language it holds is read as that language', function (string $language, string $code, string $expected) {
    expect(tokens($language, $code))->toBe($expected);
})->with([
    'php: a heredoc labelled SQL is SQL, its interpolations PHP' => [
        'php',
        "<?php \$q = <<<SQL\n    SELECT name FROM users WHERE id = {\$id} AND role = '\$role'\n    SQL;",
        "annotation:<?php  | variable:\$q | operator:= | string:<<<SQL\n | keyword:SELECT | property:name | keyword:FROM | type:users | keyword:WHERE | property:id | operator:= | punctuation:{ | variable:\$id | punctuation:} | keyword:AND | property:role | operator:= | string:' | variable:\$role | string:' | string:    SQL | punctuation:;",
    ],
    'php: a nowdoc labelled HTML is HTML, with no interpolation' => [
        'php',
        "<?php \$h = <<<'HTML'\n<b class=\"x\">\$name</b>\nHTML;",
        "annotation:<?php  | variable:\$h | operator:= | string:<<<'HTML'\n | punctuation:< | tag:b | attr-name:class | operator:= | attr-value:\"x\" | punctuation:> | punctuation:< | punctuation:/ | tag:b | punctuation:> | string:HTML | punctuation:;",
    ],
    'php: a quoted label is a label' => [
        'php',
        "<?php \$j = <<<\"JSON\"\n{\"a\": \$n}\nJSON;",
        "annotation:<?php  | variable:\$j | operator:= | string:<<<\"JSON\"\n | punctuation:{ | property:\"a\" | operator:: | variable:\$n | punctuation:} | string:JSON | punctuation:;",
    ],
    'php: the label is matched in any case, against ids and aliases' => [
        'php',
        "<?php \$g = <<<gql\nquery { me }\ngql;",
        "annotation:<?php  | variable:\$g | operator:= | string:<<<gql\n | keyword:query | punctuation:{ | punctuation:} | string:gql | punctuation:;",
    ],
    'php: an unknown label stays a string' => [
        'php',
        "<?php \$t = <<<EOT\nSELECT 1\nEOT;",
        "annotation:<?php  | variable:\$t | operator:= | string:<<<EOT\n | string:SELECT 1\n | string:EOT | punctuation:;",
    ],
    'php: an unterminated heredoc runs to the end as code' => [
        'php',
        "<?php \$q = <<<SQL\nSELECT 1",
        "annotation:<?php  | variable:\$q | operator:= | string:<<<SQL\n | keyword:SELECT | number:1",
    ],
    'php: the pattern of a preg call is a regex' => [
        'php',
        '<?php preg_match(\'/^(\\d+)-[a-z]+$/i\', $s);',
        'annotation:<?php  | function:preg_match | punctuation:( | string:\'/ | keyword:^ | punctuation:( | string-escape:\\d | operator:+ | punctuation:) | punctuation:[ | operator:- | punctuation:] | operator:+ | keyword:$ | string:/i\' | punctuation:, | variable:$s | punctuation:) | punctuation:;',
    ],
    'php: other delimiters and brackets' => [
        'php',
        '<?php preg_replace(\'#a+#\', \'b\', $s); preg_split(\'{\\s+}\', $s);',
        'annotation:<?php  | function:preg_replace | punctuation:( | string:\'# | operator:+ | string:#\' | punctuation:, | string:\'b\' | punctuation:, | variable:$s | punctuation:) | punctuation:; | function:preg_split | punctuation:( | string:\'{ | string-escape:\\s | operator:+ | string:}\' | punctuation:, | variable:$s | punctuation:) | punctuation:;',
    ],
    'php: preg_quote, later arguments and other calls keep their strings' => [
        'php',
        '<?php preg_quote(\'/a/\'); preg_match($p, \'/a/\'); strlen(\'/a/\'); preg_match("/$x/", $s);',
        'annotation:<?php  | function:preg_quote | punctuation:( | string:\'/a/\' | punctuation:) | punctuation:; | function:preg_match | punctuation:( | variable:$p | punctuation:, | string:\'/a/\' | punctuation:) | punctuation:; | function:strlen | punctuation:( | string:\'/a/\' | punctuation:) | punctuation:; | function:preg_match | punctuation:( | string:" | string:/ | variable:$x | string:/ | string:" | punctuation:, | variable:$s | punctuation:) | punctuation:;',
    ],
    'php: a string that is not a delimited pattern stays a string' => [
        'php',
        '<?php preg_match(\'abc\', $s); preg_match(\'/a/x y\', $s);',
        'annotation:<?php  | function:preg_match | punctuation:( | string:\'abc\' | punctuation:, | variable:$s | punctuation:) | punctuation:; | function:preg_match | punctuation:( | string:\'/a/x y\' | punctuation:, | variable:$s | punctuation:) | punctuation:;',
    ],
    'js: a tagged template is code in its tag\'s language, its interpolations JavaScript' => [
        'js',
        'const q = sql`SELECT * FROM t WHERE id = ${id}`;',
        'keyword:const | operator:= | string:` | keyword:SELECT | operator:* | keyword:FROM | type:t | keyword:WHERE | property:id | operator:= | punctuation:${ | punctuation:} | string:` | punctuation:;',
    ],
    'js: an unknown tag leaves a template string' => [
        'js',
        'const s = foo`SELECT ${a}`; const t = `SELECT 1`;',
        'keyword:const | operator:= | string:`SELECT  | punctuation:${ | punctuation:} | string:` | punctuation:; | keyword:const | operator:= | string:`SELECT 1` | punctuation:;',
    ],
    'js: a member of a tag and a call of one' => [
        'js',
        "const A = styled.div`color: red;`;\nconst B = styled(Button)`margin: 0;`;\nconst C = styled.div.attrs({})`color: red;`;",
        'keyword:const | type:A | operator:= | punctuation:. | property:div | string:` | property:color | punctuation:: | constant:red | punctuation:; | string:` | punctuation:; | keyword:const | type:B | operator:= | function:styled | punctuation:( | type:Button | punctuation:) | string:` | property:margin | punctuation:: | number:0 | punctuation:; | string:` | punctuation:; | keyword:const | type:C | operator:= | punctuation:. | property:div | punctuation:. | function:attrs | punctuation:( | punctuation:{ | punctuation:} | punctuation:) | string:`color: red;` | punctuation:;',
    ],
    'js: a tag that is itself a member' => [
        'js',
        'Prisma.sql`SELECT 1`; db.query`SELECT 1`;',
        'type:Prisma | punctuation:. | property:sql | string:` | keyword:SELECT | number:1 | string:` | punctuation:; | punctuation:. | property:query | string:`SELECT 1` | punctuation:;',
    ],
    'js: css, html, svg, gql and keyframes' => [
        'js',
        'css`a { color: red }`; html`<p>${x}</p>`; svg`<circle r="1"/>`; gql`query { me }`; keyframes`from { opacity: 0 }`;',
        'string:` | tag:a | punctuation:{ | property:color | punctuation:: | constant:red | punctuation:} | string:` | punctuation:; | string:` | punctuation:< | tag:p | punctuation:> | punctuation:${ | punctuation:} | punctuation:< | punctuation:/ | tag:p | punctuation:> | string:` | punctuation:; | string:` | punctuation:< | tag:circle | attr-name:r | operator:= | attr-value:"1" | punctuation:/ | punctuation:> | string:` | punctuation:; | string:` | keyword:query | punctuation:{ | punctuation:} | string:` | punctuation:; | string:` | type:from | punctuation:{ | property:opacity | punctuation:: | number:0 | punctuation:} | string:` | punctuation:;',
    ],
    'js: a comment naming the language tags the template after it' => [
        'js',
        'const a = /* html */ `<p>${x}</p>`; const b = /*sql*/`SELECT 1`; const c = /* nope */ `x`; const d = /* html */ \'x\';',
        'keyword:const | operator:= | comment:/* html */ | string:` | punctuation:< | tag:p | punctuation:> | punctuation:${ | punctuation:} | punctuation:< | punctuation:/ | tag:p | punctuation:> | string:` | punctuation:; | keyword:const | operator:= | comment:/*sql*/ | string:` | keyword:SELECT | number:1 | string:` | punctuation:; | keyword:const | operator:= | comment:/* nope */ | string:`x` | punctuation:; | keyword:const | operator:= | comment:/* html */ | string:\'x\' | punctuation:;',
    ],
    'js: a regex literal is a pattern; a division is not' => [
        'js',
        'const r = /^[a-z]+\\d*$/gi; const d = a / b / c;',
        'keyword:const | operator:= | string:/ | keyword:^ | punctuation:[ | operator:- | punctuation:] | operator:+ | string-escape:\\d | operator:* | keyword:$ | string:/gi | punctuation:; | keyword:const | operator:= | operator:/ | operator:/ | punctuation:;',
    ],
    'ts: tags work in TypeScript too' => [
        'ts',
        'const q: string = sql`SELECT ${n as number}`;',
        'keyword:const | property:q | operator:: | type:string | operator:= | string:` | keyword:SELECT | punctuation:${ | keyword:as | type:number | punctuation:} | string:` | punctuation:;',
    ],
    'ruby: a heredoc labelled SQL is SQL, its interpolations Ruby' => [
        'ruby',
        "q = <<~SQL\n  SELECT * FROM t WHERE id = #{id}\nSQL\nputs q",
        "operator:= | string:<<~SQL | string:\n | keyword:SELECT | operator:* | keyword:FROM | type:t | keyword:WHERE | property:id | operator:= | punctuation:#{ | punctuation:} | string:SQL | function:puts",
    ],
    'ruby: a quoted label does not interpolate' => [
        'ruby',
        "q = <<~'SQL'\n  SELECT '#{x}'\nSQL",
        "operator:= | string:<<~'SQL' | string:\n | keyword:SELECT | string:'#{x}' | string:SQL",
    ],
    'ruby: an unknown label stays a string' => [
        'ruby',
        "q = <<-EOF\n  SELECT 1\nEOF",
        "operator:= | string:<<-EOF | string:\n  SELECT 1\nEOF",
    ],
    'ruby: regex literals and %r are patterns' => [
        'ruby',
        'a =~ /^\\d+$/ && b =~ %r{^/a/}i',
        'operator:=~ | string:/ | keyword:^ | string-escape:\\d | operator:+ | keyword:$ | string:/ | operator:&& | operator:=~ | string:%r{ | keyword:^ | string:}i',
    ],
    'bash: a heredoc named after a language is that language, its expansions shell' => [
        'bash',
        "psql <<SQL\nSELECT * FROM \$TABLE WHERE id = \$(cat id);\nSQL\necho done",
        'function:psql | operator:<< | string:SQL | keyword:SELECT | operator:* | keyword:FROM | variable:$TABLE | keyword:WHERE | property:id | operator:= | punctuation:$( | function:cat | punctuation:) | punctuation:; | string:SQL | function:echo',
    ],
    'bash: a quoted delimiter has no expansions' => [
        'bash',
        "python3 <<'PY'\nprint(\"\$HOME\")\nPY",
        'function:python3 | operator:<< | string:\'PY\' | function:print | punctuation:( | string:"$HOME" | punctuation:) | string:PY',
    ],
    'bash: an unknown delimiter stays a string' => [
        'bash',
        "cat <<-EOF\n\thi \$x\n\tEOF",
        "function:cat | operator:<<- | string:EOF | string:\thi  | variable:\$x | string:\n\tEOF",
    ],
    'bash: an unterminated heredoc runs to the end as code' => [
        'bash',
        "psql <<SQL\nSELECT 1",
        'function:psql | operator:<< | string:SQL | keyword:SELECT | number:1',
    ],
    'dockerfile: a heredoc file named after a language, and one fed to a command' => [
        'dockerfile',
        "COPY <<JSON /etc/app.json\n{\"a\": 1}\nJSON\nRUN python3 <<PY\nprint(1)\nPY",
        'keyword:COPY | operator:<< | string:JSON | punctuation:{ | property:"a" | operator:: | number:1 | punctuation:} | string:JSON | keyword:RUN | function:python3 | operator:<< | string:PY | function:print | punctuation:( | number:1 | punctuation:) | string:PY',
    ],
    'dockerfile: an unknown tag stays a string' => [
        'dockerfile',
        "COPY <<EOF /x\nSELECT 1\nEOF",
        "keyword:COPY | operator:<< | string:EOF | string:SELECT 1\nEOF",
    ],
    'kotlin: a language comment makes the next string code' => [
        'kotlin',
        "// language=SQL\nval q = \"\"\"SELECT * FROM t WHERE id = \${id}\"\"\"",
        'comment:// language=SQL | keyword:val | operator:= | string:""" | keyword:SELECT | operator:* | keyword:FROM | type:t | keyword:WHERE | property:id | operator:= | punctuation:${ | punctuation:} | string:"""',
    ],
    'java: a language comment before a text block' => [
        'java',
        "// language=JSON\nString j = \"\"\"\n    {\"a\": 1}\n    \"\"\";",
        'comment:// language=JSON | type:String | operator:= | string:""" | punctuation:{ | property:"a" | operator:: | number:1 | punctuation:} | string:""" | punctuation:;',
    ],
    'kotlin: a language comment reaches one line only, and an unknown language none' => [
        'kotlin',
        "// language=SQL\n\nval q = \"SELECT 1\"\n// language=COBOL\nval r = \"SELECT 1\"",
        'comment:// language=SQL | keyword:val | operator:= | string:"SELECT 1" | comment:// language=COBOL | keyword:val | operator:= | string:"SELECT 1"',
    ],
    'scala: an interpolator that names a language' => [
        'scala',
        'val q = sql"SELECT * FROM t WHERE id = $id"; val s = s"SELECT $x"',
        'keyword:val | operator:= | string:" | keyword:SELECT | operator:* | keyword:FROM | type:t | keyword:WHERE | property:id | operator:= | variable:$id | string:" | punctuation:; | keyword:val | operator:= | string:"SELECT  | variable:$x | string:"',
    ],
    'python: the pattern of a re call is a regex' => [
        'python',
        "R = re.compile(r\"^(?P<name>\\w+)\$\")\nre.sub(r\"\\s+\", r\" \", s)",
        'type:R | operator:= | punctuation:. | function:compile | punctuation:( | string:r" | keyword:^ | punctuation:( | annotation:?P< | property:name | annotation:> | string-escape:\\w | operator:+ | punctuation:) | keyword:$ | string:" | punctuation:) | punctuation:. | function:sub | punctuation:( | string:r" | string-escape:\\s | operator:+ | string:" | punctuation:, | string:r" " | punctuation:, | punctuation:)',
    ],
    'python: other calls and later arguments keep their strings' => [
        'python',
        "x = compile(r\"^a\$\")\ny = re.compile(pattern)\nz = re.split(sep, r\"a+\")",
        'operator:= | function:compile | punctuation:( | string:r"^a$" | punctuation:) | operator:= | punctuation:. | function:compile | punctuation:( | punctuation:) | operator:= | punctuation:. | function:split | punctuation:( | punctuation:, | string:r"a+" | punctuation:)',
    ],
    'go: the pattern of a regexp call is a regex' => [
        'go',
        'var r = regexp.MustCompile(`^\\d+$`)',
        'keyword:var | operator:= | punctuation:. | function:MustCompile | punctuation:( | string:` | keyword:^ | string-escape:\\d | operator:+ | keyword:$ | string:` | punctuation:)',
    ],
    'rust: the pattern of Regex::new is a regex' => [
        'rust',
        'let r = Regex::new(r"^\\d+$").unwrap();',
        'keyword:let | operator:= | type:Regex | operator::: | function:new | punctuation:( | string:r" | keyword:^ | string-escape:\\d | operator:+ | keyword:$ | string:" | punctuation:) | punctuation:. | function:unwrap | punctuation:( | punctuation:) | punctuation:;',
    ],
    'php: a heredoc of PHP in PHP' => [
        'php',
        "<?php \$c = <<<'PHP'\nfunction f(\$a) { return \$a; }\nPHP;",
        "annotation:<?php  | variable:\$c | operator:= | string:<<<'PHP'\n | keyword:function | function-definition:f | punctuation:( | parameter:\$a | punctuation:) | punctuation:{ | keyword:return | variable:\$a | punctuation:; | punctuation:} | string:PHP | punctuation:;",
    ],
    'ruby: a heredoc of Ruby in Ruby, with SQL in it' => [
        'ruby',
        "code = <<~RUBY\n  def a = <<~SQL\n    SELECT 1\n  SQL\nRUBY\nputs code",
        "operator:= | string:<<~RUBY | string:\n | keyword:def | function-definition:a | operator:= | string:<<~SQL | string:\n | keyword:SELECT | number:1 | string:  SQL | string:RUBY | function:puts",
    ],
    'bash: a heredoc of shell in shell, with SQL in it' => [
        'bash',
        "bash <<SH\ncat <<SQL\nSELECT 1\nSQL\necho \$x\nSH\necho done",
        'function:bash | operator:<< | string:SH | function:cat | operator:<< | string:SQL | keyword:SELECT | number:1 | string:SQL | function:echo | variable:$x | string:SH | function:echo',
    ],
    'js: an interpolation keeps the markup around it in context' => [
        'js',
        'html`<a href="${url}" class="x">${label}</a>`',
        'string:` | punctuation:< | tag:a | attr-name:href | operator:= | attr-value:" | punctuation:${ | punctuation:} | attr-value:" | attr-name:class | operator:= | attr-value:"x" | punctuation:> | punctuation:${ | punctuation:} | punctuation:< | punctuation:/ | tag:a | punctuation:> | string:`',
    ],
    'php: two levels deep, Ruby in PHP and SQL in that' => [
        'php',
        "<?php \$rb = <<<'RUBY'\nq = <<~SQL\n  SELECT 1\nSQL\nRUBY;",
        "annotation:<?php  | variable:\$rb | operator:= | string:<<<'RUBY'\n | operator:= | string:<<~SQL | string:\n | keyword:SELECT | number:1 | string:SQL | string:RUBY | punctuation:;",
    ],
    'php: a Markdown heredoc and an INI one, by alias' => [
        'php',
        "<?php \$m = <<<MD\n# Title\nMD;\n\$c = <<<CONF\n[db]\nhost = x\nCONF;",
        "annotation:<?php  | variable:\$m | operator:= | string:<<<MD\n | keyword:# Title | string:MD | punctuation:; | variable:\$c | operator:= | string:<<<CONF\n | punctuation:[ | type:db | punctuation:] | property:host | operator:= | string:x | string:CONF | punctuation:;",
    ],
    'php: the patterns of preg_grep and preg_filter' => [
        'php',
        "<?php preg_grep('/^a+\$/', \$xs); preg_filter('#\\d#', 'x', \$s);",
        "annotation:<?php  | function:preg_grep | punctuation:( | string:'/ | keyword:^ | operator:+ | keyword:\$ | string:/' | punctuation:, | variable:\$xs | punctuation:) | punctuation:; | function:preg_filter | punctuation:( | string:'# | string-escape:\\d | string:#' | punctuation:, | string:'x' | punctuation:, | variable:\$s | punctuation:) | punctuation:;",
    ],
    'js: createGlobalStyle and injectGlobal hold CSS' => [
        'js',
        'const G = createGlobalStyle`body { color: red; }`; injectGlobal`a { b: c }`;',
        'keyword:const | type:G | operator:= | string:` | tag:body | punctuation:{ | property:color | punctuation:: | constant:red | punctuation:; | punctuation:} | string:` | punctuation:; | string:` | tag:a | punctuation:{ | property:b | punctuation:: | punctuation:} | string:` | punctuation:;',
    ],
    'rust: RegexBuilder::new, and Regex::new behind a path' => [
        'rust',
        'let r = RegexBuilder::new(r"\\d+").build(); let s = regex::Regex::new(r"a+");',
        'keyword:let | operator:= | type:RegexBuilder | operator::: | function:new | punctuation:( | string:r" | string-escape:\\d | operator:+ | string:" | punctuation:) | punctuation:. | function:build | punctuation:( | punctuation:) | punctuation:; | keyword:let | operator:= | type:regex | operator::: | type:Regex | operator::: | function:new | punctuation:( | string:r" | operator:+ | string:" | punctuation:) | punctuation:;',
    ],
    'go: the pattern of regexp.MatchString' => [
        'go',
        'ok, _ := regexp.MatchString(`\\d+`, s)',
        'punctuation:, | operator::= | punctuation:. | function:MatchString | punctuation:( | string:` | string-escape:\\d | operator:+ | string:` | punctuation:, | punctuation:)',
    ],
    'python: a pattern on the line after the parenthesis' => [
        'python',
        "p = re.compile(\n    r\"^\\d+\$\",\n)",
        'operator:= | punctuation:. | function:compile | punctuation:( | string:r" | keyword:^ | string-escape:\\d | operator:+ | keyword:$ | string:" | punctuation:, | punctuation:)',
    ],
    'js: a template in an interpolation of a template is code, one in a third level a string' => [
        'js',
        'q = sql`a ${b ? sql`c ${d ? sql`e` : f}` : g}`',
        'operator:= | string:` | property:a | punctuation:${ | operator:? | string:` | property:c | punctuation:${ | operator:? | string:`e` | operator:: | punctuation:} | string:` | operator:: | punctuation:} | string:`',
    ],
    'php: no deeper, so a regex in JavaScript in Ruby in PHP stays a string' => [
        'php',
        "<?php \$rb = <<<'RUBY'\nj = <<~JS\n  const r = /a+/;\nJS\nRUBY;",
        "annotation:<?php  | variable:\$rb | operator:= | string:<<<'RUBY'\n | operator:= | string:<<~JS | string:\n | keyword:const | operator:= | string:/a+/ | punctuation:; | string:JS | string:RUBY | punctuation:;",
    ],
]);

test('a renderer that throws inside embedded code leaves the nesting as it was', function () {
    $languages = new LanguageRegistry();
    $throwing = new class implements Renderer {
        public function open(): void {}

        public function write(TokenKind $kind, string $text): void
        {
            if ($kind === TokenKind::Keyword) {
                throw new RuntimeException('renderer failed');
            }
        }

        public function flush(): string
        {
            return '';
        }
    };
    $js = $languages->get('js');

    expect(static fn () => $js->tokenize('q = sql`a ${sql`SELECT 1`}`', $throwing))->toThrow(RuntimeException::class);
    expect(static fn () => $languages->get('php')->tokenize("<?php \$a = <<<SQL\nSELECT 1\nSQL;", $throwing))->toThrow(RuntimeException::class);

    expect(EmbeddedCode::grammar($languages, 'sql'))->not->toBeNull();
    expect(embedded_tokens($js, 'q = sql`a ${sql`b`}`'))->toBe('operator:= | string:` | property:a | punctuation:${ | string:` | property:b | string:` | punctuation:} | string:`');
    expect(embedded_tokens($languages->get('php'), "<?php \$a = <<<SQL\nSELECT 1\nSQL;"))
        ->toBe("annotation:<?php  | variable:\$a | operator:= | string:<<<SQL\n | keyword:SELECT | number:1 | string:SQL | punctuation:;");
});

test('without a registry every such string stays a string', function () {
    expect(embedded_tokens(new KeywordGrammar(Configs::javascript()), 'sql`SELECT 1`; /^a+$/'))->toBe('string:`SELECT 1` | punctuation:; | string:/^a+$/');
    expect(embedded_tokens(new PhpLexer(), "<?php \$q = <<<SQL\nSELECT 1\nSQL;"))
        ->toBe("annotation:<?php  | variable:\$q | operator:= | string:<<<SQL\n | string:SELECT 1\n | string:SQL | punctuation:;");
    expect(embedded_tokens(new ShellLexer(), "psql <<SQL\nSELECT 1\nSQL"))->toBe("function:psql | operator:<< | string:SQL | string:SELECT 1\nSQL");
});

test('a language is found by id or alias in any case, and an unknown one stays unknown', function () {
    $languages = new LanguageRegistry();

    expect(EmbeddedCode::grammar($languages, 'SQL'))->toBe($languages->get('sql'));
    expect(EmbeddedCode::grammar($languages, 'gql'))->toBe($languages->get('graphql'));
    expect(EmbeddedCode::grammar($languages, 'EOF'))->toBeNull();
    expect(EmbeddedCode::grammar($languages, ''))->toBeNull();
    expect(EmbeddedCode::grammar(null, 'sql'))->toBeNull();
});

test('replacing a grammar on a registry takes effect in embedded strings too', function () {
    $languages = new LanguageRegistry();
    $php = $languages->get('php');
    $code = "<?php \$q = <<<'SQL'\nSELECT 1\nSQL;";

    expect(embedded_tokens($php, $code))->toContain('keyword:SELECT');

    $languages->register('sql', new PlainLexer());

    expect(EmbeddedCode::grammar($languages, 'sql'))->toBeNull();
    expect(embedded_tokens($php, $code))->not->toContain('keyword:SELECT')->toContain("string:SELECT 1\n");
});

test('embedded strings stay lossless, with no empty runs, on hostile input', function (string $language) {
    $atoms = [
        "<<<SQL\n",
        "<<<'HTML'\n",
        "SQL;\n",
        "<<~SQL\n",
        "<<SQL\n",
        "<<'PY'\n",
        "SQL\n",
        "PY\n",
        "\n",
        '{$',
        '${',
        '#{',
        '$(',
        '}',
        ')',
        '$x',
        '`',
        'sql`',
        'html`',
        'styled.div`',
        'styled(a)`',
        '/* html */ `',
        '/',
        '/[',
        ']',
        '\\',
        '"',
        "'",
        '"""',
        "// language=SQL\n",
        '/* language=JSON */',
        're.compile(r"',
        "preg_match('/",
        'regexp.MustCompile(`',
        'Regex::new(r"',
        '%r{',
        'sql"',
        "COPY <<JSON /a\n",
        "JSON\n",
        '<script>',
        '</script>',
        'a',
        ' ',
        "\xc3\xa9",
        "\xff",
    ];
    $grammar = new LanguageRegistry()->get($language);
    mt_srand(7);
    for ($i = 0; $i < 300; $i++) {
        $code = '';
        for ($n = mt_rand(1, 24); $n > 0; $n--) {
            $code .= $atoms[mt_rand(0, count($atoms) - 1)];
        }
        $runs = embedded_runs($grammar, $code);

        expect(implode('', array_column($runs, 1)))->toBe($code);
        expect(array_filter($runs, static fn (array $run): bool => $run[1] === ''))->toBe([]);
    }
})->with(['php', 'js', 'ts', 'jsx', 'ruby', 'bash', 'dockerfile', 'kotlin', 'java', 'scala', 'python', 'go', 'rust', 'hcl', 'html', 'markdown', 'blade']);

test('adversarial embedded strings scale linearly', function (string $language, string $prefix, string $unit, int $size = 8_192) {
    $grammar = new LanguageRegistry()->get($language);
    $discard = new class implements Renderer {
        public function open(): void {}

        public function write(TokenKind $kind, string $text): void {}

        public function flush(): string
        {
            return '';
        }
    };

    // Best of three, so a busy machine does not turn into a false alarm.
    $time = static function (string $input) use ($grammar, $discard): float {
        $best = INF;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $start = hrtime(true);
            $grammar->tokenize($input, $discard);
            $best = min($best, (hrtime(true) - $start) / 1e6);
        }

        return $best;
    };

    // 4x the input: linear work takes ~4x the time, quadratic ~16x.
    $small = $time($prefix . str_repeat($unit, (int) ($size / strlen($unit))));
    $large = $time($prefix . str_repeat($unit, (int) ((4 * $size) / strlen($unit))));

    expect($large)->toBeLessThan(max(1.0, $small * 10), "{$language}: {$small} ms at {$size} bytes, {$large} ms at four times that");
})->with([
    'php: a 256 KB heredoc of ${' => ['php', "<?php \$q = <<<SQL\n", '${', 65_536],
    'js: a 256 KB tagged template of ${' => ['js', 'q = sql`', '${', 65_536],
    'ruby: a 256 KB heredoc of #{' => ['ruby', "q = <<~SQL\n", '#{', 65_536],
    'bash: a 256 KB heredoc of ${' => ['bash', "psql <<SQL\n", '${', 65_536],
    'bash: a heredoc of $(' => ['bash', "psql <<SQL\n", '$('],
    'js: nested tagged templates' => ['js', 'q = ', 'sql`${'],
    'scala: nested interpolators' => ['scala', 'q = ', 'sql"${'],
    'php: unterminated heredocs with a language' => ['php', '<?php ', "\$a = <<<SQL\n"],
    'ruby: unterminated heredocs with a language' => ['ruby', '', "x = <<~SQL\n"],
    'ruby: heredoc openers on one line' => ['ruby', 'f(', '<<~SQL, '],
    'bash: unterminated heredocs with a language' => ['bash', '', "psql <<SQL\n"],
    'bash: heredoc openers on one line' => ['bash', 'cat ', '<<SQL '],
    'dockerfile: unterminated heredoc files with a language' => ['dockerfile', '', "COPY <<JSON /a\n"],
    'js: a regex literal of [' => ['js', 'x = /', '['],
    'js: regex literals' => ['js', '', 'x = /[/]/;'],
    'ruby: a %r literal of [' => ['ruby', 'x = %r{', '['],
    'js: comments naming a language' => ['js', '', 'a = /* html */ `'],
    'js: calls before templates' => ['js', '', ')`'],
    'kotlin: language comments' => ['kotlin', '', "// language=SQL\n"],
    'python: unclosed patterns' => ['python', '', 're.compile(r"['],
    'php: unclosed patterns' => ['php', '<?php ', "preg_match('/["],
]);

test('signals that look to the end of their line scale linearly on one line with no line break at all', function (string $language, string $prefix, string $unit) {
    $grammar = new LanguageRegistry()->get($language);
    $discard = new class implements Renderer {
        public function open(): void {}

        public function write(TokenKind $kind, string $text): void {}

        public function flush(): string
        {
            return '';
        }
    };
    $time = static function (string $input) use ($grammar, $discard): float {
        $start = hrtime(true);
        $grammar->tokenize($input, $discard);

        return (hrtime(true) - $start) / 1e6;
    };

    // A search for a line break runs at memchr speed, so one repeated from every signal hides
    // below 64 KB behind the linear work. 8x the input: linear ~8x, quadratic 17x and up.
    $small = INF;
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $small = min($small, $time($prefix . str_repeat($unit, (int) (65_536 / strlen($unit)))));
    }
    $large = INF;
    for ($attempt = 0; $attempt < 6 && $large >= ($small * 12); $attempt++) {
        $large = min($large, $time($prefix . str_repeat($unit, (int) (524_288 / strlen($unit)))));
    }

    expect($large)->toBeLessThan($small * 12, "{$language}: {$small} ms at 64 KB, {$large} ms at 512 KB");
})->with([
    'kotlin: language comments' => ['kotlin', '', '/* language=SQL */ '],
    'java: language comments' => ['java', '', '/* language=SQL */ '],
    'ruby: heredoc openers' => ['ruby', 'f(', '<<~SQL, '],
    'bash: heredoc openers' => ['bash', 'cat ', '<<SQL '],
    'dockerfile: heredoc files' => ['dockerfile', '', 'COPY <<JSON /a '],
    'python: unclosed patterns' => ['python', '', 're.compile(r"['],
    'rust: unclosed patterns behind a path' => ['rust', '', 'regex::Regex::new(r"['],
    'php: unclosed patterns' => ['php', '<?php ', "preg_match('/["],
]);
