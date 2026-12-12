<?php

namespace Andmarruda\Lpb\Tests\Unit\Media;

use Andmarruda\Lpb\Media\Variants\GdVariantGenerator;
use Andmarruda\Lpb\Media\Variants\NullVariantGenerator;
use PHPUnit\Framework\TestCase;

/**
 * Image variant generators (ADR 27)
 */
class VariantGeneratorTest extends TestCase
{
    /**
     * Test GD writes WebP copies at the widths below the original's, keeping the ratio
     */
    public function test_gd_variants(): void
    {
        if (!GdVariantGenerator::available()) {
            $this->markTestSkipped('GD with WebP is not installed.');
        }
        $image = imagecreatetruecolor(1000, 500);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();

        $variants = (new GdVariantGenerator(70))->generate($png, 'image/png', [480, 960, 1440]);
        $this->assertSame([[480, 240], [960, 480]], array_map(fn (array $v) => [$v['width'], $v['height']], $variants));
        foreach ($variants as $variant) {
            $this->assertSame('image/webp', $variant['type']);
            $this->assertSame([$variant['width'], $variant['height']], array_slice(getimagesizefromstring($variant['contents']), 0, 2));
        }
        $this->assertSame([], (new GdVariantGenerator())->generate('not an image', 'image/png', [480]));
    }

    public function test_null_variants(): void
    {
        $this->assertSame([], (new NullVariantGenerator())->generate('x', 'image/png', [480]));
    }
}
