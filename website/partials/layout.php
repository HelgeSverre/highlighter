<?php
/**
 * The page shell. Expects $title, $lede, $head, $content and $path from render().
 *
 * @var string $title
 * @var string $lede
 * @var string $head
 * @var string $content
 * @var string $path
 */
$section = '/' . explode('/', ltrim($path, '/'))[0];
[$blocks, $seconds] = stats();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<title><?= e($title === '' ? 'highlighter' : $title . ' · highlighter') ?></title>
<meta name="description" content="<?= e($lede !== '' ? strip_tags($lede) : 'A syntax highlighter for PHP 8.5.') ?>">
<link rel="stylesheet" href="/assets/site.css">
<style id="hl-theme"><?= highlighter()->css() ?></style>
<?= $head ?>
<script src="/assets/site.js" defer></script>
</head>
<body>
<a class="skip" href="#main">Skip to the content</a>
<header class="masthead">
  <a class="wordmark" href="/"<?= $path === '/' ? ' aria-current="page"' : '' ?>><mark>high</mark>lighter</a>
  <nav aria-label="Site">
    <ul>
<?php foreach (PAGES as $href => [$label]): if ($href === '/') continue; ?>
      <li><a href="<?= e($href) ?>"<?= $section === $href ? ' aria-current="' . ($path === $href ? 'page' : 'true') . '"' : '' ?>><?= e($label) ?></a></li>
<?php endforeach ?>
      <li><a href="/demo">Playground</a></li>
      <li><a href="<?= e(REPO . '/tree/main/docs') ?>">Docs<span class="out" aria-hidden="true">↗</span></a></li>
    </ul>
  </nav>
</header>
<main id="main">
<?= $content ?>
</main>
<footer class="colophon">
  <p>helgesverre/highlighter. MIT licence. Written by Helge Sverre.</p>
  <p><a href="<?= e(REPO) ?>">Source</a> · <a href="<?= e(REPO . '/blob/main/CHANGELOG.md') ?>">Changelog</a> · <a href="/demo">Playground</a></p>
  <p class="stats">This page: <?= $blocks ?> <?= $blocks === 1 ? 'block' : 'blocks' ?> highlighted on the server in <?= number_format($seconds * 1000, 1) ?> ms, PHP <?= e(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION) ?>, when you requested it.</p>
</footer>
</body>
</html>
