<?php
namespace Andmarruda\Lpb\Locales;

use Andmarruda\Lpb\Contracts\PageLocaleRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageTreeRepositoryInterface;
use Andmarruda\Lpb\Contracts\RevisionRepositoryInterface;
use Andmarruda\Lpb\Events\PagePublished;
use Andmarruda\Lpb\Events\PageSlugChanged;
use Andmarruda\Lpb\Events\PageUnpublished;
use Andmarruda\Lpb\Exceptions\InvalidStateTransitionException;
use Andmarruda\Lpb\Exceptions\InvalidValueException;
use Andmarruda\Lpb\Exceptions\MissingTranslationsException;
use Andmarruda\Lpb\Exceptions\RecordNotFoundException;
use Andmarruda\Lpb\Exceptions\TranslationsVersionConflictException;
use Andmarruda\Lpb\Exceptions\TreeValidationException;
use Andmarruda\Lpb\Packages\MediaReferences;
use Andmarruda\Lpb\Validation\JsonPointer;
use Andmarruda\Lpb\Validation\TreeValidator;
use Andmarruda\Lpb\ValueObjects\PublishState;
use Andmarruda\Lpb\ValueObjects\SEO;
use Andmarruda\Lpb\ValueObjects\Slug;
use Andmarruda\Lpb\Widgets\WidgetRegistry;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Language versions of a page (ADR 22): one tree in the page's own
 * language, and for every other language a slug, title, SEO and the
 * translations of the tree's translatable fields.
 *
 *     $locales->save($pageId, 'en', ['slug' => 'services']);
 *     $locales->patchTranslations($pageId, 'en', 0, ['01JC…:/title' => 'Emergency in minutes']);
 *     $locales->report($pageId, 'en');   // missing, stale and ok fields
 *     $locales->publish($pageId, 'en');  // a revision with the translations applied
 *
 * Each language is published on its own. Publishing the page's own
 * language again does not republish the others: they report
 * layout_changed until the host republishes them.
 */
class PageLocales
{
    public const POLICIES = ['fallback', 'block'];

    private const TYPE = PageRepositoryInterface::REVISION_TYPE;

    private const MAX_RETRIES = 3;

    public function __construct(
        private PageRepositoryInterface $pages,
        private PageTreeRepositoryInterface $trees,
        private PageLocaleRepositoryInterface $locales,
        private RevisionRepositoryInterface $revisions,
        private WidgetRegistry $widgets,
        private Dispatcher $events,
    ) {
    }

    /**
     * The language versions of a page with their state.
     *
     * @return array<int, array>
     */
    public function all(string $pageId): array
    {
        $page = $this->page($pageId);
        return array_map(fn (array $row) => $this->state($page, $row), $this->locales->forPage($pageId));
    }

    /**
     * One language version with its state, or null.
     */
    public function find(string $pageId, string $locale): ?array
    {
        $page = $this->page($pageId);
        $row = $this->locales->find($pageId, Locale::normalize($locale));
        return $row === null ? null : $this->state($page, $row);
    }

    /**
     * Create a language version or update its slug, title, SEO and
     * missing-translation policy (fallback or block). A new version needs
     * a slug; slugs are unique per language.
     *
     * @param string $pageId
     * @param string $locale
     * @param array $fields slug, title (null for the page's), seo (null for the page's), missing_policy
     * @return array The version with its state
     */
    public function save(string $pageId, string $locale, array $fields): array
    {
        $page = $this->page($pageId);
        $locale = $this->translationLocale($page, $locale);
        $existing = $this->locales->find($pageId, $locale);

        $data = [];
        if (array_key_exists('slug', $fields) || $existing === null) {
            if (!is_string($fields['slug'] ?? null)) {
                throw new InvalidValueException('A new language version needs a slug.');
            }
            $data['slug'] = Slug::from($fields['slug'])->value();
            $this->assertSlugFree($locale, $data['slug'], $pageId, true);
        }
        if (array_key_exists('title', $fields)) {
            if ($fields['title'] !== null && (!is_string($fields['title']) || trim($fields['title']) === '')) {
                throw new InvalidValueException('title must be a non-empty string, or null for the page title.');
            }
            $data['title'] = $fields['title'];
        }
        if (array_key_exists('seo', $fields)) {
            $seo = $fields['seo'] === null ? [] : SEO::fromArray((array) $fields['seo'])->toArray();
            $data['seo'] = $seo === [] ? null : $seo;
        }
        if (array_key_exists('missing_policy', $fields)) {
            if (!in_array($fields['missing_policy'], self::POLICIES, true)) {
                throw new InvalidValueException('missing_policy must be one of: ' . implode(', ', self::POLICIES) . '.');
            }
            $data['missing_policy'] = $fields['missing_policy'];
        }

        $row = $this->locales->save($pageId, $locale, $data);
        if ($existing !== null && $existing['slug'] !== $row['slug']) {
            $this->events->dispatch(new PageSlugChanged($pageId, $existing['slug'], $row['slug'], $locale, true));
        }
        return $this->state($page, $row);
    }

