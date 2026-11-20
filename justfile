# helgesverre/highlighter — Development Commands
# https://just.systems/man/en/

# The PHP binary to use; the project needs PHP >= 8.5 (e.g. `PHP=php85 just test`).
php := env("PHP", "php")

# Show available recipes
default:
    @just --list

# === Dev ===

[doc('Install dependencies')]
[group('dev')]
install:
    composer install

[doc('Run the test suite (Pest)')]
[group('dev')]
test *ARGS:
    "{{ php }}" vendor/bin/pest {{ ARGS }}

[doc('Run the benchmarks (phpbench)')]
[group('dev')]
bench:
    "{{ php }}" vendor/bin/phpbench run --report=aggregate

[doc('Format code (mago)')]
[group('dev')]
fmt:
    composer format

[doc('Lint code (mago)')]
[group('dev')]
lint:
    composer lint

# === Run ===

[doc('Highlight a file, e.g. just highlight examples/sample.fsx --theme=classic')]
[group('run')]
highlight *ARGS:
    "{{ php }}" bin/highlight {{ ARGS }}

# === Serve ===

[doc('Serve the modern web demo (default port 8080)')]
[group('serve')]
demo port="8080":
    "{{ php }}" -S localhost:{{ port }} -t public

[doc('Serve the website with the demo at /demo, as the site links expect (default port 8080)')]
[group('serve')]
site port="8080":
    "{{ php }}" -S localhost:{{ port }} -t website website/router.php
