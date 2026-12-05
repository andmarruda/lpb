<?php

namespace Andmarruda\Lpb\Tests\Unit\Live;

use Andmarruda\Lpb\Live\TreeDiff;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the tree operations of the live mode (ADR 16)
 */
class TreeDiffTest extends TestCase
{
    private static function block(string $id, array $widgets = [], array $children = [], array $styles = []): array
    {
        return ['id' => $id, 'type' => 'flex', 'styles' => $styles, 'widgets' => $widgets, 'children' => $children];
    }

    private static function widget(string $id, string $text): array
    {
        return ['id' => $id, 'widget' => 'heading', 'schema_version' => 1, 'config' => ['text' => $text, 'tag' => 'h2'], 'styles' => []];
    }

    /**
     * Applies operations to a tree the way the player does, to check they give the new tree.
     */
    private static function apply(array $blocks, array $ops): array
    {
        // Flat model: id => [kind, parent, node]; order kept in lists
        $nodes = [];
        $lists = [];
        $walk = function (array $blocks, ?string $parent) use (&$walk, &$nodes, &$lists): void {
            foreach ($blocks as $block) {
                $nodes[$block['id']] = ['kind' => 'block', 'parent' => $parent, 'node' => ['type' => $block['type'], 'styles' => $block['styles']]];
                $lists["{$parent}/children"][] = $block['id'];
                foreach ($block['widgets'] as $widget) {
                    $nodes[$widget['id']] = ['kind' => 'widget', 'parent' => $block['id'], 'node' => array_diff_key($widget, ['id' => 1])];
                    $lists["{$block['id']}/widgets"][] = $widget['id'];
                }
                $walk($block['children'], $block['id']);
            }
        };
        $walk($blocks, null);

        $listOf = fn (string $kind, ?string $parent) => $parent . ($kind === 'block' ? '/children' : '/widgets');
        $detach = function (string $id) use (&$nodes, &$lists, $listOf): void {
            $list = $listOf($nodes[$id]['kind'], $nodes[$id]['parent']);
            $lists[$list] = array_values(array_filter($lists[$list], fn ($item) => $item !== $id));
        };
        $place = function (string $id, string $list, ?string $after) use (&$lists): void {
            $items = $lists[$list] ?? [];
            $at = $after === null ? 0 : array_search($after, $items, true) + 1;
            array_splice($items, $at, 0, [$id]);
            $lists[$list] = $items;
        };

        foreach ($ops as $op) {
            switch ($op['op']) {
                case 'insert':
                    $nodes[$op['id']] = ['kind' => $op['kind'], 'parent' => $op['parent'], 'node' => $op['kind'] === 'block' ? ['type' => $op['node']['type'], 'styles' => $op['node']['styles']] : array_diff_key($op['node'], ['id' => 1])];
                    $place($op['id'], $listOf($op['kind'], $op['parent']), $op['after']);
                    break;
                case 'move':
                    $detach($op['id']);
                    $nodes[$op['id']]['parent'] = $op['parent'];
                    $place($op['id'], $listOf($op['kind'], $op['parent']), $op['after']);
                    break;
                case 'update':
                    $nodes[$op['id']]['node'] = $op['node'];
                    break;
                case 'remove':
                    $detach($op['id']);
                    break;
            }
        }

        $build = function (?string $parent) use (&$build, &$nodes, &$lists): array {
            return array_map(fn (string $id) => ['id' => $id] + $nodes[$id]['node'] + [
                'widgets' => array_map(fn (string $w) => ['id' => $w] + $nodes[$w]['node'], $lists["{$id}/widgets"] ?? []),
                'children' => $build($id),
            ], $lists["{$parent}/children"] ?? []);
        };
        return $build(null);
    }

    private function assertReaches(array $before, array $after): array
    {
        $ops = TreeDiff::diff(['blocks' => $before], ['blocks' => $after]);
        $this->assertSame($after, self::apply($before, $ops));
        return $ops;
    }

