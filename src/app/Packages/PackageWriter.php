<?php
namespace Andmarruda\Lpb\Packages;

use Andmarruda\Lpb\Exceptions\PagePackageException;
use Illuminate\Filesystem\Filesystem;
use Throwable;
use ZipArchive;

/**
 * Writes a page package (ADR 21): files go to a staging directory (the
 * target itself for a directory package), the manifest gets the checksum
 * of every file, and a zip package is built from the staging directory.
 */
final class PackageWriter
{
    private string $root;

    /** @var array<string, string> sha256 by name */
    private array $checksums = [];

    public function __construct(private PackageFile $target)
    {
        if ($target->exists() && !(is_dir($target->path) && (new Filesystem())->isEmptyDirectory($target->path))) {
            throw new PagePackageException("'{$target->path}' already exists.");
        }
        if ($target->isZip()) {
            if (!class_exists(ZipArchive::class)) {
                throw new PagePackageException('Zip packages need the PHP zip extension; export to a directory instead.');
            }
            $this->root = sys_get_temp_dir() . '/lpb-package-' . bin2hex(random_bytes(8));
        } else {
            $this->root = $target->path;
        }
        (new Filesystem())->ensureDirectoryExists($this->root);
    }

    /**
     * @return array{sha256: string, size: int}
     */
    public function put(string $name, string $contents): array
    {
        PackageLayout::assertName($name);
        $path = "{$this->root}/{$name}";
        (new Filesystem())->ensureDirectoryExists(dirname($path));
        if (file_put_contents($path, $contents) === false) {
            throw new PagePackageException("'{$name}' could not be written.");
        }
        $this->checksums[$name] = hash('sha256', $contents);
        return ['sha256' => $this->checksums[$name], 'size' => strlen($contents)];
    }

    public function json(string $name, mixed $data): void
    {
        $this->put($name, self::encode($data));
    }

    /**
     * Write the manifest with the checksums and close the package.
     */
    public function finish(array $manifest): PackageFile
    {
        ksort($this->checksums);
        $manifest['checksums'] = $this->checksums;
        file_put_contents("{$this->root}/" . PackageLayout::MANIFEST, self::encode($manifest));

        if (!$this->target->isZip()) {
            return $this->target;
        }

        try {
            $zip = new ZipArchive();
            if ($zip->open($this->target->path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new PagePackageException("'{$this->target->path}' could not be created.");
            }
            foreach ([PackageLayout::MANIFEST, ...array_keys($this->checksums)] as $name) {
                $zip->addFile("{$this->root}/{$name}", $name);
            }
            if (!$zip->close()) {
                throw new PagePackageException("'{$this->target->path}' could not be written.");
            }
        } catch (Throwable $e) {
            $this->target->delete();
            throw $e;
        } finally {
            (new Filesystem())->deleteDirectory($this->root);
        }
        return $this->target;
    }

    /**
     * Remove what was written.
     */
    public function abort(): void
    {
        (new Filesystem())->deleteDirectory($this->root);
        $this->target->delete();
    }

    public static function encode(mixed $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n";
    }
}
