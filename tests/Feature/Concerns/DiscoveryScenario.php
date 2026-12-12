<?php

namespace Andmarruda\Lpb\Tests\Feature\Concerns;

use Andmarruda\Lpb\Contracts\PrerendererInterface;
use Andmarruda\Lpb\Contracts\ShareImageCapturerInterface;
use Andmarruda\Lpb\Delivery\DeliveryCache;
use Andmarruda\Lpb\Discovery\Discovery;
use Andmarruda\Lpb\Discovery\HttpPrerenderer;
use Andmarruda\Lpb\Discovery\PageMarkdown;
use Andmarruda\Lpb\Discovery\StructuredData;
use Andmarruda\Lpb\Widgets\WidgetRegistry;
use Andmarruda\Lpb\Discovery\ShareImages;
use Andmarruda\Lpb\Facades\Lpb;
use Andmarruda\Lpb\Http\Shell;
use Andmarruda\Lpb\Providers\DatabaseAbstractionServiceProvider;
use Andmarruda\Lpb\Support\Ulid;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Search and AI discovery of published pages (ADR 23), shared by every
 * driver. The using class prepares the database.
 */
trait DiscoveryScenario
{
    private function discoveryEditor(): void
    {
        Gate::define('lpb.edit', fn ($user = null) => $user !== null);
        Gate::define('lpb.publish', fn ($user = null) => $user !== null);
        $this->actingAs(new GenericUser(['id' => 7]));
        // The built-in library (off in the test suites), and resolvers on a
        // fresh singleton for every test
        config(['laravel-page-builder.widgets.library' => true]);
        foreach ([WidgetRegistry::class, Discovery::class, ShareImages::class, PageMarkdown::class, StructuredData::class] as $class) {
            $this->app->forgetInstance($class);
        }
    }

    private function widget(string $name, array $config): array
    {
        return ['id' => Ulid::generate(), 'widget' => $name, 'schema_version' => 1, 'config' => $config, 'styles' => []];
    }

    /**
     * A published pt-BR page with a heading, text, FAQ, a price table and a button; returns its id.
     */
    private function discoveryPage(array $seo = [], string $heading = 'Clínica Sorriso'): string
    {
        $page = $this->postJson('/lpb/api/editor/pages', ['title' => 'Clínica', 'slug' => 'clinica', 'locale' => 'pt-BR'])->assertCreated()->json();
        $this->putJson("/lpb/api/editor/pages/{$page['id']}/tree", ['expected_version' => 0, 'tree' => ['blocks' => [[
            'id' => Ulid::generate(), 'type' => 'flex', 'styles' => [], 'children' => [[
                'id' => Ulid::generate(), 'type' => 'flex', 'styles' => [], 'children' => [],
                'widgets' => [
                    $this->widget('toggle', ['items' => [
                        ['title' => 'Atendem convênio?', 'content' => '<p>Sim, os principais.</p>'],
                        ['title' => 'Tem estacionamento?', 'content' => '<p>Sim, gratuito.</p>'],
                    ]]),
                    $this->widget('price-table', ['heading' => 'Limpeza', 'currency' => 'R$', 'price' => '149,90', 'features' => [['text' => 'Raio-X incluso']]]),
                    $this->widget('button', ['text' => 'Agendar', 'link' => ['url' => 'https://wa.me/5519999990000']]),
                ],
            ]],
            'widgets' => [
                $this->widget('heading', ['text' => $heading, 'tag' => 'h1']),
                $this->widget('text', ['content' => '<p>Dentistas em Campinas com atendimento rápido e de confiança para toda a família.</p>']),
            ],
        ]]]])->assertOk();
        if ($seo !== []) {
            $this->patchJson("/lpb/api/editor/pages/{$page['id']}", ['seo' => $seo])->assertOk();
        }
        $this->postJson("/lpb/api/editor/pages/{$page['id']}/publish")->assertOk();
        return (string) $page['id'];
    }

    private function jsonLd(string $html): array
    {
        $this->assertSame(1, preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $match));
        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, array>
     */
    private function nodesByType(array $ld): array
    {
        $nodes = [];
        foreach ($ld['@graph'] as $node) {
            $nodes[$node['@type']] = $node;
        }
        return $nodes;
    }

    /**
     * Test the head without any host input: derived description, canonical, twitter card, page graph and FAQ
     */
    public function test_head_without_host_inputs(): void
    {
        $this->discoveryEditor();
        $this->discoveryPage();
        $html = Lpb::view('clinica')->getContent();

        $this->assertStringContainsString('<title>Clínica</title>', $html);
        $this->assertStringContainsString('<meta name="description" content="Dentistas em Campinas com atendimento rápido e de confiança para toda a família.">', $html);
        $this->assertStringContainsString('<link rel="canonical" href="' . url('/clinica') . '">', $html);
        $this->assertStringContainsString('<link rel="alternate" type="text/markdown" href="' . url('/clinica') . '.md">', $html);
        $this->assertStringContainsString('<meta name="twitter:card" content="summary">', $html);
        $this->assertStringNotContainsString('noindex', $html);

        $nodes = $this->nodesByType($this->jsonLd($html));
        $this->assertSame(['WebSite', 'WebPage', 'FAQPage'], array_keys($nodes));
        $this->assertSame('pt-BR', $nodes['WebPage']['inLanguage']);
        $this->assertSame(['@type' => 'Answer', 'text' => 'Sim, gratuito.'], $nodes['FAQPage']['mainEntity'][1]['acceptedAnswer']);
    }

