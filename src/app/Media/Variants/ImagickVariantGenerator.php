<?php
namespace Andmarruda\Lpb\Media\Variants;

use Andmarruda\Lpb\Contracts\ImageVariantGeneratorInterface;
use Throwable;

/**
 * WebP variants with Imagick (ADR 27).
 */
class ImagickVariantGenerator implements ImageVariantGeneratorInterface
{
    public function __construct(private int $quality = 80)
    {
    }

    public static function available(): bool
    {
        return class_exists(\Imagick::class) && \Imagick::queryFormats('WEBP') !== [];
    }

    public function generate(string $contents, string $mime, array $widths): array
    {
        try {
            $image = new \Imagick();
            $image->readImageBlob($contents);
            // The first frame of an animation
            $image = $image->getImage();
            $image->autoOrient();
            $width = $image->getImageWidth();
        } catch (Throwable) {
            return [];
        }

        $variants = [];
        foreach ($widths as $target) {
            if ($target >= $width) {
                continue;
            }
            try {
                $copy = clone $image;
                $copy->thumbnailImage($target, 0);
                $copy->stripImage();
                $copy->setImageFormat('webp');
                $copy->setImageCompressionQuality($this->quality);
                $variants[] = ['width' => $copy->getImageWidth(), 'height' => $copy->getImageHeight(), 'type' => 'image/webp', 'contents' => $copy->getImageBlob()];
                $copy->clear();
            } catch (Throwable) {
                continue;
            }
        }
        $image->clear();
        return $variants;
    }
}
