<?php
/**
 * The page shell. Expects $title, $lede, $head, $content and $path from render().
 *
 * @var string $title
 * @var string $lede
 * @var string $head
 * @var string $content
 * @var string $path
 * @var bool $wide
 */
$section = '/' . explode('/', ltrim($path, '/'))[0];

$glyph = '<svg viewBox="0 0 16 16" aria-hidden="true"><path class="fg" d="M0 0H16V10H10V16H0Z"/></svg>';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<title><?= e($title === '' ? 'highlighter' : $title . ' · highlighter') ?></title>
<meta name="description" content="<?= e($lede !== '' ? strip_tags($lede) : 'A syntax highlighter for PHP 8.5.') ?>">
<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
<link rel="stylesheet" href="/assets/site.css">
<style id="hl-theme"><?= highlighter()->css() ?></style>
<?= $head ?>
<script src="/assets/site.js" defer></script>
</head>
<body>
<a class="skip" href="#main">Skip to the content</a>
<header class="masthead">
  <a class="wordmark" href="/"<?= $path === '/' ? ' aria-current="page"' : '' ?>><?= $glyph ?>highlighter</a>
  <nav aria-label="Site">
    <ul>
<?php foreach (PAGES as $href => [$label]): if ($href === '/') continue; ?>
      <li><a href="<?= e($href) ?>"<?= $section === $href ? ' aria-current="' . ($path === $href ? 'page' : 'true') . '"' : '' ?>><?= e($label) ?></a></li>
<?php endforeach ?>
      <li><a href="<?= e(REPO . '/tree/main/docs') ?>">Docs<span class="out" aria-hidden="true">↗</span></a></li>
    </ul>
  </nav>
</header>
<main id="main"<?= $wide ? ' class="full"' : '' ?>>
<?= $content ?>
</main>
<footer class="colophon">
  <nav aria-label="Elsewhere"><a href="<?= e(REPO) ?>">GitHub</a> <a href="<?= e(REPO . '/tree/main/docs') ?>">Docs</a> <a href="/playground">Playground</a></nav>
</footer>
</body>
</html>
