<?php
namespace Andmarruda\Lpb\Widgets\Library;

use Andmarruda\Lpb\Discovery\Offers;
use Andmarruda\Lpb\Discovery\ProvidesMarkdown;
use Andmarruda\Lpb\Discovery\ProvidesStructuredData;
use Andmarruda\Lpb\Widgets\Schema;
use Andmarruda\Lpb\Widgets\WidgetDefinition;

/**
 * A pricing plan with features.
 */
class PriceTable extends WidgetDefinition implements ProvidesMarkdown, ProvidesStructuredData
{
    public string $name = 'price-table';

    public ?string $label = 'Price table';

    public ?string $category = 'marketing';

    public function schema(Schema $s): Schema
    {
        return $s
            ->string('heading')->translatable()->required()->maxLength(120)->label('Heading')
            ->string('subheading')->translatable()->maxLength(200)->label('Subheading')
            ->string('currency')->translatable()->maxLength(10)->default('$')->label('Currency symbol')
            ->string('price')->translatable()->required()->maxLength(20)->label('Price')
            ->number('offer_price')->min(0)->max(1000000000)->label('Full price (number)')->help('For search engines, when the shown price is not the full price, e.g. 1188 for "12x R$ 99".')
            ->string('offer_currency')->translatable(false)->maxLength(3)->pattern('^[A-Z]{3}$')->label('Currency code')->help('ISO 4217, e.g. BRL or USD.')
            ->string('period')->translatable()->maxLength(40)->label('Period')
            ->array('features', fn (Schema $i) => $i->string('text')->translatable()->required()->maxLength(200)->boolean('included')->default(true))->label('Features')
            ->string('button_text')->translatable()->maxLength(120)->label('Button text')
            ->link('link')->translatable()->label('Link')
            ->string('ribbon')->translatable()->maxLength(40)->label('Ribbon');
    }

    public function example(): array
    {
        return ['heading' => 'Pro', 'currency' => 'R$', 'price' => '49', 'period' => '/month', 'features' => [['text' => 'Unlimited pages'], ['text' => 'Priority support', 'included' => false]], 'button_text' => 'Choose', 'ribbon' => 'Popular'];
    }

    public function toMarkdown(array $config): ?string
    {
        $heading = trim((string) ($config['heading'] ?? ''));
        $price = trim(($config['currency'] ?? '') . ' ' . ($config['price'] ?? '') . ' ' . ($config['period'] ?? ''));
        $lines = ["### {$heading}", '', $price];
        if (($sub = trim((string) ($config['subheading'] ?? ''))) !== '') {
            $lines[] = '';
            $lines[] = $sub;
        }
        $features = [];
        foreach ($config['features'] ?? [] as $feature) {
            if (($text = trim((string) ($feature['text'] ?? ''))) !== '') {
                $features[] = ($feature['included'] ?? true) ? "- {$text}" : "- ~~{$text}~~";
            }
        }
        if ($features !== []) {
            $lines[] = '';
            array_push($lines, ...$features);
        }
        return implode("\n", $lines);
    }

    public function structuredData(array $config, array $page): array
    {
        $included = array_filter($config['features'] ?? [], fn ($f) => ($f['included'] ?? true) && trim((string) ($f['text'] ?? '')) !== '');
        $description = implode('; ', array_map(fn ($f) => trim((string) $f['text']), $included));
        $offer = Offers::offer((string) ($config['heading'] ?? ''), (string) ($config['price'] ?? ''), $config['currency'] ?? null, $description !== '' ? $description : ($config['subheading'] ?? null), $config['link']['url'] ?? null, $config['offer_price'] ?? null, $config['offer_currency'] ?? null);
        return $offer === null ? [] : [$offer];
    }
}
