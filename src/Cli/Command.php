<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Cli;

use FilesystemIterator;
use HelgeSverre\Highlighter\Exception\HighlighterException;
use HelgeSverre\Highlighter\Exception\ImageRenderException;
use HelgeSverre\Highlighter\Exception\UnknownLanguageException;
use HelgeSverre\Highlighter\Highlighter;
use HelgeSverre\Highlighter\Language\LanguageRegistry;
use HelgeSverre\Highlighter\Renderer\ColorDepth;
use HelgeSverre\Highlighter\Renderer\PngRenderer;
use HelgeSverre\Highlighter\Theme\Themes;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use UnexpectedValueException;

/**
 * `bin/highlight`: a thin driver over the same {@see Highlighter} the web demo and
 * library use, with ANSI as just another swappable renderer.
 *
 * One input prints one document. Several inputs, or a directory walked with
 * --recursive, print one combined document (or one file each under --out-dir);
 * a file that cannot be read is reported and the rest still run.
 *
 * @phpstan-type Input array{name: string, source: string, out: string, lang: string}
 * @internal
 */
final class Command
{
    public const int SUCCESS = 0;

    /** The input could not be read, highlighted or written. */
    public const int FAILURE = 1;

    /** The command line was wrong. */
    public const int USAGE = 2;

    public const array RENDERERS = ['ansi', 'span', 'font', 'json', 'svg', 'png'];

    public const array COLORS = ['auto', 'always', 'never'];

    /** Version-control directories a recursive walk never enters. */
    private const array SKIP_DIRECTORIES = ['.git', '.hg', '.svn'];

    private int $highlighted = 0;

    private int $skipped = 0;

    private int $failed = 0;

    /**
     * @param resource $stdin
     * @param resource $stdout
     * @param resource $stderr
     */
    public function __construct(
        private readonly mixed $stdin,
        private readonly mixed $stdout,
        private readonly mixed $stderr,
        private readonly LanguageRegistry $languages = new LanguageRegistry(),
    ) {}

    /** @param list<string> $args the arguments after the program name */
    public function run(array $args): int
    {
        try {
            return $this->execute(Options::parse($args));
        } catch (UsageError $e) {
            return $this->fail(self::USAGE, $e->getMessage());
        }
    }

