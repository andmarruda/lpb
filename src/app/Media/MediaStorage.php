<?php
namespace Andmarruda\Lpb\Media;

use Andmarruda\Lpb\Contracts\ImageVariantGeneratorInterface;
use Andmarruda\Lpb\Contracts\MediaContentsRepositoryInterface;
use Andmarruda\Lpb\Contracts\MediaPartRepositoryInterface;
use Andmarruda\Lpb\Contracts\MediaRepositoryInterface;
use Andmarruda\Lpb\Events\MediaChanged;
use Andmarruda\Lpb\Exceptions\InvalidValueException;
use Andmarruda\Lpb\Exceptions\RecordNotFoundException;
use Andmarruda\Lpb\Media\Variants\NullVariantGenerator;
use Andmarruda\Lpb\Support\Ulid;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Filesystem\Factory as Filesystems;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * Stores the files of media records (images, videos, audio).
 *
 * A file goes to a filesystem disk of the application (local, public, s3,
 * an S3-compatible bucket such as Cloudflare R2, ...) or, with the special
 * disk name "database", into the database itself (lpb_media_files) and is
 * served by the package's media route.
 *
 * Replacing a file keeps the media id, so pages that reference it show the
 * new file; the stored path changes, so URLs (and caches) change too.
 *
 * A record may have named parts (ADR 18), derived files stored next to it
 * and replaced and deleted with it: the layers of an imported scene SVG,
 * and the smaller copies of an image (ADR 27), listed in meta.variants.
 */
class MediaStorage
{
    public const DATABASE = 'database';

