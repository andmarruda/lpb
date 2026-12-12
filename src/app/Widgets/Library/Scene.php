<?php
namespace Andmarruda\Lpb\Widgets\Library;

use Andmarruda\Lpb\Validation\JsonPointer;
use Andmarruda\Lpb\Widgets\Schema;
use Andmarruda\Lpb\Widgets\WidgetDefinition;

/**
 * One animated scene (ADR 15): layers that move together on one timeline,
 * driven by scroll (pinned while the visitor scrolls) or played when the
 * scene enters the viewport. A story is several scenes in a row.
 *
 * Layers are cut-out images, pose sequences (frames), Lottie animations or
 * glTF models; keyframes from 0 to 1 move them (x and y in percent of the
 * scene) and set the position inside their own animation (progress).
 */
class Scene extends WidgetDefinition
{
    public const LAYER_TYPES = ['image', 'frames', 'lottie', 'model'];

    public const EASINGS = ['linear', 'ease-in', 'ease-out', 'ease-in-out', 'step'];

    /** Named curves of ADR 17, besides the five EASINGS */
    public const EASING_PRESETS = ['back-in', 'back-out', 'back-in-out', 'bounce-out', 'elastic-out', 'spring'];

    /** A name of EASINGS or EASING_PRESETS, or cubic-bezier(x1, y1, x2, y2) */
    public const EASING_PATTERN = '^(linear|ease-in|ease-out|ease-in-out|step|back-in|back-out|back-in-out|bounce-out|elastic-out|spring|cubic-bezier\\(\\s*[-+]?(\\d+(\\.\\d+)?|\\.\\d+)\\s*,\\s*[-+]?(\\d+(\\.\\d+)?|\\.\\d+)\\s*,\\s*[-+]?(\\d+(\\.\\d+)?|\\.\\d+)\\s*,\\s*[-+]?(\\d+(\\.\\d+)?|\\.\\d+)\\s*\\))$';

    public const MAX_LAYERS = 24;

    public const MAX_KEYFRAMES = 16;

    public const MAX_FRAMES = 60;

    public const MAX_LOOPS = 4;

    public const MAX_LOOP_KEYFRAMES = 6;

    public const MAX_CAMERA_KEYFRAMES = 16;

    /** Largest part of an aspect ratio W:H */
    public const MAX_ASPECT = 32;

    /** Browsers limit live WebGL contexts */
    public const MAX_MODEL_LAYERS = 2;

    public string $name = 'scene';

    public ?string $label = 'Animated scene';

    public ?string $category = 'media';

    /**
     * @param string[]|null $breakpoints Breakpoint keys; null reads laravel-page-builder.breakpoints
     */
    public function __construct(private ?array $breakpoints = null)
    {
    }

