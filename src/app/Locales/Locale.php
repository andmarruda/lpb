<?php
namespace Andmarruda\Lpb\Locales;

use Andmarruda\Lpb\Exceptions\InvalidValueException;

/**
 * BCP 47 language tags of page versions (ADR 22): validation, the
 * canonical spelling (pt-br becomes pt-BR, zh_hant_tw becomes zh-Hant-TW)
 * and the text direction.
 */
final class Locale
{
    public const MAX_LENGTH = 35;

    private const PATTERN = '/^[A-Za-z]{2,3}(?:[-_][A-Za-z0-9]{1,8})*$/';

    /** Languages written right to left when the tag has no script subtag */
    private const RTL_LANGUAGES = ['ar', 'arc', 'ckb', 'dv', 'fa', 'he', 'iw', 'ks', 'nqo', 'ps', 'sd', 'syr', 'ug', 'ur', 'yi'];

    /** Right-to-left scripts, which decide when the tag names one (az-Arab) */
    private const RTL_SCRIPTS = ['Adlm', 'Arab', 'Hebr', 'Mand', 'Nkoo', 'Rohg', 'Samr', 'Syrc', 'Thaa'];

    public static function isValid(mixed $tag): bool
    {
        return is_string($tag) && strlen($tag) <= self::MAX_LENGTH && preg_match(self::PATTERN, $tag) === 1;
    }

    /**
     * The canonical spelling of a tag: language lowercase, script title
     * case, region uppercase, hyphens.
     *
     * @throws InvalidValueException
     */
    public static function normalize(string $tag): string
    {
        if (!self::isValid($tag)) {
            throw new InvalidValueException("'{$tag}' is not a BCP 47 language tag, such as en, pt-BR or zh-Hant.");
        }

        $parts = explode('-', str_replace('_', '-', $tag));
        foreach ($parts as $index => $part) {
            $parts[$index] = match (true) {
                $index === 0 => strtolower($part),
                strlen($part) === 4 && ctype_alpha($part) => ucfirst(strtolower($part)),
                (strlen($part) === 2 && ctype_alpha($part)) || (strlen($part) === 3 && ctype_digit($part)) => strtoupper($part),
                default => strtolower($part),
            };
        }
        return implode('-', $parts);
    }

    /**
     * Text direction: the script subtag decides, then the language.
     *
     * @return 'ltr'|'rtl'
     */
    public static function dir(string $tag): string
    {
        $parts = explode('-', self::isValid($tag) ? self::normalize($tag) : strtolower($tag));
        foreach (array_slice($parts, 1) as $part) {
            if (strlen($part) === 4 && ctype_alpha($part)) {
                return in_array($part, self::RTL_SCRIPTS, true) ? 'rtl' : 'ltr';
            }
        }
        return in_array($parts[0], self::RTL_LANGUAGES, true) ? 'rtl' : 'ltr';
    }

    /**
     * laravel-page-builder.default_locale, normalized ('en' when unset or invalid).
     */
    public static function default(): string
    {
        try {
            $configured = config('laravel-page-builder.default_locale', 'en');
        } catch (\Throwable) {
            // Outside an application
            $configured = 'en';
        }
        return self::isValid($configured) ? self::normalize($configured) : 'en';
    }

    /**
     * The default language of a page record; pages stored before ADR 22
     * without one have the configured default.
     */
    public static function of(array $page): string
    {
        $locale = $page['locale'] ?? null;
        return is_string($locale) && self::isValid($locale) ? self::normalize($locale) : self::default();
    }
}
