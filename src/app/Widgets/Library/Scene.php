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

    public const MAX_LAYERS = 20;

    public const MAX_KEYFRAMES = 12;

    public const MAX_FRAMES = 60;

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
            ->string('label')->maxLength(200)->label('Description')->help('Read by screen readers instead of the animation.')
            ->enum('trigger', ['scroll', 'enter', 'loop'])->default('scroll')->label('Plays')->help('Scroll: follows the scroll while pinned. Enter: plays once when shown. Loop: repeats while shown.')
            ->string('scroll_length')->maxLength(12)->pattern(Placement::LENGTH)->default('150vh')->label('Scroll length')->help('How much scrolling the scene lasts (scroll trigger).')
            ->integer('duration')->min(300)->max(30000)->default(4000)->label('Duration (ms)')->help('Enter and loop triggers.')
            ->string('height')->maxLength(12)->pattern(Placement::LENGTH)->default('100vh')->label('Height')
            ->number('static_at')->min(0)->max(1)->default(1)->label('Still frame')->help('Moment shown without JavaScript or with reduced motion, from 0 to 1.')
            ->color('background_color')->label('Background colour')
            ->media('background')->label('Background image')
            ->array('captions', fn (Schema $c) => $c
                ->richText('text')->required()->maxLength(2000)->label('Text')
                ->number('from')->min(0)->max(1)->default(0)->label('From')
                ->number('to')->min(0)->max(1)->default(1)->label('To')
                ->enum('position', Placement::ANCHORS)->default('bottom')->label('Position')
            )->max(10)->label('Captions')
            ->array('layers', fn (Schema $l) => $l
                ->enum('type', self::LAYER_TYPES)->default('image')->label('Type')
                ->media('media')->label('File')->help('Image, Lottie JSON or glTF binary (.glb), matching the type.')
                ->array('frames', fn (Schema $f) => $f->media('image')->required()->label('Image'))->max(self::MAX_FRAMES)->label('Frames')->help('Poses shown in order (frames type).')
                ->media('poster')->label('Poster')->help('Still image for Lottie and model layers, shown while loading and as fallback.')
                ->string('alt')->maxLength(200)->label('Alternative text')
                ->string('clip')->maxLength(100)->label('Animation clip')->help('Name of the glTF animation to play (model type); the first one when empty.')
                ->integer('z')->min(0)->max(100)->default(0)->label('Stacking order')
                ->array('placements', fn (Schema $p) => Placement::fields($p))->max(Placement::MAX)->label('Placement')
                ->array('keyframes', fn (Schema $k) => $k
                    ->number('at')->required()->min(0)->max(1)->label('At')
                    ->number('x')->min(-200)->max(200)->label('X (% of width)')
                    ->number('y')->min(-200)->max(200)->label('Y (% of height)')
                    ->number('scale')->min(0)->max(10)->label('Scale')
                    ->number('rotate')->min(-3600)->max(3600)->label('Rotation (deg)')
                    ->number('opacity')->min(0)->max(1)->label('Opacity')
                    ->number('progress')->min(0)->max(1)->label('Animation progress')
                    ->enum('easing', self::EASINGS)->default('ease-in-out')->label('Easing')
                )->max(self::MAX_KEYFRAMES)->label('Keyframes')
            )->required()->min(1)->max(self::MAX_LAYERS)->label('Layers');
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

            $previous = null;
            foreach ($layer['keyframes'] ?? [] as $at => $keyframe) {
                if ($previous !== null && $keyframe['at'] <= $previous) {
                    $errors[] = ['path' => JsonPointer::append($path, 'keyframes', $at, 'at'), 'message' => 'Keyframes must be in order, each later than the previous one.'];
                }
                $previous = $keyframe['at'];
            }

            array_push($errors, ...Placement::validate($layer['placements'] ?? [], JsonPointer::append($path, 'placements'), $breakpoints));
        }

        foreach ($config['captions'] ?? [] as $index => $caption) {
            if (($caption['from'] ?? 0) > ($caption['to'] ?? 1)) {
                $errors[] = ['path' => JsonPointer::append('', 'captions', $index, 'to'), 'message' => 'A caption must end after it starts.'];
            }
        }

        return $errors;
    }

    /**
     * The ambulance arriving: a street, a person whose poses change, and an
     * ambulance crossing the screen while the visitor scrolls.
     */
    public function example(): array
    {
        return [
            'label' => 'An ambulance arrives and the crew helps a person on the street.',
            'trigger' => 'scroll',
            'scroll_length' => '150vh',
            'background_color' => '#e0f2fe',
            'captions' => [
                ['text' => '<p>Help is called.</p>', 'from' => 0, 'to' => 0.4, 'position' => 'top'],
                ['text' => '<p>The ambulance arrives in minutes.</p>', 'from' => 0.5, 'to' => 1, 'position' => 'top'],
            ],
            'layers' => [
                [
                    'type' => 'image',
                    'media' => ['$media' => 1],
                    'alt' => '',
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
                    'keyframes' => [
                        ['at' => 0, 'x' => -60],
                        ['at' => 0.6, 'x' => 40, 'easing' => 'ease-out'],
                    ],
                ],
            ],
        ];
    }
}
