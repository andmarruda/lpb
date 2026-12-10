<?php
namespace Andmarruda\Lpb\Delivery;

use Andmarruda\Lpb\Contracts\PageLocaleRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageTreeRepositoryInterface;
use Andmarruda\Lpb\Contracts\RevisionRepositoryInterface;
use Andmarruda\Lpb\Locales\Locale;
use Andmarruda\Lpb\Locales\Translations;
use Andmarruda\Lpb\Tree\PageTree;
use Andmarruda\Lpb\Widgets\WidgetRegistry;
use Andmarruda\Lpb\ValueObjects\CacheKey;
use Andmarruda\Lpb\ValueObjects\PublishState;

/**
 * Builds the payloads frontends receive (ADR 09, ADR 12).
 *
 * Published payloads go through two cache entries: a short pointer
 * lpb:pointer:{site}:{locale}:{slug} to the served revision, kept up to date
 * by the publishing events, and an immutable content entry
 * lpb:content:{revisionId}:{designVersion}. Nothing else is invalidated.
 *
 * Language versions (ADR 22): a payload carries locale and dir, and
 * alternates, the URLs of the page's published languages (x-default
 * included) when it has more than one. Alternates change when another
 * language is published, so they are added after the content entry, from
 * a short lpb:locales:{site}:{pageId} entry the publishing events forget.
 */
class PageDeliveryService
{
    public function __construct(
        private PageRepositoryInterface $pages,
        private PageTreeRepositoryInterface $trees,
        private RevisionRepositoryInterface $revisions,
        private DesignVersion $design,
        private DeliveryCache $cache,
        private ReferenceResolver $references,
        private PageLocaleRepositoryInterface $locales,
        private LocaleUrls $urls,
    ) {
    }

    /**
     * The published payload of a page, or null when it is not served.
     *
     * With a locale (ADR 22), the slug is looked up in that language: the
     * page whose own language it is, or a published language version.
     * Without (CacheKey::DEFAULT), any page with the slug, a page in the
     * default locale first.
     *
     * @param string $slug
     * @param string $locale A BCP 47 tag, or CacheKey::DEFAULT
     * @param string $site
     * @return array|null
     */
    public function published(string $slug, string $locale = CacheKey::DEFAULT, string $site = CacheKey::DEFAULT): ?array
    {
        if ($locale !== CacheKey::DEFAULT) {
            if (!Locale::isValid($locale)) {
                return null;
            }
            $locale = Locale::normalize($locale);
        }

        $pointer = $this->pointer($slug, $locale, $site);
        if ($pointer === null) {
            return null;
        }

        $designVersion = $this->design->current();
        $payload = $this->cache->remember(
            CacheKey::content($pointer['revision_id'], $designVersion)->toString(),
            $this->cache->contentTtl(),
            fn () => $this->build($pointer, $designVersion),
        );
        if ($payload === null) {
            return null;
        }

        $payload['alternates'] = $this->alternates($pointer['page_id'], $site);
        return $payload;
    }

    /**
     * The published payload of a page in a language (ADR 22), or null.
     *
     * @param string $slug The slug in that language
     * @param string|null $locale A BCP 47 tag; null looks the slug up in any language
     * @return array|null
     */
    public function find(string $slug, ?string $locale = null): ?array
    {
        return $this->published($slug, $locale ?? CacheKey::DEFAULT);
    }

