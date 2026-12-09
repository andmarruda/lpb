<?php
namespace Andmarruda\Lpb\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A page's slug changed; the delivery pointer of the old slug is stale.
 * For a language version (ADR 22), $translation is true and the slugs are
 * the version's.
 */
final class PageSlugChanged
{
    use Dispatchable;

    public function __construct(
        public readonly string $pageId,
        public readonly string $oldSlug,
        public readonly string $newSlug,
        public readonly ?string $locale = null,
        public readonly bool $translation = false,
    ) {
    }
}
