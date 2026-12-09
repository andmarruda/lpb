<?php
namespace Andmarruda\Lpb\Packages;

use Andmarruda\Lpb\Contracts\MediaPartRepositoryInterface;
use Andmarruda\Lpb\Contracts\MediaRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageTreeRepositoryInterface;
use Andmarruda\Lpb\Contracts\RevisionRepositoryInterface;
use Andmarruda\Lpb\Contracts\TemplateRepositoryInterface;
use Andmarruda\Lpb\Events\PagePackageImported;
use Andmarruda\Lpb\Events\PagePublished;
use Andmarruda\Lpb\Exceptions\PagePackageException;
use Andmarruda\Lpb\Exceptions\RecordNotFoundException;
use Andmarruda\Lpb\Media\MediaStorage;
use Andmarruda\Lpb\Models\Sql\Page as SqlPage;
use Andmarruda\Lpb\Support\Ulid;
use Andmarruda\Lpb\Tree\PageTree;
use Andmarruda\Lpb\Validation\TreeValidator;
use Andmarruda\Lpb\ValueObjects\PublishState;
use Andmarruda\Lpb\ValueObjects\SEO;
use Andmarruda\Lpb\ValueObjects\Slug;
use Andmarruda\Lpb\Widgets\WidgetRegistry;
use Composer\InstalledVersions;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Throwable;
use ZipArchive;

/**
 * Page packages (ADR 21): one page with its working tree, published
 * revision, optional history and the media they use, in a zip file or a
 * directory that any lpb installation (SQL or MongoDB) can import.
 *
 *     $file = Lpb::packages()->export($pageId, new ExportOptions(), '/tmp/bella.zip');
 *     $page = Lpb::packages()->import($file, new ImportOptions(slug: 'bella-copy'));
 *
 * Media references in widget configs become package keys (m1, m2, ...) on
 * export and new media ids on import. A reference outside a field marked
 * "x-lpb-media" (Schema::media()) or a widget's mediaReferences() fails the
 * export with the node and path.
 */
class PagePackages
{
    private const TYPE = PageRepositoryInterface::REVISION_TYPE;

    public function __construct(
        private PageRepositoryInterface $pages,
        private PageTreeRepositoryInterface $trees,
        private RevisionRepositoryInterface $revisions,
        private MediaRepositoryInterface $media,
        private MediaPartRepositoryInterface $parts,
        private MediaStorage $storage,
        private TemplateRepositoryInterface $templates,
        private WidgetRegistry $widgets,
        private Dispatcher $events,
    ) {
    }

