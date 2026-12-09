<?php
namespace Andmarruda\Lpb\Contracts;

use Andmarruda\Lpb\ValueObjects\PublishState;
use Andmarruda\Lpb\ValueObjects\SEO;

/**
 * Pages. Status and published_revision_id change only through the
 * publishing service (PublishingServiceInterface); update() rejects status.
 * Every change to content that is part of a snapshot increments
 * tree_version.
 */
interface PageRepositoryInterface extends RepositoryInterface
{
    /**
     * revisionable_type of page revisions.
     */
    public const REVISION_TYPE = 'page';

    /**
     * A page by its own slug. Slugs are unique per language (ADR 22): with
     * a locale, the page whose own language it is; without, any page with
     * the slug.
     *
     * @param string $slug
     * @param string|null $locale
     * @return array|null
     */
    public function findBySlug(string $slug, ?string $locale = null): ?array;

    /**
     * A page by slug with template (or null), blocks with their widget
     * instances, metatags and SEO: everything needed to render it.
     *
     * @param string $slug
     * @return array|null
     */
    public function findBySlugWithRelations(string $slug): ?array;

    public function getPublished(): array;
    public function withBlocks(string|int $id): ?array;
    public function withMetatags(string|int $id): ?array;
    public function getByStatus(PublishState|string $status): array;

    /**
     * Set or update a metatag of a page.
     *
     * @param string|int $pageId
     * @param string $name
     * @param string $content
     * @return array|null The updated page or null if the page was not found
     */
    public function setMetatag(string|int $pageId, string $name, string $content): ?array;

    /**
     * Get a metatag content by name.
     *
     * @param string|int $pageId
     * @param string $name
     * @return string|null
     */
    public function getMetatag(string|int $pageId, string $name): ?string;

    /**
     * Set the status and the served revision; used by the publishing service.
     *
     * @param string|int $id
     * @param PublishState $status
     * @param string|null $publishedRevisionId
     * @return array|null The updated page or null if the page was not found
     */
    public function setPublication(string|int $id, PublishState $status, ?string $publishedRevisionId): ?array;

    /**
     * Replace the SEO of a page; an empty SEO clears it.
     *
     * @param string|int $id
     * @param SEO $seo
     * @return array|null The updated page or null if the page was not found
     */
    public function setSeo(string|int $id, SEO $seo): ?array;

    public function getSeo(string|int $id): ?SEO;

    /**
     * Set tree_version; used by page package import (ADR 21) to carry the
     * source page's version over.
     *
     * @param string|int $id
     * @param int $version
     * @return void
     */
    public function setTreeVersion(string|int $id, int $version): void;

    /**
     * Delete a page without announcing it (no PageDeleted), e.g. one a
     * failed import created and nobody has seen.
     *
     * @param string|int $id
     * @return bool Whether a page was deleted
     */
    public function discard(string|int $id): bool;
}
