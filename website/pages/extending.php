<?php
use HelgeSverre\Highlighter\Grammar\GrammarConfig;
use HelgeSverre\Highlighter\Grammar\KeywordGrammar;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\Renderer;
use HelgeSverre\Highlighter\Theme\Style;
use HelgeSverre\Highlighter\Theme\Themes;
use HelgeSverre\Highlighter\TokenKind;

$title = 'Extending';
$lede = 'Add a language by configuration or with a lexer, change a theme, or write a renderer.';

/** The code between two marker comments in this file, so the page shows exactly what it ran. */
$excerpt = static function (string $name): string {
    $file = (string) file_get_contents(__FILE__);
    $start = strpos($file, "// {$name}:start\n");
    $end = strpos($file, "// {$name}:end");
    if ($start === false || $end === false) {
        return '';
    }
    $start += strlen("// {$name}:start\n");

    return rtrim(substr($file, $start, $end - $start));
};

// A highlighter of this page's own, so the language it registers stays on this page.
$highlighter = new Highlighter(theme: Themes::auto());

// gleam:start
$gleam = new KeywordGrammar(GrammarConfig::fromArray([
    'keywords' => ['fn', 'pub', 'let', 'case', 'import', 'type', 'use', 'const', 'todo'],
    'types' => ['Int', 'Float', 'String', 'Bool', 'List', 'Result', 'Nil'],
    'constants' => ['True', 'False', 'Ok', 'Error'],
    'lineComments' => ['//'],
    'functionDeclarators' => ['fn'],
    'functionCalls' => true,
    'capitalizedTypes' => true,
]));

$highlighter->languages()->register('gleam', $gleam, extensions: ['gleam']);
// gleam:end

$gleamCode = <<<'GLEAM'
    import gleam/list

    // The total of a basket, in cents
    pub fn total(items: List(Item)) -> Int {
      items
      |> list.map(fn(item) { item.price * item.quantity })
      |> list.fold(0, fn(sum, x) { sum + x })
    }
    GLEAM;

// theme:start
$theme = Themes::githubLight()
    ->withStyle(TokenKind::Keyword, new Style('#7a2e8e', bold: true))
    ->withStyle(TokenKind::Comment, new Style('#6b6355', italic: true))
    ->withClassPrefix('my-');

$mine = new Highlighter($highlighter->languages(), $theme);
// theme:end

$head = '<style>' . $theme->css . '.my-block{--my-block-margin:0}</style>';

// renderer:start
/** Plain text with every keyword in capitals: a renderer is three methods. */
final class ShoutingRenderer implements Renderer
{
    private string $out = '';

    public function open(): void
    {
        $this->out = '';
    }

    public function write(TokenKind $kind, string $text): void
    {
        $this->out .= $kind === TokenKind::Keyword ? strtoupper($text) : $text;
    }

    public function flush(): string
    {
        return $this->out;
    }
}

$loop = <<<'PHP'
    <?php
    foreach ($items as $item) {
        if ($item->free) continue;
        yield $item;
    }
    PHP;

$shouted = $highlighter->highlight($loop, 'php', new ShoutingRenderer());
// renderer:end
?>
<article class="sheet">
  <header class="sheet-head">
    <p class="margin">/extending</p>
    <div>
      <h1>Extending</h1>
      <p class="lede">Languages, themes and renderers are all open. The language, theme and renderer below are run when the page is requested, and their samples are read from the page's own source, so what you see is what ran.</p>
    </div>
  </header>

  <section aria-labelledby="config">
    <h2 class="margin" id="config"><span class="n">§1</span> A language by configuration</h2>
    <div class="body">
      <p>Most languages are data: keyword lists, comment and string delimiters, and switches for what else to recognise. <code>GrammarConfig</code> holds it and <code>KeywordGrammar</code> reads it. Gleam is not built in; this page registers it.</p>
      <?= code('php', $excerpt('gleam')) ?>
      <p class="io">and highlights this Gleam with it:</p>
      <?= frame(timed(static fn (): string => $highlighter->block($gleamCode, 'gleam'))) ?>
      <p>Grammars can also be registered as a factory, <code>fn () =&gt; new KeywordGrammar(…)</code>, built on first use. <?= doc('adding-a-language.md', 'Adding a language', 'grammarconfig-reference') ?> lists every <code>GrammarConfig</code> key.</p>
    </div>
  </section>

  <section aria-labelledby="lexer">
    <h2 class="margin" id="lexer"><span class="n">§2</span> A language with a lexer</h2>
    <div class="body">
      <p>When a keyword table cannot say what a token is, write a <code>Grammar</code>: one method that scans the code and writes runs to the renderer. It must write every byte exactly once, never throw on content, and stay linear in the length of the input.</p>
      <?= code('php', <<<'PHP'
          use HelgeSverre\Highlighter\Grammar\Grammar;
          use HelgeSverre\Highlighter\Renderer\Renderer;
          use HelgeSverre\Highlighter\TokenKind;

          final class IniLikeLexer implements Grammar
          {
              public function tokenize(string $code, Renderer $out): void
              {
                  $pos = 0;
                  $len = strlen($code);
                  while ($pos < $len) {
                      $end = strcspn($code, "\n", $pos); // a line, in one C call
                      $line = substr($code, $pos, $end);
                      $kind = match ($line[0] ?? '') {
                          ';', '#' => TokenKind::Comment,
                          '[' => TokenKind::Keyword,
                          default => TokenKind::Plain,
                      };
                      if ($line !== '') {
                          $out->write($kind, $line);
                      }
                      if ($pos + $end < $len) {
                          $out->write(TokenKind::Plain, "\n");
                      }
                      $pos += $end + 1;
                  }
              }
          }

          $highlighter->languages()->register('inilike', fn () => new IniLikeLexer(), extensions: ['inl']);
          PHP) ?>
      <p>A lexer that embeds another language takes the <code>LanguageRegistry</code> and hands that part to its grammar. <?= doc('adding-a-language.md', 'Adding a language', 'approach-2-hand-written-lexer-for-complex-languages') ?> covers both approaches, the token kinds, and the tests a new language needs.</p>
    </div>
  </section>

  <section aria-labelledby="theme">
    <h2 class="margin" id="theme"><span class="n">§3</span> A theme</h2>
    <div class="body">
      <p>Change a built-in theme one kind at a time, and give it a class prefix of its own so it can sit next to another on one page:</p>
      <?= code('php', $excerpt('theme')) ?>
      <p class="io">The Gleam sample in that theme, with <code>$mine-&gt;styleTag()</code> on the page:</p>
      <?= frame(timed(static fn (): string => $mine->block($gleamCode, 'gleam'))) ?>
    </div>
  </section>

  <section aria-labelledby="renderer">
    <h2 class="margin" id="renderer"><span class="n">§4</span> A renderer</h2>
    <div class="body">
      <p>A renderer receives runs of text with their token kind and returns a string. It owns its escaping. This one writes plain text with the keywords in capitals:</p>
      <?= code('php', $excerpt('renderer')) ?>
      <p class="io">What <code>$shouted</code> holds:</p>
      <?= code('text', $shouted) ?>
      <p>A renderer that wants diff line states and inline changes implements <code>DiffRenderer</code>; see <?= doc('diffs.md', 'Diffs', 'in-your-own-renderer') ?>.</p>
    </div>
  </section>
</article>