    /**
     * Export a page.
     *
     * @param string|array $page Page id, or the page record
     * @param ExportOptions|null $options
     * @param string|null $path Target: a path ending in .zip for a zip file, else a directory; a temporary zip (or directory without the zip extension) when null
     * @return PackageFile
     * @throws PagePackageException On an unmarked media reference, a missing media file or widget, or a target that exists
     */
    public function export(string|array $page, ?ExportOptions $options = null, ?string $path = null): PackageFile
    {
        $options ??= new ExportOptions();
        $page = is_array($page) ? $page : $this->page($page);
        $pageId = (string) $page['id'];
        $tree = $this->trees->getWorkingTree($pageId) ?? throw new RecordNotFoundException("Page '{$pageId}' not found.");

        $published = null;
        if (!$options->workingOnly && self::status($page) === PublishState::Published && !empty($page['published_revision_id'])) {
            $published = $this->revisions->findFor(self::TYPE, $pageId, (string) $page['published_revision_id']);
        }
        $history = [];
        if ($options->withRevisions) {
            foreach (array_reverse($this->revisions->getFor(self::TYPE, $pageId)) as $revision) {
                if ((string) $revision['id'] !== (string) ($published['id'] ?? '')) {
                    $history[] = $revision;
                }
            }
        }

        $export = new ExportState($options);
        $blocks = $this->prepareExport($tree['blocks'], PackageLayout::TREE, $export);
        if ($published !== null) {
            $published = $this->exportRevision($published, PackageLayout::PUBLISHED, $export);
        }
        foreach ($history as $index => $revision) {
            $history[$index] = $this->exportRevision($revision, PackageLayout::revisionFile($index + 1), $export);
        }

        $writer = new PackageWriter(PackageFile::at($path ?? self::temporaryPath((string) $page['slug'])));
        try {
            $writer->json(PackageLayout::PAGE, [
                'id' => $pageId,
                'title' => $page['title'],
                'slug' => $page['slug'],
                'status' => self::status($page)->value,
                'seo' => self::plain($tree['page']['seo'] ?? null),
                'metatags' => $tree['page']['metatags'] ?? [],
                'template' => $tree['template']['slug'] ?? null,
                'tree_version' => (int) $tree['tree_version'],
            ]);
            $writer->json(PackageLayout::TREE, ['format_version' => $tree['format_version'], 'blocks' => $blocks]);
            if ($published !== null) {
                $writer->json(PackageLayout::PUBLISHED, $published);
            }
            foreach ($history as $index => $revision) {
                $writer->json(PackageLayout::revisionFile($index + 1), $revision);
            }

            $media = [];
            foreach ($export->records as $key => $record) {
                $media[$key] = $this->writeMedia($writer, $key, $record);
            }

            ksort($export->widgets);
            return $writer->finish([
                'format' => PackageLayout::FORMAT,
                'lpb' => self::version(),
                'exported_at' => Carbon::now()->utc()->format('Y-m-d\TH:i:s\Z'),
                'page' => ['slug' => $page['slug'], 'tree_version' => (int) $tree['tree_version']],
                'widgets' => $export->widgets,
                'media' => $media,
            ]);
        } catch (Throwable $e) {
            $writer->abort();
            throw $e;
        }
    }

