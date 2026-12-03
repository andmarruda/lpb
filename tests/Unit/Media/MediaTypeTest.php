<?php

namespace Andmarruda\Lpb\Tests\Unit\Media;

use Andmarruda\Lpb\Media\MediaType;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for MIME detection from file contents (ADR 15 media types)
 */
class MediaTypeTest extends TestCase
{
    /** @var string[] */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map('unlink', $this->files);
    }

    private function file(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'lpb');
        file_put_contents($path, $contents);
        return $this->files[] = $path;
    }

    private function glb(): string
    {
        $json = '{"asset":{"version":"2.0"}}  ';
        return 'glTF' . pack('V', 2) . pack('V', 12 + 8 + strlen($json)) . pack('V', strlen($json)) . 'JSON' . $json;
    }

    /**
     * Test a glTF binary is recognised by its header
     */
    public function test_glb(): void
    {
        $this->assertSame(MediaType::GLB, MediaType::detect($this->file($this->glb())));
        $this->assertSame('glb', MediaType::extension(MediaType::GLB));
    }

    /**
     * Test other binary files are not reported as models
     */
    public function test_other_binary(): void
    {
        $this->assertNotSame(MediaType::GLB, MediaType::detect($this->file("glTX\x00\x01\x02\x03" . random_bytes(64))));
    }

    /**
     * Test Lottie JSON is application/json and other JSON is not
     */
    public function test_lottie(): void
    {
        $lottie = json_encode(['v' => '5.12.1', 'fr' => 30, 'ip' => 0, 'op' => 90, 'w' => 512, 'h' => 512, 'layers' => []]);
        $this->assertSame(MediaType::LOTTIE, MediaType::detect($this->file($lottie)));
        $this->assertSame('json', MediaType::extension(MediaType::LOTTIE));

        $this->assertSame('text/plain', MediaType::detect($this->file('{"name": "not an animation", "layers": []}')));
        $this->assertSame('text/plain', MediaType::detect($this->file('[1, 2, 3]')));
        $this->assertSame('text/plain', MediaType::detect($this->file('{"v": 5, "fr": 30, "ip": 0, "op": 90, "layers": []}')));
        $this->assertSame('text/plain', MediaType::detect($this->file('{"v": "5", "fr": 30, "ip": 0, "op": 90, "layers": [')));
    }

    /**
     * Test other types are left to libmagic
     */
    public function test_images_unchanged(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAYAAAD0In+KAAAAEUlEQVR4nGP8z8Dwn4GBgQEADwMBAP2jx2kAAAAASUVORK5CYII=');
        $this->assertSame('image/png', MediaType::detect($this->file($png)));
        $this->assertNull(MediaType::extension('image/png'));
    }
}
