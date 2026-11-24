<?php
$title = 'Not found';
?>
<article class="sheet">
  <header class="sheet-head">
    <p class="margin">404</p>
    <div>
      <h1>No page here</h1>
      <p class="lede">Nothing lives at <code><?= e($path) ?></code>. The pages are listed at the top; the full documentation is in <a href="<?= e(REPO . '/tree/main/docs') ?>">the docs folder</a> of the repository.</p>
    </div>
  </header>
</article>
