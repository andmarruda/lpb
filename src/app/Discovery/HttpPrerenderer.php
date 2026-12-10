<?php
namespace Andmarruda\Lpb\Discovery;

use Andmarruda\Lpb\Contracts\PrerendererInterface;
use Andmarruda\Lpb\Delivery\DeliveryCache;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Posts the payload to a Node render endpoint (laravel-page-builder.prerender.url)
 * that answers with the markup, using the frontend packages' prerender()
 * (ADR 23). The endpoint receives {"payload": …} and answers with
 * {"html": "…"} or with the markup as text/html.
 *
 * Any failure (timeout, error status, empty answer) returns null: a page is
 * never held back because the renderer is down. Published payloads are
 * cached by revision and design version; previews are not.
 */
class HttpPrerenderer implements PrerendererInterface
{
    public function __construct(private Http $http, private DeliveryCache $cache, private string $url, private float $timeout = 3.0)
    {
    }

    public function render(array $payload): ?string
    {
        $key = isset($payload['revision_id'], $payload['design_version'])
            ? 'lpb:prerender:' . $payload['revision_id'] . ':' . $payload['design_version'] . ':' . ($payload['locale'] ?? '')
            : null;
        if ($key !== null && is_string($cached = $this->cache->get($key))) {
            return $cached;
        }

        try {
            $response = $this->http->timeout($this->timeout)->acceptJson()->post($this->url, ['payload' => $payload]);
            if (!$response->successful()) {
                Log::warning('lpb prerender failed', ['status' => $response->status()]);
                return null;
            }
            $html = str_contains((string) $response->header('Content-Type'), 'json')
                ? $response->json('html')
                : $response->body();
        } catch (Throwable $e) {
            Log::warning('lpb prerender failed', ['error' => $e->getMessage()]);
            return null;
        }

        if (!is_string($html) || trim($html) === '') {
            return null;
        }
        if ($key !== null) {
            $this->cache->put($key, $html, $this->cache->contentTtl());
        }
        return $html;
    }
}
