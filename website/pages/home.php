<?php
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\TokenKind;

$title = '';
$lede = 'A syntax highlighter for PHP 8.5. It reads 58 languages and writes HTML, ANSI, SVG, PNG or JSON, in one pass and with no dependencies.';

$source = <<<'PHP'
    <?php

    namespace App\Billing;

    final readonly class Invoice
    {
        public function __construct(private TaxRates $rates) {}

        /** @param list<Line> $lines amounts in cents */
        public function total(array $lines, string $country): int
        {
            $net = array_sum(array_map(fn (Line $line) => $line->price * $line->quantity, $lines));

            // TODO: round per line, as the tax office does
            return $net + (int) round($net * $this->rates->for($country));
        }
    }
    PHP;

$arguments = ['lineNumbers' => true, 'highlight' => [15], 'fileName' => 'src/Billing/Invoice.php', 'languageBadge' => true, 'copyButton' => true];

$call = php_call('new RenderOptions', $arguments);
$usage = <<<PHP
    use HelgeSverre\\Highlighter\\Highlighter;
    use HelgeSverre\\Highlighter\\Renderer\\RenderOptions;
    use HelgeSverre\\Highlighter\\Theme\\Themes;

    \$highlighter = new Highlighter(theme: Themes::auto());

    echo \$highlighter->styleTag();   // the stylesheet, once per page
    echo \$highlighter->block(\$code, 'php', {$call});
    PHP;

// The token kinds in the example, counted from the same token stream the block is made of.
$unstyled = highlighter()->theme()->unstyledKinds();
$kinds = [];
foreach (highlighter()->tokens($source, 'php') as $token) {
    if ($token->kind !== TokenKind::Plain && ! in_array($token->kind, $unstyled, true)) {
        $kinds[$token->kind->value] = ($kinds[$token->kind->value] ?? 0) + 1;
    }
}
$rules = '';
foreach (array_keys($kinds) as $kind) {
    $rules .= '.inspect:has([data-kind="' . $kind . '"]:is(:hover,:focus-visible,[aria-pressed="true"])) .hl-code .hl-' . $kind . '{background:var(--mark);color:var(--mark-ink);box-shadow:0 0 0 1px var(--mark)}';
}
$head = '<style>' . $rules . '</style>';

$languages = languages();
$configured = count(array_filter($languages, static fn (array $language): bool => $language['grammar'] === 'KeywordGrammar'));

$try = try_input([]);
$result = try_render([...$try, 'code' => TRY_SAMPLE]);
?>
<article class="sheet">
  <header class="sheet-head">
    <p class="margin">PHP 8.5<br>MIT licence</p>
    <div>
      <h1>A syntax highlighter for PHP 8.5</h1>
      <p class="lede">It reads source code in 58 languages and writes it out as HTML, as ANSI for the terminal, as an SVG or PNG image, or as a JSON token stream. It scans the source once and needs nothing but PHP.</p>
      <?= code('bash', 'composer require helgesverre/highlighter') ?>
    </div>
  </header>

  <section aria-labelledby="example">
    <h2 class="margin" id="example"><span class="n">§1</span> Example</h2>
    <div class="body">
      <p>Two calls: the stylesheet once per page, then one call per block.</p>
      <?= code('php', $usage) ?>
      <p>The block below is that call's output for the code of an invoice class, made when this page was requested.</p>
      <div class="inspect">
        <?= code('php', $source, new RenderOptions(...$arguments)) ?>
        <div class="kinds">
          <p class="kinds-head" id="kinds-head">Token kinds in this block. Point at one, or tab to it, to mark its tokens.</p>
          <ul aria-labelledby="kinds-head">
<?php foreach ($kinds as $kind => $count): ?>
            <li><button type="button" data-kind="<?= e($kind) ?>" aria-pressed="false"><span class="k">hl-<?= e($kind) ?></span> <span class="c"><?= $count ?></span></button></li>
<?php endforeach ?>
          </ul>
          <p class="token-status" data-token-status hidden></p>
        </div>
      </div>
    </div>
  </section>

  <section aria-labelledby="facts">
    <h2 class="margin" id="facts"><span class="n">§2</span> In brief</h2>
    <div class="body">
      <dl class="facts">
        <dt><a href="/languages">Languages</a></dt>
        <dd><?= count($languages) ?>, from PHP, Blade and Twig to Nix, LaTeX and HTTP messages. <?= $configured ?> are a keyword table read by one <code>KeywordGrammar</code>; the other <?= count($languages) - $configured ?> have a lexer of their own. Templates, Markdown and diffs highlight the languages they embed.</dd>
        <dt>One pass</dt>
        <dd>A grammar scans the source once, in whole runs (<code>strcspn</code>, <code>strspn</code>), and writes each run straight to the renderer. No token objects are built in between. Every input byte comes out exactly once, and broken or mislabelled code never throws.</dd>
        <dt>Speed</dt>
        <dd>About 0.1 ms for a 40-line snippet and 4.9 ms for 30 KB of JavaScript, on PHP 8.5 without OPcache on Apple Silicon (<code>composer bench</code>). The footer of this page shows what its own blocks took.</dd>
        <dt>Requires</dt>
        <dd>PHP 8.5 and nothing else. The SVG and PNG renderers also use ext-mbstring, and PNG uses ext-gd with FreeType and a font file you pass.</dd>
        <dt>Renderers</dt>
        <dd>HTML spans with a stylesheet, inline <code>&lt;font&gt;</code> colours, ANSI (truecolour, 256, 16 or none), JSON tokens, SVG and PNG. A renderer is one interface with three methods.</dd>
        <dt><a href="/blocks">Blocks</a></dt>
        <dd>Line numbers, highlighted, added, removed and focused lines, a header with title, file name, language badge and copy button, collapsible ranges, wrapping, bracket pairs, indent guides, and diffs with the changed words marked.</dd>
        <dt><a href="/themes">Themes</a></dt>
        <dd>github-dark, github-light, classic, and auto, which follows the reader's colour scheme. Every colour and spacing is a CSS custom property.</dd>
        <dt><a href="/integrations">Bridges</a></dt>
        <dd>CommonMark, Laravel (Blade), Twig, Symfony, Craft CMS, Statamic, Latte, Parsedown and Fluid, and a command-line tool.</dd>
      </dl>
    </div>
  </section>

  <section aria-labelledby="try">
    <h2 class="margin" id="try"><span class="n">§3</span> Try it</h2>
    <div class="body">
      <p>Paste code and pick a language. The server highlights it and sends back the block. For every renderer and the raw output, use <a href="/demo">the playground</a>.</p>
      <?php require __DIR__ . '/../partials/try-form.php'; ?>
    </div>
  </section>
</article>
