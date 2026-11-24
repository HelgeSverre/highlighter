<?php
use HelgeSverre\Highlighter\Renderer\ImageOptions;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Renderer\SvgRenderer;
use HelgeSverre\Highlighter\Theme\Themes;

$title = 'Integrations';
$lede = 'The framework bridges, the command line, and pictures of code.';

// Setup for each bridge, from docs/bridges.md. [name, package, anchor, [language, code]...]
$bridges = [
    ['CommonMark', 'league/commonmark ^2.7', 'commonmark', [
        ['php', "\$environment->addExtension(new HighlighterExtension(\$highlighter));\n\necho \$highlighter->styleTag(), new MarkdownConverter(\$environment)->convert(\$markdown);"],
        ['markdown', "```php {3-5} title=\"Create a user\" showLineNumbers\n…\n```"],
    ]],
    ['Laravel', 'illuminate/view ^12 or ^13, auto-discovered', 'laravel', [
        ['blade', "@highlightStyles\n\n@highlight('php', ['lineNumbers' => true, 'highlight' => '2'])\n<?php\necho 'hello';\n@endhighlight\n\n<x-highlight :language=\"\$lang\" :code=\"\$snippet\" :options=\"['wrap' => true]\" />"],
    ]],
    ['Twig', 'twig/twig ^3.21', 'twig', [
        ['php', "\$twig->addExtension(new \\HelgeSverre\\Highlighter\\Bridge\\Twig\\HighlighterExtension());"],
        ['twig', "<style>{{ highlight_css() }}</style>\n\n{{ snippet.code|highlight(snippet.language, { lineNumbers: true }) }}"],
    ]],
    ['Symfony', 'symfony/http-kernel ^7.3 or ^8', 'symfony', [
        ['php', "// config/bundles.php\nHelgeSverre\\Highlighter\\Bridge\\Symfony\\HighlighterBundle::class => ['all' => true],"],
        ['yaml', "# config/packages/highlighter.yaml\nhighlighter:\n  theme: auto\n  options:\n    lineNumbers: true"],
    ]],
    ['Craft CMS', 'the Twig extension, from a module', 'craft-cms', [
        ['php', "Craft::\$app->getView()->registerTwigExtension(new HighlighterExtension());"],
    ]],
    ['Statamic', 'statamic/cms ^6, auto-discovered', 'statamic', [
        ['text', "{{ highlight:styles }}\n\n{{ snippet | highlight:php:line_numbers }}\n{{ highlight:js copy_button=\"true\" }}let a = 1;{{ /highlight:js }}"],
    ]],
    ['Latte', 'latte/latte ^3.1', 'latte', [
        ['php', "\$latte->addExtension(new \\HelgeSverre\\Highlighter\\Bridge\\Latte\\HighlighterExtension());"],
        ['text', "{highlightStyles()}\n{\$code|highlight: php, [wrap: true]}"],
    ]],
    ['Parsedown', 'erusev/parsedown ^1.8, also Kirby and Pico', 'parsedown', [
        ['php', "echo \$highlighter->styleTag(), new HighlightedParsedown(\$highlighter)->text(\$markdown);"],
    ]],
    ['Fluid', 'typo3fluid/fluid ^5, TYPO3 14', 'fluid', [
        ['xml', "{namespace hl=HelgeSverre\\Highlighter\\Bridge\\Fluid\\ViewHelpers}\n\n<hl:styles />\n<hl:highlight language=\"php\" code=\"{snippet.code}\" lineNumbers=\"1\" />"],
    ]],
];

// The command line, run in this process with bin/highlight's own Command class.
$gross = "<?php\n/** @param int \$net in cents */\nfunction gross(int \$net): int\n{\n    return \$net + intdiv(\$net, 4);\n}\n\necho \"Total: \", gross(80), \"\\n\";\n";
$runs = [
    ["cat gross.php | highlight - --lang=php \\\n    --line-numbers --highlight-lines=5 --color=always", ['-', '--lang=php', '--line-numbers', '--highlight-lines=5', '--color=always'], $gross, true],
    ['highlight --list', ['--list'], '', false],
    ["echo 'x = 1' | highlight - --lang=python --renderer=json", ['-', '--lang=python', '--renderer=json'], "x = 1\n", false],
];
$terminals = [];
$start = hrtime(true);
foreach ($runs as [$typed, $arguments, $stdin, $ansi]) {
    [$output] = cli($arguments, $stdin);
    $terminals[] = terminal($typed, rtrim($output, "\n"), $ansi);
}
stats(count($runs), (hrtime(true) - $start) / 1e9);