    /**
     * Import a package as a new page.
     *
     * Checks the package (checksums, format, widget versions), upgrades
     * older widget configs, stores the media, then the page, its tree,
     * SEO, metatags and revisions, validated like a normal save. On SQL the
     * page is stored in one transaction; on MongoDB a failure deletes what
     * was written. Media written by a failed import are deleted.
     *
     * @return array The new page
     * @throws PagePackageException|\Andmarruda\Lpb\Exceptions\InvalidValueException When the package cannot be imported
     */
    public function import(PackageFile $file, ?ImportOptions $options = null): array
    {
        $options ??= new ImportOptions();
        $reader = new PackageReader($file, self::maxBytes());
        $reader->verify();
        $manifest = $reader->manifest();
        $this->assertWidgets($manifest['widgets']);

        $source = $reader->json(PackageLayout::PAGE);
        $tree = $reader->json(PackageLayout::TREE);
        if ((int) ($tree['format_version'] ?? 1) > PageTree::FORMAT_VERSION) {
            throw new PagePackageException("The tree format {$tree['format_version']} is newer than this lpb reads (" . PageTree::FORMAT_VERSION . ').');
        }
        $working = $this->prepareImport(self::blocks($tree, PackageLayout::TREE), PackageLayout::TREE);
        $revisions = [];
        foreach ($reader->names(PackageLayout::REVISIONS) as $name) {
            $revisions[] = $this->revisionFrom($reader->json($name), $name, false);
        }
        $published = null;
        if (!$options->draft && $reader->has(PackageLayout::PUBLISHED)) {
            $published = $this->revisionFrom($reader->json(PackageLayout::PUBLISHED), PackageLayout::PUBLISHED, true);
            $revisions[] = $published;
        }
        // Oldest first, so the newest is the newest again
        usort($revisions, fn (array $a, array $b) => strcmp((string) ($a['created_at'] ?? ''), (string) ($b['created_at'] ?? '')));

        $slug = Slug::from($options->slug ?? (string) ($source['slug'] ?? ''))->value();
        if ($this->pages->findBySlug($slug)) {
            throw new PagePackageException("Slug '{$slug}' is taken; import with another slug.");
        }
        $pageId = null;
        if ($options->keepIds) {
            $pageId = (string) ($source['id'] ?? '');
            if ($pageId === '') {
                throw new PagePackageException('page.json has no id to keep.');
            }
            if ($this->exists($pageId)) {
                throw new PagePackageException("Page '{$pageId}' already exists; import without keeping ids.");
            }
        } else {
            $nodes = [];
            $working = self::renumber($working, $nodes);
            foreach ($revisions as $index => $revision) {
                $revisions[$index]['payload']['blocks'] = self::renumber($revision['payload']['blocks'], $nodes);
                $revisions[$index]['id'] = null;
                $revisions[$index]['created_at'] = null;
            }
        }
        // Fail before any file is written
        TreeValidator::make()->validate(['blocks' => $working]);

        $created = [];
        $pageCreated = null;
        try {
            $media = [];
            foreach ($manifest['media'] as $key => $entry) {
                $media[$key] = $this->importMedia($reader, (string) $key, $entry, $options, $created);
            }

            $working = $this->rewriteImport($working, $media, PackageLayout::TREE);
            foreach ($revisions as $index => $revision) {
                $revisions[$index]['payload']['blocks'] = $this->rewriteImport($revision['payload']['blocks'], $media, $revision['file']);
            }

            $store = function () use ($source, $slug, $pageId, $working, $revisions, $published, $media, $options, &$pageCreated) {
                $page = $this->pages->create(array_filter(['id' => $pageId, 'title' => (string) ($source['title'] ?? $slug), 'slug' => $slug], fn ($value) => $value !== null));
                $pageCreated = $id = (string) $page['id'];
                $template = $this->attachTemplate($source['template'] ?? null, $id);

                $this->trees->saveTree($id, ['blocks' => $working], 0);
                if (!empty($source['seo']) && is_array($source['seo'])) {
                    $this->pages->setSeo($id, SEO::fromArray($source['seo']));
                }
                foreach ((array) ($source['metatags'] ?? []) as $tag) {
                    if (isset($tag['name'], $tag['content']) && is_string($tag['name']) && is_string($tag['content'])) {
                        $this->pages->setMetatag($id, $tag['name'], $tag['content']);
                    }
                }

                $servedId = null;
                foreach ($revisions as $revision) {
                    $payload = $revision['payload'];
                    if ($revision['published']) {
                        // Served to visitors: valid now, like a save
                        $payload['blocks'] = TreeValidator::make()->validate(['blocks' => $payload['blocks']]);
                    }
                    $payload['page'] = array_merge((array) ($payload['page'] ?? []), ['id' => $id, 'slug' => $slug]);
                    $payload['template'] = $template;
                    $stored = $this->revisions->insert(self::TYPE, $id, [
                        'id' => $revision['id'],
                        'payload' => $payload,
                        'tree_version' => $revision['tree_version'],
                        'created_by' => $revision['created_by'],
                        'created_at' => $revision['created_at'],
                    ]);
                    if ($revision['published']) {
                        $servedId = (string) $stored['id'];
                    }
                }
                if ($published !== null && $servedId !== null) {
                    $this->pages->setPublication($id, PublishState::Published, $servedId);
                }
                if (is_int($source['tree_version'] ?? null) && $source['tree_version'] > 0) {
                    $this->pages->setTreeVersion($id, $source['tree_version']);
                }

                $page = $this->pages->find($id);
                if ($options->beforeStoreHook !== null) {
                    ($options->beforeStoreHook)($page, $media);
                }
                return $page;
            };

            $page = $this->usesMongo() ? $store() : (new SqlPage())->getConnection()->transaction($store);
        } catch (Throwable $e) {
            $this->undo($this->usesMongo() ? $pageCreated : null, $created);
            throw $e;
        }

        if (!empty($page['published_revision_id'])) {
            $this->events->dispatch(new PagePublished((string) $page['id'], (string) $page['slug'], (string) $page['published_revision_id']));
        }
        $this->events->dispatch(new PagePackageImported($page, $manifest));
        return $page;
    }