    public function schema(Schema $s): Schema
    {
        return $s
            ->string('label')->translatable()->maxLength(200)->label('Description')->help('Read by screen readers instead of the animation.')
            ->enum('trigger', ['scroll', 'enter', 'loop'])->default('scroll')->label('Plays')->help('Scroll: follows the scroll while pinned. Enter: plays once when shown. Loop: repeats while shown.')
            ->string('scroll_length')->maxLength(12)->pattern(Placement::LENGTH)->default('150vh')->label('Scroll length')->help('How much scrolling the scene lasts (scroll trigger).')
            ->integer('duration')->min(300)->max(30000)->default(4000)->label('Duration (ms)')->help('Enter and loop triggers.')
            ->number('static_at')->min(0)->max(1)->default(1)->label('Still frame')->help('Moment shown without JavaScript or with reduced motion, from 0 to 1.')
            ->color('background_color')->label('Background colour')
            ->string('aspect')->maxLength(5)->pattern('^(none|[1-9]\\d?:[1-9]\\d?)$')->default('none')->label('Stage aspect ratio')->help('none, or W:H such as 16:9; bands fill the rest of the frame.')
            ->color('aspect_fill')->label('Band colour')
            ->enum('stage_align', ['top', 'center', 'bottom'])->default('top')->label('Stage position')->help('Where a scroll stage shorter than the screen sits: the band goes below (top), on both sides (center) or above (bottom).')
            ->enum('camera_bounds', ['stage', 'free'])->default('stage')->label('Camera limits')->help('stage: the camera stops at the stage edges, so the band never shows; free: it may pan past them.')
            ->array('camera', fn (Schema $c) => $c
                ->number('at')->required()->min(0)->max(1)->label('At')
                ->number('x')->min(-200)->max(200)->label('X (% of the stage)')
                ->number('y')->min(-200)->max(200)->label('Y (% of the stage)')
                ->number('zoom')->min(0.5)->max(4)->label('Zoom')
                ->string('easing')->maxLength(80)->pattern(self::EASING_PATTERN)->default('ease-in-out')->label('Easing')
            )->max(self::MAX_CAMERA_KEYFRAMES)->label('Camera')
            ->array('captions', fn (Schema $c) => $c
                ->richText('text')->required()->maxLength(2000)->label('Text')
                ->number('from')->min(0)->max(1)->default(0)->label('From')
                ->number('to')->min(0)->max(1)->default(1)->label('To')
                ->enum('position', Placement::ANCHORS)->default('bottom')->label('Position')
                ->array('positions', fn (Schema $p) => $p
                    ->string('breakpoint')->translatable(false)->required()->maxLength(40)->label('Breakpoint')
                    ->enum('position', Placement::ANCHORS)->required()->label('Position')
                )->max(Placement::MAX)->label('Position by screen size')->help('Overrides the position at a breakpoint.')
            )->max(10)->label('Captions')
            ->array('layers', fn (Schema $l) => $l
                ->enum('type', self::LAYER_TYPES)->default('image')->label('Type')
                ->media('media')->label('File')->help('Image, Lottie JSON or glTF binary (.glb), matching the type.')
                ->array('frames', fn (Schema $f) => $f->media('image')->required()->label('Image'))->max(self::MAX_FRAMES)->label('Frames')->help('Poses shown in order (frames type).')
                ->media('poster')->label('Poster')->help('Still image for Lottie and model layers, shown while loading and as fallback.')
                ->string('alt')->translatable()->maxLength(200)->label('Alternative text')
                ->string('clip')->translatable(false)->maxLength(100)->label('Animation clip')->help('Name of the glTF animation to play (model type); the first one when empty.')
                ->integer('z')->min(0)->max(100)->default(0)->label('Stacking order')
                ->array('placements', fn (Schema $p) => Placement::fields($p))->max(Placement::MAX)->label('Placement')
                ->object('origin', fn (Schema $o) => $o
                    ->number('x')->min(-100)->max(200)->default(50)->label('X (% of the layer)')
                    ->number('y')->min(-100)->max(200)->default(50)->label('Y (% of the layer)')
                )->label('Origin')->help('The point the layer scales and turns around.')
                ->number('depth')->min(-1)->max(1)->default(0)->label('Depth')->help('1 is the far background (barely follows the camera), -1 the near foreground.')
                ->enum('playback', ['progress', 'loop', 'pingpong'])->default('progress')->label('Frame playback')->help('Frames layers: follow progress, or play at their own speed.')
                ->integer('fps')->min(1)->max(60)->default(12)->label('Frames per second')
                ->array('keyframes', fn (Schema $k) => self::keyframe($k, true))->max(self::MAX_KEYFRAMES)->label('Keyframes')
                ->array('loops', fn (Schema $t) => $t
                    ->integer('duration')->required()->min(100)->max(30000)->label('Duration (ms)')
                    ->enum('mode', ['loop', 'pingpong'])->default('loop')->label('Mode')
                    ->integer('delay')->min(0)->max(30000)->default(0)->label('Delay (ms)')
                    ->number('active_from')->min(0)->max(1)->default(0)->label('Active from')
                    ->number('active_to')->min(0)->max(1)->default(1)->label('Active to')
                    ->array('keyframes', fn (Schema $k) => self::keyframe($k, false))->max(self::MAX_LOOP_KEYFRAMES)->label('Keyframes')
                )->max(self::MAX_LOOPS)->label('Loops')->help('Motion that repeats in time, added to the keyframes.')
            )->required()->min(1)->max(self::MAX_LAYERS)->label('Layers');
    }

    /**
     * The fields of one keyframe; loop keyframes have no progress.
     */
    private static function keyframe(Schema $k, bool $progress): Schema
    {
        $k->number('at')->required()->min(0)->max(1)->label('At')
            ->number('x')->min(-200)->max(200)->label('X (% of the stage)')
            ->number('y')->min(-200)->max(200)->label('Y (% of the stage)')
            ->number('scale')->min(0)->max(10)->label('Scale')
            ->number('scale_x')->min(0)->max(10)->label('Scale X')->help('Multiplies scale: squash and stretch.')
            ->number('scale_y')->min(0)->max(10)->label('Scale Y')
            ->number('skew_x')->min(-80)->max(80)->label('Skew X (deg)')
            ->number('rotate')->min(-3600)->max(3600)->label('Rotation (deg)')
            ->number('opacity')->min(0)->max(1)->label('Opacity');
        if ($progress) {
            $k->number('progress')->min(0)->max(1)->label('Animation progress');
        }
        return $k->string('easing')->maxLength(80)->pattern(self::EASING_PATTERN)->default('ease-in-out')->label('Easing')
            ->help('linear, ease-in, ease-out, ease-in-out, step, ' . implode(', ', self::EASING_PRESETS) . ' or cubic-bezier(x1, y1, x2, y2).');
    }

