<?php
namespace Andmarruda\Lpb\Tree;

use Andmarruda\Lpb\Exceptions\InvalidValueException;
use Andmarruda\Lpb\Exceptions\TreeValidationException;
use Andmarruda\Lpb\Support\Ulid;

/**
 * Applies node operations to a page tree in memory (ADR 19). Pure: the
 * resulting tree is validated and saved by the caller like a full save.
 *
 *     ['op' => 'insert', 'parent' => blockId|null, 'after' => siblingId|null, 'node' => [...]]
 *     ['op' => 'update', 'id' => …, 'config' => [...], 'styles' => [...], 'type' => …, 'anchor' => …]
 *     ['op' => 'set', 'id' => …, 'path' => '/layers/3/keyframes', 'value' => …]
 *     ['op' => 'unset', 'id' => …, 'path' => '/layers/3']
 *     ['op' => 'move', 'id' => …, 'parent' => blockId|null, 'after' => siblingId|null]
 *     ['op' => 'remove', 'id' => …]
 *     ['op' => 'narrate', 'narration' => …]
 *     ['op' => 'translate', 'locale' => 'en', 'id' => …, 'path' => '/title', 'value' => …]
 *
 * Positions name the previous sibling (`after`, null for the first), as live
 * operations do (ADR 16). Any operation may carry `narration`. The first
 * failing operation stops the patch with an error at /ops/N.
 *
 * translate (ADR 22) does not change the tree: it is returned for the
 * caller to check against the patched tree and save in the language
 * version, so one request changes the layout and its translations. A null
 * value removes the translation.
 */
final class TreePatch
{
    public const OPS = ['insert', 'update', 'set', 'unset', 'move', 'remove', 'narrate', 'translate'];

    /** @var array<string, array> Node fields without widgets and children, by id */
    private array $nodes = [];

    /** @var array<string, string> 'block' or 'widget', by id */
    private array $kinds = [];

    /** @var array<string, string|null> Parent block id, by id */
    private array $parents = [];

    /** @var array<string, string[]> Ordered ids: '' for root blocks, "{id}/children", "{id}/widgets" */
    private array $lists = [];

    /** @var array<string, int> Index of the last operation that touched each node */
    private array $touched = [];

    /** @var array<string, true> */
    private array $changed = [];

    /** @var array<int, array{locale: string, id: string, path: string, value: mixed}> Translate operations by index */
    private array $translations = [];

    /**
     * @param array $blocks Nested blocks of the working tree
     * @param array $ops
     * @return array{blocks: array, changed: string[], touched: array<string, int>, notes: array<int, array{id: string|null, before: string|null, text: string}>, translations: array<int, array{locale: string, id: string, path: string, value: mixed}>}
     * @throws TreeValidationException At /ops/N for an operation that cannot be applied
     */
    public static function apply(array $blocks, array $ops): array
    {
        $patch = new self();
        $patch->index($blocks, null);

        foreach (array_values($ops) as $i => $op) {
            try {
                $patch->op($op, $i);
            } catch (InvalidValueException $e) {
                throw new TreeValidationException([['path' => "/ops/{$i}", 'message' => $e->getMessage()]]);
            }
        }

        return [
            'blocks' => $patch->nest(''),
            'changed' => array_keys($patch->changed),
            'touched' => $patch->touched,
            'notes' => self::notes(array_values($ops)),
            'translations' => $patch->translations,
        ];
    }

    /**
     * The index of the operation behind a tree validation error: the last
     * one that touched the deepest node on the error's path, or an ancestor.
     *
     * @param array $blocks The patched blocks that were validated
     * @param string $path A tree pointer such as /blocks/0/widgets/1/config/title
     * @param array<string, int> $touched From apply()
     */
    public static function opFor(array $blocks, string $path, array $touched): ?int
    {
        $segments = explode('/', ltrim($path, '/'));
        if (array_shift($segments) !== 'blocks') {
            return null;
        }

        $ids = [];
        $list = $blocks;
        while ($segments !== [] && ctype_digit($segments[0]) && is_array($list[(int) $segments[0]] ?? null)) {
            $node = $list[(int) array_shift($segments)];
            if (isset($node['id']) && is_string($node['id'])) {
                $ids[] = self::key($node['id']);
            }
            $next = array_shift($segments);
            if (!in_array($next, ['children', 'widgets'], true) || !is_array($node[$next] ?? null)) {
                break;
            }
            $list = $node[$next];
        }

        foreach (array_reverse($ids) as $id) {
            if (isset($touched[$id])) {
                return $touched[$id];
            }
        }
        return null;
    }

