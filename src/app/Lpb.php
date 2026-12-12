<?php
namespace Andmarruda\Lpb;

use Andmarruda\Lpb\Delivery\LocaleUrls;
use Andmarruda\Lpb\Discovery\CrawlerPolicy;
use Andmarruda\Lpb\Discovery\Discovery;
use Andmarruda\Lpb\Discovery\PublisherProfile;
use Andmarruda\Lpb\Delivery\PageDeliveryService;
use Andmarruda\Lpb\ValueObjects\CacheKey;
use Andmarruda\Lpb\Http\Shell;
use Andmarruda\Lpb\Packages\PagePackages;
use Illuminate\Container\Container;
use Andmarruda\Lpb\Widgets\WidgetRegistry;
use Illuminate\Contracts\Routing\ResponseFactory;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Entry point of the package, also available as the Lpb facade.
 */
class Lpb
{
    public function __construct(
        private WidgetRegistry $widgets,
        private PageDeliveryService $delivery,
        private Shell $shell,
        private ResponseFactory $responses,
    ) {
    }

    /**
     * The widget registry: Lpb::widgets()->register(Hero::class).
     *
     * @return WidgetRegistry
     */
    public function widgets(): WidgetRegistry
    {
        return $this->widgets;
    }

    /**
     * Page packages (ADR 21): Lpb::packages()->export($pageId) and
     * Lpb::packages()->import(PackageFile::at($path)).
     *
     * @return PagePackages
     */
    public function packages(): PagePackages
    {
        return Container::getInstance()->make(PagePackages::class);
    }

    /**
     * Media storage: uploads, scene imports and their preview URLs
     * (Lpb::media()->scenePreviewUrl($id), ADR 24).
     */
    public function media(): \Andmarruda\Lpb\Media\MediaStorage
    {
        return Container::getInstance()->make(\Andmarruda\Lpb\Media\MediaStorage::class);
    }

    /**
     * Delivery of published payloads: Lpb::delivery()->find($slug, 'en')
     * (ADR 22), published() and preview().
     *
     * @return PageDeliveryService
     */
    public function delivery(): PageDeliveryService
    {
        return $this->delivery;
    }

    /**
     * Set how the URL of a language version is built, for the hreflang
     * alternates of the payload and the page shell (ADR 22). Without a
     * resolver, the page's own language is at /{slug} and the others at
     * /{locale}/{slug}.
     *
     * @param callable(array $page, string $locale, string $slug): string|null $resolver The page record, the version's locale and slug; null restores the default
     * @return void
     */
    public function resolveLocaleUrlUsing(?callable $resolver): void
    {
        Container::getInstance()->make(LocaleUrls::class)->resolveUsing($resolver);
    }

    /**
     * Which existing media an import may reuse (ADR 21, reuse_media). lpb
     * matches files by content only; scoping them to a tenant, site or owner
     * is the host's call, made here. Without a callback any identical media
     * on the disk may be reused.
     *
     * @param callable(array $candidate, array $entry): bool|null $filter The existing media record and the package's media entry (filename, mime_type, meta, collection); null removes the filter
     */
    public function reusableMediaUsing(?callable $filter): void
    {
        $this->packages()->reusableMediaUsing($filter);
    }

    /**
     * Search and AI discovery (ADR 23): the head, structured data, markdown
     * versions, crawl files (robots(), sitemap(), llms(), llmsFull()) and
     * share images of delivered payloads.
     *
     * @return Discovery
     */
    public function discovery(): Discovery
    {
        return Container::getInstance()->make(Discovery::class);
    }

    /**
     * Who publishes the pages (ADR 23), written as schema.org data and used
     * in the head and in llms.txt. lpb checks shapes, never values.
     *
     * @param callable(array $page): (array|PublisherProfile|null)|null $resolver The payload's page record with its locale; null removes it
     */
    public function describePublisherUsing(?callable $resolver): void
    {
        $this->discovery()->describePublisherUsing($resolver);
    }

    /**
     * How crawlers may read the pages (ADR 23): robots.txt rules, indexing
     * and the llms files. Without a resolver everything is allowed.
     *
     * @param callable(array|null $page): (array|CrawlerPolicy|null)|null $resolver Null page for site-wide files; null removes it
     */
    public function crawlerPolicyUsing(?callable $resolver): void
    {
        $this->discovery()->crawlerPolicyUsing($resolver);
    }

    /**
     * The share image of a page when seo.og_image is empty (ADR 23): the
     * resolver wins over a generated image.
     *
     * @param callable(array $page): (array{url: string, width?: int, height?: int, alt?: string}|null)|null $resolver
     */
    public function shareImageUsing(?callable $resolver): void
    {
        $this->discovery()->shareImageUsing($resolver);
    }

    /**
     * Add to or change every page's schema.org graph (ADR 23).
     *
     * @param callable(array $graph, array $page): array $extension
     */
    public function extendStructuredDataUsing(callable $extension): void
    {
        $this->discovery()->extendStructuredDataUsing($extension);
    }

    /**
     * View flow (ADR 12): render the template's shell view with the
     * published payload as $lpb; the frontend mounts the page from the
     * embedded payload.
     *
     * @param string $slug
     * @param string|null $locale Language of the slug (ADR 22); null for any
     * @return Response
     * @throws NotFoundHttpException When the page is not published
     */
    public function view(string $slug, ?string $locale = null): Response
    {
        $payload = $this->published($slug, $locale);
        return $this->responses->view($this->shell->viewFor($payload), ['lpb' => $payload]);
    }

    /**
     * Inertia flow (ADR 12): the template's shell view becomes the root view
     * and the payload is the page component's "page" prop. Requires
     * inertiajs/inertia-laravel.
     *
     * @param string $slug
     * @param string|null $locale Language of the slug (ADR 22); null for any
     * @return Response
     * @throws NotFoundHttpException When the page is not published
     */
    public function inertia(string $slug, ?string $locale = null): Response
    {
        if (!class_exists(\Inertia\Inertia::class)) {
            throw new RuntimeException('Lpb::inertia() requires inertiajs/inertia-laravel.');
        }

        $payload = $this->published($slug, $locale);
        \Inertia\Inertia::setRootView($this->shell->viewFor($payload));

        return \Inertia\Inertia::render(config('laravel-page-builder.inertia.component', 'Lpb/Page'), ['page' => $payload])
            ->withViewData(['lpb' => $payload])
            ->toResponse(request());
    }

    private function published(string $slug, ?string $locale): array
    {
        return $this->delivery->published($slug, $locale ?? CacheKey::DEFAULT) ?? throw new NotFoundHttpException("Page '{$slug}' is not published.");
    }
}
