<?php
namespace Andmarruda\Lpb\Widgets\Library;

use Andmarruda\Lpb\Widgets\Schema;

/**
 * The loading settings of image widgets (ADR 27): priority overrides the
 * renderer's choice by position, sizes overrides the sizes attribute the
 * renderer writes from the layout.
 */
final class ImageLoading
{
    private const LENGTH = '(?:\d+(?:\.\d+)?(?:px|vw|vh|svw|dvw|em|rem|ch)|0|calc\([^()]+\))';

    private const CONDITION = '(?:(?:not\s+)?\([^()]+\)(?:\s+(?:and|or)\s+\([^()]+\))*\s+)';

    /** The sizes attribute: comma-separated "[media condition] length" */
    public const SIZES_PATTERN = '^\s*' . self::CONDITION . '?' . self::LENGTH . '(?:\s*,\s*' . self::CONDITION . '?' . self::LENGTH . ')*\s*$';

    public static function fields(Schema $s): Schema
    {
        return $s
            ->enum('priority', ['auto', 'high', 'low'])->default('auto')->label('Loading priority')->help('auto: the first block loads at once, the rest when scrolled near. high: load at once, first (the main image of the first screen). low: load when scrolled near.')
            ->string('sizes')->translatable(false)->maxLength(300)->pattern(self::SIZES_PATTERN)->label('Shown width (sizes)')->help('Only for unusual layouts: how wide the image is shown, e.g. "(max-width: 767px) 100vw, 50vw". By default it comes from the layout.');
    }
}
