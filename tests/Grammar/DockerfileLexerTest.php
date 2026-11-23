<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Grammar\DockerfileLexer;
use HelgeSverre\Highlighter\Grammar\Grammar;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\TokenKind;

/**
 * Every run the Dockerfile lexer emits for $code, plain ones included, as "kind:text".
 *
 * @return list<string>
 */
function dockerfile_runs(string $code, ?LanguageRegistry $languages): array
{
    $collector = new class implements Renderer {
        /** @var list<string> */
        public array $runs = [];

        public function open(): void {}

        public function write(TokenKind $kind, string $text): void
        {
            $this->runs[] = $kind->value . ':' . $text;
        }

        public function flush(): string
        {
            return '';
        }
    };
    new DockerfileLexer($languages)->tokenize($code, $collector);

    return $collector->runs;
}

/** The non-plain tokens of $code as "kind:text" joined by " | ", with shell text tokenized as bash. */
function dockerfile_tokens(string $code): string
{
    $runs = dockerfile_runs($code, new LanguageRegistry());

    return implode(' | ', array_filter($runs, static fn (string $run): bool => ! str_starts_with($run, 'plain:')));
}

test('dockerfile tokenizes', function (string $code, string $expected) {
    expect(dockerfile_tokens($code))->toBe($expected);
})->with([
    'a comment or a parser directive takes its line; a # inside a word is not a comment' => [
        "# syntax=docker/dockerfile:1\n  # indented\nWORKDIR /a#b",
        'comment:# syntax=docker/dockerfile:1 | comment:# indented | keyword:WORKDIR',
    ],
    'instruction keywords are recognized in any case' => [
        "from alpine\nRun ls\nMAINTAINER Jo <jo@example.com>\nSTOPSIGNAL SIGTERM\nUSER app\nWORKDIR /srv",
        'keyword:from | string:alpine | keyword:Run | function:ls | keyword:MAINTAINER | keyword:STOPSIGNAL | keyword:USER | keyword:WORKDIR',
    ],
    'a line that does not start with an instruction is plain' => [
        "FROMAGE x\nbogus RUN ls\nRUNx\n[\"a\"]",
        '',
    ],
    'FROM: the image is a string, AS a keyword in any case, the stage name a type' => [
        "FROM --platform=\$BUILDPLATFORM node:\${NODE}-alpine AS builder\nFROM builder as final\nFROM scratch",
        'keyword:FROM | property:--platform | operator:= | variable:$BUILDPLATFORM | string:node: | variable:${NODE} | string:-alpine | keyword:AS | type:builder | keyword:FROM | string:builder | keyword:as | type:final | keyword:FROM | string:scratch',
    ],
    'options after the instruction: the flag is a property, its value a string' => [
        "COPY --from=builder --chown=app:app /a /b\nRUN --mount=type=cache,target=/root/.cache --network=none make\nADD --keep-git-dir https://example.com/x.git /x",
        'keyword:COPY | property:--from | operator:= | string:builder | property:--chown | operator:= | string:app:app | keyword:RUN | property:--mount | operator:= | string:type=cache,target=/root/.cache | property:--network | operator:= | string:none | function:make | keyword:ADD | property:--keep-git-dir',
    ],
    'RUN and the shell form of CMD and ENTRYPOINT are shell, across continued lines' => [
        "RUN apt-get update && \\\n    apt-get install -y curl\nCMD echo \"\$HOME\"\nENTRYPOINT exec server",
        "keyword:RUN | function:apt-get | operator:&& | string-escape:\\\n | function:apt-get | property:-y | keyword:CMD | function:echo | string:\" | variable:\$HOME | string:\" | keyword:ENTRYPOINT | function:exec",
    ],
    'comment lines inside a continued instruction stay comments and do not end the command' => [
        "RUN apk add \\\n    # tools\n    curl \\\n# more\n    git\nENV A=1 \\\n    # why\n    B=2\nUSER app",
        "keyword:RUN | function:apk | string-escape:\\\n | comment:# tools | string-escape:\\\n | comment:# more | keyword:ENV | variable:A | operator:= | string:1 | comment:# why | variable:B | operator:= | string:2 | keyword:USER",
    ],
    'the exec form is a JSON array; a command that merely starts with a bracket is shell' => [
        "CMD [\"node\", \"server.js\"]\nENTRYPOINT [ \"/init\" ]\nRUN [\"sh\", \"-c\", \"echo \\\"hi\\\"\"]\nSHELL [\"pwsh\", \"-c\"]\nVOLUME [\"/data\"]\nCOPY [\"a b\", \"/dst/\"]\nRUN [ -f /x ] && ls",
        'keyword:CMD | punctuation:[ | string:"node" | punctuation:, | string:"server.js" | punctuation:] | keyword:ENTRYPOINT | punctuation:[ | string:"/init" | punctuation:] | keyword:RUN | punctuation:[ | string:"sh" | punctuation:, | string:"-c" | punctuation:, | string:"echo \"hi\"" | punctuation:] | keyword:SHELL | punctuation:[ | string:"pwsh" | punctuation:, | string:"-c" | punctuation:] | keyword:VOLUME | punctuation:[ | string:"/data" | punctuation:] | keyword:COPY | punctuation:[ | string:"a b" | punctuation:, | string:"/dst/" | punctuation:] | keyword:RUN | function:[ | property:-f | operator:&& | function:ls',
    ],
    'ENV and ARG name a variable; the value is a string, quoted or not, with references inside' => [
        "ENV A=1 B=\"two \$A\" C='raw \$A' D=\${A:-x}/bin\nARG VERSION\nARG TAG=latest",
        "keyword:ENV | variable:A | operator:= | string:1 | variable:B | operator:= | string:\"two  | variable:\$A | string:\" | variable:C | operator:= | string:'raw \$A' | variable:D | operator:= | variable:\${A:-x} | string:/bin | keyword:ARG | variable:VERSION | keyword:ARG | variable:TAG | operator:= | string:latest",
    ],
    'the legacy ENV form: a name, then the rest of the line is the value' => [
        "ENV GREETING hello \$USER world\nENV B=1",
        'keyword:ENV | variable:GREETING | string:hello | variable:$USER | string:world | keyword:ENV | variable:B | operator:= | string:1',
    ],
    'LABEL keys are properties, quoted or not, also on continued lines' => [
        "LABEL version=\"1.0\" org.example.name=app \"quoted key\"=\"v\" \\\n      multi=\"a b\"",
        'keyword:LABEL | property:version | operator:= | string:"1.0" | property:org.example.name | operator:= | string:app | property:"quoted key" | operator:= | string:"v" | property:multi | operator:= | string:"a b"',
    ],
    'arguments are plain words, except quoted strings and variable references' => [
        "COPY \"my file\" \${DEST:-/srv}/\$NAME/ 'x'\nWORKDIR \$HOME/app\nUSER \${UID}:\${GID}\nVOLUME /data /logs\nADD a.tar /opt/",
        "keyword:COPY | string:\"my file\" | variable:\${DEST:-/srv} | variable:\$NAME | string:'x' | keyword:WORKDIR | variable:\$HOME | keyword:USER | variable:\${UID} | variable:\${GID} | keyword:VOLUME | keyword:ADD",
    ],
    'EXPOSE: ports are numbers, the protocol stays plain' => [
        "EXPOSE 80 443/tcp \$PORT 53/udp",
        'keyword:EXPOSE | number:80 | number:443 | variable:$PORT | number:53',
    ],
    'HEALTHCHECK: CMD and NONE are keywords, and CMD takes a command in either form' => [
        "HEALTHCHECK --interval=5s CMD curl -f http://localhost/ || exit 1\nHEALTHCHECK cmd [\"/healthy\"]\nHEALTHCHECK NONE",
        'keyword:HEALTHCHECK | property:--interval | operator:= | string:5s | keyword:CMD | function:curl | property:-f | operator:|| | function:exit | number:1 | keyword:HEALTHCHECK | keyword:cmd | punctuation:[ | string:"/healthy" | punctuation:] | keyword:HEALTHCHECK | keyword:NONE',
    ],
    'ONBUILD is followed by another instruction, read by its own rules' => [
        "ONBUILD RUN make\nONBUILD COPY --chown=a . /app\nonbuild bogus\nONBUILD ENV A=1",
        'keyword:ONBUILD | keyword:RUN | function:make | keyword:ONBUILD | keyword:COPY | property:--chown | operator:= | string:a | keyword:onbuild | keyword:ONBUILD | keyword:ENV | variable:A | operator:= | string:1',
    ],
    'a heredoc that is the whole RUN command is a script; one that feeds a command is its input' => [
        "RUN <<EOF\napt-get update\n# in the script\nEOF\nRUN cat <<-'X' > /f\n\t\$raw\n\tX\nUSER app",
        "keyword:RUN | operator:<< | string:EOF | function:apt-get | comment:# in the script | string:EOF | keyword:RUN | function:cat | operator:<<- | string:'X' | operator:> | string:\t\$raw\n\tX | keyword:USER",
    ],
    'a heredoc after COPY is file contents: a string up to its terminator' => [
        "COPY <<EOF /etc/motd\nhello\nFROM here\nEOF\nUSER app",
        "keyword:COPY | operator:<< | string:EOF | string:hello\nFROM here\nEOF | keyword:USER",
    ],
    'every form of heredoc opener, and two on one line, each with its own body' => [
        "RUN cat <<EOF\nx\nEOF\nRUN cat <<\"EOF\"\n\$x\nEOF\nRUN cat <<-EOF\n\tx\n\tEOF\nCOPY <<A <<B /dst\na\nA\nb\nB\nUSER app",
        "keyword:RUN | function:cat | operator:<< | string:EOF | string:x\nEOF | keyword:RUN | function:cat | operator:<< | string:\"EOF\" | string:\$x\nEOF | keyword:RUN | function:cat | operator:<<- | string:EOF | string:\tx\n\tEOF | keyword:COPY | operator:<< | string:A | operator:<< | string:B | string:a\nA\nb\nB | keyword:USER",
    ],
    'a heredoc opener inside quotes or after a backslash is text: the instruction ends with its line' => [
        "RUN echo \"<<EOF\"\nUSER a\nRUN echo '<<EOF'\nUSER b\nRUN echo \\<<EOF\nUSER c\nCOPY \"<<EOF\" /dst\nUSER d\nEOF",
        "keyword:RUN | function:echo | string:\"<<EOF\" | keyword:USER | keyword:RUN | function:echo | string:'<<EOF' | keyword:USER | keyword:RUN | function:echo | string-escape:\\< | operator:< | keyword:USER | keyword:COPY | string:\"<<EOF\" | keyword:USER",
    ],
    'a quote stays open over an escaped quote and a continued line; an opener after it closes counts' => [
        "RUN echo \"it\\\"s <<A\" && cat <<B\nA\nB\nRUN echo 'a \\\n  <<C' \\\n  && ls\nUSER app",
        "keyword:RUN | function:echo | string:\"it | string-escape:\\\" | string:s <<A\" | operator:&& | function:cat | operator:<< | string:B | string:A\nB | keyword:RUN | function:echo | string:'a \\\n  <<C' | string-escape:\\\n | operator:&& | function:ls | keyword:USER",
    ],
    'broken input: whatever is left open ends with its instruction' => [
        "RUN echo \"open\nFROM x\nENV A=\"open\nCMD [\"a\nENV B=\${open\nCOPY --from= \nFROM a AS\nRUN <<EOF\nnever closed",
        'keyword:RUN | function:echo | string:"open | keyword:FROM | string:x | keyword:ENV | variable:A | operator:= | string:"open | keyword:CMD | punctuation:[ | string:"a | keyword:ENV | variable:B | operator:= | variable:${open | keyword:COPY | property:--from | operator:= | keyword:FROM | string:a | keyword:AS | keyword:RUN | operator:<< | string:EOF | function:never',
    ],
]);

