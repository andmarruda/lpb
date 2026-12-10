<?php
namespace Andmarruda\Lpb\Widgets\Library;

use Andmarruda\Lpb\Discovery\ProvidesMarkdown;
use Andmarruda\Lpb\Discovery\ProvidesStructuredData;
use Andmarruda\Lpb\Discovery\Html;
use Andmarruda\Lpb\Widgets\Schema;
use Andmarruda\Lpb\Widgets\WidgetDefinition;

/**
 * Collapsible sections; with multiple, works as a toggle.
 */
class Accordion extends WidgetDefinition implements ProvidesMarkdown, ProvidesStructuredData
{
    public string $name = 'accordion';

    public ?string $label = 'Accordion';

    public ?string $category = 'basic';

    public function schema(Schema $s): Schema
    {
        return $s
            ->array('items', fn (Schema $i) => $i->string('title')->translatable()->required()->maxLength(200)->richText('content'))->required()->min(1)->label('Items')
            ->boolean('multiple')->default(false)->label('Allow several open (toggle)')
            ->boolean('first_open')->default(true)->label('Open the first item');
    }

    public function example(): array
    {
        return ['items' => [['title' => 'What is it?', 'content' => '<p>A page builder.</p>'], ['title' => 'Is it free?', 'content' => '<p>Yes.</p>']]];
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
