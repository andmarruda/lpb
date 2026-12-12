<?php
namespace Andmarruda\Lpb\Http\Controllers\Editor;

use Andmarruda\Lpb\Contracts\MediaRepositoryInterface;
use Andmarruda\Lpb\Http\Controllers\Controller;
use Andmarruda\Lpb\Media\MediaStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Editor API for media: uploads to the configured storage (a filesystem disk
 * such as local, S3 or R2, or the database), replacing files and records of
 * files stored elsewhere.
 */
class MediaController extends Controller
{
    public function __construct(private MediaRepositoryInterface $media, private MediaStorage $storage)
    {
    }

    /**
     * Upload a file: multipart "file", optional "collection", "alt" and "disk".
     */
    public function upload(Request $request): JsonResponse
    {
        $this->authorizeEdit();
        $data = $request->validate($this->fileRules() + [
            'collection' => ['nullable', 'string', 'max:255'],
            'alt' => ['nullable', 'string', 'max:300'],
            'disk' => ['nullable', 'string', 'in:' . implode(',', $this->storage->disks())],
        ]);

        $media = $this->storage->upload($request->file('file'), ['collection' => $data['collection'] ?? null, 'meta' => array_filter(['alt' => $data['alt'] ?? null])], $data['disk'] ?? null);
        return new JsonResponse($media + ['url' => $this->storage->url($media)], 201);
    }

    /**
     * Import a layered SVG as a scene (ADR 18): multipart "file", optional
     * "alt" and "collection". Responds with the media record and the
     * suggested scene config, one layer per part.
     */
    public function sceneSvg(Request $request): JsonResponse
    {
        $this->authorizeEdit();
        if (!config('laravel-page-builder.media.scene_svg.enabled', true)) {
            return $this->notFound('Scene SVG import is disabled.');
        }
        $data = $request->validate($this->sceneSvgRules() + [
            'collection' => ['nullable', 'string', 'max:255'],
            'alt' => ['nullable', 'string', 'max:300'],
        ]);

        $import = $this->storage->importSceneSvg($request->file('file'), ['collection' => $data['collection'] ?? null, 'meta' => array_filter(['alt' => $data['alt'] ?? null])]);
        return new JsonResponse($this->sceneResponse($import), 201);
    }

    /**
     * Replace the file of a media record; pages that use it show the new file.
     * A scene SVG is imported again and answers like the import.
     */
    public function replace(Request $request, string $media): JsonResponse
    {
        $this->authorizeEdit();
        $found = $this->media->find($media);
        if (!$found) {
            return $this->notFound('Media not found.');
        }
        if (config('laravel-page-builder.media.scene_svg.enabled', true) && $this->storage->isSceneSvg($found)) {
            $request->validate($this->sceneSvgRules());
            return new JsonResponse($this->sceneResponse($this->storage->replaceSceneSvg($media, $request->file('file'))));
        }
        $request->validate($this->fileRules());

        $updated = $this->storage->replace($media, $request->file('file'));
        return new JsonResponse($updated + ['url' => $this->storage->url($updated)]);
    }

    private function sceneSvgRules(): array
    {
        // Any type: the import parses and sanitizes the file itself
        return ['file' => ['required', 'file', 'max:' . max(1, intdiv((int) config('laravel-page-builder.media.scene_svg.max_bytes', 2 * 1024 * 1024), 1024))]];
    }

    /**
     * @param array{media: array, scene: array} $import
     */
    private function sceneResponse(array $import): array
    {
        $media = $import['media'];
        return [
            'media' => $media + ['url' => $this->storage->url($media), 'parts' => $this->storage->parts($media)],
            'scene' => $import['scene'],
            // ADR 24: the drawing shown as a scene, for a person or a headless browser
            'preview_url' => $this->storage->scenePreviewUrl($media['id'], outline: true),
        ] + array_intersect_key($import, ['aspect_note' => true]);
    }

    private function fileRules(): array
    {
        return ['file' => [
            'required', 'file',
            'max:' . (int) config('laravel-page-builder.media.max_size', 10240),
            'mimetypes:' . implode(',', (array) config('laravel-page-builder.media.mimes', [])),
        ]];
    }

    /**
     * All media, or filtered by ?collection=, ?mime_type= (image/png, image/*) or ?search=.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorizeEdit();

        $data = match (true) {
            $request->filled('collection') => $this->media->getByCollection((string) $request->query('collection')),
            $request->filled('mime_type') => $this->media->getByMimeType((string) $request->query('mime_type')),
            $request->filled('search') => $this->media->search((string) $request->query('search')),
            default => $this->media->all(),
        };
        return new JsonResponse(['data' => $data]);
    }

    /**
     * Record a file that is already stored on an allowed disk (no upload).
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorizeEdit();
        $data = $request->only(['disk', 'path', 'filename', 'mime_type', 'size', 'meta', 'collection']);
        if (!$this->storage->isRecordablePath($data['disk'] ?? null, $data['path'] ?? null)) {
            return new JsonResponse(['message' => 'The disk must be one of: ' . implode(', ', array_diff($this->storage->disks(), [MediaStorage::DATABASE])) . '; the path must be relative, without "..".'], 422);
        }
        if (!in_array(strtolower((string) ($data['mime_type'] ?? '')), array_map('strtolower', (array) config('laravel-page-builder.media.mimes', [])), true)) {
            return new JsonResponse(['message' => 'This media type is not allowed.'], 422);
        }

        $media = $this->media->create($data);
        return new JsonResponse($media + ['url' => $this->storage->url($media)], 201);
    }

    public function show(string $media): JsonResponse
    {
        $this->authorizeEdit();
        $found = $this->media->find($media);
        return $found ? new JsonResponse($found + ['url' => $this->storage->url($found)]) : $this->notFound('Media not found.');
    }

    public function update(Request $request, string $media): JsonResponse
    {
        $this->authorizeEdit();
        // Only details: the file itself changes through replace
        $updated = $this->storage->updateDetails($media, $request->only(['meta', 'collection']));
        return $updated ? new JsonResponse($updated + ['url' => $this->storage->url($updated)]) : $this->notFound('Media not found.');
    }

    public function destroy(string $media): JsonResponse
    {
        $this->authorizeEdit();
        return $this->storage->delete($media) ? new JsonResponse(null, 204) : $this->notFound('Media not found.');
    }
}
