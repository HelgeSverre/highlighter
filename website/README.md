# The website

A few PHP files, no framework and no build step. Every code sample is highlighted by the library when a page is requested; the only dependency is the library itself, through `vendor/autoload.php` one directory up.

```text
index.php           front controller: routes, security headers, /demo
router.php          router for PHP's built-in server
lib.php             helpers: code(), the language list, the CLI runner, the try-it form
pages/*.php         one template per page
partials/*.php      the page shell and the try-it form
assets/site.css     the stylesheet; code blocks are restyled through --hl-* properties only
assets/site.js      copy buttons, token marks, form results without a reload (optional)
```

The playground in `public/index.php` is mounted at `/demo` by `index.php`.

## Run it

```sh
composer install
php -S localhost:8080 -t website website/router.php   # or: just site
```

PHP 8.5 is required, as for the library.

## Deploy it

Deploy the whole repository and make `website/` the document root. The site reads `../vendor/` (from `composer install --no-dev`; the framework packages are not needed), `../src/`, `../examples/` (the language samples) and `../public/` (the playground). Send every request that is not a file to `index.php`:

```nginx
location / {
    try_files $uri /index.php$is_args$args;
}
```

```apache
# website/.htaccess, or the vhost
FallbackResource /index.php
```

The pages need no write access and keep no state. The site sends a Content-Security-Policy that allows no other host, so it loads nothing from elsewhere.
