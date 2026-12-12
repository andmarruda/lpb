<?php
namespace Andmarruda\Lpb\Discovery;

use Andmarruda\Lpb\Delivery\LocaleUrls;
use Closure;

/**
 * What crawlers, link previews and AI assistants read of a page (ADR 23).
 *
 * The host gives generic inputs through resolvers (who publishes, how
 * crawlers are treated, a share image); lpb generates the head, the
 * structured data, the markdown version and the crawl files from them.
 * lpb never chooses those inputs.
 */
class Discovery
{
    private ?Closure $publisher = null;

    private ?Closure $policy = null;

    private ?Closure $shareImage = null;

    /** @var list<Closure> */
    private array $extensions = [];

    public function __construct(
        private LocaleUrls $urls,
        private StructuredData $structuredData,
        private PageMarkdown $markdown,
        private ShareImages $shareImages,
    ) {
    }

    /**
     * @param callable(array $page): (array|PublisherProfile|null)|null $resolver Receives the payload's page record with its locale
     */
    public function describePublisherUsing(?callable $resolver): void
    {
        $this->publisher = $resolver === null ? null : Closure::fromCallable($resolver);
    }

    /**
     * @param callable(array|null $page): (array|CrawlerPolicy|null)|null $resolver Receives null for site-wide files (robots.txt)
     */
    public function crawlerPolicyUsing(?callable $resolver): void
    {
        $this->policy = $resolver === null ? null : Closure::fromCallable($resolver);
    }

    /**
     * @param callable(array $page): (array{url: string, width?: int, height?: int, alt?: string}|null)|null $resolver
     */
    public function shareImageUsing(?callable $resolver): void
    {
        $this->shareImage = $resolver === null ? null : Closure::fromCallable($resolver);
    }

    /**
     * Add to or change the schema.org graph of every page. Extensions run in
     * the order they were added.
     *
     * @param callable(array $graph, array $page): array $extension
     */
    public function extendStructuredDataUsing(callable $extension): void
    {
        $this->extensions[] = Closure::fromCallable($extension);
    }

    public function shareImages(): ShareImages
    {
        return $this->shareImages;
    }

    public function publisher(array $payload): ?PublisherProfile
    {
        if ($this->publisher === null) {
            return null;
        }
        $profile = ($this->publisher)(self::record($payload));
        return is_array($profile) ? PublisherProfile::fromArray($profile) : $profile;
    }

    public function policy(?array $payload = null): CrawlerPolicy
    {
        $policy = $this->policy === null ? null : ($this->policy)($payload === null ? null : self::record($payload));
        return is_array($policy) ? CrawlerPolicy::fromArray($policy) : ($policy ?? new CrawlerPolicy());
    }

    /**
     * The page's canonical URL: seo.canonical, or the URL of its language
     * version (the alternates of ADR 22), or LocaleUrls.
     */
    public function url(array $payload): string
    {
        $canonical = $payload['page']['seo']['canonical'] ?? null;
        if (is_string($canonical) && $canonical !== '') {
            return $canonical;
        }
        $locale = $payload['locale'] ?? null;
        foreach ($payload['alternates'] ?? [] as $alternate) {
            if (($alternate['locale'] ?? null) === $locale && isset($alternate['url'])) {
                return (string) $alternate['url'];
            }
        }
        $record = self::record($payload);
        return $this->urls->url($record, (string) ($record['locale'] ?? ''), (string) ($payload['page']['slug'] ?? ''));
    }

    /**
     * Everything the head writes, with derived values where seo is empty.
     *
     * @param bool $preview A draft preview: never indexed
     * @return array{
     *     title: string, description: string|null, canonical: string, robots: string|null, locale: string|null,
     *     site_name: string|null, og_title: string, og_description: string|null,
     *     image: array{url: string, width: int|null, height: int|null, alt: string|null}|null,
     *     alternates: list<array{locale: string, url: string}>, markdown: string|null, json_ld: string
     * }
     */
    public function head(array $payload, bool $preview = false): array
    {
        $seo = (array) ($payload['page']['seo'] ?? []);
        $publisher = $this->publisher($payload);
        $policy = $this->policy($payload);
        $url = $this->url($payload);

        $title = (string) ($seo['title'] ?? $payload['page']['title'] ?? '');
        $description = $seo['description'] ?? null;
        if ($description === null && ($paragraph = $this->markdown->firstParagraph($payload)) !== null) {
            $description = Html::excerpt($paragraph, 155);
        }
        $description ??= $publisher?->description;

        $draft = $preview || !array_key_exists('revision_id', $payload) || $payload['revision_id'] === null;
        $robots = $seo['robots'] ?? null;
        if ($draft || !$policy->index) {
            $robots = 'noindex, nofollow';
        }

        $image = $this->image($payload, $title);
        $head = [
            'title' => $title,
            'description' => $description,
            'canonical' => $url,
            'robots' => $robots,
            'locale' => $payload['locale'] ?? null,
            'site_name' => $publisher?->siteName ?? $publisher?->name,
            'og_title' => (string) ($seo['og_title'] ?? $title),
            'og_description' => $seo['og_description'] ?? $description,
            'image' => $image,
            'alternates' => array_values($payload['alternates'] ?? []),
            'markdown' => $policy->llms && !$draft ? self::markdownUrl($url) : null,
        ];

        $graph = $this->structuredData->graph($payload, $url, $publisher, $head);
        foreach ($this->extensions as $extension) {
            $graph = array_values($extension($graph, self::record($payload)));
        }
        $head['json_ld'] = StructuredData::script($graph);

        return $head;
    }

