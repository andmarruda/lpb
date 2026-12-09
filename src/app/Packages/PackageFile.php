<?php
namespace Andmarruda\Lpb\Packages;

use Illuminate\Filesystem\Filesystem;

/**
 * A page package on disk (ADR 21): a zip file, or the same layout in a
 * directory. A path that is a directory, or that does not end in ".zip"
 * when it does not exist yet, is a directory package.
 */
final class PackageFile
{
    public function __construct(public readonly string $path)
    {
    }

    public static function at(string $path): self
    {
        return new self($path);
    }

    public function isZip(): bool
    {
        if (is_dir($this->path)) {
            return false;
        }
        return is_file($this->path) || str_ends_with(strtolower($this->path), '.zip');
    }

    public function exists(): bool
    {
        return file_exists($this->path);
    }

    /**
     * Remove the package from disk.
     */
    public function delete(): void
    {
        if (is_dir($this->path)) {
            (new Filesystem())->deleteDirectory($this->path);
        } elseif (is_file($this->path)) {
            @unlink($this->path);
        }
    }
}
