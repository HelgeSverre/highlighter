<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Theme;

/**
 * How a dual {@see Theme}'s dark palette is activated in the generated stylesheet.
 */
enum DarkMode
{
    /** Follow the OS preference via `@media (prefers-color-scheme: dark)`. */
    case Media;

    /** Activate under a `.hl-dark` (class-prefixed) ancestor — for a manual toggle. */
    case CssClass;
}
