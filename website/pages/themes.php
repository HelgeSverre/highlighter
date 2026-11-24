<?php
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Theme\Themes;

$title = 'Themes';
$lede = 'The built-in themes side by side, and how a page restyles a block through CSS custom properties.';

$samples = [
    'php' => <<<'PHP'
        <?php
        /** @param int $net in cents */
        function gross(int $net): int
        {
            return $net + intdiv($net, 4);
        }

        echo "Total: ", gross(80), "\n";
        PHP,
    'ts' => <<<'TS'
        interface User {
          id: number;
          name: string;
        }

        // Greets one user by name
        export function greet(u: User) {
          return `Hello, ${u.name}!`;
        }
        TS,
];

// Each theme gets its own class prefix, so three stylesheets share the page.
$themes = ['github-dark', 'github-light', 'classic'];
$css = '';
$rows = [];
foreach ($themes as $i => $name) {
    $theme = (Themes::byName($name) ?? Themes::default())->withClassPrefix('t' . $i . '-');
    $css .= $theme->css . '.t' . $i . '-block{--t' . $i . '-block-margin:0}';
    $highlighter = new Highlighter(highlighter()->languages(), $theme);
    foreach ($samples as $language => $source) {
        $rows[$language][$name] = frame(timed(static fn (): string => $highlighter->block($source, $language)));
    }
}

$restyle = <<<'CSS'
    .restyled .hl-block {
      --hl-keyword-color: light-dark(#a3245b, #ff8fbf);
      --hl-string-color: light-dark(#2d6a36, #8fd99c);
      --hl-highlighted-background: light-dark(rgb(255 225 74 / 0.4), rgb(245 214 61 / 0.16));
      --hl-code-padding-inline: 2em;
      --hl-gutter-gap: 1.5em;
      --hl-line-number-color: light-dark(#a39d8c, #6d685c);
    }
    CSS;

$head = '<style>' . $css . $restyle . '</style>';

// The part of this site's stylesheet that restyles every block, read from the file itself.
$siteCss = (string) file_get_contents(__DIR__ . '/../assets/site.css');
$from = strpos($siteCss, '.hl-block {');
$to = strpos($siteCss, '/* --- The token-kind inspector');
$siteRules = $from !== false && $to !== false ? trim(substr($siteCss, $from, $to - $from)) : '';
?>
<article class="sheet">
  <header class="sheet-head">
    <p class="margin">/themes</p>
    <div>
      <h1>Themes</h1>
      <p class="lede">A theme maps each token kind to a colour and owns the stylesheet. Four are built in. Every block on this page was rendered with them when you asked for it.</p>
    </div>
  </header>

  <section aria-labelledby="builtin">
    <h2 class="margin" id="builtin"><span class="n">§1</span> Built in</h2>
    <div class="body">
      <p><code>Themes::githubDark()</code> is the default. <code>githubLight()</code> uses the same mapping from kind to colour, from GitHub's Primer palette; <code>classic()</code> is the library's own, on parchment. Every token colour is at least 4.5:1 against its background, also on highlighted, added and removed lines, and a test holds the themes to it.</p>
<?php foreach ($rows as $language => $cells): ?>
      <div class="theme-row wide">
<?php foreach ($cells as $name => $block): ?>
        <figure><?= $block ?><figcaption><?= e($name) ?></figcaption></figure>
<?php endforeach ?>
      </div>
<?php endforeach ?>
      <p class="note">Each theme here has its own class prefix (<code>withClassPrefix('t0-')</code> and so on), so the three stylesheets do not override each other on one page.</p>
    </div>
  </section>

  <section aria-labelledby="auto">
    <h2 class="margin" id="auto"><span class="n">§2</span> auto</h2>
    <div class="body">
      <p><code>Themes::auto()</code> is github-light, and github-dark when the reader's system is set to dark, with no script: the stylesheet carries both palettes and switches with <code>prefers-color-scheme</code>. This site uses it for all of its own blocks, so they follow the page. Switch your system's appearance to see this one change.</p>
      <?= code('php', $samples['php']) ?>
      <p>To pair two other themes, or to switch with a class instead of the media query:</p>
      <?= code('php', <<<'PHP'
          use HelgeSverre\Highlighter\Theme\{DarkMode, Themes};

          // Dark when the system is set to dark:
          $theme = Themes::dual(Themes::githubLight(), Themes::githubDark());

          // Dark under a .hl-dark class, on the block or any ancestor:
          $theme = Themes::dual(Themes::githubLight(), Themes::githubDark(), DarkMode::CssClass);
          PHP) ?>
    </div>
  </section>

  <section aria-labelledby="properties">
    <h2 class="margin" id="properties"><span class="n">§3</span> Custom properties</h2>
    <div class="body">
      <p>Every colour and spacing in the stylesheet is a custom property, declared on <code>:where(.hl-block)</code>, which has zero specificity. A page sets properties on <code>.hl-block</code> and wins, in whatever order the stylesheets load. This CSS is on this page:</p>
      <?= code('css', $restyle) ?>
      <p class="io">and restyles this block, the same call as above with <code>lineNumbers: true, highlight: [5]</code>:</p>
      <div class="restyled"><?= code('php', $samples['php'], new RenderOptions(lineNumbers: true, highlight: [5])) ?></div>
      <p>The site itself changes its blocks only this way. These are the rules from its stylesheet, <code>assets/site.css</code>, read from the file:</p>
      <?= code('css', $siteRules) ?>
      <p><?= doc('block-anatomy.md', 'Block anatomy', 'custom-properties') ?> lists every property and its default.</p>
    </div>
  </section>

  <section aria-labelledby="own">
    <h2 class="margin" id="own"><span class="n">§4</span> Your own</h2>
    <div class="body">
      <p>Themes are immutable. <code>withStyle()</code> returns a copy with one kind changed; colours are validated, since they end up in HTML, CSS and ANSI escapes. A whole theme is a <code>Theme</code> with a style per kind. <a href="/extending#theme">Extending</a> has a worked example.</p>
      <?= code('php', <<<'PHP'
          use HelgeSverre\Highlighter\Theme\{Style, Themes};
          use HelgeSverre\Highlighter\TokenKind;

          $theme = Themes::githubDark()
              ->withStyle(TokenKind::Comment, new Style('#7a7a7a', italic: true))
              ->withClassPrefix('code-');

          // .code-comment{…}, and the markup uses code-* classes
          echo new Highlighter(theme: $theme)->styleTag();
          PHP) ?>
    </div>
  </section>
</article>
