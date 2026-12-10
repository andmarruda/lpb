<?php
namespace Andmarruda\Lpb\Contracts;

/**
 * Takes a picture of a page's first screen for its share image (ADR 23).
 * It needs a browser, which lives on the host's servers, as for the still
 * previews of ADR 20.
 */
interface ShareImageCapturerInterface
{
    /**
     * @param string $url A URL a browser can open (published page or preview)
     * @return string|null PNG or JPEG bytes, or null when the capture failed. Never throws.
     */
    public function capture(string $url, int $width, int $height): ?string;
}