    private function op(mixed $op, int $i): void
    {
        if (!is_array($op) || !in_array($op['op'] ?? null, self::OPS, true)) {
            throw new InvalidValueException('op must be one of: ' . implode(', ', self::OPS) . '.');
        }
        if (isset($op['narration']) && !is_string($op['narration'])) {
            throw new InvalidValueException('narration must be a string.');
        }

        switch ($op['op']) {
            case 'insert':
                $node = $op['node'] ?? null;
                if (!self::isObject($node)) {
                    throw new InvalidValueException('insert needs a node (a block or a widget).');
                }
                $kind = array_key_exists('widget', $node) ? 'widget' : 'block';
                $list = $this->targetList($kind, $op);
                // The parent is recorded, so later operations of the same patch can detach or move the node
                $id = $this->add($node, $list === '' ? null : explode('/', $list)[0], $i);
                $this->place($id, $list, $op);
                break;

            case 'update':
                $id = $this->existing($op);
                $this->update($id, $op);
                break;

            case 'set':
            case 'unset':
                $id = $this->existing($op);
                if ($this->kinds[$id] !== 'widget') {
                    throw new InvalidValueException("{$op['op']} changes a widget's config; {$id} is a block.");
                }
                $path = $op['path'] ?? null;
                if (!is_string($path) || $path === '' || $path[0] !== '/') {
                    throw new InvalidValueException('path must be a JSON pointer into the config, such as /title.');
                }
                if ($op['op'] === 'set' && !array_key_exists('value', $op)) {
                    throw new InvalidValueException('set needs a value.');
                }
                $segments = array_map(fn (string $s) => str_replace(['~1', '~0'], ['/', '~'], $s), explode('/', substr($path, 1)));
                $config = $this->nodes[$id]['config'] ?? [];
                $this->nodes[$id]['config'] = self::change(is_array($config) ? $config : [], $segments, $op['value'] ?? null, $op['op'] === 'unset', $path);
                break;

            case 'move':
                $id = $this->existing($op);
                $list = $this->targetList($this->kinds[$id], $op);
                $parent = $list === '' ? null : explode('/', $list)[0];
                for ($at = $parent; $at !== null; $at = $this->parents[$at]) {
                    if ($at === $id) {
                        throw new InvalidValueException('A block cannot move into itself or its own children.');
                    }
                }
                $this->detach($id);
                $this->parents[$id] = $parent;
                $this->place($id, $list, $op);
                break;

            case 'remove':
                $id = $this->existing($op);
                $this->detach($id);
                $this->forget($id);
                break;

            case 'narrate':
                if (!isset($op['narration']) || trim($op['narration']) === '') {
                    throw new InvalidValueException('narrate needs a narration.');
                }
                return;

            case 'translate':
                $id = $this->existing($op);
                if ($this->kinds[$id] !== 'widget') {
                    throw new InvalidValueException("translate changes a widget's text; {$id} is a block.");
                }
                if (!is_string($op['locale'] ?? null) || trim($op['locale']) === '') {
                    throw new InvalidValueException('translate needs a locale, such as en or pt-BR.');
                }
                $path = $op['path'] ?? null;
                if (!is_string($path) || $path === '' || $path[0] !== '/') {
                    throw new InvalidValueException('path must be a JSON pointer into the config, such as /title.');
                }
                if (!array_key_exists('value', $op)) {
                    throw new InvalidValueException('translate needs a value (null removes the translation).');
                }
                $this->translations[$i] = ['locale' => $op['locale'], 'id' => $id, 'path' => $path, 'value' => $op['value']];
                return;
        }

        $this->touched[$id] = $i;
        $this->changed[$id] = true;
    }