test('without a registry the shell text is plain and everything else is still tokenized', function () {
    $runs = dockerfile_runs("RUN echo hi \\\n  # c\n  && ls\nCMD [\"a\"]\nCMD echo", null);

    expect($runs)->toBe([
        'keyword:RUN',
        'plain: ',
        "plain:echo hi \\\n",
        'plain:  ',
        'comment:# c',
        "plain:\n",
        'plain:  && ls',
        "plain:\n",
        'keyword:CMD',
        'plain: ',
        'punctuation:[',
        'string:"a"',
        'punctuation:]',
        "plain:\n",
        'keyword:CMD',
        'plain: ',
        'plain:echo',
    ]);
});

test('the shell grammar is given one whole command at a time', function () {
    $spy = new class implements Grammar {
        /** @var list<string> */
        public array $commands = [];

        public function tokenize(string $code, Renderer $out): void
        {
            $this->commands[] = $code;
            $out->write(TokenKind::Plain, $code);
        }
    };
    $languages = new LanguageRegistry();
    $languages->register('bash', $spy);

    dockerfile_runs("FROM a\nRUN --network=none echo a \\\n  && echo b\nCMD [\"x\"]\nCMD run it\nHEALTHCHECK CMD curl x", $languages);

    expect($spy->commands)->toBe(["echo a \\\n  && echo b", 'run it', 'curl x']);
});

