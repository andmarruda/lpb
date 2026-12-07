<?php

namespace Andmarruda\Lpb\Tests\Feature\Concerns;

use Andmarruda\Lpb\Events\PageTreeSaved;
use Andmarruda\Lpb\Support\Ulid;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

/**
 * Partial tree edits (ADR 19), shared by every driver. The using class
 * prepares the database and registers the fixture widgets.
 */
trait TreePatchScenario
{
    private function patchEditor(): void
    {
        Gate::define('lpb.edit', fn ($user = null) => $user !== null);
        $this->actingAs(new GenericUser(['id' => 7]));
    }

    /**
     * A page with one block holding a hero; returns [pageId, blockId, heroId].
     */
    private function patchPage(): array
    {
        $page = $this->postJson('/lpb/api/editor/pages', ['title' => 'Home', 'slug' => 'home'])->assertCreated()->json();
        [$block, $hero] = [Ulid::generate(), Ulid::generate()];
        $this->putJson("/lpb/api/editor/pages/{$page['id']}/tree", ['expected_version' => 0, 'tree' => ['blocks' => [[
            'id' => $block, 'type' => 'flex', 'styles' => [], 'children' => [],
            'widgets' => [['id' => $hero, 'widget' => 'hero', 'schema_version' => 1, 'config' => ['title' => 'Hello', 'buttons' => [['label' => 'A', 'url' => '/a']]], 'styles' => []]],
        ]]]])->assertOk();
        return [$page['id'], $block, $hero];
    }

    private function patchOps(string $pageId, array $ops, int $version = 1, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->patchJson("/lpb/api/editor/pages/{$pageId}/tree", ['expected_version' => $version, 'ops' => $ops] + $extra);
    }

    /**
     * Test a patch applies its operations in order and saves them as one save
     */
    public function test_patch_saves_the_tree(): void
    {
        $this->patchEditor();
        [$page, $block, $hero] = $this->patchPage();
        [$section, $text] = [Ulid::generate(), Ulid::generate()];
        Event::fake([PageTreeSaved::class]);

        $response = $this->patchOps($page, [
            ['op' => 'update', 'id' => $hero, 'config' => ['subtitle' => 'Fast help']],
            ['op' => 'set', 'id' => $hero, 'path' => '/buttons/-', 'value' => ['label' => 'B', 'url' => '/b']],
            ['op' => 'insert', 'parent' => null, 'after' => $block, 'node' => [
                'id' => $section, 'type' => 'grid', 'styles' => [], 'children' => [],
                'widgets' => [['id' => $text, 'widget' => 'text', 'schema_version' => 1, 'config' => ['body' => '<p>Services</p>'], 'styles' => []]],
            ]],
            ['op' => 'move', 'id' => $section, 'parent' => null, 'after' => null],
        ])->assertOk()->json();

        $this->assertSame(['tree_version' => 2, 'changed' => [$hero, $section]], $response);
        Event::assertDispatchedTimes(PageTreeSaved::class, 1);

        $tree = $this->getJson("/lpb/api/editor/pages/{$page}")->assertOk()->json('tree');
        $this->assertSame(2, $tree['tree_version']);
        $this->assertSame([$section, $block], array_column($tree['blocks'], 'id'));
        $this->assertSame('<p>Services</p>', $tree['blocks'][0]['widgets'][0]['config']['body']);
        $config = $tree['blocks'][1]['widgets'][0]['config'];
        $this->assertSame(['Hello', 'Fast help'], [$config['title'], $config['subtitle']]);
        $this->assertSame(['A', 'B'], array_column($config['buttons'], 'label'));

        // Removing and unsetting
        $this->patchOps($page, [['op' => 'remove', 'id' => $section], ['op' => 'unset', 'id' => $hero, 'path' => '/buttons/0']], 2)
            ->assertOk()->assertJsonPath('tree_version', 3);
        $tree = $this->getJson("/lpb/api/editor/pages/{$page}")->json('tree');
        $this->assertSame([$block], array_column($tree['blocks'], 'id'));
        $this->assertSame(['B'], array_column($tree['blocks'][0]['widgets'][0]['config']['buttons'], 'label'));
    }

    /**
     * Test a stale version is a conflict, and an operation that cannot apply saves nothing
     */
    public function test_patch_conflicts_and_operation_errors(): void
    {
        $this->patchEditor();
        [$page, $block, $hero] = $this->patchPage();

        $this->patchOps($page, [['op' => 'remove', 'id' => $hero]], 0)->assertStatus(409)->assertJsonPath('current_version', 1);

        $this->patchOps($page, [
            ['op' => 'update', 'id' => $hero, 'config' => ['title' => 'Changed']],
            ['op' => 'remove', 'id' => Ulid::generate()],
        ])->assertUnprocessable()->assertJsonPath('errors.0.path', '/ops/1');
        $this->patchOps($page, [['op' => 'set', 'id' => $hero, 'path' => '/buttons/5/label', 'value' => 'x']])
            ->assertUnprocessable()->assertJsonPath('errors.0.path', '/ops/0');

        $tree = $this->getJson("/lpb/api/editor/pages/{$page}")->json('tree');
        $this->assertSame(1, $tree['tree_version']);
        $this->assertSame('Hello', $tree['blocks'][0]['widgets'][0]['config']['title']);
        $this->patchJson('/lpb/api/editor/pages/' . Ulid::generate() . '/tree', ['expected_version' => 0, 'ops' => [['op' => 'narrate', 'narration' => 'x']]])->assertNotFound();
    }

