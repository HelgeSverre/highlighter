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
        ->toContain('<main id="main">', '<nav aria-label="Site">', '<footer class="colophon">', '</html>')
        ->toContain('<h1>' . $heading)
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
    'try' => ['/try', 'Try it', 'class="try-block'],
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
    [$redirect] = site_request('/extending.html');

    expect($errors)->toBe('')->and($missing)->toContain('<h1>No page here')->and($redirect)->toBe('');
});

test('the try-it endpoint escapes what it is given and checks every field', function () {
    [$fragment, $errors] = site_request(
        '/try',
        post: ['code' => '<script>alert(1)</script>', 'lang' => '../../etc/passwd', 'theme' => '<x>', 'wrap' => '1', 'bogus' => '1'],
        server: ['HTTP_X_REQUESTED_WITH' => 'fetch'],
    );

    expect($errors)
        ->toBe('')
        ->and($fragment)
        ->toStartWith('<style>:where(.try-block,.try-inline){')
        ->toContain('data-lang="php"', 'try-wrap', '&lt;')
        ->not->toContain('<script>alert')
        ->not->toContain('<!doctype');
});

test('the try-it endpoint refuses more than 20 KB, and survives arrays where strings belong', function () {
    [$big] = site_request('/try', post: ['code' => str_repeat('x', (20 * 1024) + 1)], server: ['HTTP_X_REQUESTED_WITH' => 'fetch']);
    [$page, $errors] = site_request('/try', post: ['code' => ['x'], 'lang' => ['php'], 'lineNumbers' => ['1']]);

    expect($big)->toContain('class="try-error"')->not->toContain('hl-block')->and($errors)->toBe('')->and($page)->toContain('<h1>Try it');
});

test('the blocks workbench reads its options as content and never fails', function () {
    [$body, $errors] = site_request('/blocks', get: ['set' => '1', 'title' => ['x'], 'highlight' => '<b>', 'collapse' => '9-3,1-99999999999', 'lineNumbers' => '1']);

    expect($errors)->toBe('')->and($body)->toContain('data-line="1"')->not->toContain('<b>');
});
