<?php
namespace Andmarruda\Lpb\Media\Variants;

use Andmarruda\Lpb\Contracts\ImageVariantGeneratorInterface;
use GdImage;

/**
 * WebP variants with GD (ADR 27). Transparency is kept.
 */
class GdVariantGenerator implements ImageVariantGeneratorInterface
{
    public function __construct(private int $quality = 80)
    {
    }

    public static function available(): bool
    {
        return function_exists('imagewebp') && function_exists('imagecreatefromstring');
    }

    public function generate(string $contents, string $mime, array $widths): array
    {
        // GD warns on data it cannot read; that is a "no variants" here
        set_error_handler(fn () => true);
        try {
            $image = imagecreatefromstring($contents);
        } finally {
            restore_error_handler();
        }
        if (!$image instanceof GdImage) {
            return [];
        }

        $variants = [];
        try {
            $width = imagesx($image);
            $height = imagesy($image);
            if (!imageistruecolor($image)) {
                imagepalettetotruecolor($image);
            }
            foreach ($widths as $target) {
                if ($target >= $width) {
                    continue;
                }
                $targetHeight = max(1, (int) round($height * $target / $width));
                $copy = imagecreatetruecolor($target, $targetHeight);
                imagealphablending($copy, false);
                imagesavealpha($copy, true);
                imagecopyresampled($copy, $image, 0, 0, 0, 0, $target, $targetHeight, $width, $height);

                ob_start();
                $written = imagewebp($copy, null, $this->quality);
                $bytes = (string) ob_get_clean();
                imagedestroy($copy);
                if ($written && $bytes !== '') {
                    $variants[] = ['width' => $target, 'height' => $targetHeight, 'type' => 'image/webp', 'contents' => $bytes];
                }
            }
        } finally {
            imagedestroy($image);
        }
        return $variants;
    }
}
