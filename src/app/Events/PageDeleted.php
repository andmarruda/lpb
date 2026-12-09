<?php
namespace Andmarruda\Lpb\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A page was deleted; it is no longer served, in any language.
 */
final class PageDeleted
{
    use Dispatchable;

    /**
     * @param string $pageId
     * @param string $slug
     * @param string|null $locale The page's own language (ADR 22)
     * @param array<string, string> $localeSlugs Slugs of its other language versions, by locale
     */
    public function __construct(
        public readonly string $pageId,
        public readonly string $slug,
        public readonly ?string $locale = null,
        public readonly array $localeSlugs = [],
    ) {
    }
}
