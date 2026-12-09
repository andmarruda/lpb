<?php

namespace Andmarruda\Lpb\Tests\Unit\Packages;

use Andmarruda\Lpb\Exceptions\PagePackageException;
use Andmarruda\Lpb\Packages\PackageFile;
use Andmarruda\Lpb\Packages\PackageLayout;
use Andmarruda\Lpb\Packages\PackageReader;
use Andmarruda\Lpb\Packages\PackageWriter;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the package layout, manifest and checksums (ADR 21)
 */
class PackageFormatTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/lpb-format-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        PackageFile::at($this->path)->delete();
    }

    private function write(array $manifest = [], ?callable $files = null): PackageFile
    {
        $writer = new PackageWriter(PackageFile::at($this->path));
        $writer->json(PackageLayout::PAGE, ['slug' => 'home']);
        $writer->json(PackageLayout::TREE, ['format_version' => 1, 'blocks' => []]);
        $media = $writer->put(PackageLayout::mediaFile('m1'), 'PNG');
        $writer->put(PackageLayout::partFile('m1', 'sky', 'svg'), '<svg/>');
        if ($files) {
            $files($writer);
        }
        return $writer->finish($manifest + [
            'format' => PackageLayout::FORMAT,
            'page' => ['slug' => 'home', 'tree_version' => 1],
            'widgets' => [],
            'media' => ['m1' => ['filename' => 'a.png', 'mime_type' => 'image/png', 'size' => $media['size'], 'sha256' => $media['sha256'], 'parts' => ['sky']]],
        ]);
    }

    private function read(PackageFile $file): PackageReader
    {
        return new PackageReader($file, 1024 * 1024);
    }

    private function manifest(): array
    {
        return json_decode(file_get_contents("{$this->path}/manifest.json"), true);
    }

    private function rewriteManifest(array $manifest): void
    {
        file_put_contents("{$this->path}/manifest.json", json_encode($manifest));
    }

    /**
     * Test the manifest lists the checksum of every file, JSON and media alike
     */
    public function test_manifest_checksums_every_file(): void
    {
        $file = $this->write();
        $this->assertFalse($file->isZip());

        $manifest = $this->manifest();
        $this->assertSame(['media/m1/file', 'media/m1/parts/sky.svg', 'page.json', 'tree.json'], array_keys($manifest['checksums']));
        $this->assertSame(hash('sha256', 'PNG'), $manifest['checksums']['media/m1/file']);
        $this->assertSame(hash_file('sha256', "{$this->path}/tree.json"), $manifest['checksums']['tree.json']);

        $reader = $this->read($file);
        $reader->verify();
        $this->assertSame(['slug' => 'home'], $reader->json('page.json'));
        $this->assertSame('PNG', $reader->bytes('media/m1/file'));
        $this->assertSame(['media/m1/parts/sky.svg'], $reader->names('media/m1/parts/'));
    }

    /**
     * Test a changed file fails its checksum
     */
    public function test_changed_file_fails_the_checksum(): void
    {
        $this->write();
        file_put_contents("{$this->path}/media/m1/file", 'GIF');

        $this->expectException(PagePackageException::class);
        $this->expectExceptionMessage("Checksum mismatch for 'media/m1/file'");
        $this->read(PackageFile::at($this->path))->verify();
    }

    /**
     * Test an unknown format is refused
     */
    public function test_unknown_format_is_refused(): void
    {
        $this->write(['format' => 2]);

        $this->expectException(PagePackageException::class);
        $this->expectExceptionMessage('Package format 2 is not supported');
        $this->read(PackageFile::at($this->path));
    }

    /**
     * Test files outside the checksums cannot be read, and names cannot leave the package
     */
    public function test_unlisted_and_traversing_names(): void
    {
        $reader = $this->read($this->write());

        try {
            $reader->bytes('extra.json');
            $this->fail('An unlisted file was read');
        } catch (PagePackageException $e) {
            $this->assertStringContainsString('not part of the package', $e->getMessage());
        }

        $manifest = $this->manifest();
        $manifest['checksums']['../secret'] = str_repeat('0', 64);
        $this->rewriteManifest($manifest);
        $this->expectExceptionMessage("Invalid file name '../secret'");
        $this->read(PackageFile::at($this->path));
    }

    /**
     * Test a media entry must match its file's checksum
     */
    public function test_media_entry_must_match_its_file(): void
    {
        $this->write();
        $manifest = $this->manifest();
        $manifest['media']['m1']['sha256'] = str_repeat('a', 64);
        $this->rewriteManifest($manifest);

        $this->expectExceptionMessage("Invalid media entry 'm1'");
        $this->read(PackageFile::at($this->path));
    }

    /**
     * Test a package needs page.json and tree.json
     */
    public function test_required_files(): void
    {
        $this->write();
        $manifest = $this->manifest();
        unset($manifest['checksums']['tree.json']);
        $this->rewriteManifest($manifest);

        $this->expectExceptionMessage('The package has no tree.json');
        $this->read(PackageFile::at($this->path));
    }

    /**
     * Test an existing target is not overwritten
     */
    public function test_existing_target(): void
    {
        $this->write();

        $this->expectExceptionMessage('already exists');
        new PackageWriter(PackageFile::at($this->path));
    }

    /**
     * Test the zip layout holds the same files
     */
    public function test_zip_package(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('The zip extension is not installed.');
        }
        $this->path .= '.zip';
        $file = $this->write();

        $this->assertTrue($file->isZip());
        $reader = $this->read($file);
        $reader->verify();
        $this->assertSame('PNG', $reader->bytes('media/m1/file'));
    }
}
