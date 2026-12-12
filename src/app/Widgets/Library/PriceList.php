<?php
namespace Andmarruda\Lpb\Widgets\Library;

use Andmarruda\Lpb\Discovery\Offers;
use Andmarruda\Lpb\Discovery\ProvidesMarkdown;
use Andmarruda\Lpb\Discovery\ProvidesStructuredData;
use Andmarruda\Lpb\Widgets\Schema;
use Andmarruda\Lpb\Widgets\WidgetDefinition;

/**
 * A menu-style list of items and prices.
 */
class PriceList extends WidgetDefinition implements ProvidesMarkdown, ProvidesStructuredData
{
    public string $name = 'price-list';

    public ?string $label = 'Price list';

    public ?string $category = 'marketing';

    public function schema(Schema $s): Schema
    {
        return $s
            ->array('items', fn (Schema $i) => $i->string('title')->translatable()->required()->maxLength(200)->string('price')->translatable()->required()->maxLength(40)->number('offer_price')->min(0)->max(1000000000)->label('Full price (number)')->string('offer_currency')->translatable(false)->maxLength(3)->pattern('^[A-Z]{3}$')->label('Currency code')->string('description')->translatable()->maxLength(500)->media('image')->link('link')->translatable())->required()->label('Items');
    }

    public function example(): array
    {
        return ['items' => [['title' => 'Espresso', 'price' => 'R$ 6'], ['title' => 'Cappuccino', 'price' => 'R$ 9', 'description' => 'With steamed milk']]];
    }

    public function toMarkdown(array $config): ?string
    {
        $lines = [];
        foreach ($config['items'] ?? [] as $item) {
            $title = trim((string) ($item['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $description = trim((string) ($item['description'] ?? ''));
            $lines[] = "- **{$title}**: " . trim((string) ($item['price'] ?? '')) . ($description !== '' ? " ({$description})" : '');
        }
        return implode("\n", $lines);
    }

    public function structuredData(array $config, array $page): array
    {
        $offers = [];
        foreach ($config['items'] ?? [] as $item) {
            $offer = Offers::offer((string) ($item['title'] ?? ''), (string) ($item['price'] ?? ''), null, $item['description'] ?? null, $item['link']['url'] ?? null, $item['offer_price'] ?? null, $item['offer_currency'] ?? null);
            if ($offer !== null) {
                $offers[] = $offer;
            }
        }
        return $offers;
    }
}
