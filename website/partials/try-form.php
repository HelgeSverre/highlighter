<?php
/**
 * The try-it form. Posts to /try; site.js sends the same post with fetch and puts the
 * answer in the output, so the page stays where it is.
 *
 * @var array{code: ?string, lang: string, theme: string, flags: list<string>} $try
 * @var array{html: string, error: string} $result
 */
use HelgeSverre\Highlighter\Theme\Themes;

?>
<form class="try" method="post" action="/try#try-output" data-try>
  <div class="try-controls">
    <label>Language
      <select name="lang">
<?php foreach (highlighter()->languages()->ids() as $id): ?>
        <option value="<?= e($id) ?>"<?= $id === $try['lang'] ? ' selected' : '' ?>><?= e($id) ?></option>
<?php endforeach ?>
      </select>
    </label>
    <label>Theme
      <select name="theme">
<?php foreach (Themes::names() as $name): ?>
        <option value="<?= e($name) ?>"<?= $name === $try['theme'] ? ' selected' : '' ?>><?= e($name) ?></option>
<?php endforeach ?>
      </select>
    </label>
<?php foreach (TRY_FLAGS as $flag => $label): ?>
    <label class="check"><input type="checkbox" name="<?= e($flag) ?>" value="1"<?= in_array($flag, $try['flags'], true) ? ' checked' : '' ?>> <?= e($label) ?></label>
<?php endforeach ?>
  </div>
  <label class="try-source"><span class="visually-hidden">Code</span>
    <textarea name="code" rows="10" spellcheck="false" autocapitalize="off" autocomplete="off" maxlength="<?= TRY_LIMIT ?>"><?= e($try['code'] ?? TRY_SAMPLE) ?></textarea>
  </label>
  <p class="try-submit"><button type="submit">Highlight</button> <span class="hint">Up to 20 KB. Nothing is stored.</span></p>
</form>
<div class="try-output" id="try-output" aria-live="polite">
<?php if ($result['error'] !== ''): ?>
  <p class="try-error"><?= e($result['error']) ?></p>
<?php else: ?>
  <?= $result['html'] ?>
<?php endif ?>
</div>