    /** @throws UsageError */
    private function execute(Options $options): int
    {
        if ($options->has('help') || $options->files === [] && ! $options->has('list') && stream_isatty($this->stdin)) {
            fwrite($this->stdout, self::usage());

            return self::SUCCESS;
        }

        if ($options->has('list')) {
            fwrite($this->stdout, "Languages:\n  " . implode(', ', $this->languages->ids()) . "\n");
            fwrite($this->stdout, "Renderers:\n  " . implode(', ', self::RENDERERS) . "\n");
            fwrite($this->stdout, "Themes:\n  " . implode(', ', Themes::names()) . "\n");

            return self::SUCCESS;
        }

        $themeName = $options->value('theme', 'github-dark');
        $theme = Themes::byName($themeName) ?? throw new UsageError("unknown theme '{$themeName}' (one of: " . implode(', ', Themes::names()) . ')');

        $renderer = $options->value('renderer', 'ansi');
        if (! in_array($renderer, self::RENDERERS, true)) {
            throw new UsageError("unknown renderer '{$renderer}' (one of: " . implode(', ', self::RENDERERS) . ')');
        }

        $color = $options->value('color', 'auto');
        if (! in_array($color, self::COLORS, true)) {
            throw new UsageError("unknown --color '{$color}' (one of: " . implode(', ', self::COLORS) . ')');
        }

        $page = $options->has('html-page');
        if ($page) {
            if ($options->has('renderer') && $renderer !== 'span') {
                throw new UsageError("--html-page renders HTML spans; it cannot be combined with --renderer={$renderer}");
            }
            $renderer = 'page';
        }
        $font = $this->checkFlags($options, $renderer);

        $output = $options->optional('output');
        $outDir = $options->optional('out-dir');
        if ($output !== null && $outDir !== null) {
            throw new UsageError('--output writes one file and --out-dir one file per input; pass only one of them');
        }
        if ($renderer === 'png' && $outDir === null && ($output === null || $output === '-') && stream_isatty($this->stdout)) {
            throw new UsageError('--renderer=png writes binary data, not text for a terminal; pass --output=<file> or redirect standard output');
        }

        [$inputs, $walked] = $this->inputs($options, $outDir);
        $combined = count($inputs) > 1 || $walked;
        if ($combined && $outDir === null && in_array($renderer, Render::IMAGES, true)) {
            throw new UsageError("--renderer={$renderer} draws one image per input; pass --out-dir=<dir> for several inputs");
        }

        // Color follows the stream the output really goes to: a file is not a terminal.
        $depth = match ($color) {
            'never' => ColorDepth::NoColor,
            // An explicit "always" beats NO_COLOR and a non-terminal: the detected tier, or truecolor if none.
            'always' => ColorDepth::fromEnvironment() === ColorDepth::NoColor ? ColorDepth::TrueColor : ColorDepth::fromEnvironment(),
            default => ColorDepth::forStream($output === null && $outDir === null ? $this->stdout : fopen('php://memory', 'r')),
        };
        $title = $options->optional('title');
        $render = new Render(new Highlighter($this->languages, $theme), $renderer, $depth, $options->block, $title, $font);

        if ($outDir !== null) {
            $this->writeEach($inputs, $render, rtrim($outDir, '/') === '' ? '/' : rtrim($outDir, '/'), $title);
            $this->summarize();

            return $this->failed > 0 ? self::FAILURE : self::SUCCESS;
        }

        $bodies = [];
        foreach ($inputs as $input) {
            $body = $this->highlight($input, $render, $combined ? $input['name'] : null);
            if ($body !== null) {
                $bodies[] = [$input['name'], $body];
            }
        }

        $status = $this->failed > 0 ? self::FAILURE : self::SUCCESS;
        if ($bodies !== []) {
            $document = $combined
                ? $render->combined($title ?? count($bodies) . ' files', $bodies)
                : $render->document($title ?? $bodies[0][0], $bodies[0][1]);
            if (! $this->emit($render->terminated($document), $output, $options->has('pager'))) {
                $status = self::FAILURE;
            }
        }
        if ($walked) {
            $this->summarize();
        }

        return $status;
    }

    /**
     * Reject flags the renderer cannot show, and check what png needs before any
     * input is read.
     *
     * @return string|null the font file for png
     * @throws UsageError
     */
    private function checkFlags(Options $options, string $renderer): ?string
    {
        $lineFlags = $options->lineFlags();
        if ($lineFlags !== [] && in_array($renderer, ['font', 'json'], true)) {
            throw new UsageError("--{$lineFlags[0]} works with the ansi, span, svg and png renderers, not --renderer={$renderer}");
        }
        $htmlFlags = $options->htmlFlags();
        if ($htmlFlags !== [] && ! in_array($renderer, ['span', 'page'], true)) {
            throw new UsageError("--{$htmlFlags[0]} works with the span renderer and --html-page, not --renderer={$renderer}");
        }
        if ($options->has('tab-size') && in_array($renderer, ['ansi', 'font', 'json'], true)) {
            throw new UsageError("--tab-size works with the span, svg and png renderers and --html-page, not --renderer={$renderer}");
        }
        if ($options->has('title') && in_array($renderer, ['ansi', 'font', 'json'], true)) {
            throw new UsageError("--title works with the span, svg and png renderers and --html-page, not --renderer={$renderer}");
        }

        $font = $options->optional('font');
        if ($renderer !== 'png') {
            if ($font !== null) {
                throw new UsageError("--font is the font file of --renderer=png, not --renderer={$renderer}");
            }

            return null;
        }
        if ($font === null) {
            throw new UsageError('--renderer=png needs a TrueType or OpenType font: --font=<file.ttf>');
        }
        if (! PngRenderer::isSupported()) {
            throw new UsageError('--renderer=png needs ext-gd built with FreeType support, which this PHP does not have');
        }
        try {
            // Reading the font now reports a bad one once, instead of once per input.
            new PngRenderer(Themes::default(), $font);
        } catch (ImageRenderException $e) {
            throw new UsageError('--font: ' . $e->getMessage());
        }

        return $font;
    }

