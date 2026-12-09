<?php

namespace Andmarruda\Lpb\Tests\Unit\Locales;

use Andmarruda\Lpb\Exceptions\InvalidValueException;
use Andmarruda\Lpb\Locales\Locale;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for BCP 47 tags of language versions (ADR 22)
 */
class LocaleTest extends TestCase
{
    public static function tags(): array
    {
        return [
            'language' => ['EN', 'en'],
            'region' => ['pt-br', 'pt-BR'],
            'underscore' => ['pt_BR', 'pt-BR'],
            'script and region' => ['zh-hant-tw', 'zh-Hant-TW'],
            'numeric region' => ['es-419', 'es-419'],
            'variant' => ['de-CH-1996', 'de-CH-1996'],
        ];
    }

    #[DataProvider('tags')]
    public function test_normalizes(string $tag, string $expected): void
    {
        $this->assertTrue(Locale::isValid($tag));
        $this->assertSame($expected, Locale::normalize($tag));
    }

    /**
     * Test malformed tags are refused
     */
    public function test_rejects_invalid_tags(): void
    {
        foreach (['', 'e', 'english-language-tag-too', 'en-', 'en us', 'pt-BR!', str_repeat('a', 2) . str_repeat('-abcdefgh', 4)] as $tag) {
            $this->assertFalse(Locale::isValid($tag), $tag);
        }
        $this->expectException(InvalidValueException::class);
        Locale::normalize('x');
    }

    /**
     * Test the direction comes from the script subtag, then the language
     */
    public function test_direction(): void
    {
        foreach (['ar', 'ar-EG', 'he', 'fa-IR', 'ur', 'yi', 'ckb', 'az-Arab', 'pa-Arab'] as $tag) {
            $this->assertSame('rtl', Locale::dir($tag), $tag);
        }
        foreach (['en', 'pt-BR', 'tr', 'az-Latn', 'ar-Latn', 'zh-Hant', 'ku'] as $tag) {
            $this->assertSame('ltr', Locale::dir($tag), $tag);
        }
    }

    /**
     * Test pages without a locale have the default one
     */
    public function test_page_locale(): void
    {
        $this->assertSame('en', Locale::default());
        $this->assertSame('en', Locale::of([]));
        $this->assertSame('pt-BR', Locale::of(['locale' => 'pt-br']));
        $this->assertSame('en', Locale::of(['locale' => 'not valid']));
    }
}
