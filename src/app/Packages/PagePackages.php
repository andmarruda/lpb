<?php
namespace Andmarruda\Lpb\Packages;

use Andmarruda\Lpb\Contracts\MediaPartRepositoryInterface;
use Andmarruda\Lpb\Contracts\MediaRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageLocaleRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageTreeRepositoryInterface;
use Andmarruda\Lpb\Contracts\RevisionRepositoryInterface;
use Andmarruda\Lpb\Contracts\TemplateRepositoryInterface;
use Andmarruda\Lpb\Events\PagePackageImported;
use Andmarruda\Lpb\Events\PagePublished;
use Andmarruda\Lpb\Exceptions\PagePackageException;
use Andmarruda\Lpb\Exceptions\InvalidValueException;
use Andmarruda\Lpb\Exceptions\RecordNotFoundException;
use Andmarruda\Lpb\Locales\Locale;
use Andmarruda\Lpb\Locales\PageLocales;
use Andmarruda\Lpb\Locales\TranslatableFields;
use Andmarruda\Lpb\Locales\Translations;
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
use Closure;
use Illuminate\Container\Container;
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
 * Language versions (ADR 22) travel as locales/<locale>.json, with their
 * translations (node ids rewritten with the tree's) and published revision.
 *
 * Media references in widget configs become package keys (m1, m2, ...) on
 * export and new media ids on import. A reference outside a field marked
 * "x-lpb-media" (Schema::media()) or a widget's mediaReferences() fails the
 * export with the node and path.
 */
class PagePackages
{
    private const TYPE = PageRepositoryInterface::REVISION_TYPE;

    /** Which existing media imports may reuse: the host's scope (Lpb::reusableMediaUsing). */
    private static ?Closure $reusableMedia = null;

    /**
     * @param callable(array $candidate, array $entry): bool|null $filter
     */
    public function reusableMediaUsing(?callable $filter): void
    {
        self::$reusableMedia = $filter === null ? null : Closure::fromCallable($filter);
    }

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
        private ?PageLocaleRepositoryInterface $locales = null,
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
        $locales = [];
        $rows = $this->localeRepository()?->forPage($pageId) ?? [];
        // Default values as stored and as packaged (media as keys), to carry up-to-date source hashes
        $sources = $rows === [] ? [] : [TranslatableFields::ofTree($tree['blocks'], $this->widgets), TranslatableFields::ofTree($blocks, $this->widgets)];
        foreach ($rows as $row) {
            $file = PackageLayout::localeFile($row['locale']);
            $locales[$file] = $this->exportLocale($page, $row, $file, $options, $export, $sources);
        }

        $writer = new PackageWriter(PackageFile::at($path ?? self::temporaryPath((string) $page['slug'])));
        try {
            $writer->json(PackageLayout::PAGE, [
                'id' => $pageId,
                'title' => $page['title'],
                'slug' => $page['slug'],
                'locale' => Locale::of($page),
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
            foreach ($locales as $file => $locale) {
                $writer->json($file, $locale);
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
            ] + ($locales === [] ? [] : ['locales' => array_column(array_values($locales), 'locale')]));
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
        $ownLocale = Locale::isValid($source['locale'] ?? null) ? Locale::normalize($source['locale']) : Locale::default();
        try {
            if ($this->pages->findBySlug($slug, $ownLocale)) {
                throw new InvalidValueException("Slug '{$slug}' is taken.");
            }
            $this->localeService()?->assertSlugFree($ownLocale, $slug);
        } catch (InvalidValueException) {
            throw new PagePackageException("Slug '{$slug}' is taken; import with another slug.");
        }
        $locales = $this->readLocales($reader, $ownLocale, $options);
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
                // Ids of the source installation's users mean nothing here
                $revisions[$index]['created_by'] = null;
            }
            foreach ($locales as $index => $locale) {
                $locales[$index]['translations'] = Translations::renumber($locale['translations'], $nodes);
                if ($locale['published'] !== null) {
                    $locales[$index]['published']['payload']['blocks'] = self::renumber($locale['published']['payload']['blocks'], $nodes);
                    $locales[$index]['published']['id'] = null;
                    $locales[$index]['published']['created_at'] = null;
                    $locales[$index]['published']['created_by'] = null;
                }
            }
        }
        // Fail before any file is written: the working tree, and every
        // revision, since rollback may serve any of them
        TreeValidator::make()->validate(['blocks' => $working]);
        foreach ($revisions as $revision) {
            self::validateRevision($revision['payload']['blocks'], $revision['file']);
        }
        foreach ($locales as $locale) {
            if ($locale['published'] !== null) {
                self::validateRevision($locale['published']['payload']['blocks'], $locale['file']);
            }
        }

        $created = [];
        $pageCreated = null;
        $inserted = [];
        try {
            $media = [];
            foreach ($manifest['media'] as $key => $entry) {
                $media[$key] = $this->importMedia($reader, (string) $key, $entry, $options, $created);
            }

            $packaged = $locales === [] ? [] : TranslatableFields::ofTree($working, $this->widgets);
            $working = $this->rewriteImport($working, $media, PackageLayout::TREE);
            $imported = $locales === [] ? [] : TranslatableFields::ofTree($working, $this->widgets);
            foreach ($revisions as $index => $revision) {
                $revisions[$index]['payload']['blocks'] = $this->rewriteImport($revision['payload']['blocks'], $media, $revision['file']);
            }
            foreach ($locales as $index => $locale) {
                $locales[$index]['translations'] = $this->rewriteTranslations($locale['translations'], $media, $locale['file']);
                foreach ($locales[$index]['translations'] as $key => $entry) {
                    $locales[$index]['translations'][$key]['source'] = self::carrySource($entry['source'], (string) $key, $packaged, $imported);
                }
                if ($locale['published'] !== null) {
                    $locales[$index]['published']['payload']['blocks'] = $this->rewriteImport($locale['published']['payload']['blocks'], $media, $locale['file']);
                }
            }

            $store = function () use ($source, $slug, $ownLocale, $pageId, $working, $revisions, $published, $locales, $media, $options, &$pageCreated, &$inserted) {
                $page = $this->pages->create(array_filter(['id' => $pageId, 'title' => (string) ($source['title'] ?? $slug), 'slug' => $slug, 'locale' => $ownLocale], fn ($value) => $value !== null));
                $pageCreated = $id = (string) $page['id'];

                // The tree first: attaching a template moves tree_version
                $this->trees->saveTree($id, ['blocks' => $working], 0);
                $this->attachTemplate($source['template'] ?? null, $id);
                if (!empty($source['seo']) && is_array($source['seo'])) {
                    $this->pages->setSeo($id, SEO::fromArray($source['seo']));
                }
                foreach ((array) ($source['metatags'] ?? []) as $tag) {
                    if (isset($tag['name'], $tag['content']) && is_string($tag['name']) && is_string($tag['content'])) {
                        $this->pages->setMetatag($id, $tag['name'], $tag['content']);
                    }
                }

                // Revisions keep only their blocks from the package; the page
                // part comes from the page as stored, as a publish builds it
                $base = $this->trees->getWorkingTree($id);
                $servedId = null;
                foreach ($revisions as $revision) {
                    $payload = self::payload($base, $revision, $ownLocale);
                    $stored = $this->revisions->insert(self::TYPE, $id, [
                        'id' => $revision['id'],
                        'payload' => $payload,
                        'tree_version' => $revision['tree_version'],
                        'created_by' => $revision['created_by'],
                        'created_at' => $revision['created_at'],
                    ]);
                    $inserted[] = (string) $stored['id'];
                    if ($revision['published']) {
                        $servedId = (string) $stored['id'];
                    }
                }
                if ($published !== null && $servedId !== null) {
                    $this->pages->setPublication($id, PublishState::Published, $servedId);
                }
                $this->storeLocales($id, $base, $locales, $inserted);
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
            $this->undo($this->usesMongo() ? $pageCreated : null, $this->usesMongo() ? $inserted : [], $created);
            throw $e;
        }

        if (!empty($page['published_revision_id'])) {
            $this->events->dispatch(new PagePublished((string) $page['id'], (string) $page['slug'], (string) $page['published_revision_id'], null, Locale::of($page)));
        }
        foreach ($this->localeRepository()?->forPage((string) $page['id']) ?? [] as $row) {
            if ($row['status'] === PublishState::Published->value && !empty($row['published_revision_id'])) {
                $this->events->dispatch(new PagePublished((string) $page['id'], $row['slug'], (string) $row['published_revision_id'], null, $row['locale'], true));
            }
        }
        $this->events->dispatch(new PagePackageImported($page, $manifest));
        return $page;
    }

    /**
     * Upgrade the configs of a tree to the installed widget versions,
     * check every media reference is marked and give each media a key.
     *
     * A revision is exported as delivery serves it ($served): widgets no
     * longer registered are left out and references to deleted media are
     * removed. The
     * working tree must be whole, since it is what editors see.
     */
    private function prepareExport(array $blocks, string $file, ExportState $export, bool $served = false): array
    {
        return MediaReferences::eachWidget(PageTree::upgrade($blocks), function (array $instance, string $path) use ($file, $export, $served) {
            $name = (string) ($instance['widget'] ?? '');
            $definition = $this->widgets->get($name);
            if ($definition === null && $served) {
                return null;
            }
            $definition ?? throw new PagePackageException("Widget '{$name}' of node {$instance['id']} in {$file} is not registered.");
            $export->widgets[$name] = $definition->version;

            $config = $instance['config'] ?? [];
            $allowed = array_merge(
                MediaReferences::marked($this->widgets->schema($name), $config),
                array_map('strval', $definition->mediaReferences(is_array($config) ? $config : [])),
            );
            $instance['config'] = MediaReferences::rewrite($config, function (array $reference, string $at) use ($instance, $name, $path, $file, $allowed, $export, $served) {
                $where = "node {$instance['id']} (widget '{$name}') at {$path}/config{$at} in {$file}";
                if (!in_array($at, $allowed, true)) {
                    throw new PagePackageException("Unmarked media reference: {$where}. Build the field with Schema::media(), mark it \"x-lpb-media\": true, or return its path from mediaReferences().");
                }
                $key = $this->mediaKey($reference['$media'], $where, $export, $served);
                return $key === null ? null : ['$media' => $key] + (isset($reference['part']) ? ['part' => $reference['part']] : []);
            });
            return $instance;
        });
    }

    private function exportRevision(array $revision, string $file, ExportState $export): array
    {
        $payload = (array) $revision['payload'];
        $payload['blocks'] = $this->prepareExport((array) ($payload['blocks'] ?? []), $file, $export, true);

        return [
            'id' => (string) $revision['id'],
            'tree_version' => (int) ($revision['tree_version'] ?? 0),
            'created_by' => $revision['created_by'] ?? null,
            'created_at' => empty($revision['created_at']) ? null : Carbon::parse($revision['created_at'])->utc()->format('Y-m-d\TH:i:s\Z'),
            'payload' => self::plain($payload),
        ];
    }

    /**
     * @param bool $orNull A deleted media gives null instead of failing
     */
    private function mediaKey(int|string $id, string $where, ExportState $export, bool $orNull = false): ?string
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
            if ($orNull) {
                return null;
            }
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
        // An image's parts are its variants: the importing site makes its own
        foreach ($record['mime_type'] === 'image/svg+xml' ? $this->parts->all($record['id']) : [] as $part) {
            $bytes = $this->storage->partContents($record, $part) ?? throw new PagePackageException("Part '{$part['name']}' of media {$record['id']} is missing.");
            $writer->put(PackageLayout::partFile($key, $part['name'], pathinfo((string) $part['path'], PATHINFO_EXTENSION) ?: 'bin'), $bytes);
            $parts[] = $part['name'];
        }

        return [
            'filename' => $record['filename'],
            'mime_type' => $record['mime_type'],
            'size' => $file['size'],
            'sha256' => $file['sha256'],
            'meta' => self::plain(array_diff_key((array) ($record['meta'] ?? []), ['variants' => true])) ?: new \stdClass(),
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
            $filter = $options->reusableMedia ?? self::$reusableMedia;
            $same = $this->storage->findSame((string) $entry['sha256'], strlen($contents), (string) ($entry['mime_type'] ?? ''), $parts, null,
                $filter === null ? null : fn (array $candidate): bool => (bool) $filter($candidate, $entry));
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

    /**
     * A language version for locales/<locale>.json: its fields,
     * translations (media references as package keys) and, unless working
     * only, its published revision.
     */
    private function exportLocale(array $page, array $row, string $file, ExportOptions $options, ExportState $export, array $sources): array
    {
        $translations = [];
        foreach ($row['translations'] as $key => $entry) {
            $value = MediaReferences::rewrite($entry['value'], fn (array $reference) => ['$media' => $this->mediaKey($reference['$media'], "translation {$key} in {$file}", $export)]
                + (isset($reference['part']) ? ['part' => $reference['part']] : []));
            $translations[] = ['key' => (string) $key, 'value' => $value, 'source' => self::carrySource($entry['source'], $key, ...$sources)];
        }

        $published = null;
        if (!$options->workingOnly && $row['status'] === PublishState::Published->value && !empty($row['published_revision_id'])
            && self::status($page) !== PublishState::Archived) {
            $revision = $this->revisions->findFor(self::TYPE, (string) $page['id'], (string) $row['published_revision_id']);
            $published = $revision === null ? null : $this->exportRevision($revision, $file, $export);
        }

        return [
            'locale' => $row['locale'],
            'slug' => $row['slug'],
            'title' => $row['title'],
            'seo' => $row['seo'],
            'missing_policy' => $row['missing_policy'],
            'status' => $published === null ? PublishState::Draft->value : PublishState::Published->value,
            'translations_version' => $row['translations_version'],
            'published_translations_version' => $published === null ? null : $row['published_translations_version'],
            'translations' => $translations,
            'published' => $published,
        ];
    }

    /**
     * The language versions of a package (ADR 22); a package without
     * locales/ has none.
     *
     * @return array<int, array{file: string, locale: string, fields: array, translations: array, published: array|null, in_sync: bool}>
     */
    private function readLocales(PackageReader $reader, string $ownLocale, ImportOptions $options): array
    {
        $slugs = [];
        foreach ($options->localeSlugs as $locale => $slug) {
            $slugs[Locale::isValid($locale) ? Locale::normalize($locale) : (string) $locale] = (string) $slug;
        }
        $locales = [];
        foreach ($reader->names(PackageLayout::LOCALES) as $file) {
            $data = $reader->json($file);
            if (!Locale::isValid($data['locale'] ?? null)) {
                throw new PagePackageException("{$file} has no valid locale.");
            }
            $locale = Locale::normalize($data['locale']);
            if ($locale === $ownLocale) {
                throw new PagePackageException("{$file} is the page's own language.");
            }
            try {
                $slug = Slug::from((string) ($slugs[$locale] ?? $data['slug'] ?? ''))->value();
                $this->localeService()?->assertSlugFree($locale, $slug);
            } catch (InvalidValueException $e) {
                throw new PagePackageException("{$file}: {$e->getMessage()} Import with another slug for '{$locale}'.");
            }

            $translations = [];
            foreach ((array) ($data['translations'] ?? []) as $entry) {
                $key = Translations::normalizeKey($entry['key'] ?? null);
                if ($key === null || !is_array($entry) || !array_key_exists('value', $entry)) {
                    throw new PagePackageException("{$file} has an invalid translation.");
                }
                $translations[$key] = ['value' => $entry['value'], 'source' => (string) ($entry['source'] ?? '')];
            }

            $published = null;
            if (!$options->draft && is_array($data['published'] ?? null)) {
                $published = $this->revisionFrom($data['published'], $file, true);
            }

            $locales[] = [
                'file' => $file,
                'locale' => $locale,
                'fields' => [
                    'slug' => $slug,
                    'title' => is_string($data['title'] ?? null) ? $data['title'] : null,
                    'seo' => is_array($data['seo'] ?? null) && $data['seo'] !== [] ? SEO::fromArray($data['seo'])->toArray() : null,
                    'missing_policy' => in_array($data['missing_policy'] ?? null, PageLocales::POLICIES, true) ? $data['missing_policy'] : 'fallback',
                ],
                'translations' => $translations,
                'published' => $published,
                'in_sync' => ($data['published_translations_version'] ?? null) === ($data['translations_version'] ?? null),
            ];
        }
        return $locales;
    }

    /**
     * Package keys back to media ids in translation values.
     */
    private function rewriteTranslations(array $translations, array $media, string $file): array
    {
        foreach ($translations as $key => $entry) {
            $translations[$key]['value'] = MediaReferences::rewrite($entry['value'], function (array $reference) use ($media, $key, $file) {
                $mediaKey = $reference['$media'];
                if (!is_string($mediaKey) || !isset($media[$mediaKey])) {
                    throw new PagePackageException("Unknown media key " . json_encode($mediaKey) . " in translation {$key} in {$file}.");
                }
                return ['$media' => $media[$mediaKey]['id']] + (isset($reference['part']) ? ['part' => $reference['part']] : []);
            });
        }
        return $translations;
    }

    /**
     * Write the language versions of an imported page, with their
     * published revisions.
     */
    private function storeLocales(string $pageId, array $base, array $locales, array &$inserted): void
    {
        $repository = $this->localeRepository();
        if ($repository === null || $locales === []) {
            return;
        }
        foreach ($locales as $locale) {
            $repository->save($pageId, $locale['locale'], $locale['fields']);
            $row = $repository->saveTranslations($pageId, $locale['locale'], $locale['translations'], 0);
            if ($locale['published'] === null) {
                continue;
            }

            // As a language publish builds it: the page's fields, then the language's
            $payload = self::payload($base, $locale['published'], $locale['locale']);
            $payload['page']['slug'] = $locale['fields']['slug'];
            $payload['page']['title'] = $locale['fields']['title'] ?? $base['page']['title'];
            $payload['page']['seo'] = $locale['fields']['seo'] ?? ($base['page']['seo'] ?? null);
            $stored = $this->revisions->insert(self::TYPE, $pageId, [
                'id' => $locale['published']['id'],
                'locale' => $locale['locale'],
                'payload' => $payload,
                'tree_version' => $locale['published']['tree_version'],
                'created_by' => $locale['published']['created_by'],
                'created_at' => $locale['published']['created_at'],
            ]);
            $inserted[] = (string) $stored['id'];
            $repository->setPublication($pageId, $locale['locale'], PublishState::Published, (string) $stored['id'], $locale['published']['tree_version'],
                $locale['in_sync'] ? $row['translations_version'] : $row['translations_version'] - 1);
        }
    }

    private function localeRepository(): ?PageLocaleRepositoryInterface
    {
        if ($this->locales === null && Container::getInstance()->bound(PageLocaleRepositoryInterface::class)) {
            $this->locales = Container::getInstance()->make(PageLocaleRepositoryInterface::class);
        }
        return $this->locales;
    }

    private function localeService(): ?PageLocales
    {
        return $this->localeRepository() === null ? null : Container::getInstance()->make(PageLocales::class);
    }

    private function attachTemplate(mixed $slug, string $pageId): void
    {
        if (!is_string($slug) || $slug === '') {
            return;
        }
        $template = $this->templates->findBySlug($slug);
        if ($template !== null) {
            $this->templates->attachToPage($template['id'], $pageId);
        }
    }

    /**
     * A stored revision payload: the working snapshot of the imported page
     * (page fields, template) with the revision's validated blocks.
     */
    private static function payload(array $base, array $revision, string $locale): array
    {
        $payload = $base;
        $payload['blocks'] = TreeValidator::make()->validate(['blocks' => $revision['payload']['blocks']]);
        $payload['tree_version'] = $revision['tree_version'];
        $payload['locale'] = $locale;
        $payload['dir'] = Locale::dir($locale);
        return $payload;
    }

    /**
     * The source hash of a translation once its default value is written
     * another way (media ids as package keys, keys as new ids): carried over
     * only when it was up to date, so a stale translation stays stale.
     *
     * @param array<string, array{source: mixed}> $from Default values before
     * @param array<string, array{source: mixed}> $to The same values after
     */
    private static function carrySource(mixed $source, string $key, array $from = [], array $to = []): mixed
    {
        if (isset($from[$key], $to[$key]) && $source === Translations::hash($from[$key]['source'])) {
            return Translations::hash($to[$key]['source']);
        }
        return $source;
    }

    private static function validateRevision(array $blocks, string $file): void
    {
        try {
            TreeValidator::make()->validate(['blocks' => $blocks]);
        } catch (\Andmarruda\Lpb\Exceptions\TreeValidationException $e) {
            // Paths name the package file, e.g. revisions/0001.json/blocks/0
            throw new \Andmarruda\Lpb\Exceptions\TreeValidationException(array_map(fn (array $error) => ['path' => "{$file}{$error['path']}"] + $error, $e->errors()));
        }
    }

    /**
     * Remove what a failed import wrote outside a transaction.
     *
     * @param string|null $pageId A page to delete (MongoDB)
     * @param array<int, string> $revisionIds Revisions this import wrote (MongoDB); never others of the same page id
     * @param array $media Media records to delete
     */
    private function undo(?string $pageId, array $revisionIds, array $media): void
    {
        if ($pageId !== null) {
            try {
                $this->revisions->forget(self::TYPE, $pageId, $revisionIds);
                // Nobody heard of this page: no PageDeleted
                $this->pages->discard($pageId);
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
        self::assertShape($blocks, $file, '/blocks');
        return $blocks;
    }

    /**
     * Blocks are objects whose widgets and children are lists of objects:
     * anything else is refused here, before the tree is walked.
     */
    private static function assertShape(array $blocks, string $file, string $path): void
    {
        foreach ($blocks as $index => $block) {
            $at = "{$path}/{$index}";
            if (!is_array($block) || array_is_list($block) && $block !== []) {
                throw new PagePackageException("Invalid block at {$at} in {$file}.");
            }
            foreach (['widgets', 'children'] as $list) {
                if (!array_key_exists($list, $block)) {
                    continue;
                }
                if (!is_array($block[$list]) || !array_is_list($block[$list])) {
                    throw new PagePackageException("Invalid {$list} at {$at}/{$list} in {$file}.");
                }
            }
            foreach ($block['widgets'] ?? [] as $w => $instance) {
                if (!is_array($instance) || array_is_list($instance) && $instance !== []) {
                    throw new PagePackageException("Invalid widget instance at {$at}/widgets/{$w} in {$file}.");
                }
            }
            self::assertShape($block['children'] ?? [], $file, "{$at}/children");
        }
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
     * Whether importing the package (not as a draft) puts anything live: a
     * published revision of the page or of any language version.
     */
    public static function publishes(PackageFile $file): bool
    {
        $reader = new PackageReader($file, self::maxBytes());
        if ($reader->has(PackageLayout::PUBLISHED)) {
            return true;
        }
        foreach ($reader->names(PackageLayout::LOCALES) as $name) {
            if (is_array($reader->json($name)['published'] ?? null)) {
                return true;
            }
        }
        return false;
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
