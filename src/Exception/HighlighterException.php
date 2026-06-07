<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Exception;

use Throwable;

/**
 * Marker interface implemented by every exception this library throws, so callers
 * can trap all of them with a single `catch (HighlighterException $e)` — the same
 * convention Symfony components and league/* packages use.
 */
interface HighlighterException extends Throwable {}