    /**
     * Test the publisher, its offers and the crawler policy reach the head
     */
    public function test_publisher_and_policy(): void
    {
        $this->discoveryEditor();
        $this->discoveryPage();
        Lpb::describePublisherUsing(fn (array $page) => [
            'type' => 'Dentist', 'name' => 'Clínica Sorriso', 'url' => 'https://sorriso.example/',
            'address' => ['locality' => 'Campinas', 'region' => 'SP', 'country' => 'BR'], 'telephone' => '+5519999990000',
        ]);
        $html = Lpb::view('clinica')->getContent();
        $nodes = $this->nodesByType($this->jsonLd($html));

        $this->assertStringContainsString('<meta property="og:site_name" content="Clínica Sorriso">', $html);
        $this->assertSame('https://sorriso.example/#publisher', $nodes['WebSite']['publisher']['@id']);
        $this->assertSame([['@type' => 'Offer', 'name' => 'Limpeza', 'description' => 'Raio-X incluso', 'price' => '149.90', 'priceCurrency' => 'BRL']], $nodes['Dentist']['makesOffer']);
        $this->assertArrayNotHasKey('Review', $nodes);

        Lpb::crawlerPolicyUsing(fn (?array $page) => ['index' => false, 'llms' => false]);
        $html = Lpb::view('clinica')->getContent();
        $this->assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $html);
        $this->assertStringNotContainsString('text/markdown', $html);
    }

    /**
     * Test seo set in the editor wins over derived values, and text cannot break out of the JSON-LD script
     */
    public function test_explicit_seo_and_escaping(): void
    {
        $this->discoveryEditor();
        $this->discoveryPage([
            'title' => 'Dentista em Campinas', 'description' => 'Escrita à mão.', 'og_image' => 'https://cdn.example/share.png',
            'canonical' => 'https://sorriso.example/',
        ], 'Fim </script><script>alert(1)</script>');
        $html = Lpb::view('clinica')->getContent();

        $this->assertStringContainsString('<title>Dentista em Campinas</title>', $html);
        $this->assertStringContainsString('<meta name="description" content="Escrita à mão.">', $html);
        $this->assertStringContainsString('<link rel="canonical" href="https://sorriso.example/">', $html);
        $this->assertStringContainsString('<meta property="og:image" content="https://cdn.example/share.png">', $html);
        $this->assertStringContainsString('<meta name="twitter:card" content="summary_large_image">', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('https://sorriso.example/index.md', $html);
    }

    /**
     * Test a draft preview is never indexed
     */
    public function test_previews_are_not_indexed(): void
    {
        $this->discoveryEditor();
        $page = $this->discoveryPage();
        $payload = Lpb::delivery()->preview($page);
        $head = Lpb::discovery()->head($payload);

        $this->assertSame('noindex, nofollow', $head['robots']);
        $this->assertNull($head['markdown']);
    }

    /**
     * Test the markdown version and the crawl files
     */
    public function test_markdown_and_crawl_files(): void
    {
        $this->discoveryEditor();
        $this->discoveryPage();
        $payload = Lpb::delivery()->find('clinica');
        $markdown = Lpb::discovery()->markdown($payload);

        $this->assertStringStartsWith("# Clínica Sorriso\n\nDentistas em Campinas", $markdown);
        $this->assertStringContainsString("### Atendem convênio?\n\nSim, os principais.", $markdown);
        $this->assertStringContainsString("### Limpeza\n\nR$ 149,90\n\n- Raio-X incluso", $markdown);
        $this->assertStringContainsString('[Agendar](https://wa.me/5519999990000)', $markdown);

        $payloads = Lpb::delivery()->allPublished();
        $this->assertCount(1, $payloads);
        $sitemap = Lpb::discovery()->sitemap($payloads);
        $this->assertStringContainsString('<loc>' . url('/clinica') . '</loc>', $sitemap);
        $this->assertMatchesRegularExpression('#<lastmod>\d{4}-\d\d-\d\dT#', $sitemap);

        $llms = Lpb::discovery()->llms($payloads);
        $this->assertStringStartsWith("# Clínica\n\n> Dentistas em Campinas", $llms);
        $this->assertStringContainsString('- [Clínica](' . url('/clinica') . '.md): Dentistas', $llms);
        $this->assertStringContainsString('### Tem estacionamento?', Lpb::discovery()->llmsFull($payloads));

        Lpb::crawlerPolicyUsing(fn (?array $page) => ['index' => false]);
        $this->assertStringNotContainsString('<url>', Lpb::discovery()->sitemap($payloads));
        $this->assertSame('', Lpb::discovery()->llms($payloads));
        $this->assertSame("User-agent: *\nDisallow: /\n", Lpb::discovery()->robots());
    }

    /**
     * Test the discovery routes next to the page route
     */
    public function test_discovery_routes(): void
    {
        $this->discoveryEditor();
        $this->discoveryPage();
        config(['laravel-page-builder.routes.pages' => '/{slug}', 'laravel-page-builder.discovery.routes' => true]);
        $this->app['router']->group([], dirname((new \ReflectionClass(DatabaseAbstractionServiceProvider::class))->getFileName()) . '/../../routes/lpb.php');
        $this->app['router']->getRoutes()->refreshNameLookups();

        $this->get('/robots.txt')->assertOk()->assertSee('Sitemap: ' . url('/sitemap.xml'), false);
        $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
        $this->get('/llms.txt')->assertOk()->assertSee('## Pages', false);
        $this->get('/llms-full.txt')->assertOk();
        $this->get('/clinica.md')->assertOk()->assertHeader('Content-Type', 'text/markdown; charset=UTF-8')->assertSee('# Clínica Sorriso', false);
        $this->get('/nope.md')->assertNotFound();
        $this->get('/clinica')->assertOk();
    }

    /**
     * Test the body carries prerendered markup, cached by revision, and falls back to an empty body
     */
    public function test_prerendered_body(): void
    {
        $this->discoveryEditor();
        $page = $this->discoveryPage();
        Http::fake(['render.test/*' => Http::response(['html' => '<div class="lpb-page"><h1>Clínica Sorriso</h1></div>'])]);
        $this->app->instance(PrerendererInterface::class, new HttpPrerenderer(Http::getFacadeRoot(), app(DeliveryCache::class), 'http://render.test/render'));

        $html = Lpb::view('clinica')->getContent();
        $this->assertStringContainsString('<div id="lpb-app" data-lpb-prerendered><div class="lpb-page"><h1>Clínica Sorriso</h1></div></div><script type="application/json" id="lpb-page">', $html);
        Lpb::view('clinica');
        Http::assertSentCount(config('laravel-page-builder.cache.enabled', true) ? 1 : 2);
        Http::assertSent(fn ($request) => $request['payload']['page']['slug'] === 'clinica');

        // A preview is never cached, so it reaches the renderer, which is down
        $down = (new HttpFactory())->fake(['render.test/*' => HttpFactory::response('down', 500)]);
        $this->app->instance(PrerendererInterface::class, new HttpPrerenderer($down, app(DeliveryCache::class), 'http://render.test/render'));
        $this->assertStringStartsWith('<div id="lpb-app"></div><script type="application/json" id="lpb-page">', Shell::body(Lpb::delivery()->preview($page)));
    }

    /**
     * Test share images: generated once per revision, overridden by the host's resolver and by seo.og_image
     */
    public function test_share_images(): void
    {
        Storage::fake('public');
        $this->discoveryEditor();
        $capturer = new class implements ShareImageCapturerInterface {
            public int $calls = 0;
            public function capture(string $url, int $width, int $height): ?string
            {
                $this->calls++;
                // A 1200x630 PNG header (only the header is read)
                return substr_replace(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='), pack('NN', 1200, 630), 16, 8);
            }
        };
        $this->app->instance(ShareImageCapturerInterface::class, $capturer);
        // Share images get no variants (ADR 27): they would bump the design version and ask for a new picture
        $variants = new class implements \Andmarruda\Lpb\Contracts\ImageVariantGeneratorInterface {
            public int $calls = 0;
            public function generate(string $contents, string $mime, array $widths): array
            {
                $this->calls++;
                return [];
            }
        };
        $this->app->instance(\Andmarruda\Lpb\Contracts\ImageVariantGeneratorInterface::class, $variants);
        $this->app->forgetInstance(\Andmarruda\Lpb\Media\MediaStorage::class);
        $this->app->forgetInstance(ShareImages::class);
        $this->app->forgetInstance(Discovery::class);
        $this->discoveryPage();
        $payload = Lpb::delivery()->find('clinica');

        $image = Lpb::discovery()->shareImages()->generate($payload, url('/clinica'), 'Clínica');
        $this->assertSame([1200, 630], [$image['width'], $image['height']]);
        Lpb::discovery()->shareImages()->generate($payload, url('/clinica'));
        $this->assertSame(1, $capturer->calls);
        $this->assertSame(0, $variants->calls);

        $html = Lpb::view('clinica')->getContent();
        $this->assertStringContainsString('<meta property="og:image" content="' . $image['url'], $html);
        $this->assertStringContainsString('<meta property="og:image:width" content="1200">', $html);

        Lpb::shareImageUsing(fn (array $page) => ['url' => 'https://cdn.example/host.png', 'width' => 800, 'height' => 418, 'alt' => 'Fachada']);
        $html = Lpb::view('clinica')->getContent();
        $this->assertStringContainsString('<meta property="og:image" content="https://cdn.example/host.png">', $html);
        $this->assertStringContainsString('<meta property="og:image:alt" content="Fachada">', $html);
    }
}
