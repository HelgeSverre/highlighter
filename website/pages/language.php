<?php
use HelgeSverre\Highlighter\Renderer\RenderOptions;

/** @var string $id a registered language id, checked by index.php */
$languages = languages();
$language = $languages[$id];
$ids = array_keys($languages);
$at = (int) array_search($id, $ids, true);
$previous = $ids[$at - 1] ?? null;
$next = $ids[$at + 1] ?? null;

$title = $id;
$lede = 'The ' . $id . ' sample from examples/, highlighted by the library.';
$file = $language['sample'];
$source = $file !== null ? (string) file_get_contents($file) : '';
$fileName = $file !== null ? 'examples/' . basename($file) : null;
$arguments = ['lineNumbers' => true, 'lineAnchors' => 'L', 'fileName' => $fileName, 'languageBadge' => true, 'copyButton' => true];
?>
<article class="sheet">
  <header class="sheet-head">
    <p class="margin"><a href="/languages">/languages</a>/<?= e($id) ?></p>
    <div>
      <h1><?= e($id) ?></h1>
      <dl class="facts">
        <dt>Aliases</dt><dd><?= $language['aliases'] === [] ? 'none' : '<code>' . implode('</code> <code>', array_map(e(...), $language['aliases'])) . '</code>' ?></dd>
        <dt>Extensions</dt><dd><?= $language['extensions'] === [] ? 'none' : '<code>' . implode('</code> <code>', array_map(static fn (string $x): string => e('.' . $x), $language['extensions'])) . '</code>' ?></dd>
<?php if ($language['filenames'] !== []): ?>
        <dt>File names</dt><dd><code><?= implode('</code> <code>', array_map(e(...), $language['filenames'])) ?></code></dd>
<?php endif ?>
        <dt>Grammar</dt><dd><code><?= e($language['grammar']) ?></code></dd>
      </dl>
    </div>
  </header>

  <section aria-labelledby="sample">
    <h2 class="margin" id="sample"><span class="n">§1</span> Sample</h2>
    <div class="body">
<?php if ($file === null): ?>
      <p>There is no sample file for this language.</p>
<?php else: ?>
      <p>The file as it is in the repository, rendered with <code><?= e(php_call('new RenderOptions', array_filter($arguments, static fn (mixed $v): bool => $v !== null))) ?></code>. Every line has an anchor: <a href="#L3">#L3</a> marks line 3.</p>
      <?= code($id, $source, new RenderOptions(...$arguments)) ?>
<?php endif ?>
      <nav class="pager" aria-label="Languages">
        <span><?php if ($previous !== null): ?><a href="/languages/<?= e($previous) ?>" rel="prev">← <?= e($previous) ?></a><?php endif ?></span>
        <a href="/languages">all languages</a>
        <span><?php if ($next !== null): ?><a href="/languages/<?= e($next) ?>" rel="next"><?= e($next) ?> →</a><?php endif ?></span>
      </nav>
    </div>
  </section>
</article>
