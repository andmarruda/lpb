<?php
namespace Andmarruda\Lpb\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A change to what visitors are served for a page (ADR 08). Listeners keep
 * the delivery pointer up to date and send webhooks.
 *
 * A language version (ADR 22) fires the same events with $translation
 * true, its locale and its own slug; events of the page's own language
 * carry the page's locale and $translation false.
 */
abstract class PageEvent
{
    use Dispatchable;

    /**
     * @param string $pageId
     * @param string $slug
     * @param string|null $revisionId The revision now served, or null when the page is not served
     * @param string|null $by Opaque user identifier
     * @param string|null $locale Language of the version (ADR 22)
     * @param bool $translation Whether the version is a language other than the page's own
     */
    public function __construct(
        public readonly string $pageId,
        public readonly string $slug,
        public readonly ?string $revisionId,
        public readonly ?string $by = null,
        public readonly ?string $locale = null,
        public readonly bool $translation = false,
    ) {
    }
}
