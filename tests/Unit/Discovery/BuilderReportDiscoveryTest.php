<?php

namespace Andmarruda\Lpb\Tests\Unit\Discovery;

use Andmarruda\Lpb\Discovery\Offers;
use Andmarruda\Lpb\Discovery\PageMarkdown;
use Andmarruda\Lpb\Validation\ConfigValidator;
use Andmarruda\Lpb\Widgets\Library\Library;
use Andmarruda\Lpb\Widgets\WidgetRegistry;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;

/**
 * Offer prices (ADR 26) and section links in page markdown (ADR 28)
 */
class BuilderReportDiscoveryTest extends TestCase
{
    /**
     * Test an explicit offer price wins, and installment text gives no price
     */
    public function test_offer_prices(): void
    {
        $this->assertSame(
            ['@type' => 'Offer', 'name' => 'Pro', 'price' => '1188', 'priceCurrency' => 'BRL'],
            Offers::offer('Pro', '12x R$ 99', null, null, null, 1188, 'BRL'),
        );
        $this->assertSame('1188.5', Offers::offer('Pro', 'R$ 99', null, null, null, 1188.5)['price']);
        $this->assertSame('BRL', Offers::offer('Pro', 'R$ 99', null, null, null, 1188)['priceCurrency'], 'currency from the price text');

        foreach (['12x R$ 99', '12x de R$ 99', 'R$ 99/mês', 'R$ 99 por mês', '$9 per month', '$9/mo', '9 € al mes'] as $price) {
            $this->assertNull(Offers::offer('Pro', $price), $price);
        }
        $this->assertSame('99', Offers::offer('Pro', 'R$ 99')['price']);
    }

    /**
     * Test an anchored block gets its fragment URL under its heading, or before its content
     */
    public function test_markdown_links_anchored_sections(): void
    {
        $registry = new WidgetRegistry(new Container(), new ConfigValidator());
        foreach (Library::DEFINITIONS as $definition) {
            $registry->register($definition);
        }
        $heading = fn (string $text) => ['widget' => 'heading', 'config' => ['text' => $text, 'tag' => 'h2']];
        $payload = ['page' => ['title' => 'Home'], 'blocks' => [
            ['anchor' => 'prices', 'widgets' => [$heading('Prices')], 'children' => []],
            ['widgets' => [$heading('Team')], 'children' => [['anchor' => 'contact us', 'widgets' => [['widget' => 'text', 'config' => ['content' => '<p>Call us.</p>']]], 'children' => []]]],
        ]];

        $markdown = (new PageMarkdown($registry))->render($payload, 'https://example.com/home#old');
        $this->assertStringContainsString("## Prices\n<https://example.com/home#prices>", $markdown);
        $this->assertStringContainsString("<https://example.com/home#contact%20us>\n\n", $markdown);
        $this->assertStringNotContainsString('#old', $markdown);
        $this->assertStringNotContainsString('<https', (new PageMarkdown($registry))->render($payload));
    }
}
