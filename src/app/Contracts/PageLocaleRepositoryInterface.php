<?php
namespace Andmarruda\Lpb\Contracts;

use Andmarruda\Lpb\ValueObjects\PublishState;

/**
 * Language versions of pages (ADR 22): every language of a page other than
 * its own. SQL keeps them in lpb_page_locales, MongoDB in the page
 * document's "locales" list.
 *
 * A row is an array with page_id, locale, slug, title (null: the page's),
 * seo (array or null: the page's), missing_policy (fallback or block),
 * status (draft or published), published_revision_id,
 * published_tree_version, published_translations_version, translations
 * (key => ['value' => …, 'source' => hash]) and translations_version.
 * Callers validate and normalize; repositories store.
 */
interface PageLocaleRepositoryInterface
{
    /**
     * Language versions of a page, ordered by locale.
     *
     * @param string $pageId
     * @return array<int, array>
     */
    public function forPage(string $pageId): array;

    public function find(string $pageId, string $locale): ?array;

    /**
     * The language version with a slug in a language, of any page.
     */
    public function findBySlug(string $locale, string $slug): ?array;

    /**
     * Create a language version, or update its fields; an update
     * increments translations_version, so the version counts as changed.
     *
     * @param string $pageId
     * @param string $locale
     * @param array $fields slug, title, seo, missing_policy (only the given keys change)
     * @return array The stored row
     */
    public function save(string $pageId, string $locale, array $fields): array;

    public function delete(string $pageId, string $locale): bool;

    /**
     * Replace the translations when translations_version is still the
     * expected one, and increment it.
     *
     * @param string $pageId
     * @param string $locale
     * @param array<string, array{value: mixed, source: string}> $translations By key
     * @param int $expectedVersion
     * @return array The stored row
     * @throws \Andmarruda\Lpb\Exceptions\TranslationsVersionConflictException
     * @throws \Andmarruda\Lpb\Exceptions\RecordNotFoundException
     */
    public function saveTranslations(string $pageId, string $locale, array $translations, int $expectedVersion): array;

    /**
     * Set the status and the served revision, with the tree and
     * translation versions it was made from; used when publishing.
     *
     * @return array|null The updated row, or null when it does not exist
     */
    public function setPublication(string $pageId, string $locale, PublishState $status, ?string $revisionId, ?int $treeVersion = null, ?int $translationsVersion = null): ?array;
}