    /**
     * Test the resulting tree is validated like a full save, errors naming the operation
     */
    public function test_patch_validation_errors_name_the_operation(): void
    {
        $this->patchEditor();
        [$page, $block, $hero] = $this->patchPage();

        $errors = $this->patchOps($page, [
            ['op' => 'narrate', 'narration' => 'Retitling'],
            ['op' => 'set', 'id' => $hero, 'path' => '/title', 'value' => str_repeat('x', 121)],
            ['op' => 'insert', 'parent' => $block, 'after' => $hero, 'node' => ['id' => Ulid::generate(), 'widget' => 'nope', 'config' => []]],
        ])->assertUnprocessable()->json('errors');

        $byPath = array_column($errors, 'op', 'path');
        $this->assertSame(1, $byPath['/blocks/0/widgets/0/config/title']);
        $this->assertSame(2, $errors[1]['op']);
        $this->assertStringStartsWith('/blocks/0/widgets/1', $errors[1]['path']);
        $this->assertSame(1, $this->getJson("/lpb/api/editor/pages/{$page}")->json('tree.tree_version'));
    }

    /**
     * Test the number of operations is limited and the endpoint needs an editor
     */
    public function test_patch_limits_and_access(): void
    {
        $this->patchJson('/lpb/api/editor/pages/x/tree', ['expected_version' => 0, 'ops' => []])->assertUnauthorized();
        $this->patchEditor();
        [$page, , $hero] = $this->patchPage();
        config(['laravel-page-builder.limits.max_patch_ops' => 2]);

        $op = ['op' => 'update', 'id' => $hero, 'config' => ['subtitle' => 'x']];
        $this->patchOps($page, [$op, $op, $op])->assertUnprocessable()->assertJsonValidationErrors('ops');
        $this->patchOps($page, [])->assertUnprocessable()->assertJsonValidationErrors('ops');
        $this->patchOps($page, [$op + ['narration' => str_repeat('x', 281)]])->assertUnprocessable()->assertJsonValidationErrors('ops.0.narration');
        $this->patchOps($page, [$op, $op])->assertOk();
    }

    /**
     * Test live narration goes with the first live operation of each node (ADR 16)
     */
    public function test_patch_narration_per_operation(): void
    {
        $this->patchEditor();
        [$page, $block, $hero] = $this->patchPage();
        $live = $this->postJson("/lpb/api/editor/pages/{$page}/live")->assertCreated()->json();
        $section = Ulid::generate();

        $this->patchOps($page, [
            ['op' => 'narrate', 'narration' => 'Two changes coming'],
            ['op' => 'update', 'id' => $hero, 'config' => ['title' => 'Emergency in minutes'], 'narration' => 'A clearer title'],
            ['op' => 'insert', 'parent' => null, 'after' => $block, 'node' => [
                'id' => $section, 'type' => 'grid', 'styles' => [], 'children' => [],
                'widgets' => [['id' => Ulid::generate(), 'widget' => 'text', 'schema_version' => 1, 'config' => ['body' => '<p>x</p>'], 'styles' => []]],
            ], 'narration' => 'Adding the services section'],
            ['op' => 'narrate', 'narration' => 'Done'],
        ], 1, ['narration' => 'Editing the page'])->assertOk();

        $ops = $this->getJson($live['url'])->assertOk()->json('ops');
        $this->assertSame(['narrate', 'narrate', 'update', 'insert', 'insert', 'narrate'], array_column($ops, 'op'));
        $this->assertSame(['Editing the page', 'Two changes coming', 'A clearer title', 'Adding the services section', null, 'Done'], array_map(fn (array $op) => $op['narration'] ?? null, $ops));
        $this->assertSame([$hero, $section], [$ops[2]['id'], $ops[3]['id']]);

        // Without a session nothing is kept for the next save
        $this->deleteJson("/lpb/api/editor/pages/{$page}/live")->assertNoContent();
        $this->patchOps($page, [['op' => 'update', 'id' => $hero, 'config' => ['subtitle' => 'x'], 'narration' => 'Not recorded']], 2)->assertOk();
        $next = $this->postJson("/lpb/api/editor/pages/{$page}/live")->assertCreated()->json();
        $this->patchOps($page, [['op' => 'update', 'id' => $hero, 'config' => ['subtitle' => 'y']]], 3)->assertOk();
        $this->assertSame([null], array_map(fn (array $op) => $op['narration'] ?? null, $this->getJson($next['url'])->json('ops')));
    }
}