test('the sample is lossless and uses the whole vocabulary of a Dockerfile', function () {
    $sample = (string) file_get_contents(dirname(__DIR__, 2) . '/examples/sample.dockerfile');
    $runs = dockerfile_runs($sample, new LanguageRegistry());
    $kinds = array_unique(array_map(static fn (string $run): string => substr($run, 0, (int) strpos($run, ':')), $runs));
    sort($kinds);

    expect(implode('', array_map(static fn (string $run): string => substr($run, strpos($run, ':') + 1), $runs)))->toBe($sample);
    expect($kinds)->toBe(['comment', 'function', 'keyword', 'number', 'operator', 'plain', 'property', 'punctuation', 'string', 'string-escape', 'type', 'variable']);
});

test('dockerfile is lossless on hostile input, with and without a registry', function () {
    set_error_handler(static fn (int $no, string $message, string $file, int $line) => throw new ErrorException($message, 0, $no, $file, $line));

    try {
        $openers = [
            '#',
            'RUN',
            'RUN ',
            'RUN \\',
            "RUN \\\n",
            "RUN a \\\n#",
            "RUN a \\\n  # c\n",
            'RUN "',
            "RUN '",
            'RUN $(',
            'RUN <<',
            'RUN <<-',
            'RUN <<EOF',
            "RUN <<EOF\n",
            "RUN <<'A' <<B\n",
            'RUN "<<EOF',
            "RUN '<<EOF",
            'RUN \\<<EOF',
            'RUN <<"EOF',
            "RUN \"<<EOF\"\nEOF",
            'RUN --',
            'RUN --mount=',
            'RUN [',
            'CMD [',
            'CMD ["',
            'CMD ["a\\',
            'ENV',
            'ENV A="',
            "ENV A='",
            'ENV A=${',
            'ENV A=$',
            'ENV ${',
            'ENV A \\',
            'ARG =',
            'LABEL "',
            'LABEL =',
            'LABEL a="${',
            'FROM',
            'FROM a AS',
            'FROM --platform=${',
            'COPY --',
            'COPY --from=',
            'COPY <<EOF',
            "COPY <<EOF /x\nbody",
            'EXPOSE',
            'EXPOSE 80/',
            'ONBUILD',
            'ONBUILD ',
            'ONBUILD ONBUILD RUN',
            'HEALTHCHECK',
            'HEALTHCHECK CMD',
            'HEALTHCHECK CMD [',
            'HEALTHCHECK NONE ',
            '${',
            '$',
            '\\',
            '[',
            '--',
            '<<',
        ];
        $inputs = ['', ' ', "\n\n", "\xff\xfe", "\x00", "RUN\x00 \xff\xfe \\\n\x00", "ENV \xff=\xfe \${\x00}", "FROM \xff AS \xfe\r\nRUN a\r\n", "# \xff\x00"];
        foreach ($openers as $opener) {
            array_push($inputs, $opener, str_repeat($opener, 40), str_repeat($opener . "\n", 40), str_repeat($opener . ' ', 40) . "\xff");
        }
        // Every prefix of the sample: each construct cut off at every byte.
        $sample = (string) file_get_contents(dirname(__DIR__, 2) . '/examples/sample.dockerfile');
        for ($length = 1; $length <= strlen($sample); $length++) {
            $inputs[] = substr($sample, 0, $length);
        }

        foreach ($inputs as $input) {
            foreach ([new LanguageRegistry(), null] as $languages) {
                $text = '';
                foreach (dockerfile_runs($input, $languages) as $run) {
                    $run = substr($run, strpos($run, ':') + 1);
                    if ($run === '') {
                        $this->fail('empty run on: ' . json_encode($input, JSON_INVALID_UTF8_SUBSTITUTE));
                    }
                    $text .= $run;
                }
                if ($text !== $input) {
                    $this->fail('lossy on: ' . json_encode($input, JSON_INVALID_UTF8_SUBSTITUTE));
                }
            }
        }

        expect(count($inputs))->toBeGreaterThan(200);
    } finally {
        restore_error_handler();
    }
});

