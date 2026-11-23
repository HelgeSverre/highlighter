<?php

declare(strict_types=1);

namespace HelgeSverre\Highlighter\Exception;

use RuntimeException;

/**
 * Thrown by {@see \HelgeSverre\Highlighter\Renderer\PngRenderer} when it cannot
 * produce an image: ext-gd (with FreeType) is not loaded, a font file cannot be
 * read, the code would make an image too large to allocate, or GD fails to encode.
 */
final class ImageRenderException extends RuntimeException implements HighlighterException
{
    public static function missingGd(): self
    {
        return new self('PngRenderer needs ext-gd built with FreeType support (imagettftext).');
    }

    public static function unreadableFont(string $path, string $reason = ''): self
    {
        return new self("Cannot use font '{$path}'" . ($reason !== '' ? ": {$reason}" : '.'));
    }

    public static function tooLarge(int $width, int $height, int $limit): self
    {
        return new self("The image would be {$width}x{$height} pixels; the limit is {$limit} pixels in total.");
    }

    public static function encodingFailed(): self
    {
        return new self('GD failed to encode the PNG.');
    }
}