    /**
     * Checks across fields: what each layer type needs, keyframe order,
     * caption ranges, the number of model layers and placement breakpoints.
     */
    public function validate(array $config): array
    {
        $breakpoints = Placement::breakpoints($this->breakpoints);
        $errors = [];
        $models = 0;

        foreach ($config['layers'] ?? [] as $index => $layer) {
            $path = JsonPointer::append('', 'layers', $index);
            $type = $layer['type'] ?? 'image';

            if ($type === 'frames') {
                if (count($layer['frames'] ?? []) < 2) {
                    $errors[] = ['path' => JsonPointer::append($path, 'frames'), 'message' => 'A frames layer needs at least two frames.'];
                }
            } elseif (!isset($layer['media'])) {
                $errors[] = ['path' => JsonPointer::append($path, 'media'), 'message' => "A {$type} layer needs a file."];
            }
            if (in_array($type, ['lottie', 'model'], true) && !isset($layer['poster'])) {
                $errors[] = ['path' => JsonPointer::append($path, 'poster'), 'message' => "A {$type} layer needs a poster image."];
            }
            if ($type === 'model' && ++$models > self::MAX_MODEL_LAYERS) {
                $errors[] = ['path' => JsonPointer::append($path, 'type'), 'message' => 'A scene can have at most ' . self::MAX_MODEL_LAYERS . ' model layers.'];
            }

            if (($layer['playback'] ?? 'progress') !== 'progress' && $type !== 'frames') {
                $errors[] = ['path' => JsonPointer::append($path, 'playback'), 'message' => 'Only frames layers play at their own speed.'];
            }

            array_push($errors, ...self::keyframes($layer['keyframes'] ?? [], JsonPointer::append($path, 'keyframes')));
            foreach ($layer['loops'] ?? [] as $index => $loop) {
                $loopPath = JsonPointer::append($path, 'loops', $index);
                if (($loop['active_from'] ?? 0) > ($loop['active_to'] ?? 1)) {
                    $errors[] = ['path' => JsonPointer::append($loopPath, 'active_to'), 'message' => 'A loop must stop after it starts.'];
                }
                array_push($errors, ...self::keyframes($loop['keyframes'] ?? [], JsonPointer::append($loopPath, 'keyframes')));
            }

            array_push($errors, ...Placement::validate($layer['placements'] ?? [], JsonPointer::append($path, 'placements'), $breakpoints));
        }

        array_push($errors, ...self::keyframes($config['camera'] ?? [], '/camera'));

        if (preg_match('/^(\d+):(\d+)$/', (string) ($config['aspect'] ?? ''), $ratio) && max((int) $ratio[1], (int) $ratio[2]) > self::MAX_ASPECT) {
            $errors[] = ['path' => '/aspect', 'message' => 'Each side of the aspect ratio must be at most ' . self::MAX_ASPECT . '.'];
        }

        foreach ($config['captions'] ?? [] as $index => $caption) {
            if (($caption['from'] ?? 0) > ($caption['to'] ?? 1)) {
                $errors[] = ['path' => JsonPointer::append('', 'captions', $index, 'to'), 'message' => 'A caption must end after it starts.'];
            }
            array_push($errors, ...Placement::validate($caption['positions'] ?? [], JsonPointer::append('', 'captions', $index, 'positions'), $breakpoints));
        }

        return $errors;
    }

    /**
     * Camera keyframes that would show the band around the stage. The
     * renderers clamp them, so they are warnings, not errors (ADR 25). At
     * zoom z the view is 100/z % of the stage, so its center moves at most
     * 50 - 50/z % from the middle.
     */
    public function warnings(array $config): array
    {
        if (($config['camera_bounds'] ?? 'stage') === 'free') {
            return [];
        }
        $warnings = [];
        $x = 0.0;
        $y = 0.0;
        $zoom = 1.0;
        foreach ($config['camera'] ?? [] as $index => $keyframe) {
            // An omitted value keeps the previous keyframe's
            $x = (float) ($keyframe['x'] ?? $x);
            $y = (float) ($keyframe['y'] ?? $y);
            $zoom = (float) ($keyframe['zoom'] ?? $zoom);
            $limit = max(0.0, 50 - 50 / $zoom);
            $past = [];
            foreach (['x' => [$x, 'right', 'left'], 'y' => [$y, 'bottom', 'top']] as [$value, $positive, $negative]) {
                $over = abs($value) - $limit;
                if ($over > 0.01) {
                    $past[] = 'it goes ' . round($over, 1) . '% past the stage\'s ' . ($value > 0 ? $positive : $negative) . ' edge';
                }
            }
            if ($zoom < 1) {
                $past[] = 'a zoom below 1 shows it on every side';
            }
            if ($past !== []) {
                $warnings[] = [
                    'path' => JsonPointer::append('', 'camera', $index),
                    'message' => 'The camera at ' . $keyframe['at'] . ' would show the band around the stage: ' . implode(', and ', $past) . '. It stops at the edge; set camera_bounds to free to allow it.',
                ];
            }
        }
        return $warnings;
    }

