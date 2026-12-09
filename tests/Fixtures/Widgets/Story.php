<?php

namespace Andmarruda\Lpb\Tests\Fixtures\Widgets;

use Andmarruda\Lpb\Widgets\Schema;
use Andmarruda\Lpb\Widgets\WidgetDefinition;

/**
 * Free content: "blocks" holds any objects, and image blocks carry a media
 * reference listed by mediaReferences(). "cover" is a media reference
 * without the mark, to test the export check.
 */
class Story extends WidgetDefinition
{
    public string $name = 'story';

    public function schema(Schema $s): Schema
    {
        return Schema::raw([
            'type' => 'object',
            'properties' => [
                'blocks' => ['type' => 'array'],
                'cover' => ['type' => 'object'],
            ],
            'additionalProperties' => false,
        ]);
    }

    public function mediaReferences(array $config): array
    {
        $paths = [];
        foreach ($config['blocks'] ?? [] as $index => $block) {
            if (($block['type'] ?? null) === 'image') {
                $paths[] = "/blocks/{$index}/src";
            }
        }
        return $paths;
    }
}
