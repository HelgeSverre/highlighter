<?php

declare(strict_types=1);

/*
 * Front controller: every request that is not a file under assets/ comes here.
 *
 *     php -S localhost:8080 -t website website/router.php
 *
 * On another server, make website/ the document root and send every path that is not
 * a file to this script (see website/README.md for the nginx and Apache rule).
 */

$path = rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));
$path = $path === '/' ? '/' : rtrim($path, '/');

// The full playground lives in public/; it defines helpers of its own, so it runs alone.
if ($path === '/demo' || str_starts_with($path, '/demo/')) {
    require __DIR__ . '/../public/index.php';

    return;
}

require __DIR__ . '/lib.php';

// The site makes no request to another host, and runs no inline script.
header(
    "Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; script-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
);
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

$legacy = ['/index.html' => '/', '/extending.html' => '/extending'];
if (array_key_exists($path, $legacy)) {
    header('Location: ' . $legacy[$path], true, 301);

    return;
}

if (array_key_exists($path, PAGES)) {
    render(PAGES[$path][1], $path);

    return;
}

if ($path === '/try') {
    // Code is read from a POST only; a GET shows the sample. A form posted by site.js
    // gets the result alone, a plain form post the whole page with the form filled in.
    $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    $try = try_input($post ? $_POST : []);
    $try['code'] ??= TRY_SAMPLE;
    $result = try_render($try);
    if ($result['error'] !== '') {
        http_response_code(413);
    }
    if ($post && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch') {
        header('Content-Type: text/html; charset=utf-8');
        echo $result['error'] !== '' ? '<p class="try-error">' . e($result['error']) . '</p>' : $result['html'];

        return;
    }
    render('try', $path, ['try' => $try, 'result' => $result]);

    return;
}

if (preg_match('#^/languages/([a-z0-9]+)$#D', $path, $match) === 1 && array_key_exists($match[1], languages())) {
    render('language', $path, ['id' => $match[1]]);

    return;
}

http_response_code(404);
render('not-found', $path);
