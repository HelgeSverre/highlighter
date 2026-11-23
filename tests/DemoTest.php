<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Highlighter;

/*
 * The demo page (public/index.php) run as a request: a child process sets the
 * superglobals and includes the script, so its routing, input guards and output
 * are tested without a web server.
 */

/**
 * @param array<string, mixed> $get
 * @param array<string, mixed> $post
 * @return array{string, string} [body, anything written to stderr: warnings, notices]
 */
function demo(array $get = [], array $post = []): array
{
    $bootstrap = sprintf(
        '$_GET = %s; $_POST = %s; $_SERVER["REQUEST_METHOD"] = %s; $_SERVER["REQUEST_URI"] = "/demo"; require %s;',
        var_export($get, true),
        var_export($post, true),
        var_export($post === [] ? 'GET' : 'POST', true),
        var_export(dirname(__DIR__) . '/website/router.php', true),
    );
    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', $bootstrap],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    $body = (string) stream_get_contents($pipes[1]);
    $errors = (string) stream_get_contents($pipes[2]);
    proc_close($process);

    return [$body, $errors];
}

/** @return array<string, mixed> the decoded JSON of a live update */
function demo_update(array $fields): array
{
    [$body, $errors] = demo(post: ['ajax' => '1', ...$fields]);
    expect($errors)->toBe('');

    return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
}

test('the page loads with a highlighted PHP example, the theme stylesheet and every language', function () {
    [$body, $errors] = demo();

    expect($errors)
        ->toBe('')
        ->and($body)
        ->toContain('<pre class="hl-block hl-scroll" data-lang="php"><code class="hl-code">')
        ->toContain('<style id="theme-css">:where(.hl-block,.hl-inline){')
        ->toContain('<span class="hl-keyword">');
    foreach (new Highlighter()->languages()->ids() as $id) {
        expect($body)->toContain('<option value="' . $id . '"');
    }
});

test('every language has an example the demo can load', function (string $language) {
    $update = demo_update(['lang' => $language, 'load' => '1']);

    expect($update['lang'])
        ->toBe($language)
        ->and(trim($update['code']))
        ->not
        ->toBe('')
        ->and($update['display'])
        ->toContain('data-lang="' . $language . '"');
})->with(static fn () => new Highlighter()->languages()->ids());

test('a live update highlights the posted code with the chosen renderer and theme', function () {
    $span = demo_update(['lang' => 'json', 'code' => '{"a": 1}', 'theme' => 'classic', 'lines' => '1']);
    $json = demo_update(['lang' => 'json', 'code' => '{"a": 1}', 'renderer' => 'json']);

    expect($span['display'])
        ->toContain('<span class="hl-line" data-line="1">')
        ->toContain('<span class="hl-property">&quot;a&quot;</span>')
        ->and($span['css'])
        ->toBe(new Highlighter(theme: HelgeSverre\Highlighter\Theme\Themes::classic())->css())
        ->and(json_decode($json['emitted'], true))
        ->toContain(['kind' => 'property', 'text' => '"a"']);
});

test('bracket pairs and indent guides are switched on by their checkboxes', function () {
    $plain = demo_update(['lang' => 'json', 'code' => "{\n    \"a\": [1]\n}"]);
    $both = demo_update(['lang' => 'json', 'code' => "{\n    \"a\": [1]\n}", 'brackets' => '1', 'guides' => '1']);

    expect($plain['display'])
        ->not->toContain('hl-bracket-')
        ->not->toContain('hl-indent')->and($both['display'])->toContain(
            '<span class="hl-bracket-1">{</span>',
            '<span class="hl-bracket-2">[</span>',
            '<span class="hl-indent">    </span>',
        );
});

test('the ANSI renderer is handed to the terminal byte for byte, with a readable copy alongside', function () {
    $update = demo_update(['lang' => 'json', 'code' => "[true, \"\e[31m\"]", 'renderer' => 'ansi']);

    preg_match('/data-ansi="([^"]+)"/', $update['display'], $match);
    $bytes = (string) base64_decode($match[1] ?? '', true);

    expect($update['display'])
        ->toContain('<div class="terminal"')
        ->and($bytes)
        ->toContain("\e[")
        ->toContain('true')
        // an escape typed into the source is shown, never executed
        ->toContain('␛[31m')
        ->and($update['emitted'])
        ->not->toContain("\e");
});

test('malformed parameters fall back to the defaults', function () {
    $update = demo_update(['lang' => ['x'], 'theme' => 'nope', 'renderer' => ['y'], 'code' => ['z']]);

    expect($update['lang'])->toBe('php')->and($update['rawLabel'])->toBe('Emitted HTML')->and($update['code'])->toContain('<?php');
});

test('the terminal emulator is served by the demo itself', function () {
    [$script, $scriptErrors] = demo(['asset' => 'xterm.js']);
    [$style] = demo(['asset' => 'xterm.css']);
    [$unknown, $unknownErrors] = demo(['asset' => '../index.php']);

    expect($script)
        ->toContain('Terminal')
        ->and(strlen($script))
        ->toBeGreaterThan(100_000)
        ->and($style)
        ->toContain('.xterm')
        ->and($unknown)
        ->toBe('')
        ->and($scriptErrors . $unknownErrors)
        ->toBe('');
});

test('the page loads the terminal emulator from the demo, not from a CDN', function () {
    [$body] = demo(['renderer' => 'ansi']);

    expect($body)->toContain('src="?asset=xterm.js"')->not->toContain('cdn.jsdelivr.net');
});
