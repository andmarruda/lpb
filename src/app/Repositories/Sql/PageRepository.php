<?php

namespace Andmarruda\Lpb\Repositories\Sql;

use Andmarruda\Lpb\Models\Sql\Page;
use Andmarruda\Lpb\Locales\Locale;
use Andmarruda\Lpb\Repositories\BaseRepository;
use Andmarruda\Lpb\Repositories\Concerns\ManagesPageState;
use Andmarruda\Lpb\ValueObjects\PublishState;
use Andmarruda\Lpb\Contracts\PageRepositoryInterface;

/**
 * SQL implementation of the Page repository.
 *
 * This repository handles page data stored in SQL databases using Eloquent.
 * It extends BaseRepository for common CRUD operations and adds SQL-specific
 * methods for page management including eager loading of relationships.
 */
class PageRepository extends BaseRepository implements PageRepositoryInterface
{
    use ManagesPageState;

    /**
     * Create a new SQL page repository instance.
     *
     * @param Page $model The SQL Page model instance
     */
    public function __construct(Page $model)
    {
        parent::__construct($model);
    }

    /**
     * Delete a page record. Its blocks go first, in their own statement: MySQL
     * refuses the page cascade into lpb_blocks, whose parent key points at itself.
     *
     * @param \Illuminate\Database\Eloquent\Model $page
     */
    protected function deleteRecord($page): bool
    {
        $page->blocks()->delete();
        return (bool) $page->delete();
    }

    /**
     * Find a page by its slug, in a language or in any (ADR 22).
     *
     * @param string $slug The page slug
     * @param string|null $locale The page's own language; null for any
     * @return array|null The page data as array or null if not found
     */
    public function findBySlug(string $slug, ?string $locale = null): ?array
    {
        $query = $this->model->bySlug($slug);
        if ($locale !== null) {
            $query->where('locale', Locale::normalize($locale));
        } else {
            // Slugs repeat across languages: the oldest page wins, every time
            $query->orderBy('created_at')->orderBy('id');
        }
        $page = $query->first();
        return $page ? $page->toArray() : null;
    }

    /**
     * Find a page by its slug with its template, blocks, widget instances and metatags.
     *
     * @param string $slug The page slug
     * @return array|null The page with relations as array or null if not found
     */
    public function findBySlugWithRelations(string $slug): ?array
    {
        return $this->model->with(['template', 'blocks.widgetInstances', 'metatags'])->bySlug($slug)->first()?->toArray();
    }

    /**
     * Retrieve all published pages.
     *
     * @return array Collection of published pages as array
     */
    public function getPublished(): array
    {
        return $this->model->published()->get()->toArray();
    }

    /**
     * Find a page with its blocks and their widget instances eager loaded.
     *
     * @param string|int $id The page identifier
     * @return array|null The page with blocks as array or null if not found
     */
    public function withBlocks(string|int $id): ?array
    {
        $page = $this->model->with('blocks.widgetInstances')->find($id);
        return $page ? $page->toArray() : null;
    }

    /**
     * Find a page with its metatags eager loaded.
     *
     * @param string|int $id The page identifier
     * @return array|null The page with metatags as array or null if not found
     */
    public function withMetatags(string|int $id): ?array
    {
        $page = $this->model->with('metatags')->find($id);
        return $page ? $page->toArray() : null;
    }

    /**
     * Retrieve pages by status.
     *
     * @param PublishState|string $status The page status (published, draft, archived)
     * @return array Collection of pages with the given status
     */
    public function getByStatus(PublishState|string $status): array
    {
        $status = $status instanceof PublishState ? $status->value : $status;
        return $this->model->where('status', $status)->get()->toArray();
    }

    /**
     * Set or update a metatag in an existing page.
     *
     * @param string|int $pageId The page identifier
     * @param string $name The metatag name
     * @param string $content The metatag content
     * @return array|null The updated page as array or null if not found
     */
    public function setMetatag(string|int $pageId, string $name, string $content): ?array
    {
        $page = $this->model->find($pageId);
        if (!$page) {
            return null;
        }

        $page->metatags()->updateOrCreate(['name' => $name], ['content' => $content]);
        $this->bumpTreeVersion($pageId);

        return $this->withContent($page);
    }

    /**
     * Get a specific metatag value from a page.
     *
     * @param string|int $pageId The page identifier
     * @param string $name The metatag name
     * @return string|null The metatag content or null if not found
     */
    public function getMetatag(string|int $pageId, string $name): ?string
    {
        return $this->model->find($pageId)?->metatags()->where('name', $name)->value('content');
    }

    protected function localeSlugs($page): array
    {
        return $page->locales()->pluck('slug', 'locale')->all();
    }

    /**
     * Reload a page with its metatags.
     *
     * @param Page $page
     * @return array
     */
    protected function withContent(Page $page): array
    {
        return $page->fresh(['metatags'])->toArray();
    }

}
