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

require __DIR__ . '/lib.php';

// The site makes no request to another host, and runs no inline script.
header(
    "Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; script-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
);
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

$legacy = ['/index.html' => '/', '/extending.html' => '/extending', '/demo' => '/playground', '/try' => '/playground'];
if (array_key_exists($path, $legacy)) {
    header('Location: ' . $legacy[$path], true, 301);

    return;
}

if ($path === '/playground') {
    // Code is read from a POST; a GET shows the sample of the language it names. A post
    // from site.js gets JSON (the code when a sample was loaded, and the output panes);
    // a plain form post gets the whole page with the form filled in.
    $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    $playground = playground_input($post ? $_POST : ['lang' => $_GET['lang'] ?? null]);
    $result = playground_render($playground);
    if (strlen($playground['code']) > PLAYGROUND_LIMIT) {
        http_response_code(413);
    }
    if ($post && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch') {
        ob_start();
        require __DIR__ . '/partials/playground-output.php';
        header('Content-Type: application/json');
        echo json_encode(['code' => $playground['loaded'] ? $playground['code'] : null, 'output' => (string) ob_get_clean()], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        return;
    }
    render('playground', $path, ['playground' => $playground, 'result' => $result]);

    return;
}

if (array_key_exists($path, PAGES)) {
    render(PAGES[$path][1], $path);

    return;
}

if (preg_match('#^/languages/([a-z0-9]+)$#D', $path, $match) === 1 && array_key_exists($match[1], languages())) {
    render('language', $path, ['id' => $match[1]]);

    return;
}

http_response_code(404);
render('not-found', $path);