    /**
     * Delete a language version; a published one stops being served.
     */
    public function delete(string $pageId, string $locale, ?string $by = null): bool
    {
        $page = $this->page($pageId);
        $locale = $this->translationLocale($page, $locale);
        $row = $this->locales->find($pageId, $locale);
        if ($row === null || !$this->locales->delete($pageId, $locale)) {
            return false;
        }
        if ($row['status'] === PublishState::Published->value) {
            $this->events->dispatch(new PageUnpublished($pageId, $row['slug'], null, $by, $locale, true));
        }
        return true;
    }

    /**
     * The translations of a language version.
     *
     * @return array{locale: string, translations_version: int, translations: array<string, mixed>}
     */
    public function translations(string $pageId, string $locale): array
    {
        $row = $this->row($pageId, $locale);
        return [
            'locale' => $row['locale'],
            'translations_version' => $row['translations_version'],
            'translations' => Translations::values($row['translations']),
        ];
    }

    /**
     * Set and remove translations. Only fields marked translatable in the
     * page's tree are accepted; every value is checked against the
     * widget's schema as if it were in the config.
     *
     * @param string $pageId
     * @param string $locale
     * @param int $expectedVersion The translations_version the client edited
     * @param array<string, mixed> $set Values by key ("<node id>:<json pointer>")
     * @param string[] $unset Keys
     * @return array{locale: string, translations_version: int, translations: array<string, mixed>}
     * @throws TreeValidationException With paths /set/<key>
     * @throws TranslationsVersionConflictException
     */
    public function patchTranslations(string $pageId, string $locale, int $expectedVersion, array $set, array $unset = []): array
    {
        $row = $this->row($pageId, $locale);
        $tree = $this->trees->getWorkingTree($pageId) ?? throw new RecordNotFoundException("Page '{$pageId}' not found.");
        $entries = $this->check($tree['blocks'], $set, fn (string $key) => JsonPointer::append('/set', $key));

        $translations = $row['translations'];
        foreach ($unset as $key) {
            unset($translations[Translations::normalizeKey($key) ?? (string) $key]);
        }
        $translations = array_merge($translations, $entries);

        $this->locales->saveTranslations($pageId, $row['locale'], $translations, $expectedVersion);
        return $this->translations($pageId, $row['locale']);
    }

    /**
     * Every translatable field of the tree in one language: missing,
     * stale (the default text changed after the translation was saved) or
     * ok, with the default text for the first two. Also lists
     * translations whose field is gone (orphans) and string fields no
     * widget marks either way (warnings).
     */
    public function report(string $pageId, string $locale): array
    {
        $row = $this->row($pageId, $locale);
        $tree = $this->trees->getWorkingTree($pageId) ?? throw new RecordNotFoundException("Page '{$pageId}' not found.");

        $summary = ['missing' => 0, 'stale' => 0, 'ok' => 0];
        $fields = [];
        $known = TranslatableFields::ofTree($tree['blocks'], $this->widgets);
        foreach ($known as $key => $field) {
            $translation = $row['translations'][$key] ?? null;
            $state = $translation === null ? 'missing' : ($translation['source'] === Translations::hash($field['source']) ? 'ok' : 'stale');
            $summary[$state]++;

            $item = ['key' => $key, 'node' => $field['node'], 'widget' => $field['widget'], 'path' => $field['path'], 'state' => $state];
            if ($state !== 'ok') {
                $item['source'] = $field['source'];
            }
            if ($translation !== null) {
                $item['value'] = $translation['value'];
            }
            $fields[] = $item;
        }

        $warnings = [];
        MediaReferences::eachWidget($tree['blocks'], function (array $instance) use (&$warnings) {
            $name = (string) ($instance['widget'] ?? '');
            if ($this->widgets->has($name) && isset($instance['id'])) {
                foreach (TranslatableFields::unmarked($this->widgets->schema($name), $instance['config'] ?? []) as $path) {
                    $warnings[] = [
                        'key' => Translations::key((string) $instance['id'], $path),
                        'node' => TranslatableFields::node((string) $instance['id']),
                        'widget' => $name,
                        'path' => $path,
                        'message' => "String field of widget '{$name}' is not marked translatable; mark it ->translatable(), or ->translatable(false) when it is not text.",
                    ];
                }
            }
            return $instance;
        });

        return [
            'locale' => $row['locale'],
            'missing_policy' => $row['missing_policy'],
            'translations_version' => $row['translations_version'],
            'tree_version' => (int) $tree['tree_version'],
            'summary' => $summary,
            'fields' => $fields,
            'orphans' => array_values(array_diff(array_keys($row['translations']), array_keys($known))),
            'warnings' => $warnings,
        ];
    }

