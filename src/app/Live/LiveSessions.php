<?php
namespace Andmarruda\Lpb\Live;

use Andmarruda\Lpb\Contracts\LiveRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageTreeRepositoryInterface;
use Andmarruda\Lpb\Delivery\PageDeliveryService;
use Andmarruda\Lpb\Events\PageTreeSaved;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;

/**
 * Live build sessions (ADR 16): while one is open, every save of the page's
 * working tree is recorded as the operations that lead from the previous
 * tree to the new one, for viewers to replay as they arrive or later.
 *
 * Recordings of a session are serialized with a cache lock (when the store
 * supports locks) and always diff the last recorded tree against the current
 * working tree, so concurrent saves and restores keep their order.
 */
class LiveSessions
{
    /** @var array<string, string> Narration of the next save, by page id */
    private array $narration = [];

    /** @var array<string, array> Narration of the next save's nodes (ADR 19), by page id */
    private array $notes = [];

    public function __construct(
        private LiveRepositoryInterface $sessions,
        private PageTreeRepositoryInterface $trees,
        private PageDeliveryService $delivery,
        private Encrypter $encrypter,
    ) {
    }

    /**
     * Start a session on a page, ending any open one.
     *
     * @return array|null The session, or null if the page does not exist
     */
    public function start(string $pageId, ?string $by = null): ?array
    {
        $tree = $this->trees->getWorkingTree($pageId);
        if ($tree === null) {
            return null;
        }
        if ($open = $this->sessions->active($pageId)) {
            $this->sessions->end((string) $open['id']);
        }
        return $this->sessions->create($pageId, $by, self::snapshot($tree));
    }

    /**
     * End the open session of a page.
     *
     * @return bool False if there was none
     */
    public function end(string $pageId): bool
    {
        $session = $this->active($pageId);
        if ($session === null) {
            return false;
        }
        $this->sessions->end((string) $session['id']);
        return true;
    }

    /**
     * The open session of a page; one idle for longer than live.max_minutes is ended.
     */
    public function active(string $pageId): ?array
    {
        $session = $this->sessions->active($pageId);
        if ($session !== null && $this->idle($session)) {
            $this->sessions->end((string) $session['id']);
            return null;
        }
        return $session;
    }

    /**
     * Attach narration to the next save of a page (null clears it).
     */
    public function narrate(string $pageId, ?string $text): void
    {
        if ($text === null || trim($text) === '') {
            unset($this->narration[$pageId]);
        } else {
            $this->narration[$pageId] = trim($text);
        }
    }

    /**
     * Attach narration to the nodes of the next save of a page (a partial
     * edit, ADR 19): each sentence goes with the first operation on its node;
     * one without a node is its own narrate operation, placed before the
     * first operation on the node named by `before` (or last).
     *
     * @param array<int, array{id: string|null, before: string|null, text: string}> $notes Empty clears them
     */
    public function annotate(string $pageId, array $notes): void
    {
        if ($notes === []) {
            unset($this->notes[$pageId]);
        } else {
            $this->notes[$pageId] = $notes;
        }
    }

    /**
     * Record narration on its own, without a save.
     *
     * @return bool False if the page has no open session
     */
    public function say(string $pageId, string $text): bool
    {
        $this->narrate($pageId, $text);
        try {
            return $this->record($pageId);
        } finally {
            $this->narrate($pageId, null);
        }
    }

    /**
     * Listener of PageTreeSaved.
     */
    public function treeSaved(PageTreeSaved $event): void
    {
        $this->record($event->pageId);
    }

    /**
     * A signed URL viewers open, valid for live.ttl seconds.
     *
     * @return array{url: string, expires_at: string}
     */
    public function url(string $sessionId): array
    {
        $expires = Carbon::now()->addSeconds((int) config('laravel-page-builder.live.ttl', 86400));
        $url = URL::temporarySignedRoute('lpb.live', $expires, ['token' => $this->encrypter->encryptString($sessionId)]);
        return ['url' => $url, 'expires_at' => $expires->toIso8601String()];
    }

