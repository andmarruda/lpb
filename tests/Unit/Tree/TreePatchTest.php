<?php

namespace Andmarruda\Lpb\Tests\Unit\Tree;

use Andmarruda\Lpb\Exceptions\TreeValidationException;
use Andmarruda\Lpb\Tree\TreePatch;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for partial tree edits (ADR 19)
 */
class TreePatchTest extends TestCase
{
    private const A = '01JA0000000000000000000000';
    private const B = '01JB0000000000000000000000';
    private const C = '01JC0000000000000000000000';
    private const W1 = '01JD0000000000000000000001';
    private const W2 = '01JD0000000000000000000002';
    private const N = '01JN0000000000000000000000';
    private const NW = '01JN0000000000000000000001';

    private static function widget(string $id, array $config = []): array
    {
        return ['id' => $id, 'widget' => 'hero', 'schema_version' => 1, 'config' => $config, 'styles' => []];
    }

    private static function block(string $id, array $widgets = [], array $children = []): array
    {
        return ['id' => $id, 'type' => 'flex', 'styles' => [], 'widgets' => $widgets, 'children' => $children];
    }

    /**
     * A: widgets W1, W2 and child block C; B after A
     */
    private function tree(): array
    {
        return [
            self::block(self::A, [self::widget(self::W1, ['title' => 'One', 'layers' => [['z' => 1], ['z' => 2]]]), self::widget(self::W2)], [self::block(self::C)]),
            self::block(self::B),
        ];
    }

    private function apply(array $ops): array
    {
        return TreePatch::apply($this->tree(), $ops);
    }

    /**
     * @return array{path: string, message: string}
     */
    private function error(array $ops): array
    {
        try {
            $this->apply($ops);
        } catch (TreeValidationException $e) {
            $this->assertCount(1, $e->errors());
            return $e->errors()[0];
        }
        $this->fail('The patch was applied');
    }

    private static function ids(array $nodes): array
    {
        return array_column($nodes, 'id');
    }

    /**
     * Test no operations give the same tree
     */
    public function test_no_operations(): void
    {
        $result = $this->apply([]);

        $this->assertSame($this->tree(), $result['blocks']);
        $this->assertSame([], $result['changed']);
    }

    /**
     * Test insert places a node after a sibling, first with null, at the root with a null parent
     */
    public function test_insert(): void
    {
        $node = self::block(self::N, [self::widget(self::NW)]);

        $first = $this->apply([['op' => 'insert', 'parent' => null, 'after' => null, 'node' => $node]])['blocks'];
        $this->assertSame([self::N, self::A, self::B], self::ids($first));
        $this->assertSame([self::NW], self::ids($first[0]['widgets']));

        $after = $this->apply([['op' => 'insert', 'parent' => null, 'after' => self::A, 'node' => $node]]);
        $this->assertSame([self::A, self::N, self::B], self::ids($after['blocks']));
        $this->assertSame([self::N], $after['changed']);
        $this->assertEquals([self::N => 0, self::NW => 0], $after['touched']);

        $widget = $this->apply([['op' => 'insert', 'parent' => self::A, 'after' => self::W1, 'node' => self::widget(self::NW)]])['blocks'];
        $this->assertSame([self::W1, self::NW, self::W2], self::ids($widget[0]['widgets']));

        $child = $this->apply([['op' => 'insert', 'parent' => self::A, 'after' => self::C, 'node' => self::block(self::N)]])['blocks'];
        $this->assertSame([self::C, self::N], self::ids($child[0]['children']));

        // Lowercase ids are matched and stored as the validator normalises them
        $lower = $this->apply([['op' => 'insert', 'parent' => strtolower(self::A), 'after' => strtolower(self::W2), 'node' => self::widget(strtolower(self::NW))]])['blocks'];
        $this->assertSame([self::W1, self::W2, self::NW], self::ids($lower[0]['widgets']));
    }