    /**
     * Publish a language version: a revision of the working tree with the
     * translations applied, the version's slug, title and SEO. With the
     * block policy, a missing or stale translation refuses the publish.
     *
     * @return array The new revision
     * @throws MissingTranslationsException
     * @throws InvalidStateTransitionException When the page is archived
     */
    public function publish(string $pageId, string $locale, ?string $by = null): array
    {
        $page = $this->page($pageId);
        if (self::status($page) === PublishState::Archived) {
            throw new InvalidStateTransitionException('Unarchive the page before publishing a language version.');
        }
        $row = $this->row($pageId, $locale);
        $tree = $this->trees->getWorkingTree($pageId) ?? throw new RecordNotFoundException("Page '{$pageId}' not found.");

        $applied = Translations::apply($tree['blocks'], $row['translations'], $this->widgets);
        // block publishes only translations that are there and up to date
        if ($row['missing_policy'] === 'block' && ($applied['missing'] !== [] || $applied['stale'] !== [])) {
            throw new MissingTranslationsException($row['locale'], array_merge($applied['missing'], $applied['stale']));
        }
        // Served to visitors: valid now, like a save
        TreeValidator::make()->validate(['blocks' => $applied['blocks']]);

        $snapshot = $tree;
        $snapshot['blocks'] = $applied['blocks'];
        $snapshot['page']['slug'] = $row['slug'];
        $snapshot['page']['title'] = $row['title'] ?? $tree['page']['title'];
        $snapshot['page']['seo'] = $row['seo'] ?? ($tree['page']['seo'] ?? null);
        $snapshot['locale'] = $row['locale'];
        $snapshot['dir'] = Locale::dir($row['locale']);

        $revision = $this->revisions->record(self::TYPE, $pageId, $snapshot, (int) $tree['tree_version'], $by, $row['locale']);
        $revisionId = (string) $revision['id'];
        $this->locales->setPublication($pageId, $row['locale'], PublishState::Published, $revisionId, (int) $tree['tree_version'], $row['translations_version']);

        // Retention per language; protect what the version serves now
        $served = $this->locales->find($pageId, $row['locale'])['published_revision_id'] ?? $revisionId;
        $this->revisions->prune(self::TYPE, $pageId, max(1, (int) config('laravel-page-builder.revisions.keep', 3)), (string) $served, [$row['locale']]);

        $this->events->dispatch(new PagePublished($pageId, $row['slug'], $revisionId, $by, $row['locale'], true));
        return $revision;
    }

    /**
     * Stop serving a language version.
     */
    public function unpublish(string $pageId, string $locale, ?string $by = null): void
    {
        $row = $this->row($pageId, $locale);
        if ($row['status'] !== PublishState::Published->value) {
            throw new InvalidStateTransitionException("The '{$row['locale']}' version is not published.");
        }
        $this->locales->setPublication($pageId, $row['locale'], PublishState::Draft, null);
        $this->events->dispatch(new PageUnpublished($pageId, $row['slug'], null, $by, $row['locale'], true));
    }

