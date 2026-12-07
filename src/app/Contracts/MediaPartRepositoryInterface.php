<?php
namespace Andmarruda\Lpb\Contracts;

/**
 * Named derived files of a media record (ADR 18): the layers of a scene
 * SVG, later image variants. Parts belong to their record: they are
 * replaced and deleted with it. A part is
 * {media_id, name, path, mime_type, size, meta}; contents are kept only for
 * records on the "database" disk.
 */
interface MediaPartRepositoryInterface
{
    /**
     * @return array<int, array> The parts of a record, by name, without contents
     */
    public function all(string|int $mediaId): array;

    /**
     * The part without its contents, or null.
     */
    public function find(string|int $mediaId, string $name): ?array;

    /**
     * Contents of a database-stored part, when $path is its current path.
     */
    public function contents(string|int $mediaId, string $name, string $path): ?string;

    /**
     * Replace every part of a record.
     *
     * @param array<int, array{name: string, path: string, mime_type: string, size: int, meta?: array, contents?: string|null}> $parts
     */
    public function replace(string|int $mediaId, array $parts): void;

    public function delete(string|int $mediaId): void;
}
