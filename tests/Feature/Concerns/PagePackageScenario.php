<?php

namespace Andmarruda\Lpb\Tests\Feature\Concerns;

use Andmarruda\Lpb\Contracts\MediaPartRepositoryInterface;
use Andmarruda\Lpb\Contracts\MediaRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageTreeRepositoryInterface;
use Andmarruda\Lpb\Contracts\PublishingServiceInterface;
use Andmarruda\Lpb\Contracts\RevisionRepositoryInterface;
use Andmarruda\Lpb\Contracts\TemplateRepositoryInterface;
use Andmarruda\Lpb\Delivery\PageDeliveryService;
use Andmarruda\Lpb\Events\PageDeleted;
use Andmarruda\Lpb\Events\PagePackageImported;
use Andmarruda\Lpb\Exceptions\PagePackageException;
use Andmarruda\Lpb\Exceptions\TreeValidationException;
use Andmarruda\Lpb\Facades\Lpb;
use Andmarruda\Lpb\Media\MediaStorage;
use Andmarruda\Lpb\Packages\ExportOptions;
use Andmarruda\Lpb\Packages\ImportOptions;
use Andmarruda\Lpb\Packages\PackageFile;
use Andmarruda\Lpb\Packages\PackageReader;
use Andmarruda\Lpb\Packages\PagePackages;
use Andmarruda\Lpb\Support\Ulid;
use Andmarruda\Lpb\Testing\AssertsPackageRoundTrip;
use Andmarruda\Lpb\ValueObjects\SEO;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\After;
use RuntimeException;

/**
 * Page packages, export and import (ADR 21), shared by every driver. The
 * using class prepares the database and registers the fixture widgets.
 */
trait PagePackageScenario
{
    use AssertsPackageRoundTrip;

    /** A 1x1 PNG */
    private static string $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    /** @var string[] */
    private array $packagePaths = [];

    #[After]
    protected function removePackages(): void
    {
        foreach ($this->packagePaths as $path) {
            PackageFile::at($path)->delete();
        }
    }

    private function packagePath(string $suffix = ''): string
    {
        return $this->packagePaths[] = sys_get_temp_dir() . '/lpb-test-' . bin2hex(random_bytes(6)) . $suffix;
    }

    private function zipPath(): string
    {
        if (!class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('The zip extension is not installed.');
        }
        return $this->packagePath('.zip');
    }

    private function packages(): PagePackages
    {
        return Lpb::packages();
    }

    private function image(): array
    {
        return app(MediaStorage::class)->upload(UploadedFile::fake()->createWithContent('logo.png', base64_decode(self::$png)), ['meta' => ['alt' => 'Logo']]);
    }

    private function heroBlocks(array $config, ?string $blockId = null, ?string $widgetId = null): array
    {
        return [[
            'id' => $blockId ?? Ulid::generate(), 'type' => 'flex', 'styles' => [['props' => ['gap' => '1rem']]], 'children' => [[
                'id' => Ulid::generate(), 'type' => 'grid', 'styles' => [], 'children' => [],
                'widgets' => [['id' => Ulid::generate(), 'widget' => 'text', 'schema_version' => 1, 'config' => ['body' => '<p>Hi</p>'], 'styles' => []]],
            ]],
            'widgets' => [['id' => $widgetId ?? Ulid::generate(), 'widget' => 'hero', 'schema_version' => 1, 'config' => $config, 'styles' => []]],
        ]];
    }

    /**
     * A page with a hero using $config, published unless $publish is false.
     */
    private function sourcePage(array $config, string $slug = 'landing', bool $publish = true): array
    {
        $page = app(PageRepositoryInterface::class)->create(['title' => 'Landing', 'slug' => $slug]);
        app(PageTreeRepositoryInterface::class)->saveTree((string) $page['id'], ['blocks' => $this->heroBlocks($config)], 0);
        if ($publish) {
            app(PublishingServiceInterface::class)->publish((string) $page['id'], '7');
        }
        return app(PageRepositoryInterface::class)->find((string) $page['id']);
    }

    private function tree(string|int $pageId): array
    {
        return app(PageTreeRepositoryInterface::class)->getWorkingTree((string) $pageId);
    }

    private function hero(array $blocks): array
    {
        return $blocks[0]['widgets'][0]['config'];
    }

