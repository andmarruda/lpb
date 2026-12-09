<?php
namespace Andmarruda\Lpb\Testing;

use Andmarruda\Lpb\Contracts\PageRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageTreeRepositoryInterface;
use Andmarruda\Lpb\Packages\ExportOptions;
use Andmarruda\Lpb\Packages\ImportOptions;
use Andmarruda\Lpb\Packages\MediaReferences;
use Andmarruda\Lpb\Packages\PackageFile;
use Andmarruda\Lpb\Packages\PagePackages;
use Andmarruda\Lpb\Support\Ulid;

/**
 * For widget authors: checks a widget survives a page package round trip
 * (ADR 21), so a missing "x-lpb-media" mark shows up in tests.
 *
 *     use AssertsPackageRoundTrip, RefreshDatabase;
 *
 *     public function test_gallery_round_trip(): void
 *     {
 *         $image = app(MediaStorage::class)->upload(UploadedFile::fake()->image('a.png'));
 *         $this->assertPackageRoundTrip('gallery', ['images' => [['image' => ['$media' => $image['id']]]]]);
 *     }
 *
 * Use it in a Laravel test case with lpb's tables (or collections) ready.
 */
trait AssertsPackageRoundTrip
{
    /**
     * Save a page with one instance of the widget, export it, import the
     * package as a new page and assert the imported config equals the
     * saved one, with each media id replaced by its imported copy's.
     *
     * @param string $widget Registered widget name
     * @param array $config A valid config; media references point at existing media
     * @param ExportOptions|null $export
     * @param ImportOptions|null $import Defaults to a new slug
     * @return array The imported page's working tree
     */
    protected function assertPackageRoundTrip(string $widget, array $config, ?ExportOptions $export = null, ?ImportOptions $import = null): array
    {
        $pages = app(PageRepositoryInterface::class);
        $trees = app(PageTreeRepositoryInterface::class);
        $packages = app(PagePackages::class);

        $slug = 'round-trip-' . strtolower(Ulid::generate());
        $page = $pages->create(['title' => 'Round trip', 'slug' => $slug]);
        $saved = $trees->saveTree((string) $page['id'], ['blocks' => [[
            'id' => Ulid::generate(), 'type' => 'flex', 'styles' => [], 'children' => [],
            'widgets' => [['id' => Ulid::generate(), 'widget' => $widget, 'config' => $config, 'styles' => []]],
        ]]], 0);
        $original = $saved['blocks'][0]['widgets'][0]['config'];

        $path = sys_get_temp_dir() . '/lpb-round-trip-' . bin2hex(random_bytes(6));
        try {
            $file = $packages->export((string) $page['id'], $export, $path);
            $imported = $packages->import($file, $import ?? new ImportOptions(slug: "{$slug}-copy"));
        } finally {
            PackageFile::at($path)->delete();
        }

        $tree = $trees->getWorkingTree((string) $imported['id']);
        $copy = $tree['blocks'][0]['widgets'][0]['config'] ?? null;
        $this->assertIsArray($copy, "The imported page has no '{$widget}' instance.");

        $before = MediaReferences::find($original);
        $after = MediaReferences::find($copy);
        $this->assertSame(array_keys($before), array_keys($after), "Media references of '{$widget}' moved in the round trip.");

        $ids = [];
        foreach ($before as $at => $reference) {
            $ids[(string) $reference['$media']] ??= $after[$at]['$media'];
            $this->assertEquals($ids[(string) $reference['$media']], $after[$at]['$media'], "The same media became different records at {$at}.");
        }
        $expected = MediaReferences::rewrite($original, fn (array $reference) => ['$media' => $ids[(string) $reference['$media']]] + array_diff_key($reference, ['$media' => true]));
        $this->assertEquals($expected, $copy, "The config of '{$widget}' changed in the round trip.");

        return $tree;
    }
}
