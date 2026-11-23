<?php

declare(strict_types=1);

/*
 * The images in docs/images are built by docs/gallery/build.php and shown by the
 * README and the pages in docs/. Every image a page links to must exist, and every
 * image must be linked from some page, so a renamed or dropped shot cannot rot.
 */

/** @return array<string, list<string>> image path => the pages that link to it */
function gallery_links(): array
{
    $root = dirname(__DIR__);
    $links = [];
    foreach ([$root . '/README.md', ...(glob($root . '/docs/*.md') ?: [])] as $page) {
        preg_match_all('/(?:src="|\]\()([^")]+\.(?:png|svg|jpe?g|gif|webp))/i', (string) file_get_contents($page), $matches);
        foreach ($matches[1] as $src) {
            if (str_contains($src, '://')) {
                continue;
            }
            $links[dirname($page) . '/' . $src][] = basename($page);
        }
    }

    return $links;
}

it('links only images that exist', function (): void {
    $missing = [];
    foreach (gallery_links() as $image => $pages) {
        if (is_file($image)) {
            continue;
        }
        $missing[] = $image . ' (in ' . implode(', ', array_unique($pages)) . ')';
    }

    expect($missing)->toBe([]);
});

it('links every image in docs/images', function (): void {
    $linked = array_map(static fn (string $image): string => realpath($image) ?: $image, array_keys(gallery_links()));
    $images = glob(dirname(__DIR__) . '/docs/images/*') ?: [];
    $unlinked = array_values(array_filter($images, static fn (string $image): bool => ! in_array(realpath($image), $linked, true)));

    expect($images)
        ->not
        ->toBeEmpty()
        ->and($unlinked)
        ->toBe([]);
});
