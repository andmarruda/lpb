<?php

namespace Andmarruda\Lpb\Tests\Feature\Concerns;

use Andmarruda\Lpb\Contracts\LiveRepositoryInterface;
use Andmarruda\Lpb\Support\Ulid;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/**
 * Live build sessions (ADR 16), shared by every driver. The using class
 * prepares the database and registers the fixture widgets.
 */
trait LiveScenario
{
    private function liveEditor(): static
    {
        Gate::define('lpb.edit', fn ($user = null) => $user !== null);
        return $this->actingAs(new GenericUser(['id' => 7, 'name' => 'Editor']));
    }

    private function livePage(): array
    {
        return $this->postJson('/lpb/api/editor/pages', ['title' => 'Home', 'slug' => 'home'])->assertCreated()->json();
    }

    private function saveLive(string $pageId, array $blocks, ?string $narration = null): array
    {
        $version = $this->getJson("/lpb/api/editor/pages/{$pageId}")->json('tree_version');
        return $this->putJson("/lpb/api/editor/pages/{$pageId}/tree", array_filter([
            'tree' => ['blocks' => $blocks], 'expected_version' => $version, 'narration' => $narration,
        ], fn ($value) => $value !== null))->assertOk()->json();
    }

    private static function heroBlock(string $blockId, string $widgetId, string $title): array
    {
        return [
            'id' => $blockId, 'type' => 'flex', 'styles' => [], 'children' => [],
            'widgets' => [['id' => $widgetId, 'widget' => 'hero', 'schema_version' => 1, 'config' => ['title' => $title], 'styles' => []]],
        ];
    }

    /**
     * Test a session records each save as operations that viewers read in order
     */
    public function test_live_session_records_saves(): void
    {
        $this->liveEditor();
        $page = $this->livePage();
        [$block, $widget] = [Ulid::generate(), Ulid::generate()];

        $live = $this->postJson("/lpb/api/editor/pages/{$page['id']}/live")->assertCreated()->json();
        $this->assertNotEmpty($live['url']);

        $this->saveLive($page['id'], [self::heroBlock($block, $widget, 'Hello')], 'Adding the hero');
        $this->saveLive($page['id'], [self::heroBlock($block, $widget, 'Hello world')]);
        $this->postJson("/lpb/api/editor/pages/{$page['id']}/live/say", ['text' => 'Done for now'])->assertNoContent();

        $read = $this->getJson($live['url'])->assertOk()->json();
        $this->assertSame([], $read['tree']['blocks']);
        $this->assertSame(['insert', 'insert', 'update', 'narrate'], array_column($read['ops'], 'op'));
        $this->assertSame([1, 2, 3, 4], array_column($read['ops'], 'seq'));
        $this->assertSame('Adding the hero', $read['ops'][0]['narration']);
        $this->assertSame(['parent' => $block, 'after' => null], array_intersect_key($read['ops'][1], ['parent' => 1, 'after' => 1]));
        $this->assertSame('Hello world', $read['ops'][2]['node']['config']['title']);
        $this->assertSame('Done for now', $read['ops'][3]['narration']);
        $this->assertSame(4, $read['next']);
        $this->assertFalse($read['ended']);

        // Polling from a position gives only what follows, without the tree
        $later = $this->getJson($live['url'] . '&after=2')->assertOk()->json();
        $this->assertNull($later['tree']);
        $this->assertSame([3, 4], array_column($later['ops'], 'seq'));

        $this->deleteJson("/lpb/api/editor/pages/{$page['id']}/live")->assertNoContent();
        $this->deleteJson("/lpb/api/editor/pages/{$page['id']}/live")->assertNotFound();
        $this->assertTrue($this->getJson($live['url'])->json('ended'));

        // Saves after the end are not recorded
        $this->saveLive($page['id'], []);
        $this->assertSame(4, $this->getJson($live['url'])->json('next'));
    }

    /**
     * Test the event stream sends the start, the operations with ids, and the end
     */
    public function test_live_event_stream(): void
    {
        config(['laravel-page-builder.live.stream_seconds' => 0]);
        $this->liveEditor();
        $page = $this->livePage();
        $this->saveLive($page['id'], [self::heroBlock(Ulid::generate(), Ulid::generate(), 'Before')]);

        $live = $this->postJson("/lpb/api/editor/pages/{$page['id']}/live")->assertCreated()->json();
        $this->saveLive($page['id'], []);

        $response = $this->get($live['url'], ['Accept' => 'text/event-stream'])->assertOk();
        $this->assertStringStartsWith('text/event-stream', $response->headers->get('Content-Type'));
        $body = $response->streamedContent();
        $this->assertStringStartsWith("retry: 1000\nevent: ping\n", $body);
        $this->assertMatchesRegularExpression('/event: start\ndata: \{.*"title":"Before"/', $body);
        $this->assertStringContainsString("id: 1\nevent: op\ndata: {\"seq\":1,\"op\":\"remove\"", $body);
        $this->assertStringNotContainsString('event: end', $body);

        // Reconnecting with Last-Event-ID skips the start and what was seen
        $this->deleteJson("/lpb/api/editor/pages/{$page['id']}/live")->assertNoContent();
        $body = $this->get($live['url'], ['Accept' => 'text/event-stream', 'Last-Event-ID' => '1'])->streamedContent();
        $this->assertStringNotContainsString('event: start', $body);
        $this->assertStringNotContainsString('event: op', $body);
        $this->assertStringContainsString("event: end\ndata: {\"next\":1}", $body);
    }

    /**
     * Test signed URLs, access to the editor endpoints, idle sessions and pruning
     */
    public function test_live_access_expiry_and_pruning(): void
    {
        $this->postJson('/lpb/api/editor/pages/x/live')->assertUnauthorized();
        $this->liveEditor();
        $this->postJson('/lpb/api/editor/pages/' . Ulid::generate() . '/live')->assertNotFound();

        $page = $this->livePage();
        $first = $this->postJson("/lpb/api/editor/pages/{$page['id']}/live")->assertCreated()->json();
        $this->getJson($first['url'] . 'x')->assertForbidden();
        $this->getJson($first['url'] . '&page=2')->assertForbidden();

        // A new session ends the open one
        $second = $this->postJson("/lpb/api/editor/pages/{$page['id']}/live")->assertCreated()->json();
        $this->assertTrue($this->getJson($first['url'])->json('ended'));
        $this->assertFalse($this->getJson($second['url'])->json('ended'));

        // Idle longer than live.max_minutes: ended, and the next save is not recorded
        Carbon::setTestNow(Carbon::now()->addMinutes(121));
        $this->assertTrue($this->getJson($second['url'])->json('ended'));
        $this->saveLive($page['id'], [self::heroBlock(Ulid::generate(), Ulid::generate(), 'Late')]);
        $this->assertSame([], $this->getJson($second['url'])->json('ops'));

        Carbon::setTestNow(Carbon::now()->addDays(31));
        $this->artisan('lpb:live:prune')->expectsOutput('Deleted 2 live session(s).')->assertSuccessful();
        $this->assertNull(app(LiveRepositoryInterface::class)->find($second['id']));
        $this->getJson($second['url'])->assertForbidden();
        Carbon::setTestNow();
    }
}
