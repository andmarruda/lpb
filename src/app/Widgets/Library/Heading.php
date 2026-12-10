<?php
namespace Andmarruda\Lpb\Widgets\Library;

use Andmarruda\Lpb\Discovery\ProvidesMarkdown;
use Andmarruda\Lpb\Widgets\Schema;
use Andmarruda\Lpb\Widgets\WidgetDefinition;

/**
 * A title or heading.
 */
class Heading extends WidgetDefinition implements ProvidesMarkdown
{
    public string $name = 'heading';

    public ?string $label = 'Heading';

    public ?string $category = 'basic';

    public function schema(Schema $s): Schema
    {
        return $s
            ->string('text')->translatable()->required()->maxLength(500)->label('Text')
            ->enum('tag', ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'div', 'span'])->default('h2')->label('HTML tag')
            ->enum('align', ['left', 'center', 'right', 'justify'])->label('Alignment')
            ->link('link')->translatable()->label('Link');
    }

    public function example(): array
    {
        return ['text' => 'Build pages faster', 'tag' => 'h2', 'align' => 'center'];
    }

    public function toMarkdown(array $config): ?string
    {
        $text = trim((string) ($config['text'] ?? ''));
        if ($text === '') {
            return '';
        }
        $tag = (string) ($config['tag'] ?? 'h2');
        return preg_match('/^h([1-6])$/', $tag, $m) ? str_repeat('#', (int) $m[1]) . ' ' . $text : $text;
    }
}
