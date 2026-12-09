<?php

namespace Andmarruda\Lpb\Tests\Fixtures\Widgets;

use Andmarruda\Lpb\Widgets\Schema;
use Andmarruda\Lpb\Widgets\WidgetDefinition;

/**
 * Translatable fields of every kind (ADR 22): a marked string, rich text,
 * a list of strings, a link label, a media field with text drawn in it,
 * items with marked strings; "code" is unmarked text, "icon" is marked as
 * not text.
 */
class Promo extends WidgetDefinition
{
    public string $name = 'promo';

    public function schema(Schema $s): Schema
    {
        return $s
            ->string('title')->translatable()->maxLength(40)
            ->richText('body')
            ->strings('tags')->translatable()
            ->link('cta')->translatable()
            ->media('banner')->translatable()
            ->array('items', fn (Schema $i) => $i->string('label')->translatable()->required())
            ->string('code')
            ->string('icon')->translatable(false)
            ->enum('size', ['sm', 'lg']);
    }
}
