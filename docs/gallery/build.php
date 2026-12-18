<?php

declare(strict_types=1);

/*
 * Builds the screenshots in docs/images/ that the README and docs/gallery.md show.
 *
 *     php docs/gallery/build.php                 # every image
 *     php docs/gallery/build.php hero themes-php # only these
 *     composer gallery
 *
 * Every picture is real output: each shot is an HTML page made of Highlighter::block()
 * and the theme's own stylesheet (or the CLI's ANSI, or PngRenderer's bytes), rendered
 * by headless Chrome at 2x. Each page is measured first (--dump-dom, after a script has
 * written the height of the shot into the DOM) and then captured at exactly that size,
 * so no image has dead space. The numbered markers of the anatomy images are placed by
 * a script that measures the real elements, so they follow the markup when it changes.
 *
 * Needs Google Chrome or Chromium (CHROME_BIN, default the macOS app path) and ext-gd
 * with FreeType plus a monospace TTF/OTF/TTC font for the PngRenderer image (GALLERY_FONT,
 * and optionally GALLERY_FONT_BOLD, GALLERY_FONT_ITALIC, GALLERY_FONT_BOLD_ITALIC).
 * Images are quantized with pngquant when it is installed, else with ImageMagick, then
 * passed through oxipng when that is installed.
 */

use HelgeSverre\Highlighter\Bridge\CommonMark\HighlighterExtension;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Renderer\ImageOptions;
use HelgeSverre\Highlighter\Renderer\PngRenderer;
use HelgeSverre\Highlighter\Renderer\RenderOptions;
use HelgeSverre\Highlighter\Theme\Theme;
use HelgeSverre\Highlighter\Theme\Themes;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\MarkdownConverter;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

const ROOT = __DIR__ . '/../..';

const OUT = __DIR__ . '/../images';

/** The README column on GitHub is about 880 CSS pixels wide; a two-column table cell fits 400. */
const FULL = 880;

const CELL = 400;

const MONO = 'ui-monospace, "SF Mono", SFMono-Regular, Menlo, Consolas, "DejaVu Sans Mono", monospace';

const SANS = '-apple-system, BlinkMacSystemFont, "Segoe UI", "Noto Sans", Helvetica, Arial, sans-serif';

/** The colour of the anatomy markers: GitHub's accent blue, readable on a light page, a dark page and a dark block. */
const MARKER = '#1f6feb';

// --- Snippets ---------------------------------------------------------------

const HERO = <<<'PHP'
    <?php

    namespace App\Billing;

    final readonly class InvoiceTotals
    {
        public function __construct(private TaxRates $rates) {}

        /** @param list<LineItem> $items */
        public function gross(array $items, string $country): Money
        {
            $net = array_sum(array_map(fn (LineItem $item) => $item->price * $item->quantity, $items));

            return Money::ofMinor($net + (int) round($net * $this->rates->for($country)), 'EUR');
        }
    }
    PHP;

const ANATOMY = <<<'PHP'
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