    /**
     * The page as markdown (its .md version).
     */
    public function markdown(array $payload): string
    {
        return $this->markdown->render($payload, $this->url($payload));
    }

    /**
     * robots.txt from the site-wide crawler policy.
     *
     * @param list<string> $sitemaps Absolute URLs of the sitemaps to list
     */
    public function robots(array $sitemaps = []): string
    {
        return $this->policy()->robots($sitemaps);
    }

    /**
     * sitemap.xml of published payloads, with their language versions.
     * Pages whose policy says index: false are left out.
     *
     * @param list<array> $payloads
     */
    public function sitemap(array $payloads): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">' . "\n";
        foreach ($this->indexable($payloads) as $payload) {
            $xml .= "  <url>\n    <loc>" . self::xml($this->url($payload)) . "</loc>\n";
            if (!empty($payload['published_at'])) {
                $xml .= '    <lastmod>' . self::xml(date('c', strtotime((string) $payload['published_at']))) . "</lastmod>\n";
            }
            foreach ($payload['alternates'] ?? [] as $alternate) {
                $xml .= '    <xhtml:link rel="alternate" hreflang="' . self::xml((string) $alternate['locale']) . '" href="' . self::xml((string) $alternate['url']) . '"/>' . "\n";
            }
            $xml .= "  </url>\n";
        }
        return $xml . "</urlset>\n";
    }

    /**
     * llms.txt (llmstxt.org): who publishes, then one link per page.
     *
     * @param list<array> $payloads
     */
    public function llms(array $payloads): string
    {
        $payloads = $this->forLlms($payloads);
        if ($payloads === []) {
            return '';
        }
        $publisher = $this->publisher($payloads[0]);
        $first = $this->head($payloads[0]);
        $lines = ['# ' . ($publisher?->siteName ?? $publisher?->name ?? $first['title'])];
        if (($summary = $publisher?->description ?? $first['description']) !== null) {
            $lines[] = '';
            $lines[] = '> ' . $summary;
        }
        if ($publisher !== null) {
            $facts = array_filter([
                $publisher->address !== [] ? 'Address: ' . implode(', ', $publisher->address) : null,
                $publisher->telephone !== null ? "Phone: {$publisher->telephone}" : null,
                $publisher->email !== null ? "Email: {$publisher->email}" : null,
                $publisher->areaServed !== [] ? 'Area served: ' . implode(', ', $publisher->areaServed) : null,
                $publisher->openingHours !== [] ? 'Opening hours: ' . implode('; ', array_map(fn (array $h) => implode(',', $h['days']) . " {$h['opens']}-{$h['closes']}", $publisher->openingHours)) : null,
            ]);
            if ($facts !== []) {
                $lines[] = '';
                array_push($lines, ...$facts);
            }
        }
        $lines[] = '';
        $lines[] = '## Pages';
        $lines[] = '';
        foreach ($payloads as $payload) {
            $head = $this->head($payload);
            $lines[] = '- [' . $head['title'] . '](' . self::markdownUrl($head['canonical']) . ')' . ($head['description'] !== null ? ': ' . $head['description'] : '');
        }
        return implode("\n", $lines) . "\n";
    }

    /**
     * llms-full.txt: every page's markdown, one after the other.
     *
     * @param list<array> $payloads
     */
    public function llmsFull(array $payloads): string
    {
        $parts = [];
        foreach ($this->forLlms($payloads) as $payload) {
            $parts[] = "<!-- " . $this->url($payload) . " -->\n\n" . trim($this->markdown($payload));
        }
        return $parts === [] ? '' : implode("\n\n---\n\n", $parts) . "\n";
    }

    /**
     * The URL of a page's markdown version: index.md for a URL ending in /,
     * otherwise the URL with .md.
     */
    public static function markdownUrl(string $url): string
    {
        $url = strtok($url, '?#');
        return str_ends_with($url, '/') ? $url . 'index.md' : $url . '.md';
    }

    /**
     * @return array{url: string, width: int|null, height: int|null, alt: string|null}|null
     */
    private function image(array $payload, string $title): ?array
    {
        $explicit = $payload['page']['seo']['og_image'] ?? null;
        if (is_string($explicit) && $explicit !== '') {
            return ['url' => $explicit, 'width' => null, 'height' => null, 'alt' => $title];
        }
        $image = $this->shareImage === null ? null : ($this->shareImage)(self::record($payload));
        if (is_array($image) && !empty($image['url'])) {
            return ['url' => self::absolute((string) $image['url']), 'width' => $image['width'] ?? null, 'height' => $image['height'] ?? null, 'alt' => $image['alt'] ?? $title];
        }
        $id = (string) ($payload['page']['id'] ?? '');
        if ($id !== '' && ($stored = $this->shareImages->find($id, $payload['locale'] ?? null)) !== null) {
            return ['url' => self::absolute($stored['url']), 'width' => $stored['width'], 'height' => $stored['height'], 'alt' => $title];
        }
        return null;
    }

    /**
     * @return list<array>
     */
    private function indexable(array $payloads): array
    {
        return array_values(array_filter($payloads, fn (array $payload) => $this->policy($payload)->index));
    }

    /**
     * @return list<array>
     */
    private function forLlms(array $payloads): array
    {
        return array_values(array_filter($this->indexable($payloads), fn (array $payload) => $this->policy($payload)->llms));
    }

    /**
     * The payload's page record with its language, as resolvers receive it.
     */
    private static function record(array $payload): array
    {
        return (array) ($payload['page'] ?? []) + ['locale' => $payload['locale'] ?? null];
    }

    private static function absolute(string $url): string
    {
        return preg_match('#^https?://#i', $url) ? $url : url($url);
    }

    private static function xml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