    /**
     * Upgrade the configs of a tree to the installed widget versions,
     * check every media reference is marked and give each media a key.
     */
    private function prepareExport(array $blocks, string $file, ExportState $export): array
    {
        return MediaReferences::eachWidget(PageTree::upgrade($blocks), function (array $instance, string $path) use ($file, $export) {
            $name = (string) ($instance['widget'] ?? '');
            $definition = $this->widgets->get($name)
                ?? throw new PagePackageException("Widget '{$name}' of node {$instance['id']} in {$file} is not registered.");
            $export->widgets[$name] = $definition->version;

            $config = $instance['config'] ?? [];
            $allowed = array_merge(
                MediaReferences::marked($this->widgets->schema($name), $config),
                array_map('strval', $definition->mediaReferences(is_array($config) ? $config : [])),
            );
            $instance['config'] = MediaReferences::rewrite($config, function (array $reference, string $at) use ($instance, $name, $path, $file, $allowed, $export) {
                $where = "node {$instance['id']} (widget '{$name}') at {$path}/config{$at} in {$file}";
                if (!in_array($at, $allowed, true)) {
                    throw new PagePackageException("Unmarked media reference: {$where}. Build the field with Schema::media(), mark it \"x-lpb-media\": true, or return its path from mediaReferences().");
                }
                return ['$media' => $this->mediaKey($reference['$media'], $where, $export)] + (isset($reference['part']) ? ['part' => $reference['part']] : []);
            });
            return $instance;
        });
    }

    private function exportRevision(array $revision, string $file, ExportState $export): array
    {
        $payload = (array) $revision['payload'];
        $payload['blocks'] = $this->prepareExport((array) ($payload['blocks'] ?? []), $file, $export);

        return [
            'id' => (string) $revision['id'],
            'tree_version' => (int) ($revision['tree_version'] ?? 0),
            'created_by' => $revision['created_by'] ?? null,
            'created_at' => empty($revision['created_at']) ? null : Carbon::parse($revision['created_at'])->utc()->format('Y-m-d\TH:i:s\Z'),
            'payload' => self::plain($payload),
        ];
    }

    private function mediaKey(int|string $id, string $where, ExportState $export): string
    {
        if (isset($export->keys[(string) $id])) {
            return $export->keys[(string) $id];
        }
        try {
            $record = $this->media->find($id);
        } catch (Throwable) {
            $record = null;
        }
        if ($record === null) {
            throw new PagePackageException("Media {$id} referenced by {$where} does not exist.");
        }
        if ($export->options->mediaFilter !== null && !($export->options->mediaFilter)($record)) {
            throw new PagePackageException("Media {$id} referenced by {$where} is left out by the media filter.");
        }

        $key = 'm' . (count($export->keys) + 1);
        $export->records[$key] = $record;
        return $export->keys[(string) $id] = $key;
    }

    private function writeMedia(PackageWriter $writer, string $key, array $record): array
    {
        $contents = $this->storage->contents($record) ?? throw new PagePackageException("The file of media {$record['id']} is missing.");
        $file = $writer->put(PackageLayout::mediaFile($key), $contents);

        $parts = [];
        foreach ($this->parts->all($record['id']) as $part) {
            $bytes = $this->storage->partContents($record, $part) ?? throw new PagePackageException("Part '{$part['name']}' of media {$record['id']} is missing.");
            $writer->put(PackageLayout::partFile($key, $part['name'], pathinfo((string) $part['path'], PATHINFO_EXTENSION) ?: 'bin'), $bytes);
            $parts[] = $part['name'];
        }

        return [
            'filename' => $record['filename'],
            'mime_type' => $record['mime_type'],
            'size' => $file['size'],
            'sha256' => $file['sha256'],
            'meta' => self::plain($record['meta'] ?? []) ?: new \stdClass(),
            'collection' => $record['collection'] ?? null,
            'parts' => $parts,
        ];
    }

    /**
     * Refuse widgets that are missing or newer than the installed ones.
     */
    private function assertWidgets(array $widgets): void
    {
        foreach ($widgets as $name => $version) {
            $definition = $this->widgets->get((string) $name)
                ?? throw new PagePackageException("The package uses widget '{$name}', which is not installed.");
            if ($version > $definition->version) {
                throw new PagePackageException("The package uses widget '{$name}' version {$version}, newer than the installed version {$definition->version}.");
            }
        }
    }

