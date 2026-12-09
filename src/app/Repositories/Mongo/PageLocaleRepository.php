<?php

namespace Andmarruda\Lpb\Repositories\Mongo;

use Andmarruda\Lpb\Contracts\PageLocaleRepositoryInterface;
use Andmarruda\Lpb\Exceptions\RecordNotFoundException;
use Andmarruda\Lpb\Exceptions\TranslationsVersionConflictException;
use Andmarruda\Lpb\Models\Mongo\Page;
use Andmarruda\Lpb\ValueObjects\PublishState;

/**
 * MongoDB implementation of language versions (ADR 22): the page
 * document's "locales" list, one embedded document per language. Every
 * write is a single update of the page document filtered on the element
 * (positional $), so translations_version is checked atomically.
 */
class PageLocaleRepository implements PageLocaleRepositoryInterface
{
    private const FIELDS = ['slug', 'title', 'seo', 'missing_policy'];

    public function __construct(protected Page $pages)
    {
    }

    public function forPage(string $pageId): array
    {
        $rows = array_map(fn (array $row) => $this->present($pageId, $row), $this->rows($this->pages->newQuery()->find($pageId)));
        usort($rows, fn (array $a, array $b) => strcmp($a['locale'], $b['locale']));
        return $rows;
    }

    public function find(string $pageId, string $locale): ?array
    {
        foreach ($this->rows($this->pages->newQuery()->find($pageId)) as $row) {
            if (($row['locale'] ?? null) === $locale) {
                return $this->present($pageId, $row);
            }
        }
        return null;
    }

    public function findBySlug(string $locale, string $slug): ?array
    {
        $page = $this->pages->newQuery()->where('locales', 'elemMatch', ['locale' => $locale, 'slug' => $slug])->first();
        if ($page === null) {
            return null;
        }
        foreach ($this->rows($page) as $row) {
            if (($row['locale'] ?? null) === $locale && ($row['slug'] ?? null) === $slug) {
                return $this->present((string) $page->getKey(), $row);
            }
        }
        return null;
    }

    public function save(string $pageId, string $locale, array $fields): array
    {
        $fields = array_intersect_key($fields, array_flip(self::FIELDS));
        if ($this->find($pageId, $locale) === null) {
            $this->pages->newQuery()->whereKey($pageId)->where('locales.locale', '!=', $locale)->push('locales', [[
                'locale' => $locale,
                'slug' => (string) ($fields['slug'] ?? ''),
                'title' => $fields['title'] ?? null,
                'seo' => $fields['seo'] ?? null,
                'missing_policy' => $fields['missing_policy'] ?? 'fallback',
                'status' => PublishState::Draft->value,
                'published_revision_id' => null,
                'published_tree_version' => null,
                'published_translations_version' => null,
                'translations' => [],
                'translations_version' => 0,
            ]]);
        } else {
            $set = [];
            foreach ($fields as $field => $value) {
                $set["locales.$.{$field}"] = $value;
            }
            $this->pages->newQuery()->whereKey($pageId)->where('locales.locale', $locale)
                ->update($set + ['$inc' => ['locales.$.translations_version' => 1]]);
        }

        return $this->find($pageId, $locale) ?? throw new RecordNotFoundException("Page '{$pageId}' not found.");
    }

    public function delete(string $pageId, string $locale): bool
    {
        if ($this->find($pageId, $locale) === null) {
            return false;
        }
        $this->pages->newQuery()->whereKey($pageId)->pull('locales', ['locale' => $locale]);
        return true;
    }

    public function saveTranslations(string $pageId, string $locale, array $translations, int $expectedVersion): array
    {
        $list = [];
        foreach ($translations as $key => $entry) {
            $list[] = ['key' => (string) $key, 'value' => $entry['value'], 'source' => (string) $entry['source']];
        }

        $updated = $this->pages->newQuery()
            ->whereKey($pageId)
            ->where('locales', 'elemMatch', ['locale' => $locale, 'translations_version' => $expectedVersion])
            ->update(['locales.$.translations' => $list, 'locales.$.translations_version' => $expectedVersion + 1]);

        if ($updated === 0) {
            $row = $this->find($pageId, $locale) ?? throw new RecordNotFoundException("Page '{$pageId}' has no '{$locale}' version.");
            throw new TranslationsVersionConflictException($row['translations_version'], $expectedVersion, $locale);
        }
        return $this->find($pageId, $locale);
    }

    public function setPublication(string $pageId, string $locale, PublishState $status, ?string $revisionId, ?int $treeVersion = null, ?int $translationsVersion = null): ?array
    {
        $this->pages->newQuery()->whereKey($pageId)->where('locales.locale', $locale)->update([
            'locales.$.status' => $status->value,
            'locales.$.published_revision_id' => $revisionId,
            'locales.$.published_tree_version' => $revisionId === null ? null : $treeVersion,
            'locales.$.published_translations_version' => $revisionId === null ? null : $translationsVersion,
        ]);
        return $this->find($pageId, $locale);
    }

    /**
     * @return array<int, array>
     */
    private function rows(?Page $page): array
    {
        return array_values(array_filter((array) ($page?->getAttribute('locales') ?? []), 'is_array'));
    }

    private function present(string $pageId, array $row): array
    {
        $translations = [];
        foreach ((array) ($row['translations'] ?? []) as $entry) {
            if (is_array($entry) && isset($entry['key'])) {
                $translations[(string) $entry['key']] = ['value' => $entry['value'] ?? null, 'source' => (string) ($entry['source'] ?? '')];
            }
        }

        return [
            'page_id' => $pageId,
            'locale' => (string) $row['locale'],
            'slug' => (string) ($row['slug'] ?? ''),
            'title' => $row['title'] ?? null,
            'seo' => !empty($row['seo']) && is_array($row['seo']) ? $row['seo'] : null,
            'missing_policy' => (string) ($row['missing_policy'] ?? 'fallback'),
            'status' => (string) ($row['status'] ?? PublishState::Draft->value),
            'published_revision_id' => isset($row['published_revision_id']) ? (string) $row['published_revision_id'] : null,
            'published_tree_version' => isset($row['published_tree_version']) ? (int) $row['published_tree_version'] : null,
            'published_translations_version' => isset($row['published_translations_version']) ? (int) $row['published_translations_version'] : null,
            'translations' => $translations,
            'translations_version' => (int) ($row['translations_version'] ?? 0),
        ];
    }
}
