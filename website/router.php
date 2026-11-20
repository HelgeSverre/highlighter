<?php

declare(strict_types=1);

/*
 * Router for PHP's built-in server: the static site at "/", the live demo at "/demo".
 *
 *     php -S localhost:8080 -t website website/router.php
 *
 * This is the layout the site's links assume ("Live Demo" points at /demo; the
 * demo's own navigation points back at / and /extending.html). On a real host,
 * serve website/ as the document root and map /demo to public/index.php.
 */

$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

if ($path === '/demo' || str_starts_with($path, '/demo/')) {
    require __DIR__ . '/../public/index.php';

    return true;
}

return false; // let the built-in server serve the static file
