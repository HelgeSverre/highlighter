<?php

declare(strict_types=1);

/*
 * Router for PHP's built-in server:
 *
 *     php -S localhost:8080 -t website website/router.php
 *
 * Files under /assets/ are served as they are; every other path goes to the front
 * controller, index.php, which also mounts the playground (public/index.php) at /demo.
 */

$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

if (str_starts_with($path, '/assets/') && ! str_contains($path, '..') && is_file(__DIR__ . $path)) {
    return false; // let the built-in server serve the static file
}

require __DIR__ . '/index.php';

return true;