    /**
     * Check each node's widget and upgrade older configs (ADR 13).
     */
    private function prepareImport(array $blocks, string $file): array
    {
        return MediaReferences::eachWidget($blocks, function (mixed $instance, string $path) use ($file) {
            if (!is_array($instance)) {
                throw new PagePackageException("Invalid widget instance at {$path} in {$file}.");
            }
            $name = (string) ($instance['widget'] ?? '');
            $version = (int) ($instance['schema_version'] ?? 1);
            $definition = $this->widgets->get($name)
                ?? throw new PagePackageException("Node " . ($instance['id'] ?? '?') . " in {$file} uses widget '{$name}', which is not installed.");
            if ($version > $definition->version) {
                throw new PagePackageException("Node " . ($instance['id'] ?? '?') . " in {$file} uses widget '{$name}' version {$version}, newer than the installed version {$definition->version}.");
            }
            [$instance['config'], $instance['schema_version']] = $this->widgets->upgrade($name, is_array($instance['config'] ?? null) ? $instance['config'] : [], $version);
            return $instance;
        });
    }

    /**
     * @return array{id: string|null, file: string, published: bool, tree_version: int, created_by: string|null, created_at: string|null, payload: array}
     */
    private function revisionFrom(array $revision, string $file, bool $published): array
    {
        $payload = $revision['payload'] ?? null;
        if (!is_array($payload)) {
            throw new PagePackageException("{$file} has no payload.");
        }
        $payload['blocks'] = $this->prepareImport(self::blocks($payload, $file), $file);

        return [
            'id' => isset($revision['id']) ? (string) $revision['id'] : null,
            'file' => $file,
            'published' => $published,
            'tree_version' => (int) ($revision['tree_version'] ?? 0),
            'created_by' => isset($revision['created_by']) ? (string) $revision['created_by'] : null,
            'created_at' => isset($revision['created_at']) ? (string) $revision['created_at'] : null,
            'payload' => $payload,
        ];
    }

    /**
     * Store one media item of the package, or reuse an identical one.
     *
     * @param array $created Records written by this import, for cleanup
     */
    private function importMedia(PackageReader $reader, string $key, array $entry, ImportOptions $options, array &$created): array
    {
        $contents = $reader->bytes(PackageLayout::mediaFile($key));
        $parts = array_values(array_map('strval', (array) ($entry['parts'] ?? [])));
        foreach ($parts as $name) {
            if ($reader->names("media/{$key}/parts/{$name}.") === []) {
                throw new PagePackageException("Part '{$name}' of media {$key} is missing from the package.");
            }
        }

        if ($options->reuseMedia) {
            $same = $this->storage->findSame((string) $entry['sha256'], strlen($contents), (string) ($entry['mime_type'] ?? ''), $parts);
            if ($same !== null) {
                return $same;
            }
        }

        $record = $this->storage->storeContents((string) $entry['filename'], $contents, [
            'meta' => (array) ($entry['meta'] ?? []),
            'collection' => is_string($entry['collection'] ?? null) ? $entry['collection'] : null,
        ], $parts);
        $created[] = $record;
        return $record;
    }

    /**
     * Package keys back to media ids.
     *
     * @param array<string, array> $media Records by key
     */
    private function rewriteImport(array $blocks, array $media, string $file): array
    {
        return MediaReferences::eachWidget($blocks, function (array $instance, string $path) use ($media, $file) {
            $instance['config'] = MediaReferences::rewrite($instance['config'] ?? [], function (array $reference, string $at) use ($media, $instance, $path, $file) {
                $key = $reference['$media'];
                if (!is_string($key) || !isset($media[$key])) {
                    throw new PagePackageException("Unknown media key " . json_encode($key) . " at node {$instance['id']}, {$path}/config{$at} in {$file}.");
                }
                return ['$media' => $media[$key]['id']] + (isset($reference['part']) ? ['part' => $reference['part']] : []);
            });
            return $instance;
        });
    }