    /**
     * Stop serving every language version, e.g. when the page is archived.
     */
    public function withdrawAll(string $pageId, ?string $by = null): void
    {
        foreach ($this->locales->forPage($pageId) as $row) {
            if ($row['status'] === PublishState::Published->value) {
                $this->locales->setPublication($pageId, $row['locale'], PublishState::Draft, null);
                $this->events->dispatch(new PageUnpublished($pageId, $row['slug'], null, $by, $row['locale'], true));
            }
        }
    }

    /**
     * Check the translate operations of a tree patch (ADR 19) against the
     * patched blocks, before anything is saved.
     *
     * @param string $pageId
     * @param array $blocks The patched blocks
     * @param array<int, array{locale: mixed, id: string, path: string, value: mixed}> $ops By index in the patch
     * @return array<string, array<string, array|null>> Entries by locale, then key; null removes the translation
     * @throws TreeValidationException At /ops/N
     */
    public function stage(string $pageId, array $blocks, array $ops): array
    {
        $page = $this->page($pageId);
        $staged = [];
        foreach ($ops as $index => $op) {
            $at = "/ops/{$index}";
            try {
                $locale = $this->translationLocale($page, is_string($op['locale'] ?? null) ? $op['locale'] : '');
                if ($this->locales->find($pageId, $locale) === null) {
                    throw new InvalidValueException("The page has no '{$locale}' version; create it with PUT .../locales/{$locale} first.");
                }
            } catch (InvalidValueException $e) {
                throw new TreeValidationException([['path' => $at, 'message' => $e->getMessage()]]);
            }
            $key = Translations::key($op['id'], $op['path']);
            $staged[$locale] ??= [];
            if ($op['value'] === null) {
                $staged[$locale][$key] = null;
                continue;
            }
            $staged[$locale] = array_merge($staged[$locale], $this->check($blocks, [$key => $op['value']], fn () => $at));
        }
        return $staged;
    }

    /**
     * Save staged translations, each language against its current
     * translations_version (retried when a concurrent save wins).
     *
     * @param array<string, array<string, array|null>> $staged From stage()
     * @return array<string, int> The new translations_version by locale
     */
    public function commit(string $pageId, array $staged): array
    {
        $versions = [];
        foreach ($staged as $locale => $entries) {
            for ($attempt = 1; ; $attempt++) {
                $row = $this->locales->find($pageId, $locale) ?? throw new RecordNotFoundException("Page '{$pageId}' has no '{$locale}' version.");
                $translations = $row['translations'];
                foreach ($entries as $key => $entry) {
                    if ($entry === null) {
                        unset($translations[$key]);
                    } else {
                        $translations[$key] = $entry;
                    }
                }
                try {
                    $versions[$locale] = $this->locales->saveTranslations($pageId, $locale, $translations, $row['translations_version'])['translations_version'];
                    break;
                } catch (TranslationsVersionConflictException $e) {
                    if ($attempt >= self::MAX_RETRIES) {
                        throw $e;
                    }
                }
            }
        }
        return $versions;
    }

    /**
     * Refuse a slug that another page or language version already uses in
     * the language.
     *
     * @param string $locale
     * @param string $slug
     * @param string|null $pageId The page being written
     * @param bool $translation Whether the slug is for a language version (else the page's own)
     * @throws InvalidValueException
     */
    public function assertSlugFree(string $locale, string $slug, ?string $pageId = null, bool $translation = false): void
    {
        $locale = Locale::normalize($locale);
        $page = $this->pages->findBySlug($slug, $locale);
        $row = $this->locales->findBySlug($locale, $slug);
        $samePage = fn (?string $id) => $pageId !== null && $id === $pageId;

        if (($page !== null && !($samePage((string) $page['id']) && !$translation))
            || ($row !== null && !($samePage($row['page_id']) && $translation))) {
            throw new InvalidValueException("Slug '{$slug}' is already used in '{$locale}'.");
        }
    }

