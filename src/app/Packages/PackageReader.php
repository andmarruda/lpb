<?php
namespace Andmarruda\Lpb\Packages;

use Andmarruda\Lpb\Exceptions\PagePackageException;
use JsonException;
use ZipArchive;

/**
 * Reads a page package (ADR 21), zip or directory. Only files listed in the
 * manifest's checksums can be read, and each is checked against its
 * checksum when read.
 */
final class PackageReader
{
    private ?ZipArchive $zip = null;

    private array $manifest;

    /**
     * @param PackageFile $file
     * @param int $maxBytes Most bytes the unpacked files may take
     * @throws PagePackageException When the package cannot be read or its manifest is invalid
     */
    public function __construct(private PackageFile $file, int $maxBytes)
    {
        if (!$file->exists()) {
            throw new PagePackageException("Package '{$file->path}' not found.");
        }
        if ($file->isZip()) {
            $this->openZip($maxBytes);
        }
        $this->manifest = $this->decode(PackageLayout::MANIFEST, $this->raw(PackageLayout::MANIFEST));
        $this->assertManifest();
    }

    public function __destruct()
    {
        $this->zip?->close();
    }

    public function manifest(): array
    {
        return $this->manifest;
    }

    public function has(string $name): bool
    {
        return isset($this->manifest['checksums'][$name]);
    }

    /**
     * Listed names under a prefix, sorted.
     *
     * @return string[]
     */
    public function names(string $prefix): array
    {
        $names = array_values(array_filter(array_keys($this->manifest['checksums']), fn (string $name) => str_starts_with($name, $prefix)));
        sort($names);
        return $names;
    }

    /**
     * Check every listed file against its checksum.
     */
    public function verify(): void
    {
        foreach (array_keys($this->manifest['checksums']) as $name) {
            $this->bytes($name);
        }
    }

    public function bytes(string $name): string
    {
        $expected = $this->manifest['checksums'][$name] ?? throw new PagePackageException("'{$name}' is not part of the package.");
        $contents = $this->raw($name);
        if (!hash_equals((string) $expected, hash('sha256', $contents))) {
            throw new PagePackageException("Checksum mismatch for '{$name}'.");
        }
        return $contents;
    }

    public function json(string $name): array
    {
        return $this->decode($name, $this->bytes($name));
    }

    private function raw(string $name): string
    {
        PackageLayout::assertName($name);
        if ($this->zip !== null) {
            $contents = $this->zip->getFromName($name);
        } else {
            $path = "{$this->file->path}/{$name}";
            // No link anywhere on the way may lead out of the package
            $root = realpath($this->file->path);
            $real = realpath($path);
            $inside = $root !== false && $real !== false && str_starts_with($real, $root . DIRECTORY_SEPARATOR);
            $contents = $inside && is_file($real) && !is_link($path) ? file_get_contents($real) : false;
        }
        if ($contents === false) {
            throw new PagePackageException("'{$name}' is missing from the package.");
        }
        return $contents;
    }

    private function decode(string $name, string $json): array
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new PagePackageException("'{$name}' is not valid JSON.");
        }
        if (!is_array($data)) {
            throw new PagePackageException("'{$name}' must hold an object.");
        }
        return $data;
    }

    private function openZip(int $maxBytes): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw new PagePackageException('Zip packages need the PHP zip extension.');
        }
        $zip = new ZipArchive();
        if ($zip->open($this->file->path, ZipArchive::RDONLY) !== true) {
            throw new PagePackageException('The package is not a valid zip file.');
        }
        $this->zip = $zip;

        // Unpacked size, so a small upload cannot expand without bound
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $total += (int) ($zip->statIndex($i)['size'] ?? 0);
        }
        if ($total > $maxBytes) {
            throw new PagePackageException('The unpacked package is larger than ' . intdiv($maxBytes, 1024 * 1024) . ' MB.');
        }
    }

    private function assertManifest(): void
    {
        $manifest = $this->manifest;
        if (!is_int($manifest['format'] ?? null)) {
            throw new PagePackageException('The manifest has no format.');
        }
        if ($manifest['format'] !== PackageLayout::FORMAT) {
            throw new PagePackageException("Package format {$manifest['format']} is not supported; this lpb reads format " . PackageLayout::FORMAT . '.');
        }
        foreach (['page', 'widgets', 'media', 'checksums'] as $key) {
            if (!is_array($manifest[$key] ?? null)) {
                throw new PagePackageException("The manifest has no {$key}.");
            }
        }
        foreach ($manifest['checksums'] as $name => $sha) {
            PackageLayout::assertName((string) $name);
            if (!is_string($sha) || !preg_match('/^[0-9a-f]{64}$/', $sha)) {
                throw new PagePackageException("Invalid checksum for '{$name}'.");
            }
        }
        foreach ([PackageLayout::PAGE, PackageLayout::TREE] as $required) {
            if (!$this->has($required)) {
                throw new PagePackageException("The package has no {$required}.");
            }
        }
        foreach ($manifest['widgets'] as $name => $version) {
            if (!is_string($name) || !is_int($version) || $version < 1) {
                throw new PagePackageException('Invalid widget version in the manifest: ' . json_encode([$name => $version]) . '.');
            }
        }
        foreach ($manifest['media'] as $key => $media) {
            if (!preg_match(PackageLayout::MEDIA_KEY_PATTERN, (string) $key) || !is_array($media)
                || !is_string($media['filename'] ?? null) || !is_string($media['sha256'] ?? null) || !is_array($media['parts'] ?? [])
                || !$this->has(PackageLayout::mediaFile((string) $key)) || $manifest['checksums'][PackageLayout::mediaFile((string) $key)] !== $media['sha256']) {
                throw new PagePackageException("Invalid media entry '{$key}' in the manifest.");
            }
        }
    }
}
