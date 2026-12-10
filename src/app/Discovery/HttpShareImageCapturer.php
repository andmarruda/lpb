<?php
namespace Andmarruda\Lpb\Discovery;

use Andmarruda\Lpb\Contracts\ShareImageCapturerInterface;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks a capture endpoint (laravel-page-builder.share_image.capture_url) for
 * the picture: it receives {"url", "width", "height"} and answers with the
 * image bytes (image/png or image/jpeg).
 */
class HttpShareImageCapturer implements ShareImageCapturerInterface
{
    public function __construct(private Http $http, private string $endpoint, private float $timeout = 20.0)
    {
    }

    public function capture(string $url, int $width, int $height): ?string
    {
        try {
            $response = $this->http->timeout($this->timeout)->post($this->endpoint, ['url' => $url, 'width' => $width, 'height' => $height]);
        } catch (Throwable $e) {
            Log::warning('lpb share image capture failed', ['error' => $e->getMessage()]);
            return null;
        }
        $type = (string) $response->header('Content-Type');
        if (!$response->successful() || !preg_match('#^image/(png|jpeg)#', $type) || $response->body() === '') {
            Log::warning('lpb share image capture failed', ['status' => $response->status(), 'type' => $type]);
            return null;
        }
        return $response->body();
    }
}
