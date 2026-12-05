<?php
namespace Andmarruda\Lpb\Contracts;

/**
 * Live build sessions and their operations (ADR 16).
 *
 * Session arrays carry id, page_id, started_by, starting_tree, last_tree,
 * last_seq, ended_at, created_at and updated_at. Operation arrays carry seq
 * and op. Appends to one session must be serialized by the caller.
 */
interface LiveRepositoryInterface
{
    /**
     * @param string $pageId
     * @param string|null $startedBy Opaque user identifier
     * @param array $tree The working tree when the session starts
     * @return array The new session
     */
    public function create(string $pageId, ?string $startedBy, array $tree): array;

    public function find(string $id): ?array;

    /**
     * The session of a page that has not ended, if any.
     */
    public function active(string $pageId): ?array;

    /**
     * Append operations after the session's last one and remember the tree they lead to.
     *
     * @param string $id
     * @param array<int, array> $ops
     * @param array $tree
     * @return int The new last sequence number
     */
    public function append(string $id, array $ops, array $tree): int;

    public function end(string $id): void;

    /**
     * Operations after a sequence number, in order.
     *
     * @return array<int, array{seq: int, op: array}>
     */
    public function ops(string $id, int $afterSeq, int $limit): array;

    /**
     * Delete sessions, and their operations, not updated since a moment.
     *
     * @return int Number of sessions deleted
     */
    public function prune(\DateTimeInterface $before): int;
}