// A real SVG, drawn by SvgRenderer now.
$svgArguments = ['lineNumbers' => true, 'highlight' => [5]];
$svg = timed(static fn (): string => highlighter()->highlight($gross, 'php', new SvgRenderer(
    Themes::githubDark(),
    new RenderOptions(...$svgArguments),
    new ImageOptions(windowTitle: 'gross.php'),
)));
?>
<article class="sheet">
  <header class="sheet-head">
    <p class="margin">/integrations</p>
    <div>
      <h1>Integrations</h1>
      <p class="lede">Bridges put the highlighter into Markdown, templates and frameworks. None of their packages is a dependency: require the one you use. Every bridge prints the same block markup as <code>block()</code>, and takes the <code>RenderOptions</code> names as options.</p>
    </div>
  </header>

  <section aria-labelledby="bridges">
    <h2 class="margin" id="bridges"><span class="n">§1</span> Bridges</h2>
    <div class="body">
      <p>Each needs the theme stylesheet once per page, and its setup is the few lines below. Install steps, options, limits and recipes for other systems (Drupal, Kirby, Hyde, Jigsaw, Filament, spatie/laravel-markdown and more) are in <?= doc('bridges.md', 'Framework bridges') ?>.</p>
<?php foreach ($bridges as [$name, $package, $anchor, $snippets]): ?>
      <div class="bridge">
        <h3><?= e($name) ?> <span class="pkg"><?= e($package) ?></span></h3>
<?php foreach ($snippets as [$language, $source]): ?>
        <?= code($language, $source) ?>
<?php endforeach ?>
        <p class="note"><?= doc('bridges.md', 'Setup and options for ' . $name, $anchor) ?></p>
      </div>
<?php endforeach ?>
    </div>
  </section>

  <section aria-labelledby="cli">
    <h2 class="margin" id="cli"><span class="n">§2</span> Command line</h2>
    <div class="body">
      <p><code>vendor/bin/highlight</code> writes ANSI to a terminal, an HTML page, JSON tokens or an image. These ran when the page was requested, through the same <code>Command</code> class the script uses; the colours are its truecolour escapes turned into HTML.</p>
<?php foreach ($terminals as $terminal): ?>
      <?= $terminal ?>
<?php endforeach ?>
      <p>Colour is on only when writing to a terminal, unless <code>--color=always</code>, and honours <code>NO_COLOR</code> and <code>FORCE_COLOR</code>. Control bytes in the source are printed as visible symbols, so highlighted input cannot drive the terminal. Every flag is in <?= doc('cli.md', 'Command line') ?>.</p>
    </div>
  </section>

  <section aria-labelledby="images">
    <h2 class="margin" id="images"><span class="n">§3</span> Images</h2>
    <div class="body">
      <p><code>SvgRenderer</code> draws a standalone SVG: one <code>&lt;text&gt;</code> per line, laid out on a grid of character cells. This one was drawn for this request and is inlined into the page:</p>
      <?= code('php', "\$svg = \$highlighter->highlight(\$code, 'php', new SvgRenderer(\n    Themes::githubDark(),\n    " . php_call('new RenderOptions', $svgArguments) . ",\n    new ImageOptions(windowTitle: 'gross.php'),\n));") ?>
      <div class="figure-svg" role="img" aria-label="The gross.php sample drawn as an SVG image, with line numbers and line 5 highlighted, in the github-dark theme"><?= $svg ?></div>
      <p><code>PngRenderer</code> draws the same layout into a PNG with ext-gd and a TrueType or OpenType font file you pass; pass the font, since none is bundled. Options and limits are in <?= doc('images.md', 'Images') ?>.</p>
    </div>
  </section>
</article>
