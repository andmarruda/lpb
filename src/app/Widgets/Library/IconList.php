<?php
namespace Andmarruda\Lpb\Widgets\Library;

use Andmarruda\Lpb\Discovery\ProvidesMarkdown;
use Andmarruda\Lpb\Widgets\Schema;
use Andmarruda\Lpb\Widgets\WidgetDefinition;

/**
 * A list of items with icons.
 */
class IconList extends WidgetDefinition implements ProvidesMarkdown
{
    public string $name = 'icon-list';

    public ?string $label = 'Icon list';

    public ?string $category = 'basic';

    public function schema(Schema $s): Schema
    {
        return $s
            ->array('items', fn (Schema $i) => $i->string('text')->translatable()->required()->maxLength(300)->string('icon')->translatable(false)->maxLength(60)->link('link')->translatable())->required()->label('Items')
            ->enum('layout', ['vertical', 'horizontal'])->default('vertical')->label('Layout');
    }

    public function example(): array
    {
        return ['items' => [['text' => 'Free shipping', 'icon' => 'check'], ['text' => '24/7 support', 'icon' => 'check']]];
    }

    public function toMarkdown(array $config): ?string
    {
        $lines = [];
        foreach ($config['items'] ?? [] as $item) {
            $text = trim((string) ($item['text'] ?? ''));
            $url = $item['link']['url'] ?? null;
            if ($text !== '') {
                $lines[] = '- ' . (is_string($url) && $url !== '' ? "[{$text}]({$url})" : $text);
            }
        }
        return implode("\n", $lines);
    }
}