    /**
     * Test insert errors name the operation
     */
    public function test_insert_errors(): void
    {
        $ok = ['op' => 'narrate', 'narration' => 'First'];
        $this->assertSame('/ops/1', $this->error([$ok, ['op' => 'insert', 'parent' => self::W1, 'after' => null, 'node' => self::block(self::N)]])['path']);
        $this->assertStringContainsString('Unknown parent', $this->error([['op' => 'insert', 'parent' => 'nope', 'after' => null, 'node' => self::block(self::N)]])['message']);
        $this->assertStringContainsString('not a child', $this->error([['op' => 'insert', 'parent' => null, 'after' => self::C, 'node' => self::block(self::N)]])['message']);
        $this->assertStringContainsString('parent block', $this->error([['op' => 'insert', 'parent' => null, 'after' => null, 'node' => self::widget(self::NW)]])['message']);
        $this->assertStringContainsString('already in the tree', $this->error([['op' => 'insert', 'parent' => null, 'after' => null, 'node' => self::block(self::B)]])['message']);
        $this->assertStringContainsString('already in the tree', $this->error([['op' => 'insert', 'parent' => null, 'after' => null, 'node' => self::block(self::N, [self::widget(self::W1)])]])['message']);
        $this->assertStringContainsString('needs an id', $this->error([['op' => 'insert', 'parent' => null, 'after' => null, 'node' => ['type' => 'flex']]])['message']);
        $this->assertStringContainsString('needs parent and after', $this->error([['op' => 'insert', 'parent' => null, 'node' => self::block(self::N)]])['message']);
        $this->assertStringContainsString('needs a node', $this->error([['op' => 'insert', 'parent' => null, 'after' => null]])['message']);
        $this->assertStringContainsString('must hold widgets', $this->error([['op' => 'insert', 'parent' => null, 'after' => null, 'node' => self::block(self::N, [self::block(self::C)])]])['message']);
        $this->assertStringContainsString('op must be one of', $this->error([['op' => 'replace']])['message']);
        $this->assertSame('/ops/0', $this->error(['insert'])['path']);
    }

    /**
     * Test update merges config keys, deletes null keys, replaces styles and changes a block's type
     */
    public function test_update(): void
    {
        $styles = ['base' => ['color' => 'red']];
        $blocks = $this->apply([
            ['op' => 'update', 'id' => self::W1, 'config' => ['subtitle' => 'Two', 'title' => null], 'styles' => $styles],
            ['op' => 'update', 'id' => self::C, 'type' => 'grid', 'styles' => $styles],
        ])['blocks'];

        $this->assertSame(['layers' => [['z' => 1], ['z' => 2]], 'subtitle' => 'Two'], $blocks[0]['widgets'][0]['config']);
        $this->assertSame($styles, $blocks[0]['widgets'][0]['styles']);
        $this->assertSame('grid', $blocks[0]['children'][0]['type']);
        $this->assertSame($styles, $blocks[0]['children'][0]['styles']);

        $this->assertStringContainsString('Unknown node id', $this->error([['op' => 'update', 'id' => self::N, 'config' => []]])['message']);
        $this->assertStringContainsString('no config', $this->error([['op' => 'update', 'id' => self::A, 'config' => ['x' => 1]]])['message']);
        $this->assertStringContainsString('Only a block', $this->error([['op' => 'update', 'id' => self::W1, 'type' => 'grid']])['message']);
        $this->assertStringContainsString('config must be an object', $this->error([['op' => 'update', 'id' => self::W1, 'config' => [1, 2]]])['message']);
    }

