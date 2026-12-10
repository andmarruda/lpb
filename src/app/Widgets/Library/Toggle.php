<?php
namespace Andmarruda\Lpb\Widgets\Library;

use Andmarruda\Lpb\Discovery\ProvidesMarkdown;
use Andmarruda\Lpb\Discovery\ProvidesStructuredData;
use Andmarruda\Lpb\Discovery\Html;
use Andmarruda\Lpb\Widgets\Schema;
use Andmarruda\Lpb\Widgets\WidgetDefinition;

/**
 * Collapsible sections that open independently.
 */
class Toggle extends WidgetDefinition implements ProvidesMarkdown, ProvidesStructuredData
{
    public string $name = 'toggle';

    public ?string $label = 'Toggle';

    public ?string $category = 'basic';

    public function schema(Schema $s): Schema
    {
        return $s
            ->array('items', fn (Schema $i) => $i->string('title')->translatable()->required()->maxLength(200)->richText('content'))->required()->min(1)->label('Items')
            ->boolean('first_open')->default(false)->label('Open the first item');
    }

    public function example(): array
    {
        return ['items' => [['title' => 'Shipping', 'content' => '<p>Ships in 2 days.</p>'], ['title' => 'Returns', 'content' => '<p>30 days to return.</p>']]];
    }

    public function toMarkdown(array $config): ?string
    {
        $parts = [];
        foreach ($config['items'] ?? [] as $item) {
            $title = trim((string) ($item['title'] ?? ''));
            $answer = Html::toMarkdown((string) ($item['content'] ?? ''));
            if ($title !== '') {
                $parts[] = "### {$title}" . ($answer !== '' ? "\n\n{$answer}" : '');
            }
        }
        return implode("\n\n", $parts);
    }

    public function structuredData(array $config, array $page): array
    {
        $questions = [];
        foreach ($config['items'] ?? [] as $item) {
            $title = trim((string) ($item['title'] ?? ''));
            $answer = Html::toText((string) ($item['content'] ?? ''));
            if ($title !== '' && $answer !== '') {
                $questions[] = ['@type' => 'Question', 'name' => $title, 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $answer]];
            }
        }
        return $questions;
    }
}
