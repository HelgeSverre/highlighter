<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Cli;

use RuntimeException;

/**
 * A command line the CLI cannot act on. {@see Command} reports the message on one
 * line and exits with {@see Command::USAGE}.
 *
 * @internal
 */
final class UsageError extends RuntimeException {}