    /**
     * Check translation values against the tree's translatable fields.
     *
     * @param array $blocks Nested blocks
     * @param array<string, mixed> $set Values by key
     * @param callable(string $key): string $path Error path of a key
     * @return array<string, array{value: mixed, source: string}> Entries by normalized key
     * @throws TreeValidationException
     */
    public function check(array $blocks, array $set, callable $path): array
    {
        $instances = [];
        MediaReferences::eachWidget($blocks, function (array $instance) use (&$instances) {
            if (isset($instance['id'])) {
                $instances[TranslatableFields::node((string) $instance['id'])] = $instance;
            }
            return $instance;
        });

        $entries = [];
        $errors = [];
        foreach ($set as $key => $value) {
            $at = $path((string) $key);
            $parsed = Translations::parse((string) $key);
            if ($parsed === null) {
                $errors[] = ['path' => $at, 'message' => 'A translation key is "<node id>:<json pointer>", such as "01JC…:/title".'];
                continue;
            }
            [$node, $pointer] = $parsed;
            $instance = $instances[$node] ?? null;
            $name = (string) ($instance['widget'] ?? '');
            if ($instance === null || !$this->widgets->has($name)) {
                $errors[] = ['path' => $at, 'message' => "Node {$node} is not a widget of the page."];
                continue;
            }

            $config = is_array($instance['config'] ?? null) ? $instance['config'] : [];
            $fields = TranslatableFields::paths($this->widgets->schema($name), $config);
            if (!array_key_exists($pointer, $fields)) {
                $errors[] = ['path' => $at, 'message' => "{$pointer} is not a translatable field of widget '{$name}'; layout changes go through the tree."];
                continue;
            }

            $source = $fields[$pointer];
            if (MediaReferences::isReference($source)) {
                $value = is_int($value) || is_string($value) ? ['$media' => $value] : $value;
                if (!MediaReferences::isReference($value)) {
                    $errors[] = ['path' => $at, 'message' => 'The translation of a media field is a media id or {"$media": id}.'];
                    continue;
                }
            } elseif (!is_string($value)) {
                $errors[] = ['path' => $at, 'message' => 'A translation is a string.'];
                continue;
            }

            [, , $problems] = $this->widgets->check($name, Translations::set($config, $pointer, $value), $instance['schema_version'] ?? null);
            $problems = array_filter($problems, fn (array $problem) => str_starts_with($problem['path'], '/config' . $pointer));
            if ($problems !== []) {
                foreach ($problems as $problem) {
                    $errors[] = ['path' => $at, 'message' => $problem['message']];
                }
                continue;
            }
            $entries[Translations::key($node, $pointer)] = ['value' => $value, 'source' => Translations::hash($source)];
        }

        if ($errors !== []) {
            throw new TreeValidationException($errors);
        }
        return $entries;
    }

    /**
     * State of a language version: its fields, layout_changed (the page's
     * tree changed since the version was last published) and
     * has_unpublished_changes.
     */
    public function state(array $page, array $row): array
    {
        $published = $row['status'] === PublishState::Published->value;
        $layoutChanged = $published && $row['published_tree_version'] !== (int) ($page['tree_version'] ?? 0);

        return [
            'locale' => $row['locale'],
            'slug' => $row['slug'],
            'title' => $row['title'],
            'seo' => $row['seo'],
            'dir' => Locale::dir($row['locale']),
            'missing_policy' => $row['missing_policy'],
            'status' => $row['status'],
            'published_revision_id' => $row['published_revision_id'],
            'translations_version' => $row['translations_version'],
            'layout_changed' => $layoutChanged,
            'has_unpublished_changes' => !$published || $layoutChanged || $row['published_translations_version'] !== $row['translations_version'],
        ];
    }

    private function row(string $pageId, string $locale): array
    {
        $page = $this->page($pageId);
        $locale = $this->translationLocale($page, $locale);
        return $this->locales->find($pageId, $locale) ?? throw new RecordNotFoundException("Page '{$pageId}' has no '{$locale}' version.");
    }

    /**
     * A normalized locale other than the page's own.
     */
    private function translationLocale(array $page, string $locale): string
    {
        $locale = Locale::normalize($locale);
        if ($locale === Locale::of($page)) {
            throw new InvalidValueException("'{$locale}' is the page's own language: edit the page and its tree instead.");
        }
        return $locale;
    }

    private function page(string $pageId): array
    {
        return $this->pages->find($pageId) ?? throw new RecordNotFoundException("Page '{$pageId}' not found.");
    }

    private static function status(array $page): PublishState
    {
        $status = $page['status'] ?? PublishState::Draft;
        return $status instanceof PublishState ? $status : (PublishState::tryFrom((string) $status) ?? PublishState::Draft);
    }
}
