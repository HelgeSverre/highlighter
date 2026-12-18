<?php
/**
 * @var array{code: string, lang: string, theme: string, renderer: string, block: array<string, bool|string>, loaded: bool} $playground
 * @var array{error: string, shown: string, raw: string, rawLanguage: string, tokens: list<array{string, string}>, more: int} $result
 */
use HelgeSverre\Highlighter\Theme\Themes;

$title = 'Playground';
$lede = 'Highlight your own code with any language, theme, renderer and block option.';
$wide = true;
$head = '<link rel="stylesheet" href="/assets/xterm/xterm.min.css"><script src="/assets/xterm/xterm.min.js" defer></script>';
$state = $playground['block'];
?>
<article class="playground">
  <h1 class="visually-hidden">Playground</h1>
  <form class="pg" method="post" action="/playground" data-playground<?= $playground['loaded'] ? ' data-sample' : '' ?>>
    <div class="form-box pg-controls">
      <div class="bar">
        <label>Language
          <select name="lang">
<?php foreach (array_unique([...highlighter()->languages()->ids(), $playground['lang']]) as $id): ?>
            <option value="<?= e($id) ?>"<?= $id === $playground['lang'] ? ' selected' : '' ?>><?= e($id) ?></option>
<?php endforeach ?>
          </select>
        </label>
        <label>Theme
          <select name="theme">
<?php foreach (Themes::names() as $name): ?>
            <option value="<?= e($name) ?>"<?= $name === $playground['theme'] ? ' selected' : '' ?>><?= e($name) ?></option>
<?php endforeach ?>
          </select>
        </label>
        <label>Renderer
          <select name="renderer">
<?php foreach (RENDERERS as $name => $label): ?>
            <option value="<?= e($name) ?>"<?= $name === $playground['renderer'] ? ' selected' : '' ?>><?= e($label) ?></option>
<?php endforeach ?>
          </select>
        </label>
        <span class="bar-end">
          <button type="submit" name="load" value="1" class="quiet">Load sample</button>
          <button type="submit">Render</button>
        </span>
      </div>
      <details class="pg-options"<?= block_given($state) !== [] ? ' open' : '' ?>>
        <summary>Block options <span class="hint">HTML spans and SVG</span></summary>
        <?php require __DIR__ . '/../partials/block-options.php'; ?>
      </details>
    </div>
    <label class="pg-editor"><span class="visually-hidden">Code</span>
      <textarea name="code" wrap="off" spellcheck="false" autocapitalize="off" autocomplete="off" maxlength="<?= PLAYGROUND_LIMIT ?>"><?= e($playground['code']) ?></textarea>
    </label>
  </form>
  <div class="pg-output">
    <div class="tabs" role="tablist" aria-label="Output" data-tabs hidden>
      <button type="button" role="tab" data-tab="rendered" aria-selected="true">Rendered</button>
      <button type="button" role="tab" data-tab="raw" aria-selected="false">Raw output</button>
      <button type="button" role="tab" data-tab="tokens" aria-selected="false">Tokens</button>
    </div>
    <div class="panes" id="pg-output" aria-live="polite">
<?php require __DIR__ . '/../partials/playground-output.php'; ?>
    </div>
  </div>
</article>