    /**
     * New ULIDs for every node; the same old id gets the same new id in
     * every tree, so revisions and the working tree still match.
     *
     * @param array<string, string> $map
     */
    private static function renumber(array $blocks, array &$map): array
    {
        foreach ($blocks as $index => $block) {
            if (!is_array($block)) {
                continue;
            }
            if (isset($block['id']) && is_string($block['id'])) {
                $block['id'] = $map[strtoupper($block['id'])] ??= Ulid::generate();
            }
            foreach ((array) ($block['widgets'] ?? []) as $w => $instance) {
                if (is_array($instance) && isset($instance['id']) && is_string($instance['id'])) {
                    $block['widgets'][$w]['id'] = $map[strtoupper($instance['id'])] ??= Ulid::generate();
                }
            }
            $block['children'] = self::renumber((array) ($block['children'] ?? []), $map);
            $blocks[$index] = $block;
        }
        return $blocks;
    }

    private function attachTemplate(mixed $slug, string $pageId): ?array
    {
        if (!is_string($slug) || $slug === '') {
            return null;
        }
        $template = $this->templates->findBySlug($slug);
        if ($template === null || !$this->templates->attachToPage($template['id'], $pageId)) {
            return null;
        }
        return ['id' => (string) $template['id'], 'slug' => $template['slug']];
    }

    /**
     * Remove what a failed import wrote outside a transaction.
     *
     * @param string|null $pageId A page to delete (MongoDB)
     * @param array $media Media records to delete
     */
    private function undo(?string $pageId, array $media): void
    {
        if ($pageId !== null) {
            try {
                $this->revisions->prune(self::TYPE, $pageId, 0);
                $this->pages->delete($pageId);
            } catch (Throwable) {
                // Keep the original error
            }
        }
        foreach ($media as $record) {
            try {
                $this->storage->delete($record['id']);
            } catch (Throwable) {
                // Keep the original error
            }
        }
    }

    private function page(string $id): array
    {
        return $this->pages->find($id) ?? throw new RecordNotFoundException("Page '{$id}' not found.");
    }

    private function exists(string $id): bool
    {
        try {
            return $this->pages->find($id) !== null;
        } catch (Throwable) {
            return false;
        }
    }

    private function usesMongo(): bool
    {
        return in_array(config('laravel-page-builder.database_driver', 'sql'), ['mongodb', 'mongo'], true);
    }

    private static function blocks(array $tree, string $file): array
    {
        $blocks = $tree['blocks'] ?? null;
        if (!is_array($blocks) || !array_is_list($blocks)) {
            throw new PagePackageException("{$file} has no blocks.");
        }
        return $blocks;
    }

    private static function status(array $page): PublishState
    {
        $status = $page['status'] ?? PublishState::Draft;
        return $status instanceof PublishState ? $status : (PublishState::tryFrom((string) $status) ?? PublishState::Draft);
    }

    /**
     * Plain JSON data (value objects and models serialised).
     */
    private static function plain(mixed $value): mixed
    {
        return $value === null ? null : json_decode(json_encode($value, JSON_THROW_ON_ERROR), true);
    }

    /**
     * Most bytes of a package: limits.max_package_mb.
     */
    public static function maxBytes(): int
    {
        return max(1, (int) config('laravel-page-builder.limits.max_package_mb', 200)) * 1024 * 1024;
    }

    /**
     * The installed lpb version, as written in manifests.
     */
    public static function version(): string
    {
        try {
            if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('andmarruda/lpb')) {
                return InstalledVersions::getPrettyVersion('andmarruda/lpb') ?? 'dev';
            }
        } catch (Throwable) {
            // Not installed through Composer
        }
        return 'dev';
    }

    private static function temporaryPath(string $slug): string
    {
        $base = sys_get_temp_dir() . '/lpb-' . ($slug !== '' ? $slug : 'page') . '-' . bin2hex(random_bytes(6));
        return class_exists(ZipArchive::class) ? "{$base}.zip" : $base;
    }
}
