<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Bridge;

use HelgeSverre\Highlighter\Support\Source;

/**
 * Code written inside a template tag, such as a Blade `@highlight` block or a Twig
 * `{% highlight %}` tag, sits indented to the template's markup and starts on the
 * line after the tag. {@see dedent()} turns it back into the code the author meant.
 */
final class Snippet
{
    /**
     * Drop the blank lines before the code and the indentation every non-blank line
     * shares, so a block indented to its surrounding markup renders flush left.
     * Indentation is compared byte for byte: a tab and four spaces are different.
     */
    public static function dedent(string $code): string
    {
        $code = Source::unifyNewlines($code);
        $lines = explode("\n", $code);

        while ($lines !== [] && trim($lines[0], " \t") === '') {
            array_shift($lines);
        }

        $common = null;
        foreach ($lines as $line) {
            $indentLength = strspn($line, " \t");
            if ($indentLength === strlen($line)) {
                continue;
            }
            $indent = substr($line, 0, $indentLength);
            if ($common === null) {
                $common = $indent;
                continue;
            }
            $shared = 0;
            $max = min(strlen($common), $indentLength);
            while ($shared < $max && $common[$shared] === $indent[$shared]) {
                $shared++;
            }
            $common = substr($common, 0, $shared);
        }

        if ($common !== null && $common !== '') {
            $length = strlen($common);
            foreach ($lines as $i => $line) {
                $lines[$i] = str_starts_with($line, $common) ? substr($line, $length) : ltrim($line, " \t");
            }
        }

        return implode("\n", $lines);
    }
}
