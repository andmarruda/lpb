<?php

namespace Andmarruda\Lpb\Repositories\Concerns;

/**
 * Media parts on both drivers (ADR 18). The using class provides $model,
 * a lpb_media_parts model. Contents are stored base64-encoded, like
 * lpb_media_files, so every driver stores them as text.
 */
trait ManagesMediaParts
{
    public function all(string|int $mediaId): array
    {
        return array_map(fn ($part) => $this->present($part), $this->model->newQuery()->where('media_id', (string) $mediaId)->orderBy('name')->get()->all());
    }

    public function find(string|int $mediaId, string $name): ?array
    {
        $part = $this->model->newQuery()->where('media_id', (string) $mediaId)->where('name', $name)->first();
        return $part === null ? null : $this->present($part);
    }

    public function contents(string|int $mediaId, string $name, string $path): ?string
    {
        $contents = $this->model->newQuery()->where('media_id', (string) $mediaId)->where('name', $name)->where('path', $path)->value('contents');
        return $contents === null ? null : (base64_decode($contents, true) ?: null);
    }

    public function replace(string|int $mediaId, array $parts): void
    {
        $this->transaction(function () use ($mediaId, $parts) {
            $this->delete($mediaId);
            foreach ($parts as $part) {
                $this->model->newQuery()->create([
                    'media_id' => (string) $mediaId,
                    'name' => $part['name'],
                    'path' => $part['path'],
                    'mime_type' => $part['mime_type'],
                    'size' => (int) $part['size'],
                    'meta' => $part['meta'] ?? [],
                    'contents' => isset($part['contents']) ? base64_encode($part['contents']) : null,
                ]);
            }
        });
    }

    public function delete(string|int $mediaId): void
    {
        $this->model->newQuery()->where('media_id', (string) $mediaId)->delete();
    }

    private function present($part): array
    {
        $data = $part->toArray();
        unset($data['contents'], $data['_id']);
        return ['media_id' => (string) $data['media_id'], 'meta' => (array) ($data['meta'] ?? [])] + $data;
    }
}
