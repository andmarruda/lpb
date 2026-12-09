<?php
namespace Andmarruda\Lpb\Delivery;

use Andmarruda\Lpb\Events\PageArchived;
use Andmarruda\Lpb\Events\PageDeleted;
use Andmarruda\Lpb\Events\PagePublished;
use Andmarruda\Lpb\Events\PageRolledBack;
use Andmarruda\Lpb\Events\PageSlugChanged;
use Andmarruda\Lpb\Events\PageUnpublished;
use Andmarruda\Lpb\Locales\Locale;
use Andmarruda\Lpb\ValueObjects\CacheKey;

/**
 * Keeps delivery pointers in step with publishing: the only invalidation
 * page content needs (ADR 09).
 *
 * The page's own language is reachable by slug alone (locale 'default')
 * and by slug in its locale; a language version (ADR 22) only by slug in
 * its locale. Every event also forgets the page's published languages,
 * which the hreflang alternates are built from.
 */
class UpdatePointers
{
    public function __construct(private PageDeliveryService $delivery)
    {
    }

    public function served(PagePublished|PageRolledBack $event): void
    {
        foreach (self::locales($event->locale, $event->translation) as $locale) {
            // A slug alone prefers the page in the default locale, so another
            // page with the same slug is looked up again rather than pointed at
            if ($locale === CacheKey::DEFAULT && $event->locale !== null && $event->locale !== Locale::default()) {
                $this->delivery->forgetPointer($event->slug, $locale);
                continue;
            }
            $this->delivery->rememberPointer($event->slug, $event->pageId, (string) $event->revisionId, $locale);
        }
        $this->delivery->forgetLocales($event->pageId);
    }

    public function withdrawn(PageUnpublished|PageArchived $event): void
    {
        foreach (self::locales($event->locale, $event->translation) as $locale) {
            $this->delivery->forgetPointer($event->slug, $locale);
        }
        $this->delivery->forgetLocales($event->pageId);
    }

    public function deleted(PageDeleted $event): void
    {
        foreach (self::locales($event->locale, false) as $locale) {
            $this->delivery->forgetPointer($event->slug, $locale);
        }
        foreach ($event->localeSlugs as $locale => $slug) {
            $this->delivery->forgetPointer($slug, (string) $locale);
        }
        $this->delivery->forgetLocales($event->pageId);
    }

    public function renamed(PageSlugChanged $event): void
    {
        foreach (self::locales($event->locale, $event->translation) as $locale) {
            $this->delivery->forgetPointer($event->oldSlug, $locale);
            $this->delivery->forgetPointer($event->newSlug, $locale);
        }
        $this->delivery->forgetLocales($event->pageId);
    }

    /**
     * Events handled, mapped to the handling method.
     *
     * @return array<class-string, string>
     */
    public static function listens(): array
    {
        return [
            PagePublished::class => 'served',
            PageRolledBack::class => 'served',
            PageUnpublished::class => 'withdrawn',
            PageArchived::class => 'withdrawn',
            PageDeleted::class => 'deleted',
            PageSlugChanged::class => 'renamed',
        ];
    }

    /**
     * Pointer locales of a version.
     *
     * @return string[]
     */
    private static function locales(?string $locale, bool $translation): array
    {
        if ($translation) {
            return [(string) $locale];
        }
        return $locale === null ? [CacheKey::DEFAULT] : [CacheKey::DEFAULT, $locale];
    }
}