    private function update(string $id, array $op): void
    {
        if (array_key_exists('config', $op)) {
            if ($this->kinds[$id] !== 'widget') {
                throw new InvalidValueException('Blocks have no config.');
            }
            if (!self::isObject($op['config'])) {
                throw new InvalidValueException('config must be an object of the keys to change.');
            }
            $config = is_array($this->nodes[$id]['config'] ?? null) ? $this->nodes[$id]['config'] : [];
            foreach ($op['config'] as $key => $value) {
                if ($value === null) {
                    unset($config[$key]);
                } else {
                    $config[$key] = $value;
                }
            }
            $this->nodes[$id]['config'] = $config;
        }
        if (array_key_exists('styles', $op)) {
            $this->nodes[$id]['styles'] = $op['styles'];
        }
        if (array_key_exists('type', $op)) {
            if ($this->kinds[$id] !== 'block') {
                throw new InvalidValueException('Only a block may change its type.');
            }
            $this->nodes[$id]['type'] = $op['type'];
        }
        // A block's anchor (ADR 28); null removes it
        if (array_key_exists('anchor', $op)) {
            if ($this->kinds[$id] !== 'block') {
                throw new InvalidValueException('Only a block has an anchor; use an anchor widget inside a block.');
            }
            if ($op['anchor'] === null || $op['anchor'] === '') {
                unset($this->nodes[$id]['anchor']);
            } else {
                $this->nodes[$id]['anchor'] = $op['anchor'];
            }
        }
    }

    /**
     * The sibling list an insert or move goes to.
     */
    private function targetList(string $kind, array $op): string
    {
        if (!array_key_exists('parent', $op) || !array_key_exists('after', $op)) {
            throw new InvalidValueException("{$op['op']} needs parent and after (null for the root and for the first place).");
        }
        $parent = $op['parent'];
        if ($parent === null) {
            if ($kind === 'widget') {
                throw new InvalidValueException('A widget needs a parent block.');
            }
            return '';
        }
        $parent = is_string($parent) ? self::key($parent) : null;
        if ($parent === null || ($this->kinds[$parent] ?? null) !== 'block') {
            throw new InvalidValueException('Unknown parent block ' . json_encode($op['parent']) . '.');
        }
        return $kind === 'widget' ? "{$parent}/widgets" : "{$parent}/children";
    }

    private function place(string $id, string $list, array $op): void
    {
        $position = 0;
        if ($op['after'] !== null) {
            $after = is_string($op['after']) ? array_search(self::key($op['after']), $this->lists[$list] ?? [], true) : false;
            if ($after === false) {
                throw new InvalidValueException('after ' . json_encode($op['after']) . ' is not a child of that parent.');
            }
            $position = $after + 1;
        }
        $this->lists[$list] ??= [];
        array_splice($this->lists[$list], $position, 0, [$id]);
    }

    private function existing(array $op): string
    {
        $id = is_string($op['id'] ?? null) ? self::key($op['id']) : null;
        if ($id === null || !isset($this->nodes[$id])) {
            throw new InvalidValueException('Unknown node id ' . json_encode($op['id'] ?? null) . '.');
        }
        return $id;
    }

    /**
     * Index an inserted node and its subtree; the caller places it.
     */
    private function add(array $node, ?string $parent, int $i): string
    {
        if (!is_string($node['id'] ?? null) || $node['id'] === '') {
            throw new InvalidValueException('Every inserted node needs an id (a ULID generated by the client).');
        }
        $id = self::key($node['id']);
        if (isset($this->nodes[$id])) {
            throw new InvalidValueException("Node id {$id} is already in the tree.");
        }
        $kind = array_key_exists('widget', $node) ? 'widget' : 'block';
        if ($kind === 'widget') {
            $this->nodes[$id] = ['id' => $id] + $node;
        } else {
            $this->nodes[$id] = ['id' => $id] + array_diff_key($node, ['widgets' => true, 'children' => true]);
            foreach (['widgets', 'children'] as $key) {
                $items = $node[$key] ?? [];
                if (!is_array($items) || !array_is_list($items)) {
                    throw new InvalidValueException("{$key} of an inserted block must be a list.");
                }
                $this->lists["{$id}/{$key}"] = [];
                foreach ($items as $item) {
                    if (!self::isObject($item) || ($key === 'widgets') !== array_key_exists('widget', $item)) {
                        throw new InvalidValueException("{$key} of an inserted block must hold " . ($key === 'widgets' ? 'widgets.' : 'blocks.'));
                    }
                    $this->lists["{$id}/{$key}"][] = $this->add($item, $id, $i);
                }
            }
        }
        $this->kinds[$id] = $kind;
        $this->parents[$id] = $parent;
        $this->touched[$id] = $i;
        return $id;
    }

    private function detach(string $id): void
    {
        $parent = $this->parents[$id];
        $list = $parent === null ? '' : ($this->kinds[$id] === 'widget' ? "{$parent}/widgets" : "{$parent}/children");
        $this->lists[$list] = array_values(array_diff($this->lists[$list], [$id]));
    }

