<?php
namespace Andmarruda\Lpb\Discovery;

use Andmarruda\Lpb\Widgets\WidgetRegistry;

/**
 * The schema.org graph of a delivered page (ADR 23): WebSite, WebPage, the
 * publisher the host described, and what the widgets add.
 */
class StructuredData
{
    public function __construct(private WidgetRegistry $widgets)
    {
    }

    /**
     * @param array $payload Delivered payload
     * @param string $url The page's canonical URL
     * @param array{title: string, description: string|null, image: array|null} $head
     * @return list<array<string, mixed>>
     */
    public function graph(array $payload, string $url, ?PublisherProfile $publisher, array $head): array
    {
        $locale = $payload['locale'] ?? null;
        $site = self::origin($publisher?->url ?? $url);
        $publisherNode = $publisher?->toSchema($site);

        $contributions = [];
        $this->collect($payload['blocks'] ?? [], ['url' => $url, 'locale' => $locale], $contributions);

        $questions = array_values(array_filter($contributions, fn (array $node) => ($node['@type'] ?? null) === 'Question'));
        $offers = array_values(array_filter($contributions, fn (array $node) => ($node['@type'] ?? null) === 'Offer'));
        $others = array_values(array_filter($contributions, fn (array $node) => !in_array($node['@type'] ?? null, ['Question', 'Offer'], true)));

        if ($publisherNode !== null && $offers !== []) {
            $publisherNode['makesOffer'] = $offers;
        }

        $webPage = array_filter([
            '@type' => 'WebPage',
            '@id' => PublisherProfile::id($url, 'webpage'),
            'url' => $url,
            'name' => $head['title'],
            'description' => $head['description'],
            'inLanguage' => $locale,
            'isPartOf' => ['@id' => PublisherProfile::id($site, 'website')],
            'about' => $publisherNode !== null ? ['@id' => $publisherNode['@id']] : null,
            'primaryImageOfPage' => $head['image'] !== null ? array_filter([
                '@type' => 'ImageObject',
                'url' => $head['image']['url'],
                'width' => $head['image']['width'] ?? null,
                'height' => $head['image']['height'] ?? null,
            ]) : null,
        ], fn ($value) => $value !== null && $value !== '');

        $graph = [
            array_filter([
                '@type' => 'WebSite',
                '@id' => PublisherProfile::id($site, 'website'),
                'url' => $site,
                'name' => $publisher?->siteName ?? $publisher?->name ?? $head['title'],
                'inLanguage' => $locale,
                'publisher' => $publisherNode !== null ? ['@id' => $publisherNode['@id']] : null,
            ], fn ($value) => $value !== null),
            $webPage,
        ];
        if ($publisherNode !== null) {
            $graph[] = $publisherNode;
        }
        if (count($questions) >= 2) {
            $graph[] = ['@type' => 'FAQPage', '@id' => PublisherProfile::id($url, 'faq'), 'mainEntity' => $questions];
        }
        return array_merge($graph, $others);
    }

    /**
     * The graph as a script tag, safe inside HTML.
     *
     * @param list<array<string, mixed>> $graph
     */
    public static function script(array $graph): string
    {
        $json = json_encode(['@context' => 'https://schema.org', '@graph' => $graph], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return '<script type="application/ld+json">' . $json . '</script>';
    }

    public static function origin(string $url): string
    {
        $parts = parse_url($url);
        if (!isset($parts['scheme'], $parts['host'])) {
            return $url;
        }
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . '/';
    }

    /**
     * @param list<array> $found
     */
    private function collect(array $blocks, array $page, array &$found): void
    {
        foreach ($blocks as $block) {
            foreach ($block['widgets'] ?? [] as $instance) {
                $definition = $this->widgets->get((string) ($instance['widget'] ?? ''));
                if ($definition instanceof ProvidesStructuredData) {
                    foreach ($definition->structuredData(is_array($instance['config'] ?? null) ? $instance['config'] : [], $page) as $node) {
                        if (is_array($node) && isset($node['@type'])) {
                            $found[] = $node;
                        }
                    }
                }
            }
            $this->collect($block['children'] ?? [], $page, $found);
        }
    }
}
