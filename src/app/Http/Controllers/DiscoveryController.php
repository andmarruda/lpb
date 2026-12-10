<?php
namespace Andmarruda\Lpb\Http\Controllers;

use Andmarruda\Lpb\Delivery\PageDeliveryService;
use Andmarruda\Lpb\Discovery\Discovery;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Crawl files next to the optional page route (ADR 23), when
 * laravel-page-builder.discovery.routes is on.
 */
class DiscoveryController extends Controller
{
    public function __construct(private Discovery $discovery, private PageDeliveryService $delivery)
    {
    }

    public function robots(): Response
    {
        return $this->text($this->discovery->robots([url('/sitemap.xml')]));
    }

    public function sitemap(): Response
    {
        return response($this->discovery->sitemap($this->delivery->allPublished()), 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    public function llms(): Response
    {
        return $this->text($this->found($this->discovery->llms($this->delivery->allPublished())));
    }

    public function llmsFull(): Response
    {
        return $this->text($this->found($this->discovery->llmsFull($this->delivery->allPublished())));
    }

    public function markdown(Request $request): Response
    {
        $locale = $request->route('locale');
        $payload = $this->delivery->find((string) $request->route('slug'), is_string($locale) ? $locale : null);
        if ($payload === null || !$this->discovery->policy($payload)->llms || !$this->discovery->policy($payload)->index) {
            throw new NotFoundHttpException();
        }
        return response($this->discovery->markdown($payload), 200, ['Content-Type' => 'text/markdown; charset=UTF-8']);
    }

    private function found(string $text): string
    {
        return $text !== '' ? $text : throw new NotFoundHttpException();
    }

    private function text(string $text): Response
    {
        return response($text, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