test('dockerfile scales linearly on adversarial input', function (string $unit) {
    $discard = new class implements Renderer {
        public function open(): void {}

        public function write(TokenKind $kind, string $text): void {}

        public function flush(): string
        {
            return '';
        }
    };
    $lexer = new DockerfileLexer(new LanguageRegistry());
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
    'one instruction continued forever' => ["RUN a \\\n"],
    'continued lines with comment lines between them' => ["RUN a \\\n# c\n"],
    'heredoc openers, one per line' => ["RUN <<A\n"],
    'heredoc openers on one line' => ['RUN <<A '],
    'heredocs that close at once' => ["RUN <<A\nA\n"],
    'file heredocs that never close' => ["COPY <<A /x\n"],
    'quoted heredoc openers on one line' => ['RUN "<<A" '],
    'escaped heredoc openers on one line' => ['RUN \\<<A '],
    'heredoc openers in a quote that never closes' => ["RUN '<<A \\\n"],
    'heredoc openers on continued lines' => ["RUN <<A \\\n"],
    'heredoc openers with an open quoted tag' => ['RUN <<"A '],
    'open variable braces' => ['ENV A=${'],
    'open variable braces with a default' => ['COPY ${a:-b '],
    'open variable braces in a string' => ['ENV A="${'],
    'open strings' => ['ENV A="$'],
    'open single quotes' => ["LABEL a='"],
    'open flag values' => ['COPY --a=${b '],
    'open arrays' => ['CMD ["'],
    'nested ONBUILD' => ['ONBUILD '],
    'comment lines' => ["#\n"],
    'backslashes followed by blanks' => ['RUN \\ '],
    'lines that are not instructions' => ["x \\\n"],
    'substitutions handed to the shell' => ['RUN $('],
]);