    /**
     * Test set and unset change one value at a JSON pointer inside a config
     */
    public function test_set_and_unset(): void
    {
        $config = fn (array $ops) => $this->apply($ops)['blocks'][0]['widgets'][0]['config'];

        $this->assertSame([['z' => 1], ['z' => 5]], $config([['op' => 'set', 'id' => self::W1, 'path' => '/layers/1/z', 'value' => 5]])['layers']);
        $this->assertSame([['z' => 1], ['z' => 2], ['z' => 3]], $config([['op' => 'set', 'id' => self::W1, 'path' => '/layers/-', 'value' => ['z' => 3]]])['layers']);
        $this->assertSame([['z' => 1], ['z' => 2], ['z' => 3]], $config([['op' => 'set', 'id' => self::W1, 'path' => '/layers/2', 'value' => ['z' => 3]]])['layers']);
        $this->assertSame([['z' => 9]], $config([['op' => 'set', 'id' => self::W1, 'path' => '/layers', 'value' => [['z' => 9]]]])['layers']);
        $this->assertSame('New', $config([['op' => 'set', 'id' => self::W1, 'path' => '/a~1b', 'value' => 'New']])['a/b']);
        $this->assertSame(['x' => 1], $this->apply([['op' => 'set', 'id' => self::W2, 'path' => '/sub', 'value' => ['x' => 1]]])['blocks'][0]['widgets'][1]['config']['sub']);
        $this->assertSame(['z' => 2, 'name' => 'tree'], $config([['op' => 'set', 'id' => self::W1, 'path' => '/layers/1/name', 'value' => 'tree']])['layers'][1]);

        $this->assertSame([['z' => 2]], $config([['op' => 'unset', 'id' => self::W1, 'path' => '/layers/0']])['layers']);
        $this->assertArrayNotHasKey('title', $config([['op' => 'unset', 'id' => self::W1, 'path' => '/title']]));
        $this->assertSame([['z' => 1], []], $config([['op' => 'unset', 'id' => self::W1, 'path' => '/layers/1/z']])['layers']);

        foreach ([
            ['op' => 'set', 'id' => self::W1, 'path' => '/missing/x', 'value' => 1],
            ['op' => 'set', 'id' => self::W1, 'path' => '/layers/5', 'value' => 1],
            ['op' => 'set', 'id' => self::W1, 'path' => '/layers/x', 'value' => 1],
            ['op' => 'set', 'id' => self::W1, 'path' => '/title/x', 'value' => 1],
            ['op' => 'unset', 'id' => self::W1, 'path' => '/subtitle'],
            ['op' => 'unset', 'id' => self::W1, 'path' => '/layers/2'],
        ] as $op) {
            $this->assertStringContainsString('does not resolve', $this->error([$op])['message'], $op['path']);
        }
        $this->assertStringContainsString('JSON pointer', $this->error([['op' => 'set', 'id' => self::W1, 'path' => 'title', 'value' => 1]])['message']);
        $this->assertStringContainsString('JSON pointer', $this->error([['op' => 'set', 'id' => self::W1, 'path' => '', 'value' => 1]])['message']);
        $this->assertStringContainsString('needs a value', $this->error([['op' => 'set', 'id' => self::W1, 'path' => '/title']])['message']);
        $this->assertStringContainsString('is a block', $this->error([['op' => 'set', 'id' => self::A, 'path' => '/x', 'value' => 1]])['message']);
    }

    /**
     * Test move takes the subtree to another parent and position, never into itself
     */
    public function test_move(): void
    {
        $blocks = $this->apply([['op' => 'move', 'id' => self::A, 'parent' => self::B, 'after' => null]])['blocks'];
        $this->assertSame([self::B], self::ids($blocks));
        $this->assertSame([self::A], self::ids($blocks[0]['children']));
        $this->assertSame([self::C], self::ids($blocks[0]['children'][0]['children']));

        $blocks = $this->apply([['op' => 'move', 'id' => self::A, 'parent' => null, 'after' => self::B]])['blocks'];
        $this->assertSame([self::B, self::A], self::ids($blocks));

        $blocks = $this->apply([['op' => 'move', 'id' => self::W1, 'parent' => self::B, 'after' => null], ['op' => 'move', 'id' => self::W2, 'parent' => self::B, 'after' => self::W1]])['blocks'];
        $this->assertSame([], $blocks[0]['widgets']);
        $this->assertSame([self::W1, self::W2], self::ids($blocks[1]['widgets']));

        $blocks = $this->apply([['op' => 'move', 'id' => self::C, 'parent' => null, 'after' => null]])['blocks'];
        $this->assertSame([self::C, self::A, self::B], self::ids($blocks));

        $this->assertStringContainsString('into itself', $this->error([['op' => 'move', 'id' => self::A, 'parent' => self::C, 'after' => null]])['message']);
        $this->assertStringContainsString('into itself', $this->error([['op' => 'move', 'id' => self::A, 'parent' => self::A, 'after' => null]])['message']);
        $this->assertStringContainsString('not a child', $this->error([['op' => 'move', 'id' => self::A, 'parent' => null, 'after' => self::A]])['message']);
        $this->assertStringContainsString('parent block', $this->error([['op' => 'move', 'id' => self::W1, 'parent' => null, 'after' => null]])['message']);
    }

