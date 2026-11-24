<?php
/**
 * The playground's output panes. Without JavaScript they stand one after the other;
 * site.js turns them into tabs.
 *
 * @var array{code: string, lang: string, theme: string, renderer: string, block: array<string, bool|string>, loaded: bool} $playground
 * @var array{error: string, shown: string, raw: string, rawLanguage: string, tokens: list<array{string, string}>, more: int} $result
 */
?>
<?php if ($result['error'] !== ''): ?>
<p class="pg-message" role="status"><?= e($result['error']) ?></p>
<?php else: ?>
<section class="pane" data-pane="rendered" aria-labelledby="pane-rendered">
  <h2 class="pane-title" id="pane-rendered">Rendered</h2>
  <?= $result['shown'] ?>
</section>
<section class="pane" data-pane="raw" aria-labelledby="pane-raw">
  <h2 class="pane-title" id="pane-raw">Raw output</h2>
  <?= code($result['rawLanguage'], $result['raw']) ?>
</section>
<section class="pane" data-pane="tokens" aria-labelledby="pane-tokens">
  <h2 class="pane-title" id="pane-tokens">Tokens</h2>
  <div class="scroll-x pg-tokens">
    <table>
      <thead><tr><th scope="col">kind</th><th scope="col">text</th></tr></thead>
      <tbody>
<?php foreach ($result['tokens'] as [$kind, $text]): ?>
        <tr><td><?= e($kind) ?></td><td><code><?= e(strtr($text, ["\n" => "↵", "\t" => "→", " " => "·", "\e" => "␛"])) ?></code></td></tr>
<?php endforeach ?>
      </tbody>
    </table>
  </div>
<?php if ($result['more'] > 0): ?>
  <p class="note"><?= number_format($result['more']) ?> more tokens are not listed.</p>
<?php endif ?>
</section>
<?php endif ?>