    private function forget(string $id): void
    {
        foreach (["{$id}/widgets", "{$id}/children"] as $list) {
            foreach ($this->lists[$list] ?? [] as $child) {
                $this->forget($child);
            }
            unset($this->lists[$list]);
        }
        unset($this->nodes[$id], $this->kinds[$id], $this->parents[$id], $this->touched[$id]);
    }

    private function index(array $blocks, ?string $parent): void
    {
        $list = $parent === null ? '' : "{$parent}/children";
        $this->lists[$list] = [];
        foreach ($blocks as $block) {
            $id = self::key((string) $block['id']);
            $this->nodes[$id] = array_diff_key($block, ['widgets' => true, 'children' => true]);
            $this->kinds[$id] = 'block';
            $this->parents[$id] = $parent;
            $this->lists[$list][] = $id;
            $this->lists["{$id}/widgets"] = [];
            foreach ($block['widgets'] ?? [] as $widget) {
                $widgetId = self::key((string) $widget['id']);
                $this->nodes[$widgetId] = $widget;
                $this->kinds[$widgetId] = 'widget';
                $this->parents[$widgetId] = $id;
                $this->lists["{$id}/widgets"][] = $widgetId;
            }
            $this->index($block['children'] ?? [], $id);
        }
    }

    private function nest(string $list): array
    {
        return array_map(fn (string $id) => $this->nodes[$id] + [
            'widgets' => array_map(fn (string $widget) => $this->nodes[$widget], $this->lists["{$id}/widgets"] ?? []),
            'children' => $this->nest("{$id}/children"),
        ], $this->lists[$list] ?? []);
    }

    /**
     * Set or remove the value at a JSON pointer: the parent must exist, an
     * array index may be the length or "-" to append.
     */
    private static function change(mixed $container, array $segments, mixed $value, bool $remove, string $path): array
    {
        if (!is_array($container)) {
            throw new InvalidValueException("The path {$path} does not resolve: a parent is not an object or a list.");
        }
        $segment = array_shift($segments);
        $isList = array_is_list($container);

        if ($segments !== [] || $remove) {
            $key = $isList
                ? (ctype_digit($segment) && (int) $segment < count($container) ? (int) $segment : null)
                : (array_key_exists($segment, $container) ? $segment : null);
            if ($key === null) {
                throw new InvalidValueException("The path {$path} does not resolve.");
            }
            if ($segments === []) {
                unset($container[$key]);
                return $isList ? array_values($container) : $container;
            }
            $container[$key] = self::change($container[$key], $segments, $value, $remove, $path);
            return $container;
        }

        if ($isList && ($segment === '-' || ctype_digit($segment))) {
            $index = $segment === '-' ? count($container) : (int) $segment;
            if ($index > count($container)) {
                throw new InvalidValueException("The path {$path} does not resolve: index {$index} is past the end of the list.");
            }
            $container[$index] = $value;
            return $container;
        }
        if ($isList && $container !== []) {
            throw new InvalidValueException("The path {$path} does not resolve: use an index or - in a list.");
        }
        $container[$segment] = $value;
        return $container;
    }

    /**
     * Narration of the operations: a node's own sentence, or a narrate
     * operation placed before the next operation's node.
     *
     * @return array<int, array{id: string|null, before: string|null, text: string}>
     */
    private static function notes(array $ops): array
    {
        $notes = [];
        foreach ($ops as $i => $op) {
            $text = trim((string) ($op['narration'] ?? ''));
            if ($text === '') {
                continue;
            }
            if ($op['op'] !== 'narrate') {
                $notes[] = ['id' => self::target($op), 'before' => null, 'text' => $text];
                continue;
            }
            $before = null;
            foreach (array_slice($ops, $i + 1) as $next) {
                if (($before = self::target($next)) !== null) {
                    break;
                }
            }
            $notes[] = ['id' => null, 'before' => $before, 'text' => $text];
        }
        return $notes;
    }

    private static function target(array $op): ?string
    {
        $id = $op['op'] === 'insert' ? ($op['node']['id'] ?? null) : ($op['id'] ?? null);
        return is_string($id) ? self::key($id) : null;
    }

    private static function key(string $id): string
    {
        return Ulid::isValid($id) ? Ulid::normalize($id) : $id;
    }

    private static function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }
}