    /**
     * The blocks without node ids, for comparing trees across imports.
     */
    private function shape(array $blocks): array
    {
        return array_map(fn (array $block) => [
            'type' => $block['type'],
            'styles' => $block['styles'],
            'widgets' => array_map(fn (array $instance) => array_diff_key($instance, ['id' => true]), $block['widgets']),
            'children' => $this->shape($block['children']),
        ], $blocks);
    }

    private function nodeIds(array $blocks): array
    {
        $ids = [];
        foreach ($blocks as $block) {
            $ids[] = $block['id'];
            array_push($ids, ...array_column($block['widgets'], 'id'), ...$this->nodeIds($block['children']));
        }
        return $ids;
    }

    /**
     * Change a JSON file of a directory package, keeping its checksum right.
     */
    private function editPackage(string $dir, string $name, callable $change): void
    {
        $data = $change(json_decode(file_get_contents("{$dir}/{$name}"), true));
        $bytes = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        file_put_contents("{$dir}/{$name}", $bytes);
        $manifest = json_decode(file_get_contents("{$dir}/manifest.json"), true);
        $manifest['checksums'][$name] = hash('sha256', $bytes);
        file_put_contents("{$dir}/manifest.json", json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    }

    private function counts(): array
    {
        return [count(app(PageRepositoryInterface::class)->all()), count(app(MediaRepositoryInterface::class)->all())];
    }

    /**
     * Test a page with an image survives a zip round trip as a new page with a copy of the image
     */
    public function test_round_trip_with_an_image(): void
    {
        Storage::fake('public');
        $image = $this->image();
        $source = $this->sourcePage(['title' => 'Welcome', 'image' => ['$media' => $image['id']]]);

        $file = $this->packages()->export((string) $source['id'], null, $this->zipPath());
        $this->assertTrue($file->isZip());
        $manifest = (new PackageReader($file, PagePackages::maxBytes()))->manifest();
        $this->assertSame(1, $manifest['format']);
        $this->assertSame(['hero' => 1, 'text' => 1], $manifest['widgets']);
        $this->assertSame(['slug' => 'landing', 'tree_version' => $source['tree_version']], $manifest['page']);
        $this->assertSame(['m1'], array_keys($manifest['media']));
        $this->assertSame(hash('sha256', base64_decode(self::$png)), $manifest['media']['m1']['sha256']);
        $this->assertSame(['media/m1/file', 'page.json', 'published.json', 'tree.json'], array_keys($manifest['checksums']));

        $page = $this->packages()->import($file, new ImportOptions(slug: 'landing-copy'));

        $this->assertNotEquals($source['id'], $page['id']);
        $this->assertSame(['landing-copy', 'published', 'Landing'], [$page['slug'], $page['status'], $page['title']]);
        $before = $this->tree($source['id']);
        $after = $this->tree($page['id']);
        $this->assertSame([], array_intersect($this->nodeIds($before['blocks']), $this->nodeIds($after['blocks'])));

        $copy = $this->hero($after['blocks'])['image']['$media'];
        $this->assertNotEquals($image['id'], $copy);
        $record = app(MediaRepositoryInterface::class)->find($copy);
        $this->assertSame(['logo.png', 'image/png', 'Logo'], [$record['filename'], $record['mime_type'], $record['meta']['alt']]);
        $this->assertSame(base64_decode(self::$png), app(MediaStorage::class)->contents($record));
        Storage::disk('public')->assertExists($record['path']);

        $expected = $this->shape($before['blocks']);
        $expected[0]['widgets'][0]['config']['image']['$media'] = $copy;
        $this->assertEquals($expected, $this->shape($after['blocks']));

        $delivered = app(PageDeliveryService::class)->published('landing-copy');
        $this->assertSame(Storage::disk('public')->url($record['path']), $this->hero($delivered['blocks'])['image']['url']);
    }

    /**
     * Test the widget author helper on a library-style media field
     */
    public function test_round_trip_helper(): void
    {
        Storage::fake('public');
        $image = $this->image();

        $tree = $this->assertPackageRoundTrip('hero', ['title' => 'Hi', 'image' => ['$media' => $image['id']], 'buttons' => [['label' => 'Go', 'url' => '/go']]]);

        $this->assertSame('Hi', $this->hero($tree['blocks'])['title']);
    }

    /**
     * Test a scene SVG keeps its parts, and part references keep their part name
     */
    public function test_scene_parts_round_trip(): void
    {
        config(['laravel-page-builder.media.disk' => 'database']);
        $svg = UploadedFile::fake()->createWithContent('story.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1600 900">'
            . '<rect width="1600" height="900" fill="#e0f2fe"/>'
            . '<g id="tree" data-lpb-box="400 100 200 400"><title>A tree</title><rect x="400" y="100" width="200" height="400"/></g>'
            . '<g id="sun"><circle cx="1400" cy="120" r="60"/></g></svg>');
        $scene = app(MediaStorage::class)->importSceneSvg($svg, ['meta' => ['alt' => 'The street']])['media'];
        $source = $this->sourcePage(['image' => ['$media' => $scene['id'], 'part' => 'tree']]);

        $path = $this->packagePath();
        $this->packages()->export((string) $source['id'], null, $path);
        $this->assertFileExists("{$path}/media/m1/file");
        foreach (['base', 'sun', 'tree'] as $part) {
            $this->assertFileExists("{$path}/media/m1/parts/{$part}.svg");
        }
        $this->assertSame(['$media' => 'm1', 'part' => 'tree'], $this->hero(json_decode(file_get_contents("{$path}/tree.json"), true)['blocks'])['image']);

        $page = $this->packages()->import(PackageFile::at($path), new ImportOptions(slug: 'story-copy'));

        $reference = $this->hero($this->tree($page['id'])['blocks'])['image'];
        $this->assertSame('tree', $reference['part']);
        $this->assertNotEquals($scene['id'], $reference['$media']);
        $copy = app(MediaRepositoryInterface::class)->find($reference['$media']);
        $this->assertSame(['database', 'image/svg+xml', 'The street'], [$copy['disk'], $copy['mime_type'], $copy['meta']['alt']]);
        $parts = app(MediaPartRepositoryInterface::class)->all($copy['id']);
        $this->assertSame(['base', 'sun', 'tree'], array_column($parts, 'name'));
        $original = collect(app(MediaPartRepositoryInterface::class)->all($scene['id']))->firstWhere('name', 'tree');
        $this->assertSame(app(MediaStorage::class)->partContents($scene, $original), app(MediaStorage::class)->partContents($copy, collect($parts)->firstWhere('name', 'tree')));

        $delivered = $this->hero(app(PageDeliveryService::class)->published('story-copy')['blocks'])['image'];
        $this->assertSame('tree', $delivered['part']);
        $this->get($delivered['url'])->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
    }

    /**
     * Test the published revision and the working tree both travel, with tree_version
     */
    public function test_published_and_working_trees(): void
    {
        $source = $this->sourcePage(['title' => 'Published title']);
        $blocks = $this->tree($source['id'])['blocks'];
        $blocks[0]['widgets'][0]['config']['title'] = 'Draft title';
        app(PageTreeRepositoryInterface::class)->saveTree((string) $source['id'], ['blocks' => $blocks], $source['tree_version']);
        $source = app(PageRepositoryInterface::class)->find((string) $source['id']);

        $page = $this->packages()->import($this->packages()->export((string) $source['id'], null, $this->packagePath()), new ImportOptions(slug: 'copy'));

        $this->assertSame('Draft title', $this->hero($this->tree($page['id'])['blocks'])['title']);
        $this->assertSame('Published title', $this->hero(app(PageDeliveryService::class)->published('copy')['blocks'])['title']);
        $this->assertSame($source['tree_version'], $this->tree($page['id'])['tree_version']);
        $this->assertTrue(app(PublishingServiceInterface::class)->hasUnpublishedChanges((string) $page['id']));
        $this->assertCount(1, app(PublishingServiceInterface::class)->revisions((string) $page['id']));
        // The served payload names the new page
        $served = app(RevisionRepositoryInterface::class)->findFor('page', (string) $page['id'], (string) $page['published_revision_id']);
        $this->assertSame([(string) $page['id'], 'copy'], [$served['payload']['page']['id'], $served['payload']['page']['slug']]);

        // A published page without unpublished changes imports without them
        app(PublishingServiceInterface::class)->publish((string) $source['id']);
        $again = $this->packages()->import($this->packages()->export((string) $source['id'], null, $this->packagePath()), new ImportOptions(slug: 'copy-two'));
        $this->assertFalse(app(PublishingServiceInterface::class)->hasUnpublishedChanges((string) $again['id']));

        // Working only: a draft template
        $path = $this->packagePath();
        $this->packages()->export((string) $source['id'], new ExportOptions(workingOnly: true), $path);
        $this->assertFileDoesNotExist("{$path}/published.json");
        $draft = $this->packages()->import(PackageFile::at($path), new ImportOptions(slug: 'template'));
        $this->assertSame(['draft', null], [$draft['status'], $draft['published_revision_id'] ?? null]);
    }

    /**
     * Test SEO and metatags travel with the page
     */
    public function test_seo_and_metatags(): void
    {
        $source = $this->sourcePage(['title' => 'Hi'], publish: false);
        app(PageRepositoryInterface::class)->setSeo((string) $source['id'], SEO::fromArray(['title' => 'Landing', 'description' => 'A page']));
        app(PageRepositoryInterface::class)->setMetatag((string) $source['id'], 'author', 'Lpb');

        $page = $this->packages()->import($this->packages()->export((string) $source['id'], null, $this->packagePath()), new ImportOptions(slug: 'copy'));

        $this->assertSame(['title' => 'Landing', 'description' => 'A page'], app(PageRepositoryInterface::class)->getSeo((string) $page['id'])->toArray());
        $this->assertSame('Lpb', app(PageRepositoryInterface::class)->getMetatag((string) $page['id'], 'author'));
        $this->assertSame('draft', $page['status']);
    }

    /**
     * Test the revision history travels only when asked, and keep-ids moves a page with its ids
     */
    public function test_revisions_and_keep_ids_move(): void
    {
        $source = $this->sourcePage(['title' => 'One']);
        foreach (['Two', 'Three'] as $title) {
            $blocks = $this->tree($source['id'])['blocks'];
            $blocks[0]['widgets'][0]['config']['title'] = $title;
            app(PageTreeRepositoryInterface::class)->saveTree((string) $source['id'], ['blocks' => $blocks], $this->tree($source['id'])['tree_version']);
            app(PublishingServiceInterface::class)->publish((string) $source['id']);
        }
        $id = (string) $source['id'];
        $source = app(PageRepositoryInterface::class)->find($id);
        $revisions = app(PublishingServiceInterface::class)->revisions($id);
        $this->assertCount(3, $revisions);
        $nodes = $this->nodeIds($this->tree($id)['blocks']);

        $plain = $this->packagePath();
        $this->packages()->export($id, null, $plain);
        $this->assertSame([], glob("{$plain}/revisions/*.json"));

        $path = $this->packagePath();
        $this->packages()->export($id, new ExportOptions(withRevisions: true), $path);
        $this->assertCount(2, glob("{$path}/revisions/*.json"));

        app(PageRepositoryInterface::class)->delete($id);
        app(RevisionRepositoryInterface::class)->prune('page', $id, 0);

        $page = $this->packages()->import(PackageFile::at($path), new ImportOptions(keepIds: true));

        $this->assertSame([$id, 'landing', (string) $source['published_revision_id']], [(string) $page['id'], $page['slug'], (string) $page['published_revision_id']]);
        $this->assertSame($nodes, $this->nodeIds($this->tree($id)['blocks']));
        $this->assertSame(array_column($revisions, 'id'), array_column(app(PublishingServiceInterface::class)->revisions($id), 'id'));
        $this->assertSame('Three', $this->hero(app(PageDeliveryService::class)->published('landing')['blocks'])['title']);
        $this->assertSame($source['tree_version'], $page['tree_version']);
    }

    /**
     * Test keep-ids fails when the page exists, and writes nothing
     */
    public function test_keep_ids_collision(): void
    {
        Storage::fake('public');
        $source = $this->sourcePage(['image' => ['$media' => $this->image()['id']]]);
        $file = $this->packages()->export((string) $source['id'], null, $this->packagePath());
        $counts = $this->counts();

        try {
            $this->packages()->import($file, new ImportOptions(slug: 'moved', keepIds: true));
            $this->fail('The import succeeded');
        } catch (PagePackageException $e) {
            $this->assertStringContainsString("Page '{$source['id']}' already exists", $e->getMessage());
        }
        $this->assertSame($counts, $this->counts());
    }

    /**
     * Test a taken slug fails without --slug, and a new slug imports
     */
    public function test_slug_conflict(): void
    {
        $source = $this->sourcePage(['title' => 'Hi']);
        $file = $this->packages()->export((string) $source['id'], null, $this->packagePath());

        try {
            $this->packages()->import($file);
            $this->fail('The import succeeded');
        } catch (PagePackageException $e) {
            $this->assertSame("Slug 'landing' is taken; import with another slug.", $e->getMessage());
        }

        $this->assertSame('landing-2', $this->packages()->import($file, new ImportOptions(slug: 'landing-2'))['slug']);
    }

    /**
     * Test --draft imports a published package unpublished, without revisions
     */
    public function test_draft_import(): void
    {
        $source = $this->sourcePage(['title' => 'Hi']);

        $page = $this->packages()->import($this->packages()->export((string) $source['id'], null, $this->packagePath()), new ImportOptions(slug: 'copy', draft: true));

        $this->assertSame('draft', $page['status']);
        $this->assertEmpty($page['published_revision_id'] ?? null);
        $this->assertSame([], app(PublishingServiceInterface::class)->revisions((string) $page['id']));
        $this->assertNull(app(PageDeliveryService::class)->published('copy'));
        $this->assertSame('Hi', $this->hero($this->tree($page['id'])['blocks'])['title']);
    }

    /**
     * Test reuseMedia uses a record with the same file instead of a copy
     */
    public function test_reuse_media(): void
    {
        Storage::fake('public');
        $image = $this->image();
        $source = $this->sourcePage(['image' => ['$media' => $image['id']]]);
        $file = $this->packages()->export((string) $source['id'], null, $this->packagePath());
        $media = count(app(MediaRepositoryInterface::class)->all());

        $page = $this->packages()->import($file, new ImportOptions(slug: 'copy', reuseMedia: true));

        $this->assertEquals($image['id'], $this->hero($this->tree($page['id'])['blocks'])['image']['$media']);
        $this->assertSame($media, count(app(MediaRepositoryInterface::class)->all()));

        $this->packages()->import($file, new ImportOptions(slug: 'copy-2'));
        $this->assertSame($media + 1, count(app(MediaRepositoryInterface::class)->all()));
    }

    /**
     * Test a failure in beforeStore leaves no page, no media and no files; the hook gets the page and media
     */
    public function test_before_store_failure_rolls_back(): void
    {
        Storage::fake('public');
        $source = $this->sourcePage(['image' => ['$media' => $this->image()['id']]]);
        $file = $this->packages()->export((string) $source['id'], new ExportOptions(withRevisions: true), $this->packagePath());
        $counts = $this->counts();
        $files = Storage::disk('public')->allFiles();
        $seen = null;

        try {
            $this->packages()->import($file, (new ImportOptions(slug: 'copy'))->beforeStore(function (array $page, array $media) use (&$seen) {
                $seen = [$page['slug'], $page['status'], array_keys($media), app(PageRepositoryInterface::class)->findBySlug('copy') !== null];
                throw new RuntimeException('Host failed');
            }));
            $this->fail('The import succeeded');
        } catch (RuntimeException $e) {
            $this->assertSame('Host failed', $e->getMessage());
        }

        $this->assertSame(['copy', 'published', ['m1'], true], $seen);
        $this->assertSame($counts, $this->counts());
        $this->assertNull(app(PageRepositoryInterface::class)->findBySlug('copy'));
        $this->assertSame($files, Storage::disk('public')->allFiles());
        $this->assertCount(1, app(RevisionRepositoryInterface::class)->getFor('page', (string) $source['id']));
    }

    /**
     * Test an invalid tree fails before any media is written
     */
    public function test_invalid_tree_fails_before_media(): void
    {
        Storage::fake('public');
        $source = $this->sourcePage(['image' => ['$media' => $this->image()['id']]]);
        $file = $this->packages()->export((string) $source['id'], null, $this->packagePath());
        $counts = $this->counts();
        config(['laravel-page-builder.limits.max_nodes' => 2]);

        $this->expectException(TreeValidationException::class);
        try {
            $this->packages()->import($file, new ImportOptions(slug: 'copy'));
        } finally {
            $this->assertSame($counts, $this->counts());
        }
    }

    /**
     * Test the import event fires after the page is stored, with the manifest
     */
    public function test_import_event(): void
    {
        $source = $this->sourcePage(['title' => 'Hi']);
        $file = $this->packages()->export((string) $source['id'], null, $this->packagePath());
        Event::fake([PagePackageImported::class]);

        $page = $this->packages()->import($file, new ImportOptions(slug: 'copy'));

        Event::assertDispatched(PagePackageImported::class, fn (PagePackageImported $event) => (string) $event->page['id'] === (string) $page['id']
            && $event->manifest['page']['slug'] === 'landing'
            && app(PageRepositoryInterface::class)->find((string) $page['id']) !== null);
    }

    /**
     * Test the editor endpoints: export needs lpb.edit, importing a published package also lpb.publish
     */
    public function test_api_export_and_import(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('The zip extension is not installed.');
        }
        Storage::fake('public');
        $source = $this->sourcePage(['image' => ['$media' => $this->image()['id']]]);
        $api = '/lpb/api/editor/pages';

        $this->postJson("{$api}/{$source['id']}/export")->assertUnauthorized();
        $this->actingAs(new GenericUser(['id' => 1]))->postJson("{$api}/{$source['id']}/export")->assertForbidden();

        Gate::define('lpb.edit', fn ($user = null) => $user !== null);
        Gate::define('lpb.publish', fn ($user = null) => false);
        $this->postJson("{$api}/missing/export")->assertNotFound();
        $response = $this->post("{$api}/{$source['id']}/export");
        $response->assertOk()->assertHeader('Content-Type', 'application/zip');
        $this->assertStringContainsString('landing.zip', $response->headers->get('Content-Disposition'));
        $zip = $this->packagePath('.zip');
        copy($response->baseResponse->getFile()->getPathname(), $zip);

        $upload = fn () => new UploadedFile($zip, 'landing.zip', 'application/zip', null, true);
        $this->post("{$api}/import", ['file' => $upload(), 'slug' => 'copy'], ['Accept' => 'application/json'])->assertForbidden();
        $draft = $this->post("{$api}/import", ['file' => $upload(), 'slug' => 'copy', 'draft' => '1'], ['Accept' => 'application/json'])->assertCreated()->json();
        $this->assertSame(['copy', 'draft'], [$draft['slug'], $draft['status']]);
        $this->assertNotNull($this->hero($draft['tree']['blocks'])['image']['$media']);

        Gate::define('lpb.publish', fn ($user = null) => $user !== null);
        $published = $this->post("{$api}/import", ['file' => $upload(), 'slug' => 'copy-2'], ['Accept' => 'application/json'])->assertCreated()->json();
        $this->assertSame('published', $published['status']);
        $this->post("{$api}/import", ['file' => $upload()], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonFragment(['message' => "Slug 'landing' is taken; import with another slug."]);

        config(['laravel-page-builder.limits.max_package_mb' => 0]);
        $this->post("{$api}/import", ['file' => UploadedFile::fake()->create('big.zip', 2048), 'slug' => 'big'], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('file');
    }

    /**
     * Test the export and import commands
     */
    public function test_commands(): void
    {
        $source = $this->sourcePage(['title' => 'Hi']);
        $path = $this->packagePath();

        $this->artisan('lpb:page:export', ['page' => 'landing', 'path' => $path, '--working-only' => true])->assertSuccessful();
        $this->assertFileExists("{$path}/manifest.json");
        $this->assertFileDoesNotExist("{$path}/published.json");
        $this->artisan('lpb:page:export', ['page' => 'nope', 'path' => $this->packagePath()])->assertFailed();

        $this->artisan('lpb:page:import', ['path' => $path])->expectsOutputToContain("Slug 'landing' is taken")->assertFailed();
        $this->artisan('lpb:page:import', ['path' => $path, '--slug' => 'copy'])->expectsOutputToContain("Imported 'copy'")->assertSuccessful();
        $this->assertSame('draft', app(PageRepositoryInterface::class)->findBySlug('copy')['status']);
    }

    /**
     * Test the format does not depend on the driver: importing the fixture
     * package (keeping ids) and exporting it again gives the same package
     */
    public function test_package_format_is_driver_independent(): void
    {
        Storage::fake('public');
        $fixture = dirname(__DIR__, 2) . '/Fixtures/Packages/landing';

        $page = $this->packages()->import(PackageFile::at($fixture), new ImportOptions(keepIds: true));
        $this->assertSame('9b2f6c1e-4d3a-4f5b-8c7d-1a2b3c4d5e6f', (string) $page['id']);
        $this->assertSame('Welcome', $this->hero(app(PageDeliveryService::class)->published('landing')['blocks'])['title']);

        $path = $this->packagePath();
        $this->packages()->export($page, null, $path);

        $read = function (string $dir): array {
            $manifest = json_decode(file_get_contents("{$dir}/manifest.json"), true);
            $files = [];
            foreach (array_keys($manifest['checksums']) as $name) {
                $files[$name] = str_ends_with($name, '.json') ? json_decode(file_get_contents("{$dir}/{$name}"), true) : hash_file('sha256', "{$dir}/{$name}");
            }
            unset($manifest['exported_at'], $manifest['lpb'], $manifest['checksums']);
            return ['manifest' => $manifest, 'files' => $files];
        };
        $this->assertEquals($read($fixture), $read($path));
    }

    /**
     * Test a package naming a template that exists here imports with it attached
     */
    public function test_template_is_attached_on_import(): void
    {
        $templates = app(TemplateRepositoryInterface::class);
        $template = $templates->create(['name' => 'Site', 'slug' => 'site', 'view_path' => 'lpb::shell']);
        $source = $this->sourcePage(['title' => 'Hi'], 'landing', false);
        $templates->attachToPage($template['id'], $source['id']);
        app(PublishingServiceInterface::class)->publish((string) $source['id']);

        $page = $this->packages()->import($this->packages()->export((string) $source['id'], null, $this->packagePath()), new ImportOptions(slug: 'copy'));

        $this->assertSame('site', $this->tree($page['id'])['template']['slug']);
        $this->assertSame('site', app(PageDeliveryService::class)->published('copy')['template']['slug']);
    }

    /**
     * Test the published revision keeps only its blocks from the package: page fields come from the stored page
     */
    public function test_published_page_fields_come_from_the_page(): void
    {
        $source = $this->sourcePage(['title' => 'Hi']);
        $dir = $this->packagePath();
        $this->packages()->export((string) $source['id'], null, $dir);
        $this->editPackage($dir, 'published.json', function (array $revision) {
            $revision['payload']['page']['title'] = 'Forged';
            $revision['payload']['page']['seo'] = ['canonical' => 'javascript:alert(1)'];
            $revision['payload']['extra'] = 'x';
            return $revision;
        });

        $this->packages()->import(PackageFile::at($dir), new ImportOptions(slug: 'copy'));

        $served = app(PageDeliveryService::class)->published('copy');
        $this->assertSame(['Landing', 'copy'], [$served['page']['title'], $served['page']['slug']]);
        $this->assertStringNotContainsString('javascript', json_encode($served));
        $this->assertArrayNotHasKey('extra', $served);
    }

    /**
     * Test history revisions are validated like the published one, since rollback can serve them
     */
    public function test_history_revisions_are_validated(): void
    {
        $source = $this->sourcePage(['title' => 'One']);
        $blocks = $this->tree($source['id'])['blocks'];
        $blocks[0]['widgets'][0]['config']['title'] = 'Two';
        app(PageTreeRepositoryInterface::class)->saveTree((string) $source['id'], ['blocks' => $blocks], $this->tree($source['id'])['tree_version']);
        app(PublishingServiceInterface::class)->publish((string) $source['id']);
        $dir = $this->packagePath();
        $this->packages()->export((string) $source['id'], new ExportOptions(withRevisions: true), $dir);
        $this->editPackage($dir, 'revisions/0001.json', function (array $revision) {
            $revision['payload']['blocks'][0]['widgets'][0]['config']['title'] = ['not' => 'text'];
            return $revision;
        });
        $counts = $this->counts();

        try {
            $this->packages()->import(PackageFile::at($dir), new ImportOptions(slug: 'copy', draft: true));
            $this->fail('The import succeeded');
        } catch (TreeValidationException $e) {
            $this->assertStringStartsWith('revisions/0001.json/blocks/0/widgets/0/config/title', $e->errors()[0]['path']);
        }
        $this->assertSame($counts, $this->counts());
    }

    /**
     * Test a failed keep-ids import leaves revisions it did not write, and announces no deletion
     */
    public function test_failed_import_keeps_other_revisions(): void
    {
        $source = $this->sourcePage(['title' => 'One']);
        $id = (string) $source['id'];
        $path = $this->packagePath();
        $this->packages()->export($id, new ExportOptions(withRevisions: true), $path);
        // Deleting a page leaves its revisions; their ids now collide
        app(PageRepositoryInterface::class)->delete($id);
        Event::fake([PageDeleted::class]);

        try {
            $this->packages()->import(PackageFile::at($path), new ImportOptions(keepIds: true));
            $this->fail('The import succeeded');
        } catch (\Andmarruda\Lpb\Exceptions\InvalidValueException) {
        }

        $this->assertCount(1, app(RevisionRepositoryInterface::class)->getFor('page', $id));
        $this->assertNull(app(PageRepositoryInterface::class)->find($id));
        Event::assertNotDispatched(PageDeleted::class);
    }

    /**
     * Test the host decides which media an import may reuse, globally or per import
     */
    public function test_reusable_media_is_scoped_by_the_host(): void
    {
        Storage::fake('public');
        $image = $this->image();
        $source = $this->sourcePage(['image' => ['$media' => $image['id']]]);
        $file = $this->packages()->export((string) $source['id'], null, $this->packagePath());
        $media = count(app(MediaRepositoryInterface::class)->all());

        try {
            Lpb::reusableMediaUsing(fn (array $candidate, array $entry) => false);
            $this->packages()->import($file, new ImportOptions(slug: 'copy', reuseMedia: true));
            $this->assertSame($media + 1, count(app(MediaRepositoryInterface::class)->all()));

            $seen = [];
            $page = $this->packages()->import($file, (new ImportOptions(slug: 'copy-2', reuseMedia: true))->reusableMedia(function (array $candidate, array $entry) use (&$seen, $image) {
                $seen[] = $entry['filename'];
                return (string) $candidate['id'] === (string) $image['id'];
            }));
            $this->assertEquals($image['id'], $this->hero($this->tree($page['id'])['blocks'])['image']['$media']);
            $this->assertContains('logo.png', $seen);
            $this->assertSame($media + 1, count(app(MediaRepositoryInterface::class)->all()));
        } finally {
            Lpb::reusableMediaUsing(null);
        }
    }

    /**
     * Test malformed blocks are refused as invalid packages, not server errors
     */
    public function test_malformed_blocks_are_refused(): void
    {
        $source = $this->sourcePage(['title' => 'Hi'], 'landing', false);
        foreach ([[5], [['id' => 'x', 'widgets' => 'x']], [['id' => 'x', 'children' => [['x']]]]] as $blocks) {
            $dir = $this->packagePath();
            $this->packages()->export((string) $source['id'], null, $dir);
            $this->editPackage($dir, 'tree.json', fn (array $tree) => ['blocks' => $blocks] + $tree);
            try {
                $this->packages()->import(PackageFile::at($dir), new ImportOptions(slug: 'copy'));
                $this->fail('The import succeeded');
            } catch (PagePackageException $e) {
                $this->assertMatchesRegularExpression('/^Invalid (block|widgets) at \/blocks/', $e->getMessage());
            }
        }
    }

    /**
     * Test revision authors are not taken from the package unless ids are kept
     */
    public function test_revision_authors_are_not_imported(): void
    {
        $source = $this->sourcePage(['title' => 'Hi']);
        $file = $this->packages()->export((string) $source['id'], null, $this->packagePath());

        $page = $this->packages()->import($file, new ImportOptions(slug: 'copy'));

        $this->assertSame([null], array_column(app(PublishingServiceInterface::class)->revisions((string) $page['id']), 'created_by'));
    }

    /**
     * Test a published revision is exported as served: references to deleted media are removed instead of failing
     */
    public function test_export_with_deleted_media_in_the_published_revision(): void
    {
        Storage::fake('public');
        $image = $this->image();
        $source = $this->sourcePage(['title' => 'Hi', 'image' => ['$media' => $image['id']]]);
        $blocks = $this->tree($source['id'])['blocks'];
        unset($blocks[0]['widgets'][0]['config']['image']);
        app(PageTreeRepositoryInterface::class)->saveTree((string) $source['id'], ['blocks' => $blocks], $this->tree($source['id'])['tree_version']);
        app(MediaStorage::class)->delete($image['id']);
        $dir = $this->packagePath();

        $this->packages()->export((string) $source['id'], null, $dir);

        $published = json_decode(file_get_contents("{$dir}/published.json"), true);
        $this->assertArrayNotHasKey('image', $published['payload']['blocks'][0]['widgets'][0]['config']);
        $this->packages()->import(PackageFile::at($dir), new ImportOptions(slug: 'copy'));
        $this->assertSame('Hi', $this->hero(app(PageDeliveryService::class)->published('copy')['blocks'])['title']);
    }

    /**
     * Test a directory package cannot reach files outside itself through a linked folder
     */
    public function test_directory_package_refuses_links_out(): void
    {
        Storage::fake('public');
        $source = $this->sourcePage(['image' => ['$media' => $this->image()['id']]]);
        $dir = $this->packagePath();
        $this->packages()->export((string) $source['id'], null, $dir);
        $outside = $this->packagePath();
        rename("{$dir}/media", $outside);
        symlink($outside, "{$dir}/media");

        $this->expectException(PagePackageException::class);
        $this->packages()->import(PackageFile::at($dir), new ImportOptions(slug: 'copy'));
    }
}
