<?php

namespace Andmarruda\Lpb\Repositories\Concerns;

use Illuminate\Support\Carbon;

/**
 * Live session storage shared by both drivers; expects $sessions and $ops
 * model properties.
 */
trait ManagesLiveSessions
{
    public function create(string $pageId, ?string $startedBy, array $tree): array
    {
        return $this->sessions->create([
            'page_id' => $pageId,
            'started_by' => $startedBy,
            'starting_tree' => $tree,
            'last_tree' => $tree,
            'last_seq' => 0,
            'ended_at' => null,
        ])->toArray();
    }

    public function find(string $id): ?array
    {
        return $this->sessions->newQuery()->find($id)?->toArray();
    }

    public function active(string $pageId): ?array
    {
        return $this->sessions->newQuery()
            ->where('page_id', $pageId)
            ->whereNull('ended_at')
            ->orderByDesc('created_at')
            ->first()?->toArray();
    }

    public function append(string $id, array $ops, array $tree): int
    {
        $session = $this->sessions->newQuery()->findOrFail($id);
        $seq = (int) $session->last_seq;
        foreach ($ops as $op) {
            $this->ops->newQuery()->create(['session_id' => $id, 'seq' => ++$seq, 'op' => $op]);
        }
        // Touches updated_at even without operations: the session is still in use
        $session->forceFill(['last_seq' => $seq, 'last_tree' => $tree, 'updated_at' => Carbon::now()])->save();
        return $seq;
    }

    public function end(string $id): void
    {
        $this->sessions->newQuery()->whereKey($id)->whereNull('ended_at')->update(['ended_at' => Carbon::now()]);
    }

    public function ops(string $id, int $afterSeq, int $limit): array
    {
        return $this->ops->newQuery()
            ->where('session_id', $id)
            ->where('seq', '>', $afterSeq)
            ->orderBy('seq')
            ->limit($limit)
            ->get()
            ->map(fn ($row) => ['seq' => (int) $row->seq, 'op' => (array) $row->op])
            ->all();
    }

    public function prune(\DateTimeInterface $before): int
    {
        $ids = $this->sessions->newQuery()->where('updated_at', '<', $before)->pluck($this->sessions->getKeyName())->map(fn ($key) => (string) $key)->all();
        if ($ids === []) {
            return 0;
        }
        $this->ops->newQuery()->whereIn('session_id', $ids)->delete();
        $this->sessions->newQuery()->whereIn($this->sessions->getKeyName(), $ids)->delete();
        return count($ids);
    }
}
