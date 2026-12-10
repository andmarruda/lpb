<?php

namespace Andmarruda\Lpb\Tests\Unit\Discovery;

use Andmarruda\Lpb\Discovery\CrawlerPolicy;
use Andmarruda\Lpb\Discovery\Html;
use Andmarruda\Lpb\Discovery\Offers;
use Andmarruda\Lpb\Discovery\PublisherProfile;
use Andmarruda\Lpb\Exceptions\InvalidValueException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the values of search and AI discovery (ADR 23)
 */
class DiscoveryValuesTest extends TestCase
{
    /**
     * Test a full profile becomes a schema.org node
     */
    public function test_publisher_profile_to_schema(): void
    {
        $profile = PublisherProfile::fromArray([
            'type' => 'Dentist',
            'name' => 'Clínica Sorriso',
            'url' => 'https://sorriso.example/',
            'telephone' => '+5519999990000',
            'address' => ['street' => 'Rua das Flores, 100', 'locality' => 'Campinas', 'region' => 'SP', 'country' => 'BR'],
            'geo' => ['latitude' => -22.9, 'longitude' => -47.06],
            'opening_hours' => [['days' => ['Mo', 'Tu'], 'opens' => '08:00', 'closes' => '18:00']],
            'area_served' => ['Campinas'],
            'same_as' => ['https://instagram.com/sorriso'],
        ]);
        $node = $profile->toSchema('https://ignored.example/');

        $this->assertSame('Dentist', $node['@type']);
        $this->assertSame('https://sorriso.example/#publisher', $node['@id']);
        $this->assertSame(['@type' => 'PostalAddress', 'streetAddress' => 'Rua das Flores, 100', 'addressLocality' => 'Campinas', 'addressRegion' => 'SP', 'addressCountry' => 'BR'], $node['address']);
        $this->assertSame(['Monday', 'Tuesday'], $node['openingHoursSpecification'][0]['dayOfWeek']);
        $this->assertSame('Campinas', $node['areaServed']);
        $this->assertSame(['@type' => 'GeoCoordinates', 'latitude' => -22.9, 'longitude' => -47.06], $node['geo']);
        $this->assertArrayNotHasKey('email', $node);
    }

    /**
     * Test the profile refuses what it cannot write
     */
    #[DataProvider('badProfiles')]
    public function test_publisher_profile_validation(array $data): void
    {
        $this->expectException(InvalidValueException::class);
        PublisherProfile::fromArray($data);
    }

    public static function badProfiles(): array
    {
        return [
            'unknown key' => [['name' => 'A', 'rating' => 5]],
            'no name' => [['type' => 'Dentist']],
            'type not a schema.org name' => [['name' => 'A', 'type' => 'dentist clinic']],
            'relative url' => [['name' => 'A', 'url' => '/home']],
            'bad hours' => [['name' => 'A', 'opening_hours' => [['days' => ['Monday'], 'opens' => '8h', 'closes' => '18:00']]]],
            'bad geo' => [['name' => 'A', 'geo' => ['latitude' => 120, 'longitude' => 0]]],
            'unknown address key' => [['name' => 'A', 'address' => ['city' => 'Campinas']]],
        ];
    }

    /**
     * Test robots.txt from the default policy, from rules, and when nothing may be indexed
     */
    public function test_crawler_policy_robots(): void
    {
        $this->assertSame("User-agent: *\nAllow: /\n\nSitemap: https://a.example/sitemap.xml\n", (new CrawlerPolicy())->robots(['https://a.example/sitemap.xml']));

        $policy = CrawlerPolicy::fromArray(['rules' => [
            ['user_agent' => '*', 'allow' => ['/']],
            ['user_agent' => 'GPTBot', 'disallow' => ['/']],
        ]]);
        $this->assertSame("User-agent: *\nAllow: /\n\nUser-agent: GPTBot\nDisallow: /\n", $policy->robots());

        $this->assertSame("User-agent: *\nDisallow: /\n", CrawlerPolicy::fromArray(['index' => false])->robots());
        $this->assertContains('ClaudeBot', CrawlerPolicy::KNOWN_AI_AGENTS);
    }

    /**
     * Test rules cannot inject lines into robots.txt
     */
    public function test_crawler_policy_validation(): void
    {
        $this->expectException(InvalidValueException::class);
        CrawlerPolicy::fromArray(['rules' => [['user_agent' => "*\nDisallow: /", 'allow' => ['/']]]]);
    }

    /**
     * Test free-text prices become schema.org amounts and currencies
     */
    #[DataProvider('prices')]
    public function test_offer_amounts(string $price, ?string $amount): void
    {
        $this->assertSame($amount, Offers::amount($price));
    }

    public static function prices(): array
    {
        return [
            ['49', '49'], ['R$ 49,90', '49.90'], ['1.234,56', '1234.56'], ['1,234.56', '1234.56'],
            ['$1,000', '1000'], ['1.000', '1000'], ['9.5', '9.5'], ['on request', null],
        ];
    }

    public function test_offer_node(): void
    {
        $this->assertSame(
            ['@type' => 'Offer', 'name' => 'Pro', 'description' => 'Unlimited pages', 'price' => '49', 'priceCurrency' => 'BRL'],
            Offers::offer('Pro', '49', 'R$', 'Unlimited pages', '/start'),
        );
        $this->assertSame('EUR', Offers::currency('EUR'));
        $this->assertNull(Offers::offer('Pro', 'free'));
    }

    /**
     * Test rich text as plain text, markdown and excerpts
     */
    public function test_html_conversions(): void
    {
        $html = '<h2>Hours</h2><p>Open <strong>every</strong> day.<br>See <a href="https://a.example/map">the map</a>.</p><ul><li>One</li><li>Two &amp; three</li></ul>';
        $this->assertSame('Hours Open every day. See the map. One Two & three', Html::toText($html));
        $this->assertSame("## Hours\n\nOpen **every** day.\nSee [the map](https://a.example/map).\n\n- One\n- Two & three", Html::toMarkdown($html));
        $this->assertSame('Dentists in Campinas…', Html::excerpt('Dentists in Campinas with fast service', 22));
        $this->assertSame('Short', Html::excerpt('Short', 22));
    }
}
