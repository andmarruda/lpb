<?php
namespace Andmarruda\Lpb\Media\Variants;

use Andmarruda\Lpb\Contracts\ImageVariantGeneratorInterface;

/**
 * Makes no variants: bound when neither GD nor Imagick can write WebP.
 * Images keep working, without srcset (ADR 27).
 */
class NullVariantGenerator implements ImageVariantGeneratorInterface
{
    public function generate(string $contents, string $mime, array $widths): array
    {
        return [];
    }
}
