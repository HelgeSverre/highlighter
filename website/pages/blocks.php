<?php
use HelgeSverre\Highlighter\Renderer\RenderOptions;

$title = 'Blocks';
$lede = 'Every part a code block can have, each next to the PHP that made it.';

// --- The workbench: one block whose options come from the form below it. ---------

$anatomy = <<<'PHP'
    <?php

    final class CartController
    {
        public function applyDiscount(Request $request, Cart $cart): Response
        {
            $code = $request->string('code')->trim()->upper();
            $discount = Discount::query()->where('code', $code)->whereNull('used_at')->first();

            if ($discount === null) {
                return back()->withErrors(['code' => trans('discount.unknown')]);
            }

            if ($discount->expiresAt->isPast()) {
                throw new DiscountExpired("The code {$code} has expired, so it can no longer be applied to this cart or to any later order.");
            }

            $cart->apply($discount);
            $cart->save();

            event(new DiscountApplied($cart, $discount));

            return redirect()->route('cart.show')->with('status', 'Discount applied.');
        }
    }
    PHP;

$flags = ['lineNumbers' => 'line numbers', 'wrap' => 'wrap', 'languageBadge' => 'badge', 'copyButton' => 'copy button', 'bracketPairs' => 'bracket pairs', 'indentGuides' => 'indent guides'];
$texts = ['title' => 'title', 'fileName' => 'file name', 'highlight' => 'highlight', 'focus' => 'focus', 'collapse' => 'collapse'];
$defaults = [
    'lineNumbers' => true, 'wrap' => true, 'languageBadge' => true, 'copyButton' => true, 'bracketPairs' => true, 'indentGuides' => true,
    'title' => 'Apply a discount code', 'fileName' => 'app/Http/Controllers/CartController.php', 'highlight' => '10', 'focus' => '', 'collapse' => '18-21',
];

// The form's values: flags are on or off, texts are kept as typed (at most 120 bytes).
// CodeBlocks reads them as the bridges read options from content: what it cannot read
// is dropped, and nothing here can throw.
$state = $defaults;
if (($_GET['set'] ?? null) === '1') {
    foreach (array_keys($flags) as $flag) {
        $state[$flag] = ($_GET[$flag] ?? null) === '1';
    }
    foreach (array_keys($texts) as $text) {
        $state[$text] = is_string($_GET[$text] ?? null) ? substr($_GET[$text], 0, 120) : '';
    }
}
$given = array_filter($state, static fn (mixed $value): bool => $value !== false && $value !== '');

$arrayPhp = "[\n";
foreach ($given as $name => $value) {
    $arrayPhp .= '    ' . var_export($name, true) . ' => ' . php_value($value) . ",\n";
}
$arrayPhp .= ']';
$workbenchPhp = "\$blocks = new CodeBlocks(\$highlighter);\n\necho \$blocks->block(\$code, 'php', " . ($given === [] ? '[]' : $arrayPhp) . ');';
$workbenchBlock = frame(timed(static fn (): string => blocks()->block($anatomy, 'php', $given)));

$parts = [
    'title' => ['Title', '.hl-title', 'title', ''],
    'file' => ['File name', '.hl-file-name', 'fileName', ''],
    'badge' => ['Language badge', '.hl-language-badge', 'languageBadge', ''],
    'copy' => ['Copy button', '.hl-copy-button', 'copyButton', 'shown by a few lines of script'],
    'numbers' => ['Line numbers', '.hl-line[data-line]::before', 'lineNumbers', 'drawn by CSS, never copied'],
    'highlighted' => ['Highlighted line', '.hl-highlighted', 'highlight', ''],
    'brackets' => ['Bracket pairs', '[class*="hl-bracket-"]', 'bracketPairs', 'coloured by depth'],
    'guides' => ['Indent guides', '.hl-indent', 'indentGuides', 'unit read from the code'],
    'wrap' => ['Wrap mode', '.hl-wrap', 'wrap', 'with a hanging indent'],
    'collapse' => ['Collapsed range', '.hl-collapsible-summary', 'collapse', 'a <details> element'],
];
$rules = '';
foreach ($parts as $key => [, $selector]) {
    $rules .= '.anatomy:has([data-part="' . $key . '"]:is(:hover,:focus-visible)) ' . $selector . '{background:var(--mark);color:var(--mark-ink);outline:2px solid var(--mark);outline-offset:-1px}';
}
$head = '<style>' . $rules . '</style>';