    /** Types that get variants (ADR 27); a GIF may be animated */
    public const VARIANT_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private MediaRepositoryInterface $media,
        private MediaContentsRepositoryInterface $contents,
        private Filesystems $files,
        private UrlGenerator $urls,
        private Dispatcher $events,
        private MediaPartRepositoryInterface $parts,
        private ?ImageVariantGeneratorInterface $variants = null,
    ) {
    }

    /**
     * Store a file and create its media record.
     *
     * @param UploadedFile|File $file
     * @param array $attributes Optional collection and meta (alt, title, ...); variants: false
     *     for an image that is never shown in a page (a share image), so it gets no variants
     * @param string|null $disk A disk of media.disks; defaults to media.disk
     * @return array The media record
     * @throws InvalidValueException On a disallowed disk, type or size
     */
    public function upload(UploadedFile|File $file, array $attributes = [], ?string $disk = null): array
    {
        $disk = $this->disk($disk);
        $mime = $this->assertAcceptable($file);
        $path = $this->newPath($mime, $disk);

        $record = [
            'disk' => $disk,
            'path' => $path,
            'filename' => $this->clientName($file),
            'mime_type' => $mime,
            'size' => (int) $file->getSize(),
            'meta' => array_merge($this->dimensions($file, $mime), array_intersect_key((array) ($attributes['meta'] ?? []), array_flip(['alt', 'title', 'caption', 'focal_point']))),
            'collection' => $attributes['collection'] ?? null,
        ];

        if ($disk === self::DATABASE) {
            $media = $this->media->create($record);
            try {
                $this->contents->put($media['id'], $path, (string) file_get_contents($file->getRealPath()));
            } catch (Throwable $e) {
                $this->media->delete($media['id']);
                throw $e;
            }
            if (($attributes['variants'] ?? true) !== false) {
                $this->queueVariants($media);
            }
            return $media;
        }

        $this->writeToDisk($disk, $path, $file);
        try {
            $media = $this->media->create($record);
        } catch (Throwable $e) {
            $this->files->disk($disk)->delete($path);
            throw $e;
        }
        if (($attributes['variants'] ?? true) !== false) {
            $this->queueVariants($media);
        }
        return $media;
    }

    /**
     * Replace the file of a media record, keeping its id and meta (alt, ...).
     *
     * @param string|int $id
     * @param UploadedFile|File $file
     * @return array The updated media record
     */
    public function replace(string|int $id, UploadedFile|File $file): array
    {
        $media = $this->media->find($id) ?? throw new RecordNotFoundException("Media '{$id}' not found.");
        $mime = $this->assertAcceptable($file);
        $disk = $media['disk'];
        $path = $this->newPath($mime, $disk);

        // The stored contents carry their path: if the record update below
        // fails, the old URL stops matching instead of serving the new bytes
        if ($disk === self::DATABASE) {
            $this->contents->put($media['id'], $path, (string) file_get_contents($file->getRealPath()));
        } else {
            $this->writeToDisk($disk, $path, $file);
        }

        $meta = array_merge(array_diff_key((array) ($media['meta'] ?? []), ['width' => true, 'height' => true, 'variants' => true]), $this->dimensions($file, $mime));
        $updated = $this->media->update($id, [
            'path' => $path,
            'filename' => $this->clientName($file),
            'mime_type' => $mime,
            'size' => (int) $file->getSize(),
            'meta' => $meta,
        ]);

        if ($disk !== self::DATABASE) {
            $this->files->disk($disk)->delete($media['path']);
        }
        // Parts (variants) derive from the old file
        $this->deleteParts($media);
        $this->events->dispatch(new MediaChanged((string) $media['id']));
        $this->queueVariants($updated);
        return $updated;
    }

    /**
     * Import a layered SVG (ADR 18): the sanitized drawing becomes one media
     * record and each layer one of its parts.
     *
     * @param UploadedFile|File $file
     * @param array $attributes Optional collection and meta (alt, title, ...)
     * @param string|null $disk A disk of media.disks; defaults to media.disk
     * @return array{media: array, scene: array} The record and the suggested scene config
     * @throws InvalidValueException When the SVG is too large, unsafe or cannot be split
     */
    public function importSceneSvg(UploadedFile|File $file, array $attributes = [], ?string $disk = null): array
    {
        $disk = $this->disk($disk);
        $import = SceneSvg::import($this->sceneSvgContents($file));
        $media = $this->storeScene($import, $this->clientName($file), $attributes, $disk);

        return ['media' => $media, 'scene' => SceneSvg::scene($import, $media['id'])] + SceneSvg::notes($import);
    }

    /**
     * Store a media record from bytes, e.g. from a page package (ADR 21),
     * with the same checks as an upload. A record with parts must be a
     * scene SVG: it is imported again (sanitized), and must give the same
     * part names.
     *
     * @param string $filename Display name
     * @param string $contents
     * @param array $attributes Optional collection and meta (alt, title, ...)
     * @param string[] $partNames Part names the record had
     * @param string|null $disk A disk of media.disks; defaults to media.disk
     * @return array The media record
     * @throws InvalidValueException On a disallowed disk, type or size, or parts that do not match
     */
    public function storeContents(string $filename, string $contents, array $attributes = [], array $partNames = [], ?string $disk = null): array
    {
        $disk = $this->disk($disk);
        $filename = mb_substr(preg_replace('/[^\pL\pN._ -]+/u', '_', basename($filename)) ?: 'file', 0, 200);
        $filename = trim($filename, '. ') === '' ? 'file' : $filename;

        if ($partNames !== []) {
            $max = (int) config('laravel-page-builder.media.scene_svg.max_bytes', 2 * 1024 * 1024);
            if (strlen($contents) > $max) {
                throw new InvalidValueException("'{$filename}' is larger than " . intdiv($max, 1024) . ' KB.');
            }
            $import = SceneSvg::import($contents);
            $names = array_column($import['parts'], 'name');
            sort($names);
            sort($partNames);
            if ($names !== $partNames) {
                throw new InvalidValueException("The parts of '{$filename}' do not match its drawing.");
            }
            return $this->storeScene($import, $filename, $attributes, $disk);
        }

        $directory = sys_get_temp_dir() . '/lpb-media-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700, true);
        $path = "{$directory}/{$filename}";
        try {
            file_put_contents($path, $contents);
            return $this->upload(new File($path), $attributes, $disk);
        } finally {
            @unlink($path);
            @rmdir($directory);
        }
    }

    /**
     * A record on a disk whose file has this sha256 (and these parts), to
     * reuse instead of storing the same file again.
     *
     * @param string[] $partNames
     * @param callable(array $candidate): bool|null $filter Candidates the caller allows (scope is the host's call); checked before any file is read
     */
    public function findSame(string $sha256, int $size, string $mime, array $partNames = [], ?string $disk = null, ?callable $filter = null): ?array
    {
        $disk = $this->disk($disk);
        sort($partNames);
        foreach ($this->media->getByMimeType($mime) as $candidate) {
            if ($candidate['disk'] !== $disk || (int) $candidate['size'] !== $size || ($filter !== null && !$filter($candidate))) {
                continue;
            }
            $contents = $this->contents($candidate);
            if ($contents === null || !hash_equals($sha256, hash('sha256', $contents))) {
                continue;
            }
            // Only a scene's parts are content; an image's are its variants
            $names = $mime === 'image/svg+xml' ? array_column($this->parts->all($candidate['id']), 'name') : [];
            sort($names);
            if ($names === $partNames) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * The bytes of a record's file, from any disk; null when missing.
     */
    public function contents(array $media): ?string
    {
        if ($media['disk'] === self::DATABASE) {
            return $this->contents->get($media['id'], (string) $media['path']);
        }
        return $this->diskContents($media['disk'], (string) $media['path']);
    }

    /**
     * The bytes of a part's file, from any disk; null when missing.
     */
    public function partContents(array $media, array $part): ?string
    {
        if ($media['disk'] === self::DATABASE) {
            return $this->parts->contents($media['id'], $part['name'], (string) $part['path']);
        }
        return $this->diskContents($media['disk'], (string) $part['path']);
    }

    private function diskContents(string $disk, string $path): ?string
    {
        try {
            return $this->files->disk($disk)->get($path);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Store an imported scene SVG: one record, one part per layer.
     */
    private function storeScene(array $import, string $filename, array $attributes, string $disk): array
    {
        $path = $this->newPath('image/svg+xml', $disk);
        $parts = $this->partRows($import, $path, $disk);

        $record = [
            'disk' => $disk,
            'path' => $path,
            'filename' => $filename,
            'mime_type' => 'image/svg+xml',
            'size' => strlen($import['svg']),
            'meta' => array_merge(self::size($import), array_intersect_key((array) ($attributes['meta'] ?? []), array_flip(['alt', 'title', 'caption']))),
            'collection' => $attributes['collection'] ?? null,
        ];

        if ($disk === self::DATABASE) {
            $media = $this->media->create($record);
            try {
                $this->contents->put($media['id'], $path, $import['svg']);
                $this->parts->replace($media['id'], $parts);
            } catch (Throwable $e) {
                $this->parts->delete($media['id']);
                $this->media->delete($media['id']);
                throw $e;
            }
            return $media;
        }

        $paths = [$path, ...array_column($parts, 'path')];
        try {
            $this->writeSceneFiles($disk, $path, $import['svg'], $parts);
            $media = $this->media->create($record);
            try {
                $this->parts->replace($media['id'], $parts);
            } catch (Throwable $e) {
                $this->media->delete($media['id']);
                throw $e;
            }
        } catch (Throwable $e) {
            $this->files->disk($disk)->delete($paths);
            throw $e;
        }
        return $media;
    }

    /**
     * Re-import the drawing of a scene SVG record, keeping its id and meta.
     * Parts keep their names (the group ids), so layers that use them show
     * the new artwork; their files and URLs change.
     *
     * @return array{media: array, scene: array}
     */
    public function replaceSceneSvg(string|int $id, UploadedFile|File $file): array
    {
        $media = $this->media->find($id) ?? throw new RecordNotFoundException("Media '{$id}' not found.");
        $import = SceneSvg::import($this->sceneSvgContents($file));
        $disk = $media['disk'];
        $path = $this->newPath('image/svg+xml', $disk);
        $parts = $this->partRows($import, $path, $disk);
        $old = $this->parts->all($media['id']);

        if ($disk === self::DATABASE) {
            $this->contents->put($media['id'], $path, $import['svg']);
        } else {
            $this->writeSceneFiles($disk, $path, $import['svg'], $parts);
        }
        $this->parts->replace($media['id'], $parts);

        $updated = $this->media->update($id, [
            'path' => $path,
            'filename' => $this->clientName($file),
            'mime_type' => 'image/svg+xml',
            'size' => strlen($import['svg']),
            'meta' => array_merge(array_diff_key((array) ($media['meta'] ?? []), ['width' => true, 'height' => true]), self::size($import)),
        ]);

        if ($disk !== self::DATABASE) {
            $this->deleteFiles($disk, [$media['path'], ...array_column($old, 'path')]);
        }
        $this->events->dispatch(new MediaChanged((string) $media['id']));
        return ['media' => $updated, 'scene' => SceneSvg::scene($import, $media['id'])] + SceneSvg::notes($import);
    }

    /**
     * A signed, expiring URL of the page that shows an imported scene drawing
     * as a scene (ADR 24). With $outline, each layer is outlined, numbered and
     * named in a legend.
     */
    public function scenePreviewUrl(string|int $id, int $seconds = 600, bool $outline = false): string
    {
        return \Illuminate\Support\Facades\URL::temporarySignedRoute('lpb.media.scene-preview', now()->addSeconds($seconds), ['id' => $id] + ($outline ? ['outline' => 1] : []));
    }

    /**
     * Make the variants of an image again (ADR 27), replacing the ones it
     * has, and fill in a missing width and height. GenerateMediaVariants
     * runs it after an upload; lpb:media:variants for existing media.
     *
     * @param string|null $path Only when the record's file is still this one
     * @return array|null The updated record; null when the record is gone, its file changed, or it is not an image that gets variants
     */
    public function makeVariants(string|int $id, ?string $path = null): ?array
    {
        $media = $this->media->find($id);
        if ($media === null || ($path !== null && (string) $media['path'] !== $path) || !in_array($media['mime_type'] ?? null, self::VARIANT_TYPES, true)) {
            return null;
        }
        $contents = $this->contents($media);
        if ($contents === null) {
            return null;
        }

        $meta = (array) ($media['meta'] ?? []);
        if (!isset($meta['width'], $meta['height']) && ($size = @getimagesizefromstring($contents))) {
            $meta['width'] = $size[0];
            $meta['height'] = $size[1];
        }
        $widths = $this->variantWidths($meta);
        $made = $widths === [] ? [] : $this->variantGenerator()->generate($contents, (string) $media['mime_type'], $widths);

        $disk = $media['disk'];
        $base = preg_replace('/\.[^.\/]+$/', '', (string) $media['path']);
        $rows = [];
        $entries = [];
        $written = [];
        try {
            foreach ($made as $variant) {
                $width = (int) ($variant['width'] ?? 0);
                $type = (string) ($variant['type'] ?? '');
                if ($width < 1 || $type === '' || isset($entries[$width])) {
                    continue;
                }
                $height = (int) ($variant['height'] ?? 0) ?: (isset($meta['width'], $meta['height']) ? max(1, (int) round($meta['height'] * $width / $meta['width'])) : 0);
                if (isset($variant['url'])) {
                    $entries[$width] = ['width' => $width, 'height' => $height, 'type' => $type, 'url' => (string) $variant['url']];
                    continue;
                }
                if (!isset($variant['contents'])) {
                    continue;
                }
                $name = "w{$width}";
                $variantPath = "{$base}-{$name}." . (MediaType::extension($type) ?? MimeTypes::getDefault()->getExtensions($type)[0] ?? 'bin');
                if ($disk !== self::DATABASE) {
                    if (!$this->files->disk($disk)->put($variantPath, $variant['contents'], ['visibility' => 'public'])) {
                        throw new InvalidValueException("The file could not be written to the '{$disk}' disk.");
                    }
                    $written[] = $variantPath;
                }
                $rows[] = [
                    'name' => $name,
                    'path' => $variantPath,
                    'mime_type' => $type,
                    'size' => strlen($variant['contents']),
                    'meta' => ['width' => $width, 'height' => $height],
                    'contents' => $disk === self::DATABASE ? $variant['contents'] : null,
                ];
                $entries[$width] = ['width' => $width, 'height' => $height, 'type' => $type, 'part' => $name, 'path' => $variantPath];
            }

            $old = $this->parts->all($media['id']);
            $this->parts->replace($media['id'], $rows);
        } catch (Throwable $e) {
            if ($written !== []) {
                $this->deleteFiles($disk, $written);
            }
            throw $e;
        }
        if ($disk !== self::DATABASE) {
            $this->deleteFiles($disk, array_values(array_diff(array_column($old, 'path'), $written)));
        }

        ksort($entries);
        $meta['variants'] = array_values($entries);
        if ($meta['variants'] === []) {
            unset($meta['variants']);
        }
        $updated = $this->media->update($media['id'], ['meta' => $meta]);
        $this->events->dispatch(new MediaChanged((string) $media['id']));
        return $updated;
    }

    /**
     * Whether an image gets variants: a JPEG, PNG or WebP that is not a share
     * image, with widths configured below its own and a generator that makes them.
     */
    public function wantsVariants(array $media): bool
    {
        return in_array($media['mime_type'] ?? null, self::VARIANT_TYPES, true)
            && ($media['collection'] ?? null) !== \Andmarruda\Lpb\Discovery\ShareImages::COLLECTION
            && $this->variantWidths((array) ($media['meta'] ?? [])) !== []
            && !$this->variantGenerator() instanceof NullVariantGenerator;
    }

    /**
     * The variants of a record as renderers use them: width, height, type
     * and URL, narrowest first.
     *
     * @return list<array{width: int, height: int, type: string, url: string}>
     */
    public function variantUrls(array $media): array
    {
        $variants = [];
        foreach ((array) ($media['meta']['variants'] ?? []) as $variant) {
            if (!is_array($variant) || !isset($variant['width'], $variant['type'])) {
                continue;
            }
            $url = $variant['url'] ?? (isset($variant['part'], $variant['path']) ? $this->partUrl($media, ['name' => $variant['part'], 'path' => $variant['path']]) : null);
            if (is_string($url) && $url !== '') {
                $variants[] = ['width' => (int) $variant['width'], 'height' => (int) ($variant['height'] ?? 0), 'type' => (string) $variant['type'], 'url' => $url];
            }
        }
        return $variants;
    }

    private function queueVariants(array $media): void
    {
        if ($this->wantsVariants($media)) {
            GenerateMediaVariants::dispatch($media['id'], (string) $media['path']);
        }
    }

    /**
     * Configured widths below the image's own (all of them when unknown).
     *
     * @return int[]
     */
    private function variantWidths(array $meta): array
    {
        $own = (int) ($meta['width'] ?? 0);
        $widths = array_unique(array_filter(array_map('intval', (array) config('laravel-page-builder.media.variant_widths', [])), fn (int $width) => $width > 0 && ($own === 0 || $width < $own)));
        sort($widths);
        return array_values($widths);
    }

    private function variantGenerator(): ImageVariantGeneratorInterface
    {
        return $this->variants ??= app(ImageVariantGeneratorInterface::class);
    }

    /**
     * Whether a record is an imported scene SVG: an SVG with parts.
     */
    public function isSceneSvg(array $media): bool
    {
        return ($media['mime_type'] ?? null) === 'image/svg+xml' && $this->parts->all($media['id']) !== [];
    }

    /**
     * The parts of a record, each with its URL.
     *
     * @return array<int, array>
     */
    public function parts(array $media): array
    {
        return array_map(fn (array $part) => $part + ['url' => $this->partUrl($media, $part)], $this->parts->all($media['id']));
    }

    /**
     * Public URL of a part of a media record.
     */
    public function partUrl(array $media, array $part): ?string
    {
        if (($media['disk'] ?? null) === self::DATABASE) {
            return $this->urls->route('lpb.media.part', ['media' => $media['id'], 'part' => $part['name'], 'file' => basename((string) $part['path'])]);
        }

        try {
            return $this->files->disk($media['disk'])->url($part['path']);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Contents of a database-stored part, when $file is its current name.
     *
     * @return array{contents: string, mime_type: string, filename: string}|null
     */
    public function readPart(string|int $id, string $name, string $file): ?array
    {
        try {
            $media = $this->media->find($id);
            $part = $media && $media['disk'] === self::DATABASE ? $this->parts->find($media['id'], $name) : null;
        } catch (Throwable) {
            return null;
        }
        if ($part === null || basename((string) $part['path']) !== $file) {
            return null;
        }

        $contents = $this->parts->contents($media['id'], $name, (string) $part['path']);
        $extension = pathinfo((string) $part['path'], PATHINFO_EXTENSION);
        return $contents === null ? null : ['contents' => $contents, 'mime_type' => $part['mime_type'], 'filename' => "{$name}.{$extension}"];
    }

    /**
     * Change the details editors may change (meta such as alt, and the
     * collection); delivered payloads pick them up.
     *
     * @param string|int $id
     * @param array $data meta and/or collection; other keys are ignored
     * @return array|null The updated media record, or null if not found
     */
    public function updateDetails(string|int $id, array $data): ?array
    {
        $media = $this->media->find($id);
        if (!$media) {
            return null;
        }

        $changes = [];
        if (array_key_exists('meta', $data)) {
            if (!is_array($data['meta'])) {
                throw new InvalidValueException('Media meta must be an object.');
            }
            // Dimensions describe the stored file and stay as measured
            $changes['meta'] = array_merge((array) ($media['meta'] ?? []), array_diff_key($data['meta'], ['width' => true, 'height' => true, 'variants' => true]));
        }
        if (array_key_exists('collection', $data)) {
            $changes['collection'] = $data['collection'];
        }
        if ($changes === []) {
            return $media;
        }

        $updated = $this->media->update($id, $changes);
        $this->events->dispatch(new MediaChanged((string) $media['id']));
        return $updated;
    }

    /**
     * Whether a disk and path may be recorded for a file that is already
     * stored: an allowed disk and a relative path without traversal.
     */
    public function isRecordablePath(mixed $disk, mixed $path): bool
    {
        return is_string($disk) && $disk !== self::DATABASE && in_array($disk, $this->disks(), true)
            && is_string($path) && $path !== '' && !str_starts_with($path, '/')
            && !preg_match('#(^|[/\\\\])\.\.?([/\\\\]|$)|\\\\|\x00#', $path);
    }

    /**
     * Delete a media record and its file.
     */
    public function delete(string|int $id): bool
    {
        $media = $this->media->find($id);
        if (!$media) {
            return false;
        }

        $this->deleteParts($media);
        if ($media['disk'] === self::DATABASE) {
            $this->contents->delete($media['id']);
        } else {
            $this->deleteFiles($media['disk'], [$media['path']]);
        }

        $deleted = $this->media->delete($id);
        if ($deleted) {
            $this->events->dispatch(new MediaChanged((string) $media['id']));
        }
        return $deleted;
    }

    /**
     * Public URL of a media record's file.
     */
    public function url(array $media): ?string
    {
        if (($media['disk'] ?? null) === self::DATABASE) {
            return $this->urls->route('lpb.media.file', ['media' => $media['id'], 'file' => basename((string) $media['path'])]);
        }

        try {
            return $this->files->disk($media['disk'])->url($media['path']);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Contents of a database-stored file, when $file is its current name.
     *
     * @return array{contents: string, mime_type: string, filename: string}|null
     */
    public function read(string|int $id, string $file): ?array
    {
        try {
            $media = $this->media->find($id);
        } catch (Throwable) {
            // An id the database cannot even compare (e.g. text for a bigint)
            return null;
        }
        if (!$media || $media['disk'] !== self::DATABASE || basename((string) $media['path']) !== $file) {
            return null;
        }

        $contents = $this->contents->get($media['id'], (string) $media['path']);
        return $contents === null ? null : ['contents' => $contents, 'mime_type' => $media['mime_type'], 'filename' => $media['filename']];
    }

    /**
     * The disks editors may upload to.
     *
     * @return string[]
     */
    public function disks(): array
    {
        $default = (string) config('laravel-page-builder.media.disk', 'public');
        return array_values(array_unique([$default, ...(array) config('laravel-page-builder.media.disks', [])]));
    }

    private function disk(?string $disk): string
    {
        $disk ??= (string) config('laravel-page-builder.media.disk', 'public');
        if (!in_array($disk, $this->disks(), true)) {
            throw new InvalidValueException("Media disk '{$disk}' is not allowed; use one of: " . implode(', ', $this->disks()) . '.');
        }
        return $disk;
    }

    /**
     * @return string The detected MIME type
     */
    private function assertAcceptable(UploadedFile|File $file): string
    {
        // Size first: detecting the type may read the whole file (Lottie JSON)
        $max = (int) config('laravel-page-builder.media.max_size', 10240) * 1024;
        if ($file->getSize() > $max) {
            throw new InvalidValueException('The file is larger than ' . intdiv($max, 1024) . ' KB.');
        }

        // Detected from the contents, never from the client's name or type
        $mime = MediaType::detect($file->getRealPath());
        $allowed = array_map('strtolower', (array) config('laravel-page-builder.media.mimes', []));
        if (!in_array($mime, $allowed, true)) {
            throw new InvalidValueException("Files of type '{$mime}' cannot be uploaded.");
        }
        return $mime;
    }

    private function newPath(string $mime, string $disk): string
    {
        $extension = MediaType::extension($mime) ?? MimeTypes::getDefault()->getExtensions($mime)[0] ?? 'bin';
        $directory = trim((string) config('laravel-page-builder.media.directory', 'lpb'), '/');
        $name = strtolower(Ulid::generate()) . ".{$extension}";
        return $disk === self::DATABASE ? $name : ($directory === '' ? '' : "{$directory}/") . date('Y/m') . "/{$name}";
    }

    /**
     * The part rows of an import: files next to the drawing on a disk, or
     * contents for the database (served at media/{media}/{part}/{file}).
     */
    private function partRows(array $import, string $path, string $disk): array
    {
        $base = substr($path, 0, -strlen('.svg'));
        return array_map(fn (array $part) => [
            'name' => $part['name'],
            'path' => $disk === self::DATABASE ? $path : "{$base}/{$part['name']}.svg",
            'mime_type' => 'image/svg+xml',
            'size' => strlen($part['svg']),
            'meta' => self::size($part),
            'contents' => $disk === self::DATABASE ? $part['svg'] : null,
            'svg' => $part['svg'],
        ], $import['parts']);
    }

    private function writeSceneFiles(string $disk, string $path, string $svg, array $parts): void
    {
        foreach ([['path' => $path, 'svg' => $svg], ...$parts] as $file) {
            if (!$this->files->disk($disk)->put($file['path'], $file['svg'], ['visibility' => 'public'])) {
                throw new InvalidValueException("The file could not be written to the '{$disk}' disk.");
            }
        }
    }

    /**
     * Read an uploaded SVG within media.scene_svg.max_bytes.
     */
    private function sceneSvgContents(UploadedFile|File $file): string
    {
        $max = (int) config('laravel-page-builder.media.scene_svg.max_bytes', 2 * 1024 * 1024);
        if ($file->getSize() > $max) {
            throw new InvalidValueException('The SVG is larger than ' . intdiv($max, 1024) . ' KB.');
        }
        return (string) file_get_contents($file->getRealPath());
    }

    private function deleteParts(array $media): void
    {
        if ($media['disk'] !== self::DATABASE) {
            $this->deleteFiles($media['disk'], array_column($this->parts->all($media['id']), 'path'));
        }
        $this->parts->delete($media['id']);
    }

    /**
     * @param string[] $paths
     */
    private function deleteFiles(string $disk, array $paths): void
    {
        if ($paths === []) {
            return;
        }
        try {
            $this->files->disk($disk)->delete($paths);
        } catch (Throwable) {
            // A record of a file on a disk that no longer exists can still be removed
        }
    }

    /**
     * Width and height in whole pixels of a drawing or part.
     */
    private static function size(array $svg): array
    {
        return ['width' => max(1, (int) round($svg['width'])), 'height' => max(1, (int) round($svg['height']))];
    }

    private function writeToDisk(string $disk, string $path, UploadedFile|File $file): void
    {
        $stream = fopen($file->getRealPath(), 'r');
        try {
            if (!$this->files->disk($disk)->put($path, $stream, ['visibility' => 'public'])) {
                throw new InvalidValueException("The file could not be written to the '{$disk}' disk.");
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function dimensions(UploadedFile|File $file, string $mime): array
    {
        if (!str_starts_with($mime, 'image/')) {
            return [];
        }
        $size = @getimagesize($file->getRealPath());
        return $size ? ['width' => $size[0], 'height' => $size[1]] : [];
    }

    private function clientName(UploadedFile|File $file): string
    {
        $name = $file instanceof UploadedFile ? $file->getClientOriginalName() : $file->getFilename();
        // A display name only: never used to build a path
        return mb_substr(preg_replace('/[^\pL\pN._ -]+/u', '_', $name) ?: 'file', 0, 200);
    }
}
