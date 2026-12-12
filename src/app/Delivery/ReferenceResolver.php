<?php
namespace Andmarruda\Lpb\Delivery;

use Andmarruda\Lpb\Contracts\MediaPartRepositoryInterface;
use Andmarruda\Lpb\Contracts\MediaRepositoryInterface;
use Andmarruda\Lpb\Media\MediaStorage;
use Throwable;

/**
 * Resolves references in widget configs for delivery payloads (ADR 10).
 *
 * {"$media": id} becomes {id, url, mime_type, meta}, or null when the media
 * record is gone; meta.variants lists an image's smaller copies with their
 * URLs (ADR 27). {"$media": id, "part": name} (ADR 18) becomes the part's
 * URL and type with the record's meta (alt, ...) and the part's width and
 * height, plus "part", or null when either is gone. {"$var": "token"} is
 * left for renderers, which emit var(--lpb-token).
 */
class ReferenceResolver
{
    /** @var array<string, array|null> Records by id */
    private array $records = [];

    /** @var array<string, array|null> Resolved references by id and part */
    private array $media = [];

    /** @var array<string, array<string, array>> Parts of a record by name */
    private array $parts = [];

    public function __construct(private MediaRepositoryInterface $repository, private MediaStorage $storage, private MediaPartRepositoryInterface $partRepository)
    {
    }

    /**
     * @param array $blocks Nested blocks
     * @return array
     */
    public function resolve(array $blocks): array
    {
        return array_map(function (array $block) {
            $block['widgets'] = array_map(function (array $instance) {
                $instance['config'] = $this->value($instance['config'] ?? []);
                return $instance;
            }, $block['widgets'] ?? []);
            $block['children'] = $this->resolve($block['children'] ?? []);
            return $block;
        }, $blocks);
    }

    private function value(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (isset($value['$media']) && (is_int($value['$media']) || is_string($value['$media']))) {
            $keys = array_keys($value);
            sort($keys);
            if ($keys === ['$media']) {
                return $this->media($value['$media']);
            }
            if ($keys === ['$media', 'part'] && is_string($value['part'])) {
                return $this->part($value['$media'], $value['part']);
            }
        }
        return array_map(fn ($item) => $this->value($item), $value);
    }

    private function part(int|string $id, string $name): ?array
    {
        $key = "{$id}#{$name}";
        if (array_key_exists($key, $this->media)) {
            return $this->media[$key];
        }

        $record = $this->record($id);
        if ($record !== null && !isset($this->parts[(string) $id])) {
            // One query for every part of a scene
            $this->parts[(string) $id] = array_column($this->partRepository->all($record['id']), null, 'name');
        }
        $part = $record === null ? null : ($this->parts[(string) $id][$name] ?? null);

        return $this->media[$key] = $part === null ? null : [
            'id' => $record['id'],
            'part' => $name,
            'url' => $this->storage->partUrl($record, $part),
            'mime_type' => $part['mime_type'],
            'meta' => array_merge((array) ($record['meta'] ?? []), (array) ($part['meta'] ?? [])),
        ];
    }

    private function record(int|string $id): ?array
    {
        $key = (string) $id;
        if (!array_key_exists($key, $this->records)) {
            try {
                $this->records[$key] = $this->repository->find($id);
            } catch (Throwable) {
                // e.g. an id that is not valid for the driver
                $this->records[$key] = null;
            }
        }
        return $this->records[$key];
    }

    private function media(int|string $id): ?array
    {
        $key = (string) $id;
        if (array_key_exists($key, $this->media)) {
            return $this->media[$key];
        }

        $record = $this->record($id);

        if ($record === null) {
            return $this->media[$key] = null;
        }
        $meta = (array) ($record['meta'] ?? []);
        // Variants as renderers use them (ADR 27): width, height, type, url
        unset($meta['variants']);
        $variants = $this->storage->variantUrls($record);
        return $this->media[$key] = [
            'id' => $record['id'],
            'url' => $this->storage->url($record),
            'mime_type' => $record['mime_type'],
            'meta' => $variants === [] ? $meta : $meta + ['variants' => $variants],
        ];
    }

}
