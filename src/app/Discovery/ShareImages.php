<?php
namespace Andmarruda\Lpb\Discovery;

use Andmarruda\Lpb\Contracts\SettingsRepositoryInterface;
use Andmarruda\Lpb\Contracts\ShareImageCapturerInterface;
use Andmarruda\Lpb\Media\MediaStorage;
use Throwable;

/**
 * Generated share images (ADR 23): the first screen of a published page,
 * stored as media in the "share" collection and remembered per page and
 * language with the revision and design version it shows. A new picture is
 * taken only when one of those changed.
 */
class ShareImages
{
    public const COLLECTION = 'share';

    public function __construct(
        private SettingsRepositoryInterface $settings,
        private MediaStorage $media,
        private ?ShareImageCapturerInterface $capturer,
        private int $width = 1200,
        private int $height = 630,
    ) {
    }

    /**
     * The stored image of a page in a language, if any.
     *
     * @return array{url: string, width: int, height: int, media_id: int|string, revision_id: string|null, design_version: int|null}|null
     */
    public function find(string $pageId, ?string $locale): ?array
    {
        $stored = $this->settings->get(self::key($pageId, $locale));
        $image = is_string($stored) ? json_decode($stored, true) : $stored;
        return is_array($image) && isset($image['url']) ? $image : null;
    }

    /**
     * Take the picture of a published payload, unless the stored one already
     * shows this revision and design version.
     *
     * @param array $payload A published payload
     * @param string $url Where a browser opens it
     * @param string|null $alt Text of the image
     * @return array|null The stored image, or null when no capturer is set or the capture failed
     */
    public function generate(array $payload, string $url, ?string $alt = null): ?array
    {
        $pageId = (string) ($payload['page']['id'] ?? '');
        if ($pageId === '' || $this->capturer === null) {
            return null;
        }
        $locale = $payload['locale'] ?? null;
        $current = $this->find($pageId, $locale);
        if ($current !== null && ($current['revision_id'] ?? null) === ($payload['revision_id'] ?? null)
            && ($current['design_version'] ?? null) === ($payload['design_version'] ?? null)) {
            return $current;
        }

        $bytes = $this->capturer->capture($url, $this->width, $this->height);
        if ($bytes === null) {
            return $current;
        }

        try {
            $extension = str_starts_with($bytes, "\x89PNG") ? 'png' : 'jpg';
            $slug = preg_replace('/[^a-z0-9-]+/', '-', strtolower((string) ($payload['page']['slug'] ?? 'page')));
            $record = $this->media->storeContents("share-{$slug}.{$extension}", $bytes, [
                'collection' => self::COLLECTION,
                // Never shown in a page; variants would also bump the design version and
                // so ask for a new picture on the next publish, without end
                'variants' => false,
                'meta' => array_filter(['alt' => $alt, 'width' => $this->width, 'height' => $this->height]),
            ]);
        } catch (Throwable) {
            return $current;
        }

        $url = (string) $this->media->url($record);
        $image = [
            // Absolute: link preview bots do not resolve relative URLs
            'url' => preg_match('#^https?://#i', $url) ? $url : url($url),
            'width' => $this->width,
            'height' => $this->height,
            'media_id' => $record['id'],
            'revision_id' => $payload['revision_id'] ?? null,
            'design_version' => $payload['design_version'] ?? null,
        ];
        // Settings hold scalars: the image is stored as JSON
        $this->settings->set(self::key($pageId, $locale), json_encode($image, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        return $image;
    }

    private static function key(string $pageId, ?string $locale): string
    {
        return 'share_image:' . $pageId . ':' . ($locale ?? '');
    }
}
