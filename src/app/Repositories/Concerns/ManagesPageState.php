<?php

namespace Andmarruda\Lpb\Repositories\Concerns;

use Andmarruda\Lpb\Events\PageDeleted;
use Andmarruda\Lpb\Events\PageSlugChanged;
use Andmarruda\Lpb\Exceptions\InvalidValueException;
use Andmarruda\Lpb\Locales\Locale;
use Andmarruda\Lpb\ValueObjects\PublishState;
use Andmarruda\Lpb\ValueObjects\SEO;
use Illuminate\Container\Container;

/**
 * Page fields, SEO and publication state for page repositories.
 *
 * Status changes only through setPublication(), which the publishing
 * service calls; changes to snapshot content increment tree_version.
 * Expects a $model property.
 */
trait ManagesPageState
{
    /**
     * Create a page; pages start as drafts, in the configured default
     * locale unless the data gives one (ADR 22).
     *
     * @param array $data The page data; an "id" is kept (page packages, ADR 21)
     * @return array The created page as array
     * @throws InvalidValueException When the data sets a status other than draft
     */
    public function create(array $data): array
    {
        $status = $data['status'] ?? PublishState::Draft;
        if (($status instanceof PublishState ? $status : PublishState::tryFrom((string) $status)) !== PublishState::Draft) {
            throw new InvalidValueException('Pages are created as drafts; publish them through the publishing service.');
        }
        $data['locale'] = isset($data['locale']) ? Locale::normalize((string) $data['locale']) : Locale::default();

        if (!isset($data['id'])) {
            return parent::create($data);
        }
        $page = $this->model->newInstance();
        $page->forceFill(['id' => (string) $data['id']])->fill(array_diff_key($data, ['id' => true]))->save();
        return $this->find((string) $data['id']);
    }

    /**
     * Set tree_version, e.g. to the source page's when importing a package.
     *
     * @param string|int $id
     * @param int $version
     * @return void
     */
    public function setTreeVersion(string|int $id, int $version): void
    {
        $this->model->newQuery()->whereKey($id)->update(['tree_version' => max(0, $version)]);
    }

    /**
     * Update a page's fields; status is rejected.
     *
     * @param string|int $id The page identifier
     * @param array $data The data to update
     * @return array|null The updated page as array or null if not found
     * @throws InvalidValueException When the data changes the status
     */
    public function update(string|int $id, array $data): ?array
    {
        if (array_key_exists('status', $data)) {
            throw new InvalidValueException('Page status changes go through the publishing service (publish, unpublish, archive, rollback).');
        }

        $page = $this->model->find($id);
        if (!$page) {
            return null;
        }

        $oldSlug = $page->slug;
        $oldLocale = Locale::of(['locale' => $page->locale]);
        $page->update($data);
        $this->bumpTreeVersion($id);

        if ($page->slug !== $oldSlug || Locale::of(['locale' => $page->locale]) !== $oldLocale) {
            $this->dispatchEvent(new PageSlugChanged((string) $page->getKey(), $oldSlug, $page->slug, $oldLocale));
        }

        return $page->fresh()->toArray();
    }

    /**
     * Delete a page.
     *
     * @param string|int $id The page identifier
     * @return bool True if deleted successfully, false otherwise
     */
    public function delete(string|int $id): bool
    {
        $page = $this->model->find($id);
        if (!$page) {
            return false;
        }
        $localeSlugs = $this->localeSlugs($page);
        if (!$this->deleteRecord($page)) {
            return false;
        }

        $this->dispatchEvent(new PageDeleted((string) $page->getKey(), (string) $page->slug, Locale::of(['locale' => $page->locale]), $localeSlugs));
        return true;
    }

    public function discard(string|int $id): bool
    {
        $page = $this->model->find($id);
        return $page !== null && $this->deleteRecord($page);
    }

    /**
     * Delete a page record (drivers may remove dependent rows first).
     *
     * @param mixed $page
     */
    protected function deleteRecord($page): bool
    {
        return (bool) $page->delete();
    }

    /**
     * Slugs of a page's language versions by locale (ADR 22).
     *
     * @param \Illuminate\Database\Eloquent\Model $page
     * @return array<string, string>
     */
    abstract protected function localeSlugs($page): array;

    /**
     * Set the status and the served revision; used by the publishing service.
     *
     * @param string|int $id The page identifier
     * @param PublishState $status
     * @param string|null $publishedRevisionId
     * @return array|null The updated page as array or null if not found
     */
    public function setPublication(string|int $id, PublishState $status, ?string $publishedRevisionId): ?array
    {
        $page = $this->model->find($id);
        if (!$page) {
            return null;
        }

        $page->forceFill(['status' => $status, 'published_revision_id' => $publishedRevisionId])->save();
        return $this->find($id);
    }

    /**
     * Replace the SEO of a page; an empty SEO clears it.
     *
     * @param string|int $id The page identifier
     * @param SEO $seo The SEO value object
     * @return array|null The updated page as array or null if not found
     */
    public function setSeo(string|int $id, SEO $seo): ?array
    {
        $page = $this->model->find($id);
        if (!$page) {
            return null;
        }

        $page->seo = $seo;
        $page->save();
        $this->bumpTreeVersion($id);
        return $this->find($id);
    }

    /**
     * Get the SEO of a page.
     *
     * @param string|int $id The page identifier
     * @return SEO|null Null if the page has no SEO or does not exist
     */
    public function getSeo(string|int $id): ?SEO
    {
        return $this->model->find($id)?->seo;
    }

    /**
     * Dispatch an event when the application has an event dispatcher.
     *
     * @param object $event
     * @return void
     */
    protected function dispatchEvent(object $event): void
    {
        $container = Container::getInstance();
        if ($container->bound('events')) {
            $container->make('events')->dispatch($event);
        }
    }

    /**
     * Increment a page's tree_version after a change to content that is
     * part of its snapshot (blocks, widgets, SEO, metatags, template, fields).
     *
     * @param string|int $id
     * @return void
     */
    protected function bumpTreeVersion(string|int $id): void
    {
        $this->model->newQuery()->whereKey($id)->increment('tree_version');
    }
}
