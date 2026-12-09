<?php

namespace Andmarruda\Lpb\Tests\Unit\Packages;

use Andmarruda\Lpb\Contracts\MediaPartRepositoryInterface;
use Andmarruda\Lpb\Contracts\MediaRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageTreeRepositoryInterface;
use Andmarruda\Lpb\Contracts\RevisionRepositoryInterface;
use Andmarruda\Lpb\Contracts\TemplateRepositoryInterface;
use Andmarruda\Lpb\Exceptions\PagePackageException;
use Andmarruda\Lpb\Media\MediaStorage;
use Andmarruda\Lpb\Packages\ExportOptions;
use Andmarruda\Lpb\Packages\PackageFile;
use Andmarruda\Lpb\Packages\PackageLayout;
use Andmarruda\Lpb\Packages\PackageWriter;
use Andmarruda\Lpb\Packages\PagePackages;
use Andmarruda\Lpb\Tests\Fixtures\Widgets\Card;
use Andmarruda\Lpb\Tests\Fixtures\Widgets\Hero;
use Andmarruda\Lpb\Tests\Fixtures\Widgets\Story;
use Andmarruda\Lpb\Validation\ConfigValidator;
use Andmarruda\Lpb\Widgets\WidgetRegistry;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for page package export and import checks (ADR 21), with the
 * repositories mocked
 */
class PagePackagesTest extends TestCase
{
    private const BLOCK = '01JA0000000000000000000000';
    private const WIDGET = '01JB0000000000000000000000';

    private string $path;

    private MockInterface $trees;
    private MockInterface $media;
    private MockInterface $pages;
    private MockInterface $storage;

    protected function setUp(): void
    {
        $container = new Container();
        Container::setInstance($container);
        $container->instance('config', new Repository(['laravel-page-builder' => [
            'widgets' => ['library' => false],
            'breakpoints' => ['desktop' => null],
            'limits' => ['max_depth' => 10, 'max_nodes' => 1000, 'max_package_mb' => 10],
            'database_driver' => 'mongodb',
        ]]));
        $registry = (new WidgetRegistry($container, new ConfigValidator()))->register(new Hero())->register(new Card())->register(new Story());
        $container->instance(WidgetRegistry::class, $registry);

        $this->path = sys_get_temp_dir() . '/lpb-unit-' . bin2hex(random_bytes(6));
        $this->trees = Mockery::mock(PageTreeRepositoryInterface::class);
        $this->media = Mockery::mock(MediaRepositoryInterface::class);
        $this->pages = Mockery::mock(PageRepositoryInterface::class);
        $this->storage = Mockery::mock(MediaStorage::class);
    }

    protected function tearDown(): void
    {
        PackageFile::at($this->path)->delete();
        Mockery::close();
        Container::setInstance(null);
    }

    private function packages(): PagePackages
    {
        $parts = Mockery::mock(MediaPartRepositoryInterface::class);
        $parts->allows('all')->andReturn([]);
        $events = Mockery::mock(Dispatcher::class);
        $events->allows('dispatch');

        return new PagePackages($this->pages, $this->trees, Mockery::mock(RevisionRepositoryInterface::class), $this->media, $parts, $this->storage, Mockery::mock(TemplateRepositoryInterface::class), Container::getInstance()->make(WidgetRegistry::class), $events);
    }

    private static function blocks(string $widget, array $config, int $version = 1): array
    {
        return [['id' => self::BLOCK, 'type' => 'flex', 'styles' => [], 'children' => [], 'widgets' => [
            ['id' => self::WIDGET, 'widget' => $widget, 'schema_version' => $version, 'config' => $config, 'styles' => []],
        ]]];
    }

    private function exportPage(string $widget, array $config): PackageFile
    {
        $this->trees->allows('getWorkingTree')->with('p1')->andReturn([
            'format_version' => 1,
            'page' => ['id' => 'p1', 'slug' => 'home', 'title' => 'Home', 'seo' => null, 'metatags' => []],
            'template' => null, 'tree_version' => 4, 'revision_id' => null, 'design_version' => null,
            'blocks' => self::blocks($widget, $config),
        ]);
        return $this->packages()->export(['id' => 'p1', 'slug' => 'home', 'title' => 'Home', 'status' => 'draft'], new ExportOptions(), $this->path);
    }

    private function exportError(string $widget, array $config): string
    {
        try {
            $this->exportPage($widget, $config);
        } catch (PagePackageException $e) {
            return $e->getMessage();
        }
        $this->fail('The export succeeded');
    }

    /**
     * Test the export rewrites references to keys and writes the manifest
     */
    public function test_export_rewrites_references_and_writes_the_manifest(): void
    {
        $this->media->allows('find')->with(7)->andReturn(['id' => 7, 'disk' => 'public', 'path' => 'lpb/a.png', 'filename' => 'a.png', 'mime_type' => 'image/png', 'size' => 3, 'meta' => ['alt' => 'A'], 'collection' => null]);
        $this->storage->allows('contents')->andReturn('PNG');

        $file = $this->exportPage('story', ['blocks' => [['type' => 'text'], ['type' => 'image', 'src' => ['$media' => 7]]]]);

        $manifest = json_decode(file_get_contents("{$this->path}/manifest.json"), true);
        $this->assertSame(1, $manifest['format']);
        $this->assertSame(['slug' => 'home', 'tree_version' => 4], $manifest['page']);
        $this->assertSame(['story' => 1], $manifest['widgets']);
        $this->assertSame(['filename' => 'a.png', 'mime_type' => 'image/png', 'size' => 3, 'sha256' => hash('sha256', 'PNG'), 'meta' => ['alt' => 'A'], 'collection' => null, 'parts' => []], $manifest['media']['m1']);
        $this->assertSame(['media/m1/file', 'page.json', 'tree.json'], array_keys($manifest['checksums']));
        $this->assertFalse($file->isZip());

        $tree = json_decode(file_get_contents("{$this->path}/tree.json"), true);
        $this->assertSame(['$media' => 'm1'], $tree['blocks'][0]['widgets'][0]['config']['blocks'][1]['src']);
    }

