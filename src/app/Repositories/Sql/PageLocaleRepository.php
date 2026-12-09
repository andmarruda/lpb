<?php

namespace Andmarruda\Lpb\Repositories\Sql;

use Andmarruda\Lpb\Contracts\PageLocaleRepositoryInterface;
use Andmarruda\Lpb\Exceptions\RecordNotFoundException;
use Andmarruda\Lpb\Exceptions\TranslationsVersionConflictException;
use Andmarruda\Lpb\Models\Sql\PageLocale;
use Andmarruda\Lpb\ValueObjects\PublishState;
use Illuminate\Support\Carbon;

/**
 * SQL implementation of language versions (ADR 22): one lpb_page_locales
 * row per language. Translations are stored as a list of {key, value,
 * source}, so no JSON object key order is relied on.
 */
class PageLocaleRepository implements PageLocaleRepositoryInterface
{
    public function __construct(protected PageLocale $model)
    {
    }

    public function forPage(string $pageId): array
    {
        return $this->model->newQuery()->where('page_id', $pageId)->orderBy('locale')->get()
            ->map(fn (PageLocale $row) => $this->present($row))->all();
    }

    public function find(string $pageId, string $locale): ?array
    {
        $row = $this->model->newQuery()->where('page_id', $pageId)->where('locale', $locale)->first();
        return $row ? $this->present($row) : null;
    }

    public function findBySlug(string $locale, string $slug): ?array
    {
        $row = $this->model->newQuery()->where('locale', $locale)->where('slug', $slug)->first();
        return $row ? $this->present($row) : null;
    }

    public function save(string $pageId, string $locale, array $fields): array
    {
        $fields = array_intersect_key($fields, array_flip(['slug', 'title', 'seo', 'missing_policy']));
        $row = $this->model->newQuery()->where('page_id', $pageId)->where('locale', $locale)->first();
        if ($row === null) {
            $row = $this->model->newInstance(['page_id' => $pageId, 'locale' => $locale] + $fields);
            $row->save();
            return $this->present($row->fresh());
        }

        $row->fill($fields);
        $row->save();
        // In the database, not from the value read: a concurrent PATCH keeps its bump
        $this->model->newQuery()->whereKey($row->getKey())->increment('translations_version');
        return $this->present($row->fresh());
    }

    public function delete(string $pageId, string $locale): bool
    {
        return $this->model->newQuery()->where('page_id', $pageId)->where('locale', $locale)->delete() > 0;
    }

    public function saveTranslations(string $pageId, string $locale, array $translations, int $expectedVersion): array
    {
        $list = [];
        foreach ($translations as $key => $entry) {
            $list[] = ['key' => (string) $key, 'value' => $entry['value'], 'source' => (string) $entry['source']];
        }

        $updated = $this->model->newQuery()
            ->where('page_id', $pageId)
            ->where('locale', $locale)
            ->where('translations_version', $expectedVersion)
            ->update([
                'translations' => json_encode($list, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'translations_version' => $expectedVersion + 1,
                'updated_at' => Carbon::now(),
            ]);

        if ($updated === 0) {
            $row = $this->find($pageId, $locale) ?? throw new RecordNotFoundException("Page '{$pageId}' has no '{$locale}' version.");
            throw new TranslationsVersionConflictException($row['translations_version'], $expectedVersion, $locale);
        }
        return $this->find($pageId, $locale);
    }

    public function setPublication(string $pageId, string $locale, PublishState $status, ?string $revisionId, ?int $treeVersion = null, ?int $translationsVersion = null): ?array
    {
        $this->model->newQuery()->where('page_id', $pageId)->where('locale', $locale)->update([
            'status' => $status->value,
            'published_revision_id' => $revisionId,
            'published_tree_version' => $revisionId === null ? null : $treeVersion,
            'published_translations_version' => $revisionId === null ? null : $translationsVersion,
            'updated_at' => Carbon::now(),
        ]);
        return $this->find($pageId, $locale);
    }

    private function present(PageLocale $row): array
    {
        $translations = [];
        foreach ((array) ($row->translations ?? []) as $entry) {
            if (is_array($entry) && isset($entry['key'])) {
                $translations[(string) $entry['key']] = ['value' => $entry['value'] ?? null, 'source' => (string) ($entry['source'] ?? '')];
            }
        }

        return [
            'page_id' => (string) $row->page_id,
            'locale' => (string) $row->locale,
            'slug' => (string) $row->slug,
            'title' => $row->title,
            'seo' => $row->seo ?: null,
            'missing_policy' => (string) ($row->missing_policy ?? 'fallback'),
            'status' => (string) ($row->status ?? PublishState::Draft->value),
            'published_revision_id' => $row->published_revision_id,
            'published_tree_version' => $row->published_tree_version,
            'published_translations_version' => $row->published_translations_version,
            'translations' => $translations,
            'translations_version' => (int) $row->translations_version,
        ];
    }
}