    /**
     * Test remove takes the subtree, and later operations cannot use it
     */
    public function test_remove(): void
    {
        $result = $this->apply([['op' => 'remove', 'id' => self::W2], ['op' => 'remove', 'id' => self::C]]);
        $this->assertSame([self::W1], self::ids($result['blocks'][0]['widgets']));
        $this->assertSame([], $result['blocks'][0]['children']);
        $this->assertSame([self::W2, self::C], $result['changed']);

        $this->assertSame([self::B], self::ids($this->apply([['op' => 'remove', 'id' => self::A]])['blocks']));
        $this->assertSame('/ops/1', $this->error([['op' => 'remove', 'id' => self::A], ['op' => 'update', 'id' => self::W1, 'config' => ['title' => 'x']]])['path']);
        $this->assertSame('/ops/1', $this->error([['op' => 'remove', 'id' => self::A], ['op' => 'insert', 'parent' => self::C, 'after' => null, 'node' => self::block(self::N)]])['path']);
    }

    /**
     * Test operations apply in order: after names nodes inserted or moved by earlier operations
     */
    public function test_order(): void
    {
        $result = $this->apply([
            ['op' => 'insert', 'parent' => null, 'after' => self::B, 'node' => self::block(self::N)],
            ['op' => 'move', 'id' => self::A, 'parent' => null, 'after' => self::N],
            ['op' => 'insert', 'parent' => self::N, 'after' => null, 'node' => self::widget(self::NW)],
            ['op' => 'set', 'id' => self::NW, 'path' => '/title', 'value' => 'Hi'],
            ['op' => 'update', 'id' => self::W1, 'config' => ['title' => 'Changed']],
        ]);

        $this->assertSame([self::B, self::N, self::A], self::ids($result['blocks']));
        $this->assertSame('Hi', $result['blocks'][1]['widgets'][0]['config']['title']);
        $this->assertSame([self::N, self::A, self::NW, self::W1], $result['changed']);
        $this->assertSame(['title' => 'Hi'], $result['blocks'][1]['widgets'][0]['config']);
        $this->assertSame(3, $result['touched'][self::NW]);
    }

    /**
     * Test narration: per node, and narrate operations placed before the next node
     */
    public function test_notes(): void
    {
        $result = $this->apply([
            ['op' => 'narrate', 'narration' => 'Starting'],
            ['op' => 'update', 'id' => strtolower(self::W1), 'config' => ['title' => 'x'], 'narration' => 'New title'],
            ['op' => 'remove', 'id' => self::B],
            ['op' => 'narrate', 'narration' => 'The end'],
        ]);

        $this->assertSame([
            ['id' => null, 'before' => self::W1, 'text' => 'Starting'],
            ['id' => self::W1, 'before' => null, 'text' => 'New title'],
            ['id' => null, 'before' => null, 'text' => 'The end'],
        ], $result['notes']);

        $this->assertStringContainsString('needs a narration', $this->error([['op' => 'narrate']])['message']);
        $this->assertStringContainsString('narration must be a string', $this->error([['op' => 'remove', 'id' => self::B, 'narration' => ['x']]])['message']);
    }

    /**
     * Test validation errors in the patched tree map to the operation that touched the node
     */
    public function test_op_for_validation_errors(): void
    {
        $result = $this->apply([
            ['op' => 'update', 'id' => self::W2, 'config' => ['title' => 'x']],
            ['op' => 'insert', 'parent' => self::A, 'after' => self::C, 'node' => self::block(self::N, [self::widget(self::NW)])],
        ]);

        $this->assertSame(0, TreePatch::opFor($result['blocks'], '/blocks/0/widgets/1/config/title', $result['touched']));
        $this->assertSame(1, TreePatch::opFor($result['blocks'], '/blocks/0/children/1/widgets/0/config', $result['touched']));
        $this->assertSame(1, TreePatch::opFor($result['blocks'], '/blocks/0/children/1/type', $result['touched']));
        $this->assertNull(TreePatch::opFor($result['blocks'], '/blocks/0/widgets/0/config', $result['touched']));
        $this->assertNull(TreePatch::opFor($result['blocks'], '/blocks', $result['touched']));
        $this->assertNull(TreePatch::opFor($result['blocks'], '/blocks/9/type', $result['touched']));
    }

