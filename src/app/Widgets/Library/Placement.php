<?php
namespace Andmarruda\Lpb\Widgets\Library;

use Andmarruda\Lpb\Validation\JsonPointer;
use Andmarruda\Lpb\Widgets\Schema;
use Illuminate\Container\Container;

/**
 * Placement of an image in a frame, per breakpoint: an anchor, offsets, a
 * width and a fit. Shared by the scrollytelling (ADR 14) and scene (ADR 15)
 * widgets; renderers emit it with treeCss.
 */
final class Placement
{
    /** A number with an optional unit: px, %, vw, vh or rem */
    public const LENGTH = '^-?\d{1,4}(\.\d{1,2})?(px|%|vw|vh|rem)?$';

    public const ANCHORS = ['top-left', 'top', 'top-right', 'left', 'center', 'right', 'bottom-left', 'bottom', 'bottom-right'];

    /** At most one placement per breakpoint, and an omitted breakpoint for all sizes */
    public const MAX = 4;

    /**
     * The fields of one placement.
     */
    public static function fields(Schema $p): Schema
    {
        return $p
            ->string('breakpoint')->translatable(false)->maxLength(40)->label('Breakpoint')->help('Leave empty for all sizes.')
            ->enum('anchor', self::ANCHORS)->default('center')->label('Anchor')
            ->string('offset_x')->maxLength(12)->pattern(self::LENGTH)->default('0')->label('Offset X')
            ->string('offset_y')->maxLength(12)->pattern(self::LENGTH)->default('0')->label('Offset Y')
            ->string('width')->maxLength(12)->pattern(self::LENGTH)->default('80%')->label('Width')
            ->enum('fit', ['contain', 'cover'])->default('contain')->label('Fit')
            ->number('focus_x')->min(0)->max(100)->label('Focus X (%)')->help('With cover: the point of the image kept in frame, from the left (ADR 25). Unset: the anchor decides.')
            ->number('focus_y')->min(0)->max(100)->label('Focus Y (%)')->help('With cover: the point kept in frame, from the top.');
    }

    /**
     * Placement breakpoints must be keys of the site's breakpoints, with at
     * most one placement per breakpoint (an omitted breakpoint counts as one).
     *
     * @param array $placements
     * @param string $path JSON pointer of the placements list
     * @param string[]|null $breakpoints Null skips the breakpoint key check
     * @return array<int, array{path: string, message: string}>
     */
    public static function validate(array $placements, string $path, ?array $breakpoints): array
    {
        $errors = [];
        $seen = [];
        foreach ($placements as $at => $placement) {
            $itemPath = JsonPointer::append($path, $at);
            $breakpoint = $placement['breakpoint'] ?? null;
            if ($breakpoint === '') {
                $breakpoint = null;
            }
            if ($breakpoint !== null && $breakpoints !== null && !in_array($breakpoint, $breakpoints, true)) {
                $errors[] = ['path' => JsonPointer::append($itemPath, 'breakpoint'), 'message' => 'Breakpoint must be empty or one of: ' . implode(', ', $breakpoints) . '.'];
            }
            $key = $breakpoint ?? '';
            if (isset($seen[$key])) {
                $errors[] = ['path' => $itemPath, 'message' => 'Only one placement is allowed per breakpoint.'];
            }
            $seen[$key] = true;
        }
        return $errors;
    }

    /**
     * The site's breakpoint keys.
     *
     * @param string[]|null $given Keys given to the definition (tests, custom setups)
     * @return string[]|null Null when no config is available (nothing to check against)
     */
    public static function breakpoints(?array $given): ?array
    {
        if ($given !== null) {
            return $given;
        }
        $container = Container::getInstance();
        if (!$container->bound('config')) {
            return null;
        }
        return array_keys((array) $container->make('config')->get('laravel-page-builder.breakpoints', []));
    }
}