// --- One option at a time. -------------------------------------------------------

/** @var list<array{id: string, heading: string, text: string, language: string, source: string, options: ?array<string, mixed>}> $examples */
$examples = [
    [
        'id' => 'line-numbers',
        'heading' => 'Line numbers',
        'text' => 'Numbers come from <code>data-line</code> through CSS, so they are never part of copied text. <code>firstLine</code> starts the count elsewhere, and every line list counts from it.',
        'language' => 'php',
        'source' => "public function cancel(Order \$order): void\n{\n    if (\$order->shipped()) {\n        throw new CannotCancel(\$order);\n    }\n\n    \$order->status = Status::Cancelled;\n    \$order->save();\n}",
        'options' => ['lineNumbers' => true, 'firstLine' => 41],
    ],
    [
        'id' => 'highlight',
        'heading' => 'Highlighted lines',
        'text' => 'A tint on every line listed. This site sets the tint to its own yellow through <code>--hl-highlighted-background</code>.',
        'language' => 'ts',
        'source' => "export async function load(id: string) {\n  const res = await fetch(`/users/\${id}`);\n  if (!res.ok) {\n    throw new Error(`HTTP \${res.status}`);\n  }\n  return (await res.json()) as User;\n}",
        'options' => ['lineNumbers' => true, 'highlight' => [3, 4, 5]],
    ],
    [
        'id' => 'add-remove',
        'heading' => 'Added and removed lines',
        'text' => 'For a change shown in a file of its own language rather than as a diff.',
        'language' => 'yaml',
        'source' => "services:\n  app:\n    image: php:8.4-fpm\n    image: php:8.5-fpm\n    ports:\n      - \"8080:80\"",
        'options' => ['lineNumbers' => true, 'add' => [4], 'remove' => [3]],
    ],
    [
        'id' => 'focus',
        'heading' => 'Focused lines',
        'text' => 'Once any line is focused, every other line is dimmed.',
        'language' => 'python',
        'source' => "def checkout(cart, user):\n    total = cart.total()\n    if user.is_member:\n        total *= 0.9\n    charge(user.card, total)\n    send_receipt(user.email, total)\n    return total",
        'options' => ['lineNumbers' => true, 'focus' => [3, 4]],
    ],
    [
        'id' => 'collapse',
        'heading' => 'Collapsed ranges',
        'text' => 'Lines folded into a <code>&lt;details&gt;</code> element; the label is generated by CSS. No script is involved.',
        'language' => 'ts',
        'source' => "import { z } from \"zod\";\nimport { db } from \"@/lib/db\";\nimport { mail } from \"@/lib/mail\";\nimport { log } from \"@/lib/log\";\n\nconst Email = z.string().email();\n\nexport async function join(raw: unknown) {\n  const email = Email.parse(raw);\n  await db.users.insert({ email });\n  await mail.welcome(email);\n}",
        'options' => ['lineNumbers' => true, 'collapse' => ['1-4']],
    ],
    [
        'id' => 'anchors',
        'heading' => 'Line anchors',
        'text' => 'An <code>id</code> on every line. <a href="#ex-L3">#ex-L3</a> links to line 3 of this block and tints it while it is the target.',
        'language' => 'go',
        'source' => "func Retry(n int, f func() error) (err error) {\n\tfor i := 0; i < n; i++ {\n\t\tif err = f(); err == nil {\n\t\t\treturn nil\n\t\t}\n\t}\n\treturn err\n}",
        'options' => ['lineNumbers' => true, 'lineAnchors' => 'ex-L', 'tabSize' => 4],
    ],
    [
        'id' => 'brackets',
        'heading' => 'Bracket pairs',
        'text' => 'Each opening bracket and its closer in the colour of their depth. The colours are hues no token of the theme uses.',
        'language' => 'js',
        'source' => "const byId = Object.fromEntries(\n  users.map((u) => [u.id, { ...u, tags: [] }]),\n);\n\nconsole.log(byId[ids[0]]?.name);",
        'options' => ['bracketPairs' => true],
    ],
    [
        'id' => 'guides',
        'heading' => 'Indent guides',
        'text' => 'A hairline at every indent level, drawn as a background, so the markup does not depend on the unit.',
        'language' => 'python',
        'source' => "class Retry:\n    def __call__(self, fn):\n        def wrapper(*args):\n            for attempt in range(3):\n                try:\n                    return fn(*args)\n                except TimeoutError:\n                    if attempt == 2:\n                        raise\n        return wrapper",
        'options' => ['indentGuides' => true],
    ],
    [
        'id' => 'wrap',
        'heading' => 'Wrap',
        'text' => 'Long lines wrap with a hanging indent measured from the line\'s own indent, instead of scrolling.',
        'language' => 'php',
        'source' => "if (! \$user->hasVerifiedEmail()) {\n    abort(403, \"Please verify {\$email} before you create a project: we have sent a new link to that address.\");\n}\n\nreturn \$next(\$request);",
        'options' => ['lineNumbers' => true, 'wrap' => true],
    ],
    [
        'id' => 'header',
        'heading' => 'Header',
        'text' => 'A title, a file name, a language badge and a copy button. The block becomes a <code>&lt;figure&gt;</code> with a <code>&lt;figcaption&gt;</code>. The button is rendered <code>hidden</code> and shown by the script from the docs, which this site includes.',
        'language' => 'bash',
        'source' => "#!/usr/bin/env bash\nset -euo pipefail\n\nfor f in \"\$@\"; do\n  highlight \"\$f\" --html-page --out-dir=build\ndone\necho \"Wrote \$# pages\"",
        'options' => ['title' => 'Build the docs', 'fileName' => 'bin/docs', 'languageBadge' => true, 'copyButton' => true],
    ],
    [
        'id' => 'diff',
        'heading' => 'Diffs',
        'text' => 'A diff marks its own lines, highlights each file in its own language (from the <code>+++</code> path), and marks the words that changed between a removed line and the added line paired with it.',
        'language' => 'diff',
        'source' => "diff --git a/src/Cart.php b/src/Cart.php\n--- a/src/Cart.php\n+++ b/src/Cart.php\n@@ -12,7 +12,9 @@ final class Cart\n {\n-    private const float VAT = 0.20;\n+    private const float VAT = 0.25;\n\n     public function total(): float\n     {\n-        return \$this->subtotal() * (1 + self::VAT);\n+        \$gross = \$this->subtotal() * (1 + self::VAT);\n+\n+        return round(\$gross, 2);\n     }",
        'options' => ['title' => 'Raise VAT and round the total', 'languageBadge' => true, 'diffStats' => true],
    ],
    [
        'id' => 'diff-lang',
        'heading' => 'A change without headers',
        'text' => 'Bare <code>+</code> and <code>-</code> lines are read as one hunk. <code>diff-php</code> fixes the language for the whole diff.',
        'language' => 'diff-php',
        'source' => " final class Invoice\n {\n-    public const int DUE_DAYS = 14;\n+    public const int DUE_DAYS = 30;\n\n-    public function due(): DateTime\n+    public function due(): DateTimeImmutable\n     {\n         return \$this->dueAt;\n     }",
        'options' => ['fileName' => 'src/Invoice.php', 'diffStats' => true],
    ],
    [
        'id' => 'strings',
        'heading' => 'Code inside strings',
        'text' => 'A heredoc whose label names a language is highlighted as that language, with its interpolations still PHP. Tagged templates in JavaScript and TypeScript work the same way. No options needed.',
        'language' => 'php',
        'source' => "\$rows = \$db->select(<<<SQL\n    SELECT id, email, created_at\n    FROM users\n    WHERE created_at > :since\n      AND deleted_at IS NULL\n    ORDER BY id DESC\n    SQL, ['since' => \$since]);",
        'options' => null,
    ],
    [
        'id' => 'doc-tags',
        'heading' => 'Doc tags and markers',
        'text' => 'Tags in doc comments, with the type and name after them, and task markers in any comment of any language.',
        'language' => 'php',
        'source' => "/**\n * Charges the card and returns the receipt.\n *\n * @param Money \$amount in minor units\n * @throws CardDeclined when the bank says no\n */\npublic function charge(Money \$amount): Receipt\n{\n    // TODO: retry once on a gateway timeout\n    // FIXME: assumes the currency is EUR\n    return \$this->gateway->charge(\$amount);\n}",
        'options' => null,
    ],
];
?>
<article class="sheet">
  <header class="sheet-head">
    <p class="margin">/blocks</p>
    <div>
      <h1>Blocks</h1>
      <p class="lede"><code>block()</code> returns a complete code block. With no options it is a <code>&lt;pre&gt;</code> of tokens; any <code>RenderOptions</code> wraps every line, and each option adds a part. Everything is styled by the theme's stylesheet; the library ships no JavaScript.</p>
    </div>
  </header>

  <section aria-labelledby="workbench" class="anatomy">
    <h2 class="margin" id="workbench"><span class="n">§1</span> Workbench</h2>
    <div class="body">
      <p>Change an option and the block is rendered again on the server. Without JavaScript, press Render. Point at a part in the list to mark it in the block.</p>
      <form class="try" method="get" action="/blocks#workbench" data-workbench>
        <input type="hidden" name="set" value="1">
        <div class="workbench-controls">