    /**
     * What a viewer receives: the starting tree when reading from the start,
     * then the operations after a sequence number.
     *
     * @return array{session_id: string, page_id: string, tree: array|null, ops: array, next: int, ended: bool}|null
     */
    public function read(string $sessionId, int $after = 0, int $limit = 200): ?array
    {
        $session = $this->sessions->find($sessionId);
        if ($session === null) {
            return null;
        }

        $rows = $this->sessions->ops($sessionId, $after, $limit);
        $next = $rows === [] ? $after : end($rows)['seq'];
        $ops = array_values(array_filter(array_map(fn (array $row) => $this->present($row['op'], $row['seq']), $rows)));
        $ended = (($session['ended_at'] ?? null) !== null || $this->idle($session)) && $next >= (int) $session['last_seq'];

        return [
            'session_id' => (string) $session['id'],
            'page_id' => (string) $session['page_id'],
            'tree' => $after === 0 ? $this->delivery->draft($session['starting_tree']) : null,
            'ops' => $ops,
            'next' => $next,
            'ended' => $ended,
        ];
    }

    private function record(string $pageId): bool
    {
        $lock = Cache::getStore() instanceof LockProvider ? Cache::lock("lpb:live:{$pageId}", 10) : null;
        $lock?->block(5);
        try {
            $session = $this->active($pageId);
            $tree = $session === null ? null : $this->trees->getWorkingTree($pageId);
            if ($tree === null) {
                return false;
            }

            $tree = self::snapshot($tree);
            $ops = TreeDiff::diff($session['last_tree'], $tree);
            $ops = self::withNotes($ops, $this->notes[$pageId] ?? []);
            unset($this->notes[$pageId]);
            if (isset($this->narration[$pageId])) {
                // The save's narration opens it: on its first operation, or before it when that one has its own
                if ($ops === [] || isset($ops[0]['narration'])) {
                    array_unshift($ops, ['op' => 'narrate']);
                }
                $ops[0]['narration'] = $this->narration[$pageId];
                unset($this->narration[$pageId]);
            }
            $at = Carbon::now()->toIso8601String();
            $this->sessions->append((string) $session['id'], array_map(fn (array $op) => $op + ['at' => $at], $ops), $tree);
            return true;
        } finally {
            $lock?->release();
        }
    }

    /**
     * @param array<int, array> $ops
     * @param array<int, array{id: string|null, before: string|null, text: string}> $notes
     * @return array<int, array>
     */
    private static function withNotes(array $ops, array $notes): array
    {
        $first = function (?string $id) use (&$ops): ?int {
            foreach ($ops as $index => $op) {
                if ($id !== null && ($op['id'] ?? null) === $id) {
                    return $index;
                }
            }
            return null;
        };
        foreach ($notes as $note) {
            $at = $first($note['id']);
            if ($at !== null && !isset($ops[$at]['narration'])) {
                $ops[$at]['narration'] = $note['text'];
                continue;
            }
            // A node narrated already gets a narrate operation before it; one not in the diff, at the end
            $at ??= $first($note['before']);
            array_splice($ops, $at ?? count($ops), 0, [['op' => 'narrate', 'narration' => $note['text']]]);
        }
        return $ops;
    }

    /** Key order of operations as viewers receive them; other keys follow. */
    private const OP_KEYS = ['op', 'kind', 'id', 'parent', 'after', 'title', 'narration', 'node'];

    /**
     * An operation as viewers receive it: widget content as delivered
     * (configs upgraded, references resolved). Widgets no longer registered
     * are left out.
     */
    private function present(array $op, int $seq): ?array
    {
        if (($op['kind'] ?? null) === 'widget' && isset($op['node'])) {
            $block = $this->delivery->draft(['blocks' => [['id' => '', 'widgets' => [$op['node']], 'children' => []]]])['blocks'][0];
            if ($block['widgets'] === []) {
                return null;
            }
            $op['node'] = $block['widgets'][0];
        }
        // JSON columns may store keys in their own order (MySQL sorts them):
        // send every operation in one order, whichever database keeps it
        $ordered = array_intersect_key(array_flip(self::OP_KEYS), $op);
        return ['seq' => $seq] + array_replace($ordered, $op);
    }

    private function idle(array $session): bool
    {
        $minutes = (int) config('laravel-page-builder.live.max_minutes', 120);
        return ($session['ended_at'] ?? null) === null && Carbon::parse($session['updated_at'])->addMinutes($minutes)->isPast();
    }

    /**
     * The part of a working tree a session records.
     */
    private static function snapshot(array $tree): array
    {
        unset($tree['tree_version'], $tree['revision_id'], $tree['design_version']);
        return $tree;
    }
}
