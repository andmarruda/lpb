<?php
namespace Andmarruda\Lpb\Contracts;

/**
 * Makes the smaller copies of an image that renderers list in srcset
 * (ADR 27). lpb binds GdVariantGenerator or ImagickVariantGenerator when
 * the extension is loaded, NullVariantGenerator otherwise; a host may bind
 * its own, e.g. one that points at an image service that resizes on
 * request instead of storing files.
 */
interface ImageVariantGeneratorInterface
{
    /**
     * Copies of an image at the given widths, each narrower than the original.
     *
     * A copy with "contents" is stored by lpb next to the original (and
     * deleted with it); a copy with "url" is used as is.
     *
     * @param string $contents The original's bytes
     * @param string $mime The original's type
     * @param int[] $widths Target widths, ascending, all below the original's width
     * @return list<array{width: int, height: int, type: string, contents?: string, url?: string}>
     */
    public function generate(string $contents, string $mime, array $widths): array;
}