    /**
     * Test a reference outside a marked field fails with the node and path
     */
    public function test_unmarked_reference_names_the_node_and_path(): void
    {
        $message = $this->exportError('story', ['cover' => ['$media' => 7]]);

        $this->assertStringContainsString('Unmarked media reference', $message);
        $this->assertStringContainsString('node ' . self::WIDGET, $message);
        $this->assertStringContainsString("widget 'story'", $message);
        $this->assertStringContainsString('/blocks/0/widgets/0/config/cover', $message);
        $this->assertFalse(PackageFile::at($this->path)->exists());
    }

    /**
     * Test a reference to missing media, or media the filter rejects, fails the export
     */
    public function test_missing_and_filtered_media(): void
    {
        $this->media->allows('find')->with(8)->andReturn(null);
        $this->assertStringContainsString('Media 8 referenced by node ' . self::WIDGET, $this->exportError('hero', ['image' => ['$media' => 8]]));

        $this->media->allows('find')->with(9)->andReturn(['id' => 9, 'collection' => 'other']);
        $this->trees->allows('getWorkingTree')->with('p2')->andReturn(['format_version' => 1, 'page' => [], 'template' => null, 'tree_version' => 1, 'blocks' => self::blocks('hero', ['image' => ['$media' => 9]])]);
        $options = (new ExportOptions())->filterMedia(fn (array $media) => $media['collection'] === 'mine');
        try {
            $this->packages()->export(['id' => 'p2', 'slug' => 'home', 'title' => 'Home', 'status' => 'draft'], $options, $this->path);
            $this->fail('The export succeeded');
        } catch (PagePackageException $e) {
            $this->assertStringContainsString('left out by the media filter', $e->getMessage());
        }
    }

    private function package(array $widgets, array $blocks, array $media = []): PackageFile
    {
        $writer = new PackageWriter(PackageFile::at($this->path));
        $writer->json(PackageLayout::PAGE, ['id' => 'p1', 'title' => 'Home', 'slug' => 'home', 'tree_version' => 3]);
        $writer->json(PackageLayout::TREE, ['format_version' => 1, 'blocks' => $blocks]);
        $entries = [];
        foreach ($media as $key => $contents) {
            $file = $writer->put(PackageLayout::mediaFile($key), $contents);
            $entries[$key] = ['filename' => 'a.png', 'mime_type' => 'image/png', 'size' => $file['size'], 'sha256' => $file['sha256'], 'meta' => [], 'collection' => null, 'parts' => []];
        }
        return $writer->finish(['format' => 1, 'page' => ['slug' => 'home', 'tree_version' => 3], 'widgets' => $widgets, 'media' => $entries]);
    }

    private function importError(PackageFile $file): string
    {
        try {
            $this->packages()->import($file);
        } catch (PagePackageException $e) {
            return $e->getMessage();
        }
        $this->fail('The import succeeded');
    }

    /**
     * Test a widget newer than the installed one, or not installed, is refused by name
     */
    public function test_widget_versions_are_checked(): void
    {
        $this->assertSame("The package uses widget 'hero' version 2, newer than the installed version 1.", $this->importError($this->package(['hero' => 2], [])));
        PackageFile::at($this->path)->delete();

        $this->assertSame("The package uses widget 'gallery', which is not installed.", $this->importError($this->package(['gallery' => 1], [])));
        PackageFile::at($this->path)->delete();

        $message = $this->importError($this->package(['card' => 3], self::blocks('card', ['title' => 'x', 'size' => 'md'], 4)));
        $this->assertSame('Node ' . self::WIDGET . " in tree.json uses widget 'card' version 4, newer than the installed version 3.", $message);
    }

    /**
     * Test an unknown media key fails the import and the media it wrote are deleted
     */
    public function test_unknown_media_key_fails_and_cleans_up(): void
    {
        $file = $this->package(['hero' => 1], self::blocks('hero', ['image' => ['$media' => 'm2']]), ['m1' => 'PNG']);
        $this->pages->allows('findBySlug')->andReturn(null);
        $this->storage->expects('storeContents')->with('a.png', 'PNG', Mockery::any(), [])->andReturn(['id' => 5]);
        $this->storage->expects('delete')->with(5)->andReturn(true);

        $message = $this->importError($file);

        $this->assertStringContainsString('Unknown media key "m2"', $message);
        $this->assertStringContainsString('/blocks/0/widgets/0/config/image', $message);
    }

    /**
     * Test older configs are upgraded before anything is stored, and a taken slug fails
     */
    public function test_slug_conflict_after_upgrade_check(): void
    {
        $file = $this->package(['card' => 3], self::blocks('card', ['heading' => 'Old'], 1));
        $this->pages->allows('findBySlug')->with('home', 'en')->andReturn(['id' => 'other']);

        $this->assertSame("Slug 'home' is taken; import with another slug.", $this->importError($file));
    }
}