    /**
     * The working tree of a page as a payload, never cached. With the
     * locale of one of its language versions, the translations are
     * applied (a missing one shows the default text).
     *
     * @param string $pageId
     * @param string|null $locale
     * @return array|null Null if the page (or the language version) does not exist
     */
    public function preview(string $pageId, ?string $locale = null): ?array
    {
        $tree = $this->trees->getWorkingTree($pageId);
        if ($tree === null) {
            return null;
        }

        $page = $this->pages->find($pageId) ?? [];
        $own = Locale::of($page);
        $locale = $locale !== null && Locale::isValid($locale) ? Locale::normalize($locale) : $own;
        if ($locale !== $own) {
            $row = $this->locales->find($pageId, $locale);
            if ($row === null) {
                return null;
            }
            $tree['blocks'] = Translations::apply($tree['blocks'], $row['translations'], app(WidgetRegistry::class))['blocks'];
            $tree['page']['slug'] = $row['slug'];
            $tree['page']['title'] = $row['title'] ?? $tree['page']['title'];
            $tree['page']['seo'] = $row['seo'] ?? ($tree['page']['seo'] ?? null);
        }
        $tree['locale'] = $locale;
        $tree['dir'] = Locale::dir($locale);
        return $this->draft($tree);
    }

    /**
     * A tree that is not a revision as a payload, e.g. a live session's (ADR 16).
     */
    public function draft(array $tree): array
    {
        return $this->present($tree, null, null);
    }

    /**
     * Point a slug at the revision now served.
     */
    public function rememberPointer(string $slug, string $pageId, string $revisionId, string $locale = CacheKey::DEFAULT, string $site = CacheKey::DEFAULT): void
    {
        $this->cache->put(CacheKey::pointer($slug, $locale, $site)->toString(), ['page_id' => $pageId, 'revision_id' => $revisionId], $this->cache->pointerTtl());
    }

    public function forgetPointer(string $slug, string $locale = CacheKey::DEFAULT, string $site = CacheKey::DEFAULT): void
    {
        $this->cache->forget(CacheKey::pointer($slug, $locale, $site)->toString());
    }

    /**
     * Forget the published languages of a page, after any publishing event.
     */
    public function forgetLocales(string $pageId, string $site = CacheKey::DEFAULT): void
    {
        $this->cache->forget(CacheKey::locales($pageId, $site)->toString());
    }

    /**
     * The published payload of every published page, in each published
     * language (ADR 22), for sitemaps and llms files (ADR 23).
     *
     * @param string $site
     * @return list<array>
     */
    public function allPublished(string $site = CacheKey::DEFAULT): array
    {
        $payloads = [];
        foreach ($this->pages->getPublished() as $page) {
            foreach ($this->publishedLocales((string) $page['id'])['versions'] as $version) {
                $payload = $this->published($version['slug'], $version['locale'], $site);
                if ($payload !== null) {
                    $payloads[] = $payload;
                }
            }
        }
        return $payloads;
    }

    /**
     * hreflang alternates of a page: each published language with its URL,
     * plus x-default (the page's own language); empty when fewer than two
     * languages are published.
     *
     * @return array<int, array{locale: string, url: string}>
     */
    public function alternates(string $pageId, string $site = CacheKey::DEFAULT): array
    {
        $published = $this->cache->remember(CacheKey::locales($pageId, $site)->toString(), $this->cache->pointerTtl(), fn () => $this->publishedLocales($pageId));
        if (count($published['versions']) < 2) {
            return [];
        }

        $alternates = [];
        foreach ($published['versions'] as $version) {
            $url = $this->urls->url($published['page'], $version['locale'], $version['slug']);
            $alternates[] = ['locale' => $version['locale'], 'url' => $url];
            if ($version['own']) {
                $default = ['locale' => 'x-default', 'url' => $url];
            }
        }
        if (isset($default)) {
            $alternates[] = $default;
        }
        return $alternates;
    }

    /**
     * @return array{page_id: string, revision_id: string}|null
     */
    private function pointer(string $slug, string $locale, string $site): ?array
    {
        $key = CacheKey::pointer($slug, $locale, $site)->toString();
        $pointer = $this->cache->get($key);
        if (is_array($pointer)) {
            return $pointer;
        }

        $pointer = $this->resolve($slug, $locale);
        if ($pointer === null) {
            return null;
        }
        $this->cache->put($key, $pointer, $this->cache->pointerTtl());
        return $pointer;
    }

