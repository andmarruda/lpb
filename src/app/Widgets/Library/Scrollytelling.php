<?php
namespace Andmarruda\Lpb\Widgets\Library;

use Andmarruda\Lpb\Validation\JsonPointer;
use Andmarruda\Lpb\Widgets\Schema;
use Andmarruda\Lpb\Widgets\WidgetDefinition;
use Illuminate\Container\Container;

/**
 * A story told while scrolling: a pinned image that changes at each text
 * step, moving vertically or horizontally (ADR 14).
 *
 * Each step places its image with an anchor, offsets and a width, per
 * breakpoint, so images without a background can sit anywhere on the
 * step's background colour.
 */
class Scrollytelling extends WidgetDefinition
{
    /** A number with an optional unit: px, %, vw, vh or rem */
    public const LENGTH = '^-?\d{1,4}(\.\d{1,2})?(px|%|vw|vh|rem)?$';

    public const ANCHORS = ['top-left', 'top', 'top-right', 'left', 'center', 'right', 'bottom-left', 'bottom', 'bottom-right'];

    public string $name = 'scrollytelling';

    public ?string $label = 'Scrollytelling';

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
            ->enum('direction', ['vertical', 'horizontal'])->default('vertical')->label('Scroll direction')
            ->enum('layout', ['side', 'overlay'])->default('side')->label('Layout')->help('Side: text next to the image. Overlay: text over the image.')
            ->enum('text_side', ['start', 'end'])->default('start')->label('Text side')
            ->enum('transition', ['fade', 'slide', 'none'])->default('fade')->label('Image transition')
            ->integer('transition_duration')->min(0)->max(3000)->default(400)->label('Transition (ms)')
            ->color('background_color')->label('Background colour')
            ->boolean('progress')->default(false)->label('Show progress')
            ->array('steps', fn (Schema $step) => $step
                ->media('image')->required()->label('Image')->help('Transparent WebP or AVIF keeps cut-out images small.')
                ->richText('text')->maxLength(5000)->label('Text')
                ->color('background_color')->label('Background colour')
                ->array('placements', fn (Schema $p) => $p
                    ->string('breakpoint')->maxLength(40)->label('Breakpoint')->help('Leave empty for all sizes.')
                    ->enum('anchor', self::ANCHORS)->default('center')->label('Anchor')
                    ->string('offset_x')->maxLength(12)->pattern(self::LENGTH)->default('0')->label('Offset X')
                    ->string('offset_y')->maxLength(12)->pattern(self::LENGTH)->default('0')->label('Offset Y')
                    ->string('width')->maxLength(12)->pattern(self::LENGTH)->default('80%')->label('Width')
                    ->enum('fit', ['contain', 'cover'])->default('contain')->label('Fit')
                )->max(4)->label('Image placement')
            )->required()->min(2)->max(30)->label('Steps');
    }

    /**
     * Placement breakpoints must be keys of the site's breakpoints, with at
     * most one placement per breakpoint (an omitted breakpoint counts as one).
     */
    public function validate(array $config): array
    {
        $breakpoints = $this->breakpoints();
        $errors = [];

        foreach ($config['steps'] ?? [] as $index => $step) {
            $seen = [];
            foreach ($step['placements'] ?? [] as $at => $placement) {
                $path = JsonPointer::append('', 'steps', $index, 'placements', $at);
                $breakpoint = $placement['breakpoint'] ?? null;
                if ($breakpoint === '') {
                    $breakpoint = null;
                }
                if ($breakpoint !== null && $breakpoints !== null && !in_array($breakpoint, $breakpoints, true)) {
                    $errors[] = ['path' => JsonPointer::append($path, 'breakpoint'), 'message' => 'Breakpoint must be empty or one of: ' . implode(', ', $breakpoints) . '.'];
                }
                $key = $breakpoint ?? '';
                if (isset($seen[$key])) {
                    $errors[] = ['path' => $path, 'message' => 'Only one placement is allowed per breakpoint.'];
                }
                $seen[$key] = true;
            }
        }

        return $errors;
    }

    public function example(): array
    {
        return [
            'direction' => 'vertical',
            'background_color' => '#0f172a',
            'steps' => [
                [
                    'image' => ['$media' => 1],
                    'text' => '<h3>Where it starts</h3><p>The first chapter of the story.</p>',
                    'placements' => [
                        ['anchor' => 'center', 'width' => '70%'],
                        ['breakpoint' => 'mobile', 'anchor' => 'bottom', 'width' => '100%'],
                    ],
                ],
                [
                    'image' => ['$media' => 2],
                    'text' => '<p>The image changes at each step.</p>',
                    'background_color' => '#1e3a8a',
                    'placements' => [['anchor' => 'bottom-right', 'offset_x' => '-5%', 'offset_y' => '-5%', 'width' => '50%']],
                ],
                [
                    'image' => ['$media' => 3],
                    'text' => '<p>And ends here.</p>',
                    'background_color' => ['$var' => 'color-primary'],
                ],
            ],
        ];
    }

    /**
     * @return string[]|null Null when no config is available (nothing to check against)
     */
    private function breakpoints(): ?array
    {
        if ($this->breakpoints !== null) {
            return $this->breakpoints;
        }
        $container = Container::getInstance();
        if (!$container->bound('config')) {
            return null;
        }
        return array_keys((array) $container->make('config')->get('laravel-page-builder.breakpoints', []));
    }
}