    /**
     * Every input in command-line order, a directory expanded to its files.
     * An explicitly named file whose language cannot be found is a usage error;
     * a file found by walking a directory is skipped instead.
     *
     * @return array{list<Input>, bool} the inputs, and whether a directory was walked
     * @throws UsageError
     */
    private function inputs(Options $options, ?string $outDir): array
    {
        $lang = $options->optional('lang');
        $files = $options->files === [] ? ['-'] : $options->files;
        $inputs = [];
        $walked = false;
        $stdin = false;
        foreach ($files as $file) {
            if ($file === '-' || $file === '/dev/stdin') {
                if ($stdin) {
                    throw new UsageError('standard input can be read only once');
                }
                if ($outDir !== null) {
                    throw new UsageError('--out-dir names its files after the inputs; standard input has no name, so use --output');
                }
                $stdin = true;
                $inputs[] = [
                    'name' => $file === '-' ? 'stdin' : $file,
                    'source' => '-',
                    'out' => 'stdin',
                    'lang' => $lang ?? throw new UsageError('reading from stdin needs --lang=<id>'),
                ];
                continue;
            }

            if (is_dir($file)) {
                if (! $options->has('recursive')) {
                    throw new UsageError("'{$file}' is a directory; pass --recursive to highlight the files in it");
                }
                if ($lang !== null) {
                    throw new UsageError('--lang cannot be combined with a directory: each file\'s language is detected from its name');
                }
                $walked = true;
                array_push($inputs, ...$this->walk($file, $outDir));
                continue;
            }

            $inputs[] = [
                'name' => $file,
                'source' => $file,
                'out' => self::relative($file) ?? basename($file),
                'lang' => $lang ?? $this->languages->detect($file) ?? throw new UsageError("cannot detect the language of '{$file}'; pass --lang=<id>"),
            ];
        }

        return [$inputs, $walked];
    }