    /**
     * Test an empty page built up gives inserts in reading order
     */
    public function test_inserts_in_reading_order(): void
    {
        $after = [self::block('B1', [self::widget('W1', 'Hello'), self::widget('W2', 'World')], [self::block('B2', [self::widget('W3', 'Child')])]), self::block('B3')];
        $ops = $this->assertReaches([], $after);

        $this->assertSame(['B1', 'W1', 'W2', 'B2', 'W3', 'B3'], array_column($ops, 'id'));
        $this->assertSame(['op' => 'insert', 'kind' => 'block', 'id' => 'B1', 'parent' => null, 'after' => null, 'node' => ['id' => 'B1', 'type' => 'flex', 'styles' => [], 'widgets' => [], 'children' => []]], $ops[0]);
        $this->assertSame(['parent' => 'B1', 'after' => 'W1'], array_intersect_key($ops[2], ['parent' => 1, 'after' => 1]));
        $this->assertSame(['parent' => null, 'after' => 'B1'], array_intersect_key($ops[5], ['parent' => 1, 'after' => 1]));
    }

    /**
     * Test nothing changed gives no operations, whatever the key order
     */
    public function test_no_changes(): void
    {
        $tree = [self::block('B1', [self::widget('W1', 'Hi')])];
        $reordered = $tree;
        $reordered[0]['widgets'][0]['config'] = ['tag' => 'h2', 'text' => 'Hi'];
        $this->assertSame([], TreeDiff::diff(['blocks' => $tree], ['blocks' => $reordered]));
    }

    /**
     * Test config and style changes are updates with the new content
     */
    public function test_updates(): void
    {
        $before = [self::block('B1', [self::widget('W1', 'Hello')])];
        $after = [self::block('B1', [self::widget('W1', 'Hello there')], styles: [['breakpoint' => null, 'state' => null, 'props' => ['gap' => '8px']]])];
        $ops = $this->assertReaches($before, $after);

        $this->assertSame(['update', 'update'], array_column($ops, 'op'));
        $this->assertSame('Hello there', $ops[1]['node']['config']['text']);
    }

    /**
     * Test only nodes whose order changed are moved, and moves across blocks
     */
    public function test_moves(): void
    {
        $before = [self::block('A'), self::block('B'), self::block('C'), self::block('D')];
        $ops = $this->assertReaches($before, [self::block('D'), self::block('A'), self::block('B'), self::block('C')]);
        $this->assertSame([['op' => 'move', 'kind' => 'block', 'id' => 'D', 'parent' => null, 'after' => null]], $ops);

        $ops = $this->assertReaches(
            [self::block('A', [self::widget('W1', 'One'), self::widget('W2', 'Two')]), self::block('B')],
            [self::block('A', [self::widget('W2', 'Two')]), self::block('B', [self::widget('W1', 'One')])],
        );
        $this->assertSame([['op' => 'move', 'kind' => 'widget', 'id' => 'W1', 'parent' => 'B', 'after' => null]], $ops);

        // A block nested into another
        $this->assertReaches([self::block('A'), self::block('B')], [self::block('A', children: [self::block('B')])]);
    }

    /**
     * Test removals come last and a removed block takes its subtree
     */
    public function test_removals(): void
    {
        $before = [self::block('A', [self::widget('W1', 'One')], [self::block('A1', [self::widget('W2', 'Two')])]), self::block('B')];
        $ops = $this->assertReaches($before, [self::block('B')]);
        $this->assertSame([['op' => 'remove', 'kind' => 'block', 'id' => 'A']], $ops);

        // A widget rescued from a removed block is moved before the block goes
        $ops = $this->assertReaches($before, [self::block('B', [self::widget('W2', 'Two')])]);
        $this->assertSame(['move', 'remove'], array_column($ops, 'op'));
    }

    /**
     * Test a mix of every operation reaches the new tree
     */
    public function test_mixed_changes(): void
    {
        $before = [
            self::block('A', [self::widget('W1', 'One'), self::widget('W2', 'Two'), self::widget('W3', 'Three')]),
            self::block('B', [], [self::block('B1'), self::block('B2')]),
            self::block('C'),
        ];
        $after = [
            self::block('C', [self::widget('W3', 'Three!')]),
            self::block('N', [self::widget('W4', 'New')]),
            self::block('B', [self::widget('W1', 'One')], [self::block('B2'), self::block('B1')]),
        ];
        $this->assertReaches($before, $after);
    }

    /**
     * Test a title change comes first
     */
    public function test_page_title(): void
    {
        $ops = TreeDiff::diff(['page' => ['title' => 'Old'], 'blocks' => []], ['page' => ['title' => 'New'], 'blocks' => [self::block('A')]]);
        $this->assertSame(['op' => 'page', 'title' => 'New'], $ops[0]);
        $this->assertSame('insert', $ops[1]['op']);
    }
}
