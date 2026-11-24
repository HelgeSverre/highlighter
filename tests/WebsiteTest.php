<?php

declare(strict_types=1);

use HelgeSverre\Highlighter\Highlighter;

/*
 * The website (website/) run as requests, the way DemoTest runs the playground: a child
 * process sets the superglobals and includes the router, so every page is rendered
 * without a web server and any warning or notice shows up on stderr.
 */

/**
 * @param array<string, mixed> $get
 * @param array<string, mixed> $post
 * @param array<string, string> $server
 * @return array{string, string} [body, anything written to stderr]
 */
function site_request(string $uri, array $get = [], array $post = [], array $server = []): array
{
    $bootstrap = sprintf(
        '$_GET = %s; $_POST = %s; $_SERVER = [...$_SERVER, ...%s]; require %s;',
        var_export($get, true),
        var_export($post, true),
        var_export(['REQUEST_METHOD' => $post === [] ? 'GET' : 'POST', 'REQUEST_URI' => $uri, ...$server], true),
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

test('every page renders with its landmarks, highlighted code and no warnings', function (string $uri, string $heading, string $block) {
    [$body, $errors] = site_request($uri);

    expect($errors)
        ->toBe('')
        ->and($body)
        ->toStartWith('<!doctype html>')
        ->toContain('<main id="main"', '<nav aria-label="Site">', '<footer class="colophon">', '</html>')
        ->toMatch('/<h1[^>]*>' . preg_quote($heading, '/') . '/')
        ->toContain('<style id="hl-theme">:where(.hl-block,.hl-inline){')
        ->toContain($block)
        // nothing is loaded from another host
        ->not->toMatch('/(?:src|href)="(?:https?:)?\/\/(?!github\.com)/');
})->with([
    'home' => ['/', 'A syntax highlighter', 'class="hl-block'],
    'languages' => ['/languages', 'Languages', '<table class="languages">'],
    'themes' => ['/themes', 'Themes', 'class="hl-block'],
    'blocks' => ['/blocks', 'Blocks', 'class="hl-block'],
    'integrations' => ['/integrations', 'Integrations', 'class="hl-block'],
    'extending' => ['/extending', 'Extending', 'class="hl-block'],
    'playground' => ['/playground', 'Playground', 'class="pg-block'],
]);

test('the language list is the registry, and every language has a page with its sample', function () {
    $ids = new Highlighter()->languages()->ids();
    [$list] = site_request('/languages');

    foreach ($ids as $id) {
        expect($list)->toContain('<a href="/languages/' . $id . '">' . $id . '</a>');
    }

    [$page, $errors] = site_request('/languages/fsharp');
    expect($errors)->toBe('')->and($page)->toContain('examples/sample.fsx', 'data-lang="fsharp"');
});

test('unknown paths are a 404 page, and the old static pages redirect', function () {
    [$missing, $errors] = site_request('/languages/nope');
    $redirects = array_map(static fn (string $uri): string => site_request($uri)[0], ['/extending.html', '/demo', '/try']);

    expect($errors)->toBe('')->and($missing)->toContain('<h1>No page here')->and($redirects)->toBe(['', '', '']);
});

/**
 * A playground request as site.js sends it.
 *
 * @param array<string, mixed> $fields
 * @return array{code: ?string, output: string}
 */
function playground(array $fields): array
{
    [$body, $errors] = site_request('/playground', post: $fields, server: ['HTTP_X_REQUESTED_WITH' => 'fetch']);
    expect($errors)->toBe('');

    return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
}

test('the playground renders with every renderer, with the raw output and the tokens', function (string $renderer, string $shown) {
    $response = playground(['code' => '{"a": [1, true]}', 'lang' => 'json', 'renderer' => $renderer, 'theme' => 'classic']);

    expect($response['code'])
        ->toBeNull()
        ->and($response['output'])
        ->toContain($shown, 'data-pane="raw"', 'data-pane="tokens"', '<td>property</td>');
})->with([
    'span' => ['span', '<span class="pg-property">&quot;a&quot;</span>'],
    'font' => ['font', '<font color='],
    'ansi' => ['ansi', 'class="pg-terminal" data-ansi="'],
    'json' => ['json', '&quot;kind&quot;'],
    'svg' => ['svg', '<svg xmlns="http://www.w3.org/2000/svg"'],
]);

test('every language has a sample the playground can load', function (string $language) {
    $response = playground(['lang' => $language, 'load' => '1', 'code' => 'replaced']);

    expect(trim((string) $response['code']))
        ->not->toBe('')
        ->not->toBe('replaced')->and($response['output'])->toContain('data-lang="' . $language . '"');
})->with(static fn () => new Highlighter()->languages()->ids());

test('the playground escapes what it is given, and falls back on fields it does not know', function () {
    $response = playground([
        'code' => "<script>alert(1)</script>\e[31m",
        'lang' => '../../etc/passwd',
        'theme' => '<x>',
        'renderer' => 'png',
        'set' => '1',
        'wrap' => '1',
        'title' => '<img src=x onerror=alert(1)>',
        'bogus' => '1',
    ]);

    expect($response['output'])
        // an escape byte is shown as its symbol in the raw output and the token list
        ->toContain('data-lang="php"', 'pg-wrap', '&lt;img src=x', '<td><code>␛</code></td>')
        ->not->toContain('<script>alert')
        ->not->toContain('<img src=x');
});

test('the playground ANSI output reaches the terminal byte for byte, with escapes typed into the code made visible', function () {
    $response = playground(['code' => "[true, \"\e[31m\"]", 'lang' => 'json', 'renderer' => 'ansi']);

    preg_match('/data-ansi="([^"]+)"/', $response['output'], $match);
    $bytes = (string) base64_decode($match[1] ?? '', true);

    expect($bytes)->toContain("\e[", 'true', '␛[31m');
});

test('the playground refuses more than 20 KB, says when there is nothing to do, and survives arrays where strings belong', function () {
    $big = playground(['code' => str_repeat('x', (20 * 1024) + 1)]);
    $empty = playground(['code' => "  \n"]);
    [$page, $errors] = site_request('/playground', post: ['code' => ['x'], 'lang' => ['php'], 'renderer' => ['span'], 'lineNumbers' => ['1']]);

    expect($big['output'])
        ->toContain('class="pg-message"', '20 KB')
        ->not
        ->toContain('pg-block')
        ->and($empty['output'])
        ->toContain('Nothing to highlight')
        ->and($errors)
        ->toBe('')
        ->and($page)
        ->toContain('data-lang="php"');
});

test('the playground works as a plain form post, and a GET loads the sample of the language it names', function () {
    [$post, $postErrors] = site_request('/playground', post: ['code' => 'let a = 1;', 'lang' => 'js', 'renderer' => 'span']);
    [$get, $getErrors] = site_request('/playground', get: ['lang' => 'rust']);

    expect($postErrors . $getErrors)
        ->toBe('')
        ->and($post)
        ->toStartWith('<!doctype html>')
        ->toContain('<option value="js" selected>', 'let a = 1;</textarea>', 'data-lang="js"')
        ->and($get)
        ->toContain('<option value="rust" selected>', 'data-lang="rust"');
});

test('the terminal emulator is served from the site, not from a CDN', function () {
    [$body] = site_request('/playground');

    expect($body)
        ->toContain('src="/assets/xterm/xterm.min.js"')
        ->not
        ->toContain('cdn.')
        ->and(filesize(dirname(__DIR__) . '/website/assets/xterm/xterm.min.js'))
        ->toBeGreaterThan(100_000);
});

test('the blocks workbench reads its options as content and never fails', function () {
    [$body, $errors] = site_request('/blocks', get: ['set' => '1', 'title' => ['x'], 'highlight' => '<b>', 'collapse' => '9-3,1-99999999999', 'lineNumbers' => '1']);

    expect($errors)->toBe('')->and($body)->toContain('data-line="1"')->not->toContain('<b>');
});
