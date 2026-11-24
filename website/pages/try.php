<?php
/**
 * @var array{code: ?string, lang: string, theme: string, flags: list<string>} $try
 * @var array{html: string, error: string} $result
 */
$title = 'Try it';
$lede = 'Paste code, pick a language and a theme, and the server highlights it.';
?>
<article class="sheet">
  <header class="sheet-head">
    <p class="margin">/try</p>
    <div>
      <h1>Try it</h1>
      <p class="lede">Paste code, pick a language and a theme, and the server highlights it with <code>Highlighter::block()</code>. The theme's stylesheet comes with the block, under the class prefix <code>try-</code>.</p>
    </div>
  </header>
  <section aria-labelledby="form">
    <h2 class="margin" id="form">Form</h2>
    <div class="body">
      <?php require __DIR__ . '/../partials/try-form.php'; ?>
      <p class="note">For every renderer, the emitted markup and the ANSI output in a terminal emulator, use <a href="/demo">the playground</a>.</p>
    </div>
  </section>
</article>