<?php foreach ($flags as $flag => $label): ?>
          <label class="check"><input type="checkbox" name="<?= e($flag) ?>" value="1"<?= $state[$flag] ? ' checked' : '' ?>> <?= e($label) ?></label>
<?php endforeach ?>
        </div>
        <div class="workbench-controls">
<?php foreach ($texts as $text => $label): ?>
          <label><?= e($label) ?> <input type="text" name="<?= e($text) ?>" value="<?= e((string) $state[$text]) ?>" maxlength="120" spellcheck="false"></label>
<?php endforeach ?>
          <button type="submit">Render</button>
        </div>
      </form>
      <div data-workbench-output aria-live="polite">
        <?= $workbenchBlock ?>
        <ol class="parts">
<?php foreach ($parts as $key => [$label, , $option, $note]): ?>
          <li><button type="button" data-part="<?= e($key) ?>"><?= e($label) ?></button><span class="what"><code><?= e($option) ?></code><?= $note !== '' ? ' ' . e($note) : '' ?></span></li>
<?php endforeach ?>
        </ol>
        <p class="io">The call that made it. <code>CodeBlocks</code> is what the framework bridges share; it reads options as strings, as content gives them:</p>
        <?= code('php', $workbenchPhp) ?>
      </div>
    </div>
  </section>

  <section aria-labelledby="options">
    <h2 class="margin" id="options"><span class="n">§2</span> One at a time</h2>
    <div class="body">
<?php foreach ($examples as $example):
    $options = $example['options'];
    $call = $options === null
        ? "\$highlighter->block(\$code, '{$example['language']}');"
        : ($prefix = "\$highlighter->block(\$code, '{$example['language']}', ") . php_call('new RenderOptions', $options, '', strlen($prefix)) . ');';
?>
      <div class="option" id="<?= e($example['id']) ?>">
        <h3><?= e($example['heading']) ?></h3>
        <p><?= $example['text'] ?></p>
        <?= code('php', $call) ?>
        <?= code($example['language'], $example['source'], $options === null ? null : new RenderOptions(...$options)) ?>
      </div>
<?php endforeach ?>
      <p><?= doc('block-anatomy.md', 'Block anatomy') ?> names every class, data attribute and custom property, and lists the known limits.</p>
    </div>
  </section>
</article>
