<?php
namespace Andmarruda\Lpb\Widgets\Library;

use Andmarruda\Lpb\Discovery\ProvidesMarkdown;
use Andmarruda\Lpb\Widgets\Schema;
use Andmarruda\Lpb\Widgets\WidgetDefinition;

/**
 * A single image with optional caption and link.
 */
class Image extends WidgetDefinition implements ProvidesMarkdown
{
    public string $name = 'image';

    public ?string $label = 'Image';

    public ?string $category = 'basic';

    public function schema(Schema $s): Schema
    {
        $s
            ->media('image')->required()->label('Image')
            ->string('alt')->translatable()->maxLength(300)->label('Alternative text')
            ->string('caption')->translatable()->maxLength(500)->label('Caption')
            ->link('link')->translatable()->label('Link');
        return ImageLoading::fields($s);
    }

    public function example(): array
    {
        return ['image' => ['$media' => 1], 'alt' => 'A mountain at sunrise', 'caption' => 'Sunrise'];
    }

    public function toMarkdown(array $config): ?string
    {
        $alt = trim((string) ($config['alt'] ?? $config['image']['meta']['alt'] ?? ''));
        $url = $config['image']['url'] ?? null;
        $caption = trim((string) ($config['caption'] ?? ''));
        $image = $alt !== '' && is_string($url) ? "![{$alt}]({$url})" : '';
        return trim($image . ($caption !== '' ? "\n\n{$caption}" : ''));
    }
}