    /**
     * @return array{page_id: string, revision_id: string}|null
     */
    private function resolve(string $slug, string $locale): ?array
    {
        $page = $locale === CacheKey::DEFAULT
            ? ($this->pages->findBySlug($slug, Locale::default()) ?? $this->pages->findBySlug($slug))
            : $this->pages->findBySlug($slug, $locale);
        if ($page !== null) {
            return self::status($page) === PublishState::Published->value && !empty($page['published_revision_id'])
                ? ['page_id' => (string) $page['id'], 'revision_id' => (string) $page['published_revision_id']]
                : null;
        }
        if ($locale === CacheKey::DEFAULT) {
            return null;
        }

        // A language version of a page whose own language is another (ADR 22)
        $row = $this->locales->findBySlug($locale, $slug);
        if ($row === null || $row['status'] !== PublishState::Published->value || empty($row['published_revision_id'])) {
            return null;
        }
        $page = $this->pages->find($row['page_id']);
        if ($page === null || self::status($page) === PublishState::Archived->value) {
            return null;
        }
        return ['page_id' => (string) $row['page_id'], 'revision_id' => (string) $row['published_revision_id']];
    }

    /**
     * @return array{page: array, versions: array<int, array{locale: string, slug: string, own: bool}>}
     */
    private function publishedLocales(string $pageId): array
    {
        $page = $this->pages->find($pageId);
        if ($page === null) {
            return ['page' => [], 'versions' => []];
        }

        $versions = [];
        $status = self::status($page);
        if ($status === PublishState::Published->value && !empty($page['published_revision_id'])) {
            $versions[] = ['locale' => Locale::of($page), 'slug' => (string) $page['slug'], 'own' => true];
        }
        if ($status !== PublishState::Archived->value) {
            foreach ($this->locales->forPage($pageId) as $row) {
                if ($row['status'] === PublishState::Published->value && !empty($row['published_revision_id'])) {
                    $versions[] = ['locale' => $row['locale'], 'slug' => $row['slug'], 'own' => false];
                }
            }
        }

        $record = array_intersect_key($page, array_flip(['id', 'title', 'slug', 'template_id', 'status', 'published_revision_id']));
        return ['page' => ['id' => (string) $page['id'], 'locale' => Locale::of($page)] + $record, 'versions' => $versions];
    }

    private function build(array $pointer, int $designVersion): ?array
    {
        $revision = $this->revisions->findFor(PageRepositoryInterface::REVISION_TYPE, $pointer['page_id'], $pointer['revision_id']);
        if ($revision === null) {
            return null;
        }

        $payload = $revision['payload'];
        // A language version's revision carries its language; the page's own
        // revisions take the page's language as it is now, which may have
        // changed since the publish (and revisions before ADR 22 have none)
        $payload['locale'] = $revision['locale'] ?? Locale::of($this->pages->find($pointer['page_id']) ?? []);
        $payload['dir'] = Locale::dir($payload['locale']);
        // When it was published, for sitemaps (ADR 23)
        $publishedAt = $revision['created_at'] ?? null;
        $payload['published_at'] = $publishedAt instanceof \DateTimeInterface ? $publishedAt->format(DATE_ATOM) : ($publishedAt !== null ? (string) $publishedAt : null);
        return $this->present($payload, (string) $revision['id'], $designVersion);
    }

    private static function status(array $page): string
    {
        $status = $page['status'] ?? PublishState::Draft->value;
        return $status instanceof PublishState ? $status->value : (string) $status;
    }

    /**
     * Canonical payload: configs upgraded, references resolved, editor-only
     * fields removed.
     */
    private function present(array $tree, ?string $revisionId, ?int $designVersion): array
    {
        // Widgets no longer registered (e.g. the raw html widget after it was
        // turned off) are not delivered, even from older revisions
        $tree['blocks'] = $this->references->resolve(PageTree::upgrade(PageTree::onlyRegistered($tree['blocks'] ?? [])));
        $tree['revision_id'] = $revisionId;
        $tree['design_version'] = $designVersion;
        unset($tree['tree_version']);
        return $tree;
    }
}
