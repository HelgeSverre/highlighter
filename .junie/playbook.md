# Project Playbook (PHP 8.5)

## Environment

### Variables

- `PHP_VERSION`: >= 8.5 (Required for property hooks, clone with, etc.)
- `COLORTERM`, `TERM`, `NO_COLOR`, `FORCE_COLOR`: Influences `AnsiRenderer` color depth detection.

---

## Modules

### helgesverre/highlighter

#### Summary

A clean, extensible, and fast syntax highlighter for PHP 8.5 with swappable renderers (HTML span, retro font, ANSI, JSON, SVG, PNG), co-existing language strategies, and bridges for CommonMark, Laravel, Twig, Symfony and Craft CMS.

#### How to Build

`just install`

#### How to Run Tests

`just test`

#### How to Run Single Test

`just test tests/HighlighterTest.php`

#### Run / Check

- highlight:
  `just highlight examples/sample.php`

- demo:
  `just demo 8080`

- bench:
  `just bench`

- lint:
  `just lint`

- fmt:
  `just fmt`

#### Notes

- The project requires PHP 8.5+ due to usage of modern features like property hooks and `clone with`.
- `just` is used as the primary task runner, wrapping Composer and PHP commands. Recipes call `php` unless `PHP` is set; where the default `php` is older than 8.5, run them as `PHP=php85 just test`.
- The web demo is a single-page application located in the `public/` directory.

---

## Tools

- **Just**: Task runner for development commands.
- **Composer**: PHP dependency manager.
- **Pest**: Testing framework.
- **PHPBench**: Benchmarking tool.
- **Mago**: PHP linter and formatter.

## Notes

- The `bin/highlight` script is the CLI entry point, a thin launcher over `src/Cli/Command.php`; `docs/cli.md` lists its flags.
- The 57 supported languages are php, blade, twig, html, xml, css, scss, js, ts, jsx, json, yaml, toml, ini, env, markdown, python, ruby, go, rust, java, kotlin, swift, c, cpp, csharp, lua, sql, graphql, bash, dockerfile, makefile, hcl, diff, dart, fsharp, sema, vue, svelte, astro, mdx, json5, csv, tsv, elixir, zig, haskell, r, powershell, protobuf, regex, nginx, apache, http, scala, nix and latex (`highlight --list`).
- The SVG and PNG renderers need ext-mbstring; PNG also needs ext-gd with FreeType and a font file.
