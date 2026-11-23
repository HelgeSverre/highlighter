<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Tests\Bridge\Fixtures;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * A directory under the system temp directory that belongs to this test process,
 * for the compiled views and container caches the framework tests write.
 */
final class TemporaryDirectory
{
    /** The path for $name, unique to this process; nothing is created. */
    public static function path(string $name): string
    {
        return sys_get_temp_dir() . "/highlighter-{$name}-" . getmypid();
    }

    /** Delete $path and everything in it; a path that does not exist is fine. */
    public static function remove(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if ($entry->isDir() && ! $entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($path);
    }
}