    /**
     * Keyframes later than the previous one, with cubic-bezier control
     * points in range: x within 0 and 1, y within -2 and 3.
     *
     * @return array<int, array{path: string, message: string}>
     */
    private static function keyframes(array $keyframes, string $path): array
    {
        $errors = [];
        $previous = null;
        foreach ($keyframes as $index => $keyframe) {
            if ($previous !== null && $keyframe['at'] <= $previous) {
                $errors[] = ['path' => JsonPointer::append($path, $index, 'at'), 'message' => 'Keyframes must be in order, each later than the previous one.'];
            }
            $previous = $keyframe['at'];

            if (preg_match('/^cubic-bezier\((.*)\)$/', (string) ($keyframe['easing'] ?? ''), $match)) {
                [$x1, $y1, $x2, $y2] = array_map('floatval', explode(',', $match[1]));
                if ($x1 < 0 || $x1 > 1 || $x2 < 0 || $x2 > 1 || $y1 < -2 || $y1 > 3 || $y2 < -2 || $y2 > 3) {
                    $errors[] = ['path' => JsonPointer::append($path, $index, 'easing'), 'message' => 'In cubic-bezier(x1, y1, x2, y2), x values must be between 0 and 1 and y values between -2 and 3.'];
                }
            }
        }
        return $errors;
    }

    /**
     * The ambulance arriving: a street, a person whose poses change, and an
     * ambulance crossing the screen while the visitor scrolls. It bounces on
     * its wheels while it drives, lands with an overshoot and a squash, and
     * the camera closes in at the end.
     */
    public function example(): array
    {
        return [
            'label' => 'An ambulance arrives and the crew helps a person on the street.',
            'trigger' => 'scroll',
            'scroll_length' => '150vh',
            'background_color' => '#e0f2fe',
            'aspect' => '16:9',
            'aspect_fill' => '#0c4a6e',
            'camera' => [
                ['at' => 0.6, 'zoom' => 1],
                ['at' => 1, 'x' => -10, 'zoom' => 1.3, 'easing' => 'cubic-bezier(.34, 1.56, .64, 1)'],
            ],
            'captions' => [
                ['text' => '<p>Help is called.</p>', 'from' => 0, 'to' => 0.4, 'position' => 'top'],
                ['text' => '<p>The ambulance arrives in minutes.</p>', 'from' => 0.5, 'to' => 1, 'position' => 'top'],
            ],
            'layers' => [
                [
                    'type' => 'image',
                    'media' => ['$media' => 1],
                    'alt' => '',
                    'depth' => 1,
                    'placements' => [['anchor' => 'bottom', 'width' => '100%', 'fit' => 'cover']],
                ],
                [
                    'type' => 'frames',
                    'frames' => [['image' => ['$media' => 2]], ['image' => ['$media' => 3]]],
                    'alt' => 'A person sitting on the pavement',
                    'z' => 1,
                    'placements' => [['anchor' => 'bottom-left', 'offset_x' => '20%', 'offset_y' => '-8%', 'width' => '18%']],
                    'keyframes' => [
                        ['at' => 0, 'progress' => 0],
                        ['at' => 0.7, 'progress' => 1, 'easing' => 'step'],
                    ],
                ],
                [
                    'type' => 'image',
                    'media' => ['$media' => 4],
                    'alt' => 'An ambulance',
                    'z' => 2,
                    'placements' => [['anchor' => 'bottom-left', 'offset_y' => '-6%', 'width' => '35%']],
                    'origin' => ['x' => 50, 'y' => 100],
                    'keyframes' => [
                        ['at' => 0, 'x' => -60],
                        ['at' => 0.6, 'x' => 40, 'easing' => 'back-out'],
                        ['at' => 0.65, 'scale_x' => 1.06, 'scale_y' => 0.88, 'easing' => 'ease-out'],
                        ['at' => 0.75, 'scale_x' => 1, 'scale_y' => 1, 'easing' => 'bounce-out'],
                    ],
                    'loops' => [
                        ['duration' => 400, 'mode' => 'pingpong', 'active_to' => 0.6, 'keyframes' => [['at' => 0, 'y' => 0], ['at' => 1, 'y' => -0.6]]],
                    ],
                ],
            ],
        ];
    }
}
