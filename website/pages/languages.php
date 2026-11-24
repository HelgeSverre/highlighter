<?php
$title = 'Languages';
$languages = languages();
$lede = count($languages) . ' languages, with their aliases, file extensions and grammars.';
$configured = count(array_filter($languages, static fn (array $language): bool => $language['grammar'] === 'KeywordGrammar'));

$list = static fn (array $items): string => $items === [] ? '<span class="none">·</span>' : e(implode(' ', $items));
?>
<article class="sheet">
  <header class="sheet-head">
    <p class="margin">/languages</p>
    <div>
      <h1>Languages</h1>
      <p class="lede"><?= count($languages) ?> languages. This list is read from <code>LanguageRegistry</code> when the page is requested, so it is the list the library has. Each id opens the language's sample file from <code>examples/</code>, highlighted.</p>
    </div>
  </header>

  <section aria-labelledby="index">
    <h2 class="margin" id="index"><span class="n">§1</span> Index</h2>
    <div class="body">
      <p>Any id or alias works as the language argument: <code>block($code, 'yml')</code> is YAML. <code>detect()</code> picks a language from a file name by its extension, or by the whole name for files like <code>Dockerfile.dev</code>, <code>Makefile</code> and <code>.env.local</code>.</p>
      <div class="scroll-x">
        <table class="languages">
          <thead>
            <tr><th scope="col">id</th><th scope="col">aliases</th><th scope="col">extensions</th><th scope="col">file names</th><th scope="col">grammar</th></tr>
          </thead>
          <tbody>
<?php foreach ($languages as $id => $language): ?>
            <tr>
              <td class="id"><a href="/languages/<?= e($id) ?>"><?= e($id) ?></a></td>
              <td><?= $list($language['aliases']) ?></td>
              <td><?= $list(array_map(static fn (string $ext): string => '.' . $ext, $language['extensions'])) ?></td>
              <td><?= $list($language['filenames']) ?></td>
              <td><?= e($language['grammar']) ?></td>
            </tr>
<?php endforeach ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>

  <section aria-labelledby="strategies">
    <h2 class="margin" id="strategies"><span class="n">§2</span> Two kinds of grammar</h2>
    <div class="body">
      <p><?= $configured ?> languages are a <code>GrammarConfig</code>: keyword lists, comment and string delimiters and a few switches, read by one <code>KeywordGrammar</code>. The other <?= count($languages) - $configured ?> need more than a keyword table can say. In F#, <code>'a'</code> is a character and <code>'a</code> a type variable; in YAML a scalar is a key only when a colon follows; in a shell script a word is a command or an argument by where it stands. Those have a lexer each. Both kinds implement one <code>Grammar</code> interface and write to the same renderers.</p>
      <p>Templates and documents nest the languages they contain: PHP in Blade, scripts and styles in HTML, fenced code in Markdown, shell in a Dockerfile's <code>RUN</code>, the file's own language in a diff, and SQL in a PHP heredoc labelled <code>SQL</code>. <a href="/extending">Extending</a> shows how to add a language of your own.</p>
    </div>
  </section>
</article>
