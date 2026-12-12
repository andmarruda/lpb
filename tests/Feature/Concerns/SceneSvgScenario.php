<?php

namespace Andmarruda\Lpb\Tests\Feature\Concerns;

use Andmarruda\Lpb\Contracts\MediaPartRepositoryInterface;
use Andmarruda\Lpb\Contracts\MediaRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageTreeRepositoryInterface;
use Andmarruda\Lpb\Contracts\PublishingServiceInterface;
use Andmarruda\Lpb\Delivery\PageDeliveryService;
use Andmarruda\Lpb\Exceptions\TreeValidationException;
use Andmarruda\Lpb\Support\Ulid;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/**
 * Scene import from a layered SVG (ADR 18) and media parts, shared by every
 * driver. The using class prepares the database and registers the fixture
 * widgets.
 */
trait SceneSvgScenario
{
    private function drawing(string $tree = '<rect x="400" y="100" width="200" height="400" fill="url(#bark)"/>', string $extra = ''): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('story.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1600 900">'
            . '<defs><linearGradient id="bark"><stop offset="0" stop-color="#7c2d12"/></linearGradient></defs>'
            . '<rect width="1600" height="900" fill="#e0f2fe"/>'
            . '<g id="tree" data-lpb-box="400 100 200 400"><title>A tree</title>' . $tree . '</g>'
            . '<g id="sun"><circle cx="1400" cy="120" r="60" onclick="alert(1)"/></g>' . $extra . '</svg>');
    }

    private function sceneEditor(): void
    {
        Gate::define('lpb.edit', fn ($user = null) => $user !== null);
        $this->actingAs(new GenericUser(['id' => 1]));
    }

    private function importScene(array $data = []): array
    {
        return $this->post('/lpb/api/editor/media/scene-svg', ['file' => $this->drawing()] + $data, ['Accept' => 'application/json'])->assertCreated()->json();
    }

    private function publishScene(string|int $mediaId, string $part, string $slug = 'story'): string
    {
        $page = app(PageRepositoryInterface::class)->create(['title' => 'Story', 'slug' => $slug]);
        app(PageTreeRepositoryInterface::class)->saveTree($page['id'], ['blocks' => [[
            'id' => Ulid::generate(), 'type' => 'flex', 'styles' => [], 'children' => [],
            'widgets' => [['id' => Ulid::generate(), 'widget' => 'hero', 'schema_version' => 1, 'config' => ['image' => ['$media' => $mediaId, 'part' => $part]], 'styles' => []]],
        ]]], 0);
        app(PublishingServiceInterface::class)->publish($page['id']);
        return $slug;
    }

    /**
     * Test an import stores the sanitized drawing as one record with a part per layer, on the database disk
     */
    public function test_scene_svg_import_on_the_database_disk(): void
    {
        config(['laravel-page-builder.media.disk' => 'database']);
        $this->sceneEditor();

        $response = $this->importScene(['alt' => 'The street', 'collection' => 'story']);
        $media = $response['media'];

        $this->assertSame(['database', 'image/svg+xml', 'story'], [$media['disk'], $media['mime_type'], $media['collection']]);
        $this->assertSame(['width' => 1600, 'height' => 900, 'alt' => 'The street'], $media['meta']);
        $this->assertSame(['base', 'sun', 'tree'], array_column($media['parts'], 'name'));
        $this->assertSame('16:9', $response['scene']['aspect']);
        $this->assertSame(['base', 'tree', 'sun'], array_map(fn (array $layer) => $layer['media']['part'], $response['scene']['layers']));
        $this->assertSame(['$media' => $media['id'], 'part' => 'tree'], $response['scene']['layers'][1]['media']);
        $this->assertSame('A tree', $response['scene']['layers'][1]['alt']);
        $this->assertSame(['anchor' => 'top-left', 'offset_x' => '25%', 'offset_y' => '11.11%', 'width' => '12.5%', 'fit' => 'contain'], $response['scene']['layers'][1]['placements'][0]);

        $original = $this->get($media['url'])->assertOk()->assertHeader('Content-Type', 'image/svg+xml')->getContent();
        $this->assertStringNotContainsString('onclick', $original);

        $tree = collect($media['parts'])->firstWhere('name', 'tree');
        $this->assertSame(['width' => 200, 'height' => 400], $tree['meta']);
        $this->assertMatchesRegularExpression('#/lpb/api/media/' . $media['id'] . '/tree/[0-9a-z]{26}\.svg$#', $tree['url']);
        $part = $this->get($tree['url'])->assertOk()
            ->assertHeader('Content-Type', 'image/svg+xml')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
        $this->assertStringContainsString('sandbox', $part->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('viewBox="400 100 200 400"', $part->getContent());
        $this->assertStringContainsString('id="bark"', $part->getContent());

        $this->get(str_replace('/tree/', '/sun/', $tree['url']))->assertOk();
        $this->get(str_replace('/tree/', '/moon/', $tree['url']))->assertNotFound();
        $this->get(preg_replace('#/[0-9a-z]{26}\.svg$#', '/' . strtolower(Ulid::generate()) . '.svg', $tree['url']))->assertNotFound();
        $this->get('/lpb/api/media/not-an-id/tree/x.svg')->assertNotFound();
    }

    /**
     * Test parts on a filesystem disk sit next to the drawing and resolve in delivered payloads
     */
    public function test_scene_svg_parts_on_a_disk_resolve_in_delivery(): void
    {
        Storage::fake('public');
        $this->sceneEditor();

        $media = $this->importScene(['alt' => 'The street'])['media'];
        Storage::disk('public')->assertExists($media['path']);
        foreach ($media['parts'] as $part) {
            Storage::disk('public')->assertExists($part['path']);
            $this->assertSame(Storage::disk('public')->url($part['path']), $part['url']);
            $this->assertStringStartsWith(substr($media['path'], 0, -4) . '/', $part['path']);
        }

        $slug = $this->publishScene($media['id'], 'tree');
        $image = app(PageDeliveryService::class)->published($slug)['blocks'][0]['widgets'][0]['config']['image'];
        $this->assertEquals($media['id'], $image['id']);
        $this->assertSame('tree', $image['part']);
        $this->assertSame(collect($media['parts'])->firstWhere('name', 'tree')['url'], $image['url']);
        $this->assertSame('image/svg+xml', $image['mime_type']);
        // The part's own size with the record's details
        $this->assertEquals(['width' => 200, 'height' => 400, 'alt' => 'The street'], $image['meta']);
    }

    /**
     * Test a reference to a missing part resolves to null and a malformed one is refused
     */
    public function test_part_references(): void
    {
        Storage::fake('public');
        $this->sceneEditor();
        $media = $this->importScene()['media'];

        $slug = $this->publishScene($media['id'], 'moon');
        $this->assertNull(app(PageDeliveryService::class)->published($slug)['blocks'][0]['widgets'][0]['config']['image']);

        $page = app(PageRepositoryInterface::class)->create(['title' => 'Bad', 'slug' => 'bad']);
        foreach ([['$media' => 1, 'part' => 'Bad Name'], ['$media' => 1, 'part' => 3], ['$media' => 1, 'layer' => 'tree']] as $reference) {
            try {
                app(PageTreeRepositoryInterface::class)->saveTree($page['id'], ['blocks' => [[
                    'id' => Ulid::generate(), 'type' => 'flex', 'styles' => [], 'children' => [],
                    'widgets' => [['id' => Ulid::generate(), 'widget' => 'hero', 'schema_version' => 1, 'config' => ['image' => $reference], 'styles' => []]],
                ]]], 0);
                $this->fail('Accepted ' . json_encode($reference));
            } catch (TreeValidationException $e) {
                $this->assertStringStartsWith('/blocks/0/widgets/0/config/image', $e->errors()[0]['path']);
            }
        }
    }

    /**
     * Test deleting the record deletes its parts, files and contents
     */
    public function test_scene_svg_delete_removes_parts(): void
    {
        Storage::fake('public');
        $this->sceneEditor();
        $onDisk = $this->importScene()['media'];
        config(['laravel-page-builder.media.disk' => 'database']);
        $inDatabase = $this->importScene()['media'];

        $this->deleteJson("/lpb/api/editor/media/{$onDisk['id']}")->assertNoContent();
        $this->deleteJson("/lpb/api/editor/media/{$inDatabase['id']}")->assertNoContent();

        foreach ($onDisk['parts'] as $part) {
            Storage::disk('public')->assertMissing($part['path']);
        }
        Storage::disk('public')->assertMissing($onDisk['path']);
        $this->get($inDatabase['parts'][0]['url'])->assertNotFound();
        $this->assertSame([], app(MediaPartRepositoryInterface::class)->all($onDisk['id']));
        $this->assertSame([], app(MediaPartRepositoryInterface::class)->all($inDatabase['id']));
        $this->assertNull(app(MediaRepositoryInterface::class)->find($inDatabase['id']));
    }

    /**
     * Test replacing a scene SVG imports it again, keeping the id and the part names
     */
    public function test_scene_svg_replace_keeps_part_names(): void
    {
        foreach (['public', 'database'] as $disk) {
            Storage::fake('public');
            config(['laravel-page-builder.media.disk' => $disk]);
            $this->sceneEditor();
            $old = $this->importScene(['alt' => 'Kept'])['media'];
            $slug = $this->publishScene($old['id'], 'tree', "story-{$disk}");
            $before = app(PageDeliveryService::class)->published($slug)['blocks'][0]['widgets'][0]['config']['image'];

            $replaced = $this->post("/lpb/api/editor/media/{$old['id']}/replace", [
                'file' => $this->drawing('<circle cx="500" cy="300" r="90"/>', '<g id="cloud"><ellipse/></g>'),
            ], ['Accept' => 'application/json'])->assertOk()->json();

            $this->assertEquals($old['id'], $replaced['media']['id'], $disk);
            $this->assertSame('Kept', $replaced['media']['meta']['alt']);
            $this->assertSame(['base', 'cloud', 'sun', 'tree'], array_column($replaced['media']['parts'], 'name'));
            $this->assertSame(['base', 'tree', 'sun', 'cloud'], array_map(fn (array $layer) => $layer['media']['part'], $replaced['scene']['layers']));

            $after = app(PageDeliveryService::class)->published($slug)['blocks'][0]['widgets'][0]['config']['image'];
            $this->assertNotSame($before['url'], $after['url'], $disk);
            $this->assertSame('tree', $after['part']);
            if ($disk === 'database') {
                $this->get($before['url'])->assertNotFound();
                $this->assertStringContainsString('<circle cx="500"', $this->get($after['url'])->assertOk()->getContent());
            } else {
                Storage::disk('public')->assertMissing(collect($old['parts'])->firstWhere('name', 'tree')['path']);
                Storage::disk('public')->assertMissing($old['path']);
            }

            $this->deleteJson("/lpb/api/editor/media/{$old['id']}")->assertNoContent();
        }
    }

    /**
     * Test the endpoint: editors only, its own size limit, enabled by config, SVG not needed in media.mimes
     */
    public function test_scene_svg_endpoint_rules(): void
    {
        Storage::fake('public');
        $headers = ['Accept' => 'application/json'];
        $this->post('/lpb/api/editor/media/scene-svg', ['file' => $this->drawing()], $headers)->assertUnauthorized();

        Gate::define('lpb.edit', fn ($user = null) => false);
        $this->actingAs(new GenericUser(['id' => 1]));
        $this->post('/lpb/api/editor/media/scene-svg', ['file' => $this->drawing()], $headers)->assertForbidden();

        $this->sceneEditor();
        $this->assertNotContains('image/svg+xml', config('laravel-page-builder.media.mimes'));
        $this->post('/lpb/api/editor/media/upload', ['file' => $this->drawing()], $headers)->assertUnprocessable();
        $this->post('/lpb/api/editor/media/scene-svg', [], $headers)->assertUnprocessable()->assertJsonValidationErrors('file');

        $unsafe = UploadedFile::fake()->createWithContent('x.svg', '<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><g id="a"><text>&x;</text></g></svg>');
        $this->post('/lpb/api/editor/media/scene-svg', ['file' => $unsafe], $headers)->assertUnprocessable()->assertJsonPath('message', 'SVG files with a DOCTYPE or entities are not accepted.');
        $this->post('/lpb/api/editor/media/scene-svg', ['file' => UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"><g id="a"/></svg>')], $headers)
            ->assertUnprocessable()->assertJsonPath('message', 'The SVG needs a viewBox (or a width and height in pixels).');

        config(['laravel-page-builder.media.scene_svg.max_bytes' => 100]);
        $this->post('/lpb/api/editor/media/scene-svg', ['file' => $this->drawing()], $headers)->assertUnprocessable();
        config(['laravel-page-builder.media.scene_svg.max_bytes' => 2 * 1024 * 1024]);

        config(['laravel-page-builder.media.scene_svg.enabled' => false]);
        $this->post('/lpb/api/editor/media/scene-svg', ['file' => $this->drawing()], $headers)->assertNotFound();
        config(['laravel-page-builder.media.scene_svg.enabled' => true]);

        $this->assertSame([], app(MediaRepositoryInterface::class)->all());
        $this->importScene();
        $this->assertCount(1, app(MediaRepositoryInterface::class)->all());
    }

    /**
     * Test the import answer links a signed preview of the drawing as a scene, outlined and numbered (ADR 24)
     */
    public function test_scene_preview(): void
    {
        Storage::fake('public');
        $this->sceneEditor();

        $response = $this->importScene();
        $this->assertSame("16:9 is the same ratio as the drawing's 1600:900, written reduced.", $response['aspect_note']);
        $this->assertSame('#e0f2fe', $response['scene']['background_color']);
        $this->assertStringContainsString('/scene-preview', $response['preview_url']);
        $this->assertStringContainsString('signature=', $response['preview_url']);

        $page = $this->get($response['preview_url'])->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->getContent();
        $this->assertStringContainsString('<ol class="lpb-scene-preview__legend"', $page);
        $this->assertStringContainsString('A tree', $page);
        $this->assertStringContainsString('noindex', $page);

        $plain = app(\Andmarruda\Lpb\Media\MediaStorage::class)->scenePreviewUrl($response['media']['id']);
        $this->assertStringNotContainsString('<ol class="lpb-scene-preview__legend"', $this->get($plain)->assertOk()->getContent());

        // Changing a signed parameter, or leaving out the signature, is refused
        $this->get(str_replace('outline=1', 'outline=0', $response['preview_url']))->assertForbidden();
        $this->get(strtok($response['preview_url'], '?'))->assertForbidden();

        $photo = app(\Andmarruda\Lpb\Media\MediaStorage::class)->upload(UploadedFile::fake()->createWithContent('p.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAYAAAD0In+KAAAAEUlEQVR4nGP8z8Dwn4GBgQEADwMBAP2jx2kAAAAASUVORK5CYII=')));
        $this->get(app(\Andmarruda\Lpb\Media\MediaStorage::class)->scenePreviewUrl($photo['id']))->assertNotFound();
    }
}
