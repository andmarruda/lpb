<?php
namespace Andmarruda\Lpb\Delivery;

use Andmarruda\Lpb\Locales\Locale;
use Closure;

/**
 * URLs of a page's language versions for hreflang alternates (ADR 22). lpb
 * does not choose the URL scheme: the host sets a resolver with
 * Lpb::resolveLocaleUrlUsing(fn (array $page, string $locale, string $slug): string => ...).
 *
 * Without one, the page's own language is at /{slug} and every other
 * language at /{locale}/{slug}, on the application URL.
 */
class LocaleUrls
{
    private ?Closure $resolver = null;

    /**
     * @param callable(array $page, string $locale, string $slug): string|null $resolver Null restores the default
     */
    public function resolveUsing(?callable $resolver): void
    {
        $this->resolver = $resolver === null ? null : Closure::fromCallable($resolver);
    }

    /**
     * @param array $page The page record
     * @param string $locale Language of the version
     * @param string $slug Slug of the version
     */
    public function url(array $page, string $locale, string $slug): string
    {
        if ($this->resolver !== null) {
            return (string) ($this->resolver)($page, $locale, $slug);
        }
        return url(($locale === Locale::of($page) ? '' : '/' . $locale) . '/' . $slug);
    }
}
