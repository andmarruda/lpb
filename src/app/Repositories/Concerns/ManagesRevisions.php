<?php

namespace Andmarruda\Lpb\Repositories\Concerns;

use Andmarruda\Lpb\Exceptions\InvalidRelationException;
use Andmarruda\Lpb\Exceptions\InvalidValueException;
use Andmarruda\Lpb\ValueObjects\PublishState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Revision storage shared by both drivers; expects a $model property.
 *
 * Revision ids are ULIDs on SQL and ObjectId strings on MongoDB.
 */
trait ManagesRevisions
{
    /**
     * Record a published snapshot of an entity.
     *
     * @param string $type Entity type, e.g. page
     * @param string|int $id Entity identifier
     * @param array $payload Full entity state at this moment
     * @param int $treeVersion The entity's tree_version the snapshot was taken at
     * @param string|null $createdBy Opaque user identifier
     * @param string|null $locale Language version the snapshot publishes (ADR 22); null for the entity's own language
     * @return array The recorded revision as array
     */
    public function record(string $type, string|int $id, array $payload, int $treeVersion, ?string $createdBy = null, ?string $locale = null): array
    {
        if (trim($type) === '') {
            throw new InvalidValueException('Revision type must be a non-empty string.');
        }

        return $this->model->create([
            'revisionable_type' => $type,
            'revisionable_id' => (string) $id,
            'locale' => $locale,
            'payload' => $payload,
            'status' => PublishState::Published,
            'tree_version' => $treeVersion,
            'created_by' => $createdBy,
        ])->toArray();
    }

    /**
     * Store a revision brought from elsewhere, e.g. a page package (ADR 21).
     *
     * @param string $type
     * @param string|int $id Entity identifier
     * @param array $revision payload and tree_version; optional id (kept), locale, created_by and created_at
     * @return array The stored revision as array
     */
    public function insert(string $type, string|int $id, array $revision): array
    {
        $revisionId = isset($revision['id']) ? (string) $revision['id'] : null;
        if ($revisionId !== null && $this->model->newQuery()->whereKey($revisionId)->exists()) {
            throw new InvalidValueException("Revision '{$revisionId}' already exists.");
        }

        $model = $this->model->newInstance();
        $model->forceFill(array_filter([
            'id' => $revisionId,
            'created_at' => isset($revision['created_at']) ? Carbon::parse($revision['created_at']) : null,
        ], fn ($value) => $value !== null) + [
            'revisionable_type' => $type,
            'revisionable_id' => (string) $id,
            'locale' => isset($revision['locale']) ? (string) $revision['locale'] : null,
            'payload' => $revision['payload'],
            'status' => PublishState::Published,
            'tree_version' => (int) ($revision['tree_version'] ?? 0),
            'created_by' => $revision['created_by'] ?? null,
        ])->save();

        return $model->toArray();
    }

    /**
     * A revision of an entity.
     *
     * @param string $type
     * @param string|int $id
     * @param string $revisionId
     * @return array|null Null if the revision does not exist or belongs to another entity
     */
    public function findFor(string $type, string|int $id, string $revisionId): ?array
    {
        return $this->revisionsOf($type, $id)->find($revisionId)?->toArray();
    }

    /**
     * Delete the revisions of an entity beyond the newest $keep, never the protected one.
     *
     * Deletes through the query builder: the model refuses deletes, so
     * pruning is the only way revisions are removed.
     *
     * @param string $type
     * @param string|int $id
     * @param int $keep
     * @param string|array|null $protectedId Revision id, or ids, that must be kept
     * @param array|null $locales Count only revisions of these languages (null in the list for the entity's own); null for all
     * @return int Number of revisions deleted
     */
    public function prune(string $type, string|int $id, int $keep, string|array|null $protectedId = null, ?array $locales = null): int
    {
        $query = $this->revisionsOf($type, $id);
        if ($locales !== null) {
            $named = array_values(array_filter($locales, fn ($locale) => $locale !== null));
            if (!in_array(null, $locales, true)) {
                $query->whereIn('locale', $named);
            } else {
                $query->where(fn (Builder $query) => $named === [] ? $query->whereNull('locale') : $query->whereNull('locale')->orWhereIn('locale', $named));
            }
        }
        $ids = $query->pluck($this->model->getKeyName())->map(fn ($key) => (string) $key)->all();
        $protected = array_map('strval', array_filter((array) $protectedId));
        $stale = array_values(array_diff(array_slice($ids, max(0, $keep)), $protected));
        if ($stale === []) {
            return 0;
        }

        $this->model->newQuery()->whereIn($this->model->getKeyName(), $stale)->delete();
        return count($stale);
    }

    /**
     * Retrieve the revisions of an entity, newest first.
     *
     * @param string $type Entity type
     * @param string|int $id Entity identifier
     * @return array Revisions as array
     */
    public function forget(string $type, string|int $id, array $revisionIds): int
    {
        $ids = array_values(array_map('strval', $revisionIds));
        if ($ids === []) {
            return 0;
        }
        return (int) $this->revisionsOf($type, $id)->whereIn($this->model->getKeyName(), $ids)->delete();
    }

    public function getFor(string $type, string|int $id): array
    {
        return $this->revisionsOf($type, $id)->get()->toArray();
    }

    /**
     * Retrieve the newest revision of an entity.
     *
     * @param string $type Entity type
     * @param string|int $id Entity identifier
     * @return array|null The revision as array or null if there is none
     */
    public function getLatestFor(string $type, string|int $id): ?array
    {
        return $this->revisionsOf($type, $id)->first()?->toArray();
    }

    /**
     * Return the payload of a revision without changing anything.
     *
     * @param string $type Entity type
     * @param string|int $id Entity identifier
     * @param string|int $revisionId Revision identifier
     * @return array The revision payload
     */
    public function restore(string $type, string|int $id, string|int $revisionId): array
    {
        $revision = $this->revisionsOf($type, $id)->find($revisionId)
            ?? throw new InvalidRelationException("Revision '{$revisionId}' not found for {$type} '{$id}'.");

        return $revision->payload;
    }

    /**
     * Revisions of an entity, newest first; ties keep insertion order reversed.
     *
     * @param string $type
     * @param string|int $id
     * @return Builder
     */
    protected function revisionsOf(string $type, string|int $id): Builder
    {
        return $this->model->newQuery()
            ->where('revisionable_type', $type)
            ->where('revisionable_id', (string) $id)
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }
}