const ANATOMY_DIFF = <<<'DIFF'
    diff --git a/src/Cart.php b/src/Cart.php
    --- a/src/Cart.php
    +++ b/src/Cart.php
    @@ -12,7 +12,9 @@ final class Cart
     {
    -    private const float VAT = 0.20;
    +    private const float VAT = 0.25;

         public function total(): float
         {
    -        return $this->subtotal() * (1 + self::VAT);
    +        $gross = $this->subtotal() * (1 + self::VAT);
    +
    +        return round($gross, 2);
         }
    DIFF;

/** One short sample per language for the theme rows: three blocks side by side fit about 34 columns each. */
const THEME_SAMPLES = [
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
    'python' => <<<'PY'
        import re
        from functools import cache

        @cache
        def slug(text: str) -> str:
            """A URL-safe slug."""
            words = re.findall(r"\w+", text)
            return "-".join(words).lower()
        PY,
    'html' => <<<'HTML'
        <!-- Sign-up form -->
        <form action="/join" method="post">
          <input name="email" type="email"
                 required autofocus>
          <button>Join &rarr;</button>
        </form>
        <script>
          document.forms[0].reset();
        </script>
        HTML,
];

const CANCEL = <<<'PHP'
    public function cancel(Order $order): void
    {
        if ($order->shipped()) {
            throw new CannotCancel($order);
        }

        $order->status = Status::Cancelled;
        $order->save();
    }
    PHP;

const LOAD = <<<'TS'
    export async function load(id: string) {
      const res = await fetch(`/users/${id}`);
      if (!res.ok) {
        throw new Error(`HTTP ${res.status}`);
      }
      return (await res.json()) as User;
    }
    TS;

const CHECKOUT = <<<'PY'
    def checkout(cart, user):
        total = cart.total()
        if user.is_member:
            total *= 0.9
        charge(user.card, total)
        send_receipt(user.email, total)
        return total
    PY;

const COMPOSE = <<<'YAML'
    services:
      app:
        image: php:8.4-fpm
        image: php:8.5-fpm
        ports:
          - "8080:80"
    YAML;

const INVOICE_DIFF = <<<'DIFF'
     final class Invoice
     {
    -    public const int DUE_DAYS = 14;
    +    public const int DUE_DAYS = 30;

    -    public function due(): DateTime
    +    public function due(): DateTimeImmutable
         {
             return $this->dueAt;
         }
    DIFF;

const JOIN = <<<'TS'
    import { z } from "zod";
    import { db } from "@/lib/db";
    import { mail } from "@/lib/mail";
    import { log } from "@/lib/log";

    const Email = z.string().email();

    export async function join(raw: unknown) {
      const email = Email.parse(raw);
      await db.users.insert({ email });
      await mail.welcome(email);
    }
    TS;

const BY_ID = <<<'JS'
    const byId = Object.fromEntries(
      users.map((u) => [u.id, { ...u, tags: [] }]),
    );

    console.log(byId[ids[0]]?.name);
    JS;

const RETRY = <<<'PY'
    class Retry:
        def __call__(self, fn):
            def wrapper(*args):
                for attempt in range(3):
                    try:
                        return fn(*args)
                    except TimeoutError:
                        if attempt == 2:
                            raise
            return wrapper
    PY;

const VERIFY = <<<'PHP'
    if (! $user->hasVerifiedEmail()) {
        abort(403, "Please verify {$email} before you create a project: we have sent a new link to that address.");
    }

    return $next($request);
    PHP;

const BUILD_DOCS = <<<'SH'
    #!/usr/bin/env bash
    set -euo pipefail

    for f in "$@"; do
      highlight "$f" --html-page --out-dir=build
    done
    echo "Wrote $# pages"
    SH;

const INLINE_PROSE = <<<'MD'
    Call `$highlighter->block($code, 'php'){:php}` once per sample and `$highlighter->styleTag(){:php}` once per page. In Markdown, end inline code with `{:lang}`, so `` `fetch(url){:ts}` `` becomes `fetch(url){:ts}`.
    MD;

const HEREDOC_SQL = <<<'PHP'
    $rows = $db->select(<<<SQL
        SELECT id, email, created_at
        FROM users
        WHERE created_at > :since
          AND deleted_at IS NULL
        ORDER BY id DESC
        SQL, ['since' => $since]);
    PHP;

const TAGGED_TEMPLATES = <<<'TS'
    const rows = await sql`
      SELECT id, name FROM users
      WHERE team_id = ${teamId}
    `;

    const card = css`
      padding: 1rem;
      border-radius: ${radius}px;
    `;
    TS;

const DOC_TAGS = <<<'PHP'
    /**
     * Charges the card and returns the receipt.
     *
     * @param Money $amount in minor units
     * @throws CardDeclined when the bank says no
     */
    public function charge(Money $amount): Receipt
    {
        // TODO: retry once on a gateway timeout
        // FIXME: assumes the currency is EUR
        return $this->gateway->charge($amount);
    }
    PHP;

const AREA = <<<'RS'
    /// The area of a rectangle, in m².
    fn area(width: f64, height: f64) -> f64 {
        width * height
    }

    fn main() {
        let a = area(3.0, 4.5);
        println!("{a:.1} m²");
    }
    RS;

const TERMINAL_FILE = 'gross.php';

// --- Shots ------------------------------------------------------------------

/**
 * Every image, by file name (without .png). A shot returns the page to capture
 * and its width in CSS pixels; `scheme` forces the colour scheme the page sees.
 *
 * @return array<string, Closure(): array{html: string, width: int, scheme?: 'light'|'dark'}>
 */
function shots(): array
{
    $dark = Themes::githubDark();

    $shots = [
        'hero' => static fn (): array => single(
            $dark,
            HERO,
            'php',
            new RenderOptions(
                lineNumbers: true,
                highlight: [12],
                fileName: 'src/Billing/InvoiceTotals.php',
                languageBadge: true,
                copyButton: true,
                bracketPairs: true,
            ),
            FULL,
        ),

        'anatomy-block' => static fn (): array => single(
            $dark,
            ANATOMY,
            'php',
            new RenderOptions(
                lineNumbers: true,
                highlight: [10],
                collapse: ['18-21'],
                wrap: true,
                title: 'Apply a discount code',
                fileName: 'app/Http/Controllers/CartController.php',
                languageBadge: true,
                copyButton: true,
                bracketPairs: true,
                indentGuides: true,
            ),
            FULL,
            markers: [
                [1,  'top',    '.hl-title'],
                [2,  'top',    '.hl-file-name'],
                [3,  'top',    '.hl-language-badge'],
                [4,  'top',    '.hl-copy-button'],
                [5,  'left',   '.hl-line[data-line="3"]'],
                [6,  'left',   '.hl-line[data-line="10"]'],
                [7,  'end',    '.hl-line[data-line="11"]'],
                [8,  'indent', '.hl-line[data-line="11"] .hl-indent'],
                [9,  'left',   '.hl-line[data-line="15"]'],
                [10, 'left',   '.hl-collapsible-summary'],
            ],
        ),

        'anatomy-diff' => static fn (): array => single(
            $dark,
            ANATOMY_DIFF,
            'diff',
            new RenderOptions(
                title: 'Raise VAT and round the total',
                languageBadge: true,
                diffStats: true,
            ),
            FULL,
            markers: [
                [11, 'top',  '.hl-diff-stats'],
                [12, 'left', '.hl-line:nth-child(2)'],
                [13, 'left', '.hl-hunk-header'],
                [14, 'left', '.hl-line:nth-child(6)'],
                [15, 'left', '.hl-line:nth-child(12)'],
                [16, 'end',  '.hl-line:nth-child(7)'],
            ],
        ),

        'option-line-numbers' => static fn (): array => single($dark, CANCEL, 'php', new RenderOptions(lineNumbers: true, firstLine: 41)),
        'option-highlight' => static fn (): array => single($dark, LOAD, 'ts', new RenderOptions(lineNumbers: true, highlight: [3, 4, 5])),
        'option-focus' => static fn (): array => single($dark, CHECKOUT, 'python', new RenderOptions(lineNumbers: true, focus: [3, 4])),
        'option-add-remove' => static fn (): array => single($dark, COMPOSE, 'yaml', new RenderOptions(lineNumbers: true, add: [4], remove: [3])),
        'option-diff' => static fn (): array => single($dark, INVOICE_DIFF, 'diff-php', new RenderOptions(fileName: 'src/Invoice.php', diffStats: true)),
        'option-collapse' => static fn (): array => single($dark, JOIN, 'ts', new RenderOptions(lineNumbers: true, collapse: ['1-4'])),
        'option-collapse-open' => static fn (): array => single(
            $dark,
            JOIN,
            'ts',
            new RenderOptions(lineNumbers: true, collapse: ['1-4']),
            script: 'for (const d of document.querySelectorAll("details")) d.open = true;',
        ),
        'option-bracket-pairs' => static fn (): array => single($dark, BY_ID, 'js', new RenderOptions(bracketPairs: true)),
        'option-indent-guides' => static fn (): array => single($dark, RETRY, 'python', new RenderOptions(indentGuides: true)),
        'option-wrap' => static fn (): array => single($dark, VERIFY, 'php', new RenderOptions(lineNumbers: true, wrap: true)),
        'option-header' => static fn (): array => single($dark, BUILD_DOCS, 'bash', new RenderOptions(
            title: 'Build the docs',
            fileName: 'bin/docs',
            languageBadge: true,
            copyButton: true,
        )),
        'inline-code' => static fn (): array => inline_code($dark),
        'embedded-sql' => static fn (): array => single($dark, HEREDOC_SQL, 'php'),
        'embedded-templates' => static fn (): array => single($dark, TAGGED_TEMPLATES, 'ts'),
        'doc-tags' => static fn (): array => single($dark, DOC_TAGS, 'php'),
        'definitions' => static fn (): array => single($dark, AREA, 'rust'),

        'theme-auto-light' => static fn (): array => [...single(Themes::auto(), THEME_SAMPLES['php'], 'php', label: 'auto, light colour scheme'), 'scheme' => 'light'],
        'theme-auto-dark' => static fn (): array => [...single(Themes::auto(), THEME_SAMPLES['php'], 'php', label: 'auto, dark colour scheme'), 'scheme' => 'dark'],

        'terminal' => static fn (): array => terminal(),
    ];

    foreach (array_keys(THEME_SAMPLES) as $language) {
        $shots['themes-' . $language] = static fn (): array => theme_row($language);
    }

    return $shots;
}

// --- Pages ------------------------------------------------------------------

/**
 * A page with one block, optionally with numbered markers around it.
 *
 * @param list<array{int, 'top'|'left'|'end'|'indent', string}> $markers
 * @return array{html: string, width: int}
 */
function single(
    Theme $theme,
    string $code,
    string $language,
    ?RenderOptions $options = null,
    int $width = CELL,
    array $markers = [],
    string $script = '',
    ?string $label = null,
): array {
    $highlighter = new Highlighter(theme: $theme);
    $body = $highlighter->block($code, $language, $options);
    if ($label !== null) {
        $body .= '<p class="label">' . htmlspecialchars($label) . '</p>';
    }
    // Room around the block for the markers: above the header and left of the lines.
    $padding = $markers === [] ? '0' : '40px 44px 2px';

    return [
        'html' => page($theme->css, $body, $width, $padding, $script . ($markers === [] ? '' : marker_script($markers))),
        'width' => $width,
    ];
}

/**
 * The same sample in the three built-in palettes side by side. Each theme gets its own
 * class prefix, so three stylesheets share one page without overriding each other.
 *
 * @return array{html: string, width: int}
 */
function theme_row(string $language): array
{
    $css = '';
    $cells = '';
    foreach (['github-dark', 'github-light', 'classic'] as $i => $name) {
        $theme = (Themes::byName($name) ?? throw new RuntimeException("No theme {$name}."))->withClassPrefix('t' . $i . '-');
        $highlighter = new Highlighter(theme: $theme);
        $css .= $theme->css;
        $cells .= '<div class="cell">' . $highlighter->block(THEME_SAMPLES[$language], $language) . '<p class="label">' . $name . '</p></div>';
    }
    $extra =
        '.t0-block,.t1-block,.t2-block{--t0-block-margin:0;--t1-block-margin:0;--t2-block-margin:0;--t0-block-border-radius:10px;--t1-block-border-radius:10px;--t2-block-border-radius:10px}'
        . '.row{display:grid;grid-template-columns:repeat(3,1fr);gap:12px}.row pre{font-size:12px;height:100%;box-sizing:border-box}.cell{display:flex;flex-direction:column}.cell>:first-child{flex:1}';

    return ['html' => page($css . $extra, '<div class="row">' . $cells . '</div>', FULL), 'width' => FULL];
}

/**
 * Inline code in a sentence, from Markdown through the CommonMark extension.
 *
 * @return array{html: string, width: int}
 */
function inline_code(Theme $theme): array
{
    $environment = new Environment();
    $environment->addExtension(new CommonMarkCoreExtension());
    $environment->addExtension(new HighlighterExtension(new Highlighter(theme: $theme)));
    $html = new MarkdownConverter($environment)
        ->convert(INLINE_PROSE)
        ->getContent();
    $extra =
        '.prose{margin:0;padding:14px 16px;background:#fff;color:#1f2328;border:1px solid #d1d9e0;border-radius:10px;font:15px/1.7 '
        . SANS
        . '}.prose p{margin:0}.prose code{font-family:'
        . MONO
        . ';font-size:.85em}.prose code:not(.hl-inline){background:#eff1f3;padding:.15em .35em;border-radius:.3em}';

    return ['html' => page($theme->css . $extra, '<div class="prose">' . $html . '</div>', CELL), 'width' => CELL];
}

/**
 * The terminal output of bin/highlight, its ANSI escapes turned into styled spans
 * inside a terminal window.
 *
 * @return array{html: string, width: int}
 */
function terminal(): array
{
    $dir = work_dir() . '/terminal';
    ensure_dir($dir);
    file_put_contents($dir . '/' . TERMINAL_FILE, THEME_SAMPLES['php'] . "\n");
    $arguments = ['--line-numbers', '--highlight-lines=5', '--color=always'];
    $ansi = run([PHP_BINARY, ROOT . '/bin/highlight', TERMINAL_FILE, ...$arguments], $dir, ['COLORTERM' => 'truecolor']);

    $prompt = '<span class="prompt">$</span> highlight ' . TERMINAL_FILE . ' --line-numbers \\' . "\n" . '    --highlight-lines=5';
    $body = '<div class="term"><div class="bar"><i></i><i></i><i></i><span>zsh</span></div><pre>' . $prompt . "\n" . ansi_to_html($ansi) . '</pre></div>';
    $extra =
        '.term{background:#0d1117;color:#f0f6fc;border-radius:10px;overflow:hidden;border:1px solid #30363d}'
        . '.bar{display:flex;gap:7px;align-items:center;padding:9px 12px;background:#161b22;border-bottom:1px solid #30363d;font:12px '
        . SANS
        . ';color:#9198a1}'
        . '.bar i{width:11px;height:11px;border-radius:50%;background:#ff5f57}.bar i:nth-child(2){background:#febc2e}.bar i:nth-child(3){background:#28c840}'
        . '.bar span{margin-inline:auto;transform:translateX(-30px)}.term pre{margin:0;padding:12px 14px}.prompt{color:#7ee787}';

    return ['html' => page($extra, $body, CELL), 'width' => CELL];
}

function page(string $css, string $body, int $width, string $padding = '0', string $script = ''): string
{
    $mono = MONO;
    $sans = SANS;
    $marker = MARKER;

    return <<<HTML
        <!doctype html>
        <meta charset="utf-8">
        <style>
        {$css}
        html, body { margin: 0; background: transparent; }
        body { font: 14px/1.5 {$sans}; -webkit-font-smoothing: antialiased; }
        #shot { position: relative; width: {$width}px; box-sizing: border-box; padding: {$padding}; }
        pre { font: 13px/1.5 {$mono}; }
        pre code { font: inherit; }
        .hl-block { --hl-block-margin: 0; --hl-block-border-radius: 10px; }
        /* A hairline edge, so a light block keeps its shape on a light page and a dark one on a dark page. */
        :is(pre, figure)[data-lang] { box-shadow: 0 0 0 1px rgb(128 128 128 / .3); }
        .label { margin: 6px 0 0; text-align: center; font-size: 12px; color: #8b949e; }
        .mk { position: absolute; width: 22px; height: 22px; margin: -11px 0 0 -11px; border-radius: 50%; background: {$marker}; color: #fff; font: 700 12px/22px {$sans}; text-align: center; box-shadow: 0 0 0 2px rgb(255 255 255 / .9); z-index: 2; }
        .ld { position: absolute; background: {$marker}; z-index: 1; }
        </style>
        <div id="shot">{$body}</div>
        <script>
        for (const button of document.querySelectorAll("button[hidden]")) button.hidden = false;
        {$script}
        document.documentElement.dataset.shotHeight = Math.ceil(document.getElementById("shot").getBoundingClientRect().height);
        </script>
        HTML;
}

/**
 * Places numbered markers next to the parts they name, measured from the page:
 * `top` above a header item, `left` in the margin beside a line, `end` after the
 * last character of a line, `indent` between the first two indent guides of a line.
 *
 * @param list<array{int, 'top'|'left'|'end'|'indent', string}> $markers
 */
function marker_script(array $markers): string
{
    $json = json_encode($markers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

    return <<<JS
        {
            const shot = document.getElementById("shot");
            const origin = shot.getBoundingClientRect();
            const block = shot.firstElementChild.getBoundingClientRect();
            const add = (cls, x, y, w, h, text) => {
                const el = document.createElement("div");
                el.className = cls;
                Object.assign(el.style, { left: (x - origin.left) + "px", top: (y - origin.top) + "px" });
                if (w !== undefined) Object.assign(el.style, { width: w + "px", height: h + "px" });
                if (text !== undefined) el.textContent = text;
                shot.append(el);
            };
            const rows = (el) => {
                const range = document.createRange();
                range.selectNodeContents(el);
                return [...range.getClientRects()].filter((r) => r.width > 0);
            };
            for (const [n, side, selector] of {$json}) {
                const el = document.querySelector(selector);
                if (!el) throw new Error("No element for marker " + n + ": " + selector);
                const box = el.getBoundingClientRect();
                if (side === "top") {
                    const x = box.left + box.width / 2, y = block.top - 18;
                    add("ld", x - 1, y + 11, 2, box.top - y - 13);
                    add("mk", x, y, undefined, undefined, n);
                } else if (side === "left") {
                    const row = rows(el)[0] ?? box, y = row.top + row.height / 2, x = block.left - 22;
                    add("ld", x + 11, y - 1, block.left - x - 11, 2);
                    add("mk", x, y, undefined, undefined, n);
                } else if (side === "end") {
                    const row = rows(el).at(-1);
                    add("mk", row.right + 18, row.top + row.height / 2, undefined, undefined, n);
                } else if (side === "indent") {
                    const unit = parseFloat(getComputedStyle(el).getPropertyValue("--hl-indent-unit")) || 4;
                    const ch = box.width / el.textContent.length;
                    add("mk", box.left + ch * unit * 1.5, box.top + box.height / 2, undefined, undefined, n);
                }
            }
        }
        JS;
}

/** SGR escapes (bold, dim, italic, 24-bit foreground) as styled spans; the rest of the bytes as text. */
function ansi_to_html(string $ansi): string
{
    $html = '';
    $style = [];
    $parts = preg_split('/\e\[([0-9;]*)m/', $ansi, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
    foreach ($parts as $i => $part) {
        if (($i % 2) === 0) {
            $text = htmlspecialchars($part, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $html .= $style === [] || $part === '' ? $text : '<span style="' . implode(';', $style) . '">' . $text . '</span>';

            continue;
        }
        $codes = $part === '' ? ['0'] : explode(';', $part);
        while ($codes !== []) {
            $code = array_shift($codes);
            if ($code === '38' && ($codes[0] ?? '') === '2') {
                [, $r, $g, $b] = array_pad(array_splice($codes, 0, 4), 4, '0');
                $style['color'] = "color:rgb({$r},{$g},{$b})";
            } elseif ($code === '0') {
                $style = [];
            } elseif ($code === '1') {
                $style['weight'] = 'font-weight:700';
            } elseif ($code === '2') {
                $style['opacity'] = 'opacity:.5';
            } elseif ($code === '3') {
                $style['italic'] = 'font-style:italic';
            }
        }
    }

    return $html;
}

/** The PngRenderer's own output, written straight to docs/images: no browser involved. */
function png_renderer_image(): void
{
    if (! PngRenderer::isSupported()) {
        fail('The png-renderer image needs ext-gd with FreeType.');
    }
    $font = getenv('GALLERY_FONT') ?: first_file(['/System/Library/Fonts/Menlo.ttc', '/usr/share/fonts/truetype/dejavu/DejaVuSansMono.ttf']);
    if ($font === null || ! is_file($font)) {
        fail('The png-renderer image needs a monospace font: set GALLERY_FONT to a TTF, OTF or TTC file.');
    }
    $variant = static fn (string $name): ?string => getenv($name) ?: null;

    $png = new Highlighter()->highlight(THEME_SAMPLES['php'], 'php', new PngRenderer(
        Themes::githubDark(),
        $font,
        new RenderOptions(lineNumbers: true, highlight: [5]),
        new ImageOptions(fontSize: 15, windowTitle: TERMINAL_FILE),
        scale: 2,
        boldFontPath: $variant('GALLERY_FONT_BOLD'),
        italicFontPath: $variant('GALLERY_FONT_ITALIC'),
        boldItalicFontPath: $variant('GALLERY_FONT_BOLD_ITALIC'),
    ));
    file_put_contents(OUT . '/png-renderer.png', $png);
    report('png-renderer', OUT . '/png-renderer.png');
}

// --- Capture ----------------------------------------------------------------

/** @param array{html: string, width: int, scheme?: 'light'|'dark'} $shot */
function capture(string $name, array $shot): void
{
    $html = work_dir() . '/' . $name . '.html';
    file_put_contents($html, $shot['html']);
    $url = 'file://' . $html;
    $scheme = match ($shot['scheme'] ?? null) {
        'dark' => ['--blink-settings=preferredColorScheme=0'],
        'light' => ['--blink-settings=preferredColorScheme=1'],
        null => [],
    };

    $dom = run([chrome(), ...chrome_flags(), ...$scheme, '--window-size=' . $shot['width'] . ',4000', '--dump-dom', $url]);
    if (preg_match('/data-shot-height="(\d+)"/', $dom, $match) !== 1) {
        fail("{$name}: the page did not report its height; open {$html} in a browser to see why.");
    }

    $png = OUT . '/' . $name . '.png';
    run([
        chrome(),
        ...chrome_flags(),
        ...$scheme,
        '--force-device-scale-factor=2',
        '--default-background-color=00000000',
        '--window-size=' . $shot['width'] . ',' . $match[1],
        '--screenshot=' . $png,
        $url,
    ]);
    if (! is_file($png)) {
        fail("{$name}: Chrome wrote no screenshot.");
    }
    optimise($png);
    report($name, $png);
}

/** @return list<string> */
function chrome_flags(): array
{
    return [
        '--headless=new',
        '--hide-scrollbars',
        '--force-color-profile=srgb',
        '--no-first-run',
        '--no-default-browser-check',
        '--user-data-dir=' . work_dir() . '/chrome-profile',
    ];
}

function chrome(): string
{
    static $chrome = null;
    $chrome ??= getenv('CHROME_BIN') ?: '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
    if (! is_executable($chrome)) {
        fail("Chrome not found at {$chrome}. Set CHROME_BIN to a Chrome or Chromium binary.");
    }

    return $chrome;
}

/**
 * 256 colours with alpha intact (pngquant, else ImageMagick), then oxipng, each when
 * installed. Screenshots of code look the same to the eye and shrink to about a third.
 * GD's own quantizer is not used: it drops the alpha channel, and the shots are
 * transparent around their rounded corners.
 */
function optimise(string $png): void
{
    if (has_tool('pngquant')) {
        run(['pngquant', '--quality=70-95', '--speed=1', '--strip', '--force', '--output', $png, '--', $png]);
    } elseif (has_tool('magick')) {
        run(['magick', $png, '-dither', 'None', '-colors', '256', '-strip', '-define', 'png:compression-level=9', $png]);
    } else {
        static $warned = false;
        if (! $warned) {
            fwrite(STDERR, "gallery: neither pngquant nor ImageMagick is installed, so the images stay truecolor (about three times larger).\n");
            $warned = true;
        }
    }
    if (has_tool('oxipng')) {
        run(['oxipng', '--opt=4', '--strip=safe', '--quiet', $png]);
    }
}

function has_tool(string $tool): bool
{
    static $found = [];

    return $found[$tool] ??= trim((string) shell_exec('command -v ' . escapeshellarg($tool) . ' 2>/dev/null')) !== '';
}

/**
 * @param list<string>          $command
 * @param array<string, string> $env     added to the inherited environment
 */
function run(array $command, ?string $cwd = null, array $env = []): string
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env === [] ? null : [...getenv(), ...$env]);
    if (! is_resource($process)) {
        fail('Cannot run ' . $command[0]);
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    if ($code !== 0) {
        fail(basename($command[0]) . " exited with {$code}:\n" . $err);
    }

    return $out;
}

function work_dir(): string
{
    static $dir = null;
    if ($dir === null) {
        $dir = sys_get_temp_dir() . '/highlighter-gallery-' . getmypid();
        ensure_dir($dir);
        register_shutdown_function(static function () use ($dir): void {
            $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($items as $item) {
                $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($dir);
        });
    }

    return $dir;
}

function ensure_dir(string $dir): void
{
    if (! is_dir($dir) && ! mkdir($dir, recursive: true) && ! is_dir($dir)) {
        fail("Cannot create {$dir}.");
    }
}

/** @param list<string> $candidates */
function first_file(array $candidates): ?string
{
    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }

    return null;
}

function report(string $name, string $png): void
{
    [$w, $h] = getimagesize($png) ?: [0, 0];
    printf("%-22s %4dx%-4d %6.1f KB\n", $name, $w, $h, filesize($png) / 1024);
}

function fail(string $message): never
{
    fwrite(STDERR, "gallery: {$message}\n");
    exit(1);
}

// --- Main -------------------------------------------------------------------

$shots = shots();
$wanted = array_slice($argv, 1);
$known = [...array_keys($shots), 'png-renderer'];
if (($unknown = array_diff($wanted, $known)) !== []) {
    fail('Unknown image ' . implode(', ', $unknown) . '. Known: ' . implode(', ', $known));
}
ensure_dir(OUT);
chrome();

foreach ($shots as $name => $shot) {
    if ($wanted !== [] && ! in_array($name, $wanted, true)) {
        continue;
    }
    capture($name, $shot());
}
if ($wanted === [] || in_array('png-renderer', $wanted, true)) {
    png_renderer_image();
}

if ($wanted === []) {
    $total = array_sum(array_map(filesize(...), glob(OUT . '/*.png') ?: []));
    printf("%-22s %16.1f KB\n", 'total', $total / 1024);
}