    /**
     * Test nodes inserted under a parent can be moved, removed and guarded against cycles in the same patch
     */
    public function test_inserted_nodes_know_their_parent(): void
    {
        // A into the block just inserted under it: a cycle, refused instead of dropping both
        $error = $this->error([
            ['op' => 'insert', 'parent' => self::A, 'after' => null, 'node' => self::block(self::N)],
            ['op' => 'move', 'id' => self::A, 'parent' => self::N, 'after' => null],
        ]);
        $this->assertSame('/ops/1', $error['path']);

        // Moved out to the root: in one place only
        $blocks = $this->apply([
            ['op' => 'insert', 'parent' => self::A, 'after' => null, 'node' => self::block(self::N)],
            ['op' => 'move', 'id' => self::N, 'parent' => null, 'after' => self::B],
        ])['blocks'];
        $this->assertSame([self::A, self::B, self::N], self::ids($blocks));
        $this->assertSame([self::C], self::ids($blocks[0]['children']));

        // Inserted and removed again: block and widget
        $blocks = $this->apply([
            ['op' => 'insert', 'parent' => self::A, 'after' => null, 'node' => self::block(self::N)],
            ['op' => 'insert', 'parent' => self::A, 'after' => self::W2, 'node' => self::widget(self::NW)],
            ['op' => 'remove', 'id' => self::N],
            ['op' => 'remove', 'id' => self::NW],
        ])['blocks'];
        $this->assertSame([self::C], self::ids($blocks[0]['children']));
        $this->assertSame([self::W1, self::W2], self::ids($blocks[0]['widgets']));
    }

    /**
     * Test translate operations leave the tree as it is and are returned by index (ADR 22)
     */
    public function test_translate(): void
    {
        $result = TreePatch::apply($this->tree(), [
            ['op' => 'update', 'id' => self::W2, 'config' => ['title' => 'Two']],
            ['op' => 'translate', 'locale' => 'en', 'id' => strtolower(self::W1), 'path' => '/title', 'value' => 'Uno'],
            ['op' => 'translate', 'locale' => 'es', 'id' => self::W2, 'path' => '/title', 'value' => null],
        ]);

        $this->assertSame([self::W2], $result['changed']);
        $this->assertSame('One', $result['blocks'][0]['widgets'][0]['config']['title']);
        $this->assertSame([
            1 => ['locale' => 'en', 'id' => self::W1, 'path' => '/title', 'value' => 'Uno'],
            2 => ['locale' => 'es', 'id' => self::W2, 'path' => '/title', 'value' => null],
        ], $result['translations']);
        $this->assertSame([], TreePatch::apply($this->tree(), [])['translations']);

        $this->assertStringContainsString('is a block', $this->error([['op' => 'translate', 'locale' => 'en', 'id' => self::A, 'path' => '/title', 'value' => 'x']])['message']);
        $this->assertStringContainsString('needs a locale', $this->error([['op' => 'translate', 'id' => self::W1, 'path' => '/title', 'value' => 'x']])['message']);
        $this->assertStringContainsString('JSON pointer', $this->error([['op' => 'translate', 'locale' => 'en', 'id' => self::W1, 'path' => 'title', 'value' => 'x']])['message']);
        $this->assertStringContainsString('needs a value', $this->error([['op' => 'translate', 'locale' => 'en', 'id' => self::W1, 'path' => '/title']])['message']);
    }

    /**
     * Test update sets and removes a block's anchor, and refuses one on a widget (ADR 28)
     */
    public function test_anchor(): void
    {
        $blocks = $this->apply([['op' => 'update', 'id' => self::C, 'anchor' => 'prices']])['blocks'];
        $this->assertSame('prices', $blocks[0]['children'][0]['anchor']);

        $tree = $this->tree();
        $tree[1]['anchor'] = 'old';
        $this->assertArrayNotHasKey('anchor', TreePatch::apply($tree, [['op' => 'update', 'id' => self::B, 'anchor' => null]])['blocks'][1]);
        $this->assertArrayNotHasKey('anchor', TreePatch::apply($tree, [['op' => 'update', 'id' => self::B, 'anchor' => '']])['blocks'][1]);

        $this->assertStringContainsString('Only a block has an anchor', $this->error([['op' => 'update', 'id' => self::W1, 'anchor' => 'x']])['message']);
    }
}