    /** @return list<Input> */
    private function walk(string $directory, ?string $outDir): array
    {
        $root = $directory === '/' ? '/' : rtrim($directory, '/');
        // Never highlight our own output again when --out-dir is inside the tree.
        $exclude = $outDir !== null ? realpath($outDir) : false;
        $filter = static fn (mixed $file): bool => (
            ! $file instanceof SplFileInfo
            || ! $file->isDir()
            || ! in_array($file->getFilename(), self::SKIP_DIRECTORIES, true)
            && $file->getRealPath() !== $exclude
        );

        try {
            $files = new RecursiveIteratorIterator(
                new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), $filter),
                RecursiveIteratorIterator::LEAVES_ONLY,
                RecursiveIteratorIterator::CATCH_GET_CHILD,
            );
            $paths = [];
            foreach ($files as $path => $file) {
                if (! $file instanceof SplFileInfo || ! $file->isFile()) {
                    continue;
                }
                $paths[] = $path;
            }
        } catch (UnexpectedValueException) {
            $this->failed++;
            $this->fail(self::FAILURE, "cannot read '{$directory}'");

            return [];
        }
        sort($paths, SORT_STRING);

        $inputs = [];
        foreach ($paths as $path) {
            $lang = $this->languages->detect($path);
            if ($lang === null) {
                $this->skipped++;
                continue;
            }
            $inside = ltrim(substr($path, strlen($root)), '/');
            $inputs[] = ['name' => $path, 'source' => $path, 'out' => self::relative($path) ?? $inside, 'lang' => $lang];
        }

        return $inputs;
    }

    /**
     * The highlighted body of one input, or null after reporting why there is none.
     *
     * @param Input       $input
     * @param string|null $fileName the name for the block header, when the output holds several files
     */
    private function highlight(array $input, Render $render, ?string $fileName = null): ?string
    {
        $code = $this->read($input['source']);
        if ($code === null) {
            $this->failed++;
            $this->fail(self::FAILURE, "cannot read '{$input['name']}'");

            return null;
        }

        try {
            $body = $render->body($code, $input['lang'], $fileName);
        } catch (HighlighterException $e) {
            $this->failed++;
            $this->fail(self::FAILURE, $e->getMessage() . ($e instanceof UnknownLanguageException ? ' (see --list)' : ''));

            return null;
        }
        $this->highlighted++;

        return $body;
    }

    /** @param list<Input> $inputs */
    private function writeEach(array $inputs, Render $render, string $outDir, ?string $title): void
    {
        $written = [];
        foreach ($inputs as $input) {
            $target = $outDir . '/' . $input['out'] . $render->extension();
            if (array_key_exists($target, $written)) {
                $this->failed++;
                $this->fail(self::FAILURE, "'{$input['name']}' and '{$written[$target]}' would both be written to '{$target}'");
                continue;
            }
            $written[$target] = $input['name'];

            $body = $this->highlight($input, $render);
            if ($body === null) {
                continue;
            }
            $saved = self::quietly(
                static fn (): bool => (
                    (is_dir(dirname($target)) || mkdir(dirname($target), 0o777, true))
                    && file_put_contents($target, $render->terminated($render->document($title ?? $input['name'], $body))) !== false
                ),
            );
            if (! $saved) {
                $this->highlighted--;
                $this->failed++;
                $this->fail(self::FAILURE, "cannot write '{$target}'");
            }
        }
    }

    /** Send the finished document to --output, the pager or standard output. */
    private function emit(string $document, ?string $output, bool $page): bool
    {
        if ($output !== null && $output !== '-') {
            if (! self::quietly(static fn (): bool => file_put_contents($output, $document) !== false)) {
                $this->fail(self::FAILURE, "cannot write '{$output}'");

                return false;
            }

            return true;
        }

        if ($page && $output === null && stream_isatty($this->stdout) && $this->page($document)) {
            return true;
        }
        fwrite($this->stdout, $document);

        return true;
    }

    /**
     * Pipe the document through $PAGER, or `less -R` so colors survive. LESS gets the
     * same default git uses (quit if one screen, raw colors, no screen clear) unless
     * the user set it. Returns false when no pager could be started.
     */
    private function page(string $document): bool
    {
        $pager = trim((string) getenv('PAGER'));
        if ($pager === 'cat') {
            return false;
        }
        $env = getenv();
        $env['LESS'] ??= 'FRX';

        $pipes = [];
        $process = self::quietly(function () use ($pager, $env, &$pipes): mixed {
            return proc_open($pager === '' ? 'less -R' : $pager, [0 => ['pipe', 'r'], 1 => $this->stdout, 2 => $this->stderr], $pipes, null, $env);
        });
        if (! is_resource($process) || ($pipes[0] ?? null) === null) {
            return false;
        }
        // The reader may quit early; a write to the closed pipe is not an error then.
        self::quietly(static fn (): mixed => fwrite($pipes[0], $document));
        self::quietly(static fn (): bool => fclose($pipes[0]));
        proc_close($process);

        return true;
    }

    /**
     * The contents of a file or of standard input, or null when it cannot be read.
     * Anything that opens and is not a directory works: regular files, FIFOs, `<(…)`.
     */
    private function read(string $source): ?string
    {
        if ($source === '-') {
            // Read the stream we already hold: reopening /dev/stdin fails when it is a socket.
            return (string) stream_get_contents($this->stdin);
        }
        $code = self::quietly(static fn (): string|false => is_dir($source) ? false : file_get_contents($source));

        return $code === false ? null : $code;
    }

    private function summarize(): void
    {
        $files = static fn (int $count): string => $count . ($count === 1 ? ' file' : ' files');
        fwrite($this->stderr, "highlight: {$files($this->highlighted)} highlighted, {$this->skipped} skipped (unknown language), {$this->failed} failed\n");
    }

    private function fail(int $code, string $message): int
    {
        fwrite($this->stderr, "highlight: {$message}\n");

        return $code;
    }

    /**
     * $path cleaned of `.` segments, when it stays inside the current directory;
     * null for an absolute path or one that climbs out with `..`.
     */
    private static function relative(string $path): ?string
    {
        if (str_starts_with($path, '/')) {
            return null;
        }
        $segments = array_values(array_filter(explode('/', $path), static fn (string $segment): bool => $segment !== '' && $segment !== '.'));
        if ($segments === [] || in_array('..', $segments, true)) {
            return null;
        }

        return implode('/', $segments);
    }

    /**
     * Run $operation with PHP warnings silenced: the caller reports the failure once,
     * in its own words.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private static function quietly(callable $operation): mixed
    {
        set_error_handler(static fn (): bool => true);
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }

    public static function usage(): string
    {
        $renderers = implode(', ', self::RENDERERS);
        $themes = implode(', ', Themes::names());

        return <<<TXT
            highlight — syntax highlighter (HelgeSverre\\Highlighter)

            USAGE
              highlight <file>... [options]
              highlight --recursive <directory>... --out-dir=<directory> [options]
              highlight <file> --renderer=png --font=<file.ttf> --output=<file.png>
              cat file | highlight - --lang=<id>
              highlight --list

            INPUT
              <file>             a file to highlight; - (or /dev/stdin) reads standard input
              --lang=<id>        language id/alias for every named file and stdin
                                 (detected from the file name if omitted)
              -r, --recursive    highlight every file under a directory argument; files
                                 whose language is not known from their name are skipped
              --                 treat every later argument as a file name

            OUTPUT
              --renderer=<name>  {$renderers} (default: ansi)
                                 span prints a <style> element and a <pre> block;
                                 svg and png draw one image per input (several inputs
                                 need --out-dir)
              --html-page        a complete HTML document: the theme stylesheet inlined
              --title=<text>     --html-page: the page title (default: the file name);
                                 span: a title in the block header; svg and png: a
                                 window title bar with this title
              --font=<file>      the TrueType or OpenType font png draws with (required;
                                 png also needs ext-gd with FreeType). png is binary, so
                                 it is never written to a terminal: pass --output or
                                 redirect standard output
              --theme=<name>     {$themes} (default: github-dark)
              --color=<when>     auto, always, never (default: auto — color only on a terminal,
                                 honoring NO_COLOR, FORCE_COLOR, COLORTERM and TERM)
              --output=<file>    write to <file> instead of standard output
              --out-dir=<dir>    write one file per input under <dir>, keeping its relative
                                 path and adding .html, .json, .svg, .png or .txt
                                 (absolute paths and paths with .. keep the part below
                                 the named directory or just the file name); prints a
                                 summary on stderr
              -p, --pager        page the output through \$PAGER, or less -R, when standard
                                 output is a terminal

            LINES (ansi, span, svg and png renderers)
              --line-numbers           number each line
              --first-line=<n>         the number of the first line (default: 1)
              --highlight-lines=<list> emphasize lines, e.g. 3-5,9 (ansi marks them with >)
              --add-lines=<list>       mark lines as added (ansi: +)
              --remove-lines=<list>    mark lines as removed (ansi: -)
              --focus-lines=<list>     dim every other line
                                       lists use the displayed numbers, counted from --first-line

            BLOCKS (span renderer and --html-page)
              --bracket-pairs          color (), [] and {} by nesting depth
              --indent-guides          draw a guide at every indent level
              --wrap                   wrap long lines with a hanging indent instead of scrolling
              --diff-stats             count the added and removed lines in the block header
              --tab-size=<n>           columns per tab, 1 to 16 (default: 4 for --html-page
                                       and images, the stylesheet's 8 for span); svg and png
                                       take it as well

            SEVERAL INPUTS
              Several files, or a directory, print one document: ansi puts a ==> name <==
              header before each file, span and --html-page a block whose header shows the
              name, font a <figure> with the name as caption, json a list of {"file",
              "tokens"} objects. svg and png need --out-dir instead. A file that cannot be
              read is reported and the others still print.

            OTHER
              --list             list available languages, renderers and themes
              -h, --help         show this help

            EXIT STATUS
              0 success, 1 an input could not be read, highlighted or written,
              2 invalid command line

            EXAMPLES
              highlight src/App.php
              highlight notes.fsx --theme=classic --color=always | less -R
              highlight src/App.php -p --line-numbers --highlight-lines=10-14
              highlight style.css --renderer=span > style.html
              highlight src/App.php --html-page --output=App.html
              highlight -r src --html-page --out-dir=build
              highlight src/App.php --renderer=svg --title=App.php > App.svg
              highlight src/App.php --renderer=png --font=DejaVuSansMono.ttf --output=App.png

            TXT;
    }
}
