<?php
namespace Andmarruda\Lpb\Live;

/**
 * The operations that turn one page tree into another (ADR 16).
 *
 * Operations come in the order a viewer should see them: the page title,
 * then every new, moved or changed node in reading order (a block before its
 * widgets, its widgets before its child blocks), then removals. A new block
 * is inserted empty and its widgets and children follow as their own
 * inserts.
 *
 * Positions are given as `after`: the id of the node's previous sibling in
 * the new tree (null for the first one). Applying the operations in order,
 * each node placed right after its sibling, gives the new tree. Nodes whose
 * order among their surviving siblings did not change are not moved.
 *
 *     ['op' => 'insert', 'kind' => 'widget', 'id' => …, 'parent' => blockId, 'after' => null, 'node' => [...]]
 *     ['op' => 'update', 'kind' => 'block', 'id' => …, 'node' => ['type' => …, 'styles' => […]]]
 *     ['op' => 'move', 'kind' => 'block', 'id' => …, 'parent' => null, 'after' => …]
 *     ['op' => 'remove', 'kind' => 'widget', 'id' => …]
 *     ['op' => 'page', 'title' => …]
 */
final class TreeDiff
{
    /**
     * @param array $before Tree with 'blocks' and optionally 'page' (title)
     * @param array $after Tree with 'blocks' and optionally 'page' (title)
     * @return array<int, array> Operations, without sequence numbers
     */
    public static function diff(array $before, array $after): array
    {
        $old = self::index($before['blocks'] ?? []);
        $new = self::index($after['blocks'] ?? []);
        $ops = [];

        $title = $after['page']['title'] ?? null;
        if (($before['page']['title'] ?? null) !== $title) {
            $ops[] = ['op' => 'page', 'title' => $title];
        }

        $moved = self::moved($old, $new);
        foreach ($new['nodes'] as $id => $node) {
            $previous = $old['nodes'][$id] ?? null;
            $position = ['parent' => $node['parent'], 'after' => $node['after']];
            if ($previous === null) {
                $ops[] = ['op' => 'insert', 'kind' => $node['kind'], 'id' => $id] + $position + ['node' => $node['node']];
                continue;
            }
            if (isset($moved[$id])) {
                $ops[] = ['op' => 'move', 'kind' => $node['kind'], 'id' => $id] + $position;
            }
            if (!self::same($previous['content'], $node['content'])) {
                $ops[] = ['op' => 'update', 'kind' => $node['kind'], 'id' => $id, 'node' => $node['content']];
            }
        }

        // A removed block takes its subtree; nodes that moved out of it were moved above
        foreach ($old['nodes'] as $id => $node) {
            if (!isset($new['nodes'][$id]) && ($node['parent'] === null || isset($new['nodes'][$node['parent']]))) {
                $ops[] = ['op' => 'remove', 'kind' => $node['kind'], 'id' => $id];
            }
        }

        return $ops;
    }

    /**
     * Every node in reading order, and the sibling lists.
     *
     * @return array{nodes: array<string, array>, lists: array<string, string[]>}
     */
    private static function index(array $blocks): array
    {
        $index = ['nodes' => [], 'lists' => []];
        self::walk($blocks, null, $index);
        return $index;
    }

    private static function walk(array $blocks, ?string $parent, array &$index): void
    {
        $after = null;
        foreach ($blocks as $block) {
            $id = (string) $block['id'];
            $content = ['type' => $block['type'] ?? 'flex', 'styles' => $block['styles'] ?? []];
            $index['nodes'][$id] = [
                'kind' => 'block', 'parent' => $parent, 'after' => $after, 'list' => "{$parent}/children",
                'content' => $content, 'node' => ['id' => $id] + $content + ['widgets' => [], 'children' => []],
            ];
            $index['lists']["{$parent}/children"][] = $id;
            $after = $id;

            $previousWidget = null;
            foreach ($block['widgets'] ?? [] as $widget) {
                $widgetId = (string) $widget['id'];
                $content = [
                    'widget' => $widget['widget'], 'schema_version' => $widget['schema_version'] ?? 1,
                    'config' => $widget['config'] ?? [], 'styles' => $widget['styles'] ?? [],
                ];
                $index['nodes'][$widgetId] = [
                    'kind' => 'widget', 'parent' => $id, 'after' => $previousWidget, 'list' => "{$id}/widgets",
                    'content' => $content, 'node' => ['id' => $widgetId] + $content,
                ];
                $index['lists']["{$id}/widgets"][] = $widgetId;
                $previousWidget = $widgetId;
            }

            self::walk($block['children'] ?? [], $id, $index);
        }
    }

    /**
     * Nodes that moved: to another list, or out of the longest run of
     * survivors whose relative order did not change.
     *
     * @return array<string, true>
     */
    private static function moved(array $old, array $new): array
    {
        $moved = [];
        foreach ($new['lists'] as $list => $ids) {
            $survivors = [];
            foreach ($ids as $id) {
                $previous = $old['nodes'][$id] ?? null;
                if ($previous === null) {
                    continue;
                }
                if ($previous['list'] !== $list) {
                    $moved[$id] = true;
                    continue;
                }
                $survivors[$id] = array_search($id, $old['lists'][$list], true);
            }
            $kept = array_flip(self::longestIncreasing($survivors));
            foreach (array_keys($survivors) as $id) {
                if (!isset($kept[$id])) {
                    $moved[$id] = true;
                }
            }
        }
        return $moved;
    }

    /**
     * Keys of the longest subsequence whose values increase (sibling lists are small).
     *
     * @param array<string, int> $positions
     * @return string[]
     */
    private static function longestIncreasing(array $positions): array
    {
        $keys = array_keys($positions);
        $values = array_values($positions);
        $count = count($values);
        $length = array_fill(0, $count, 1);
        $previous = array_fill(0, $count, -1);
        $best = -1;
        for ($i = 0; $i < $count; $i++) {
            for ($j = 0; $j < $i; $j++) {
                if ($values[$j] < $values[$i] && $length[$j] + 1 > $length[$i]) {
                    $length[$i] = $length[$j] + 1;
                    $previous[$i] = $j;
                }
            }
            if ($best === -1 || $length[$i] > $length[$best]) {
                $best = $i;
            }
        }
        $result = [];
        for ($i = $best; $i !== -1; $i = $previous[$i]) {
            $result[] = $keys[$i];
        }
        return $result;
    }

    /**
     * Equal values; object keys may come back in another order from JSON columns and documents.
     */
    private static function same(mixed $a, mixed $b): bool
    {
        return self::canonical($a) === self::canonical($b);
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $value = array_map(self::canonical(...), $value);
        if (!array_is_list($value)) {
            ksort($value);
        }
        return $value;
    }
}
