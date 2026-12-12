<?php

namespace Andmarruda\Lpb\Tests\Unit\Widgets;

use Andmarruda\Lpb\Validation\ConfigValidator;
use Andmarruda\Lpb\Widgets\Library\Scene;
use Andmarruda\Lpb\Widgets\TypeScriptGenerator;
use Andmarruda\Lpb\Widgets\WidgetRegistry;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the animated scene widget (ADR 15)
 */
class SceneTest extends TestCase
{
    private function registry(): WidgetRegistry
    {
        return (new WidgetRegistry(new Container(), new ConfigValidator()))
            ->register(new Scene(['desktop', 'tablet', 'mobile']));
    }

    private function layer(array $extra = []): array
    {
        return ['media' => ['$media' => 1]] + $extra;
    }

    /**
     * @return array Errors of a config
     */
    private function errors(array $config): array
    {
        return $this->registry()->check('scene', $config, null)[2];
    }

    /**
     * @return string[] Paths of the errors of a config
     */
    private function paths(array $config): array
    {
        return array_column($this->errors($config), 'path');
    }

    /**
     * Test the example is valid, including the definition's own checks
     */
    public function test_example_is_valid(): void
    {
        $this->assertSame([], $this->errors((new Scene())->example()));
    }

    /**
     * Test the scene needs one to twenty layers and known triggers
     */
    public function test_layers_and_trigger(): void
    {
        $this->assertSame([], $this->errors(['layers' => [$this->layer()]]));
        $this->assertSame(['/config/layers'], $this->paths(['layers' => []]));
        $this->assertSame(['/config/layers'], $this->paths(['layers' => array_fill(0, 25, $this->layer())]));
        $this->assertSame(['/config'], $this->paths([]));
        $this->assertSame([], $this->errors(['layers' => [$this->layer()], 'trigger' => 'loop', 'duration' => 2000]));
        $this->assertSame(['/config/trigger'], $this->paths(['layers' => [$this->layer()], 'trigger' => 'hover']));
        $this->assertSame(['/config/duration'], $this->paths(['layers' => [$this->layer()], 'duration' => 100]));
        $this->assertSame(['/config/scroll_length'], $this->paths(['layers' => [$this->layer()], 'scroll_length' => 'calc(100vh)']));
        $this->assertSame(['/config/static_at'], $this->paths(['layers' => [$this->layer()], 'static_at' => 1.5]));
    }

    /**
     * Test what each layer type needs: a file, two frames, a poster
     */
    public function test_layer_types(): void
    {
        $this->assertSame(['/config/layers/0/media'], $this->paths(['layers' => [['type' => 'image']]]));
        $this->assertSame(['/config/layers/0/frames'], $this->paths(['layers' => [['type' => 'frames', 'frames' => [['image' => ['$media' => 1]]]]]]));
        $this->assertSame([], $this->errors(['layers' => [['type' => 'frames', 'frames' => [['image' => ['$media' => 1]], ['image' => ['$media' => 2]]]]]]));
        $this->assertSame(['/config/layers/0/poster'], $this->paths(['layers' => [$this->layer(['type' => 'lottie'])]]));
        $this->assertSame([], $this->errors(['layers' => [$this->layer(['type' => 'lottie', 'poster' => ['$media' => 2]])]]));
        $this->assertSame(['/config/layers/0/media', '/config/layers/0/poster'], $this->paths(['layers' => [['type' => 'model']]]));
        $this->assertSame(['/config/layers/0/type'], $this->paths(['layers' => [$this->layer(['type' => 'video'])]]));
    }

    /**
     * Test a scene allows two model layers at most
     */
    public function test_model_layer_limit(): void
    {
        $model = $this->layer(['type' => 'model', 'poster' => ['$media' => 2], 'clip' => 'Walk']);

        $this->assertSame([], $this->errors(['layers' => [$model, $model, $this->layer()]]));
        $this->assertSame(['/config/layers/3/type'], $this->paths(['layers' => [$model, $this->layer(), $model, $model]]));
    }

    /**
     * Test keyframe values are bounded and keyframes are in order
     */
    public function test_keyframes(): void
    {
        $valid = [['at' => 0, 'x' => -60, 'opacity' => 0], ['at' => 0.5, 'x' => 40, 'scale' => 1.2, 'easing' => 'step'], ['at' => 1, 'rotate' => 360, 'progress' => 1]];
        $this->assertSame([], $this->errors(['layers' => [$this->layer(['keyframes' => $valid])]]));

        $this->assertSame(['/config/layers/0/keyframes/1/at'], $this->paths(['layers' => [$this->layer(['keyframes' => [['at' => 0.5], ['at' => 0.2]]])]]));
        $this->assertSame(['/config/layers/0/keyframes/1/at'], $this->paths(['layers' => [$this->layer(['keyframes' => [['at' => 0.5], ['at' => 0.5]]])]]));
        $this->assertSame(['/config/layers/0/keyframes/0'], $this->paths(['layers' => [$this->layer(['keyframes' => [['x' => 10]]])]]));
        $this->assertSame(['/config/layers/0/keyframes/0/x'], $this->paths(['layers' => [$this->layer(['keyframes' => [['at' => 0, 'x' => 300]]])]]));
        $this->assertSame(['/config/layers/0/keyframes/0/opacity'], $this->paths(['layers' => [$this->layer(['keyframes' => [['at' => 0, 'opacity' => 2]]])]]));
        $this->assertSame(['/config/layers/0/keyframes/0/easing'], $this->paths(['layers' => [$this->layer(['keyframes' => [['at' => 0, 'easing' => 'bounce']]])]]));
        $this->assertSame(['/config/layers/0/keyframes/0'], $this->paths(['layers' => [$this->layer(['keyframes' => [['at' => 0, 'color' => 'red']]])]]));
        $this->assertSame(['/config/layers/0/keyframes'], $this->paths(['layers' => [$this->layer(['keyframes' => array_map(fn ($i) => ['at' => $i / 20], range(0, 16))])]]));
    }

    /**
     * Test easing names, presets and cubic-bezier curves (ADR 17)
     */
    public function test_easings(): void
    {
        $with = fn (string $easing) => ['layers' => [$this->layer(['keyframes' => [['at' => 0, 'easing' => $easing]]])]];

        foreach ([...Scene::EASINGS, ...Scene::EASING_PRESETS, 'cubic-bezier(.34, 1.56, .64, 1)', 'cubic-bezier(0,-2,1,3)', 'cubic-bezier( 0.5 , +0.1 , .5 , -.56 )'] as $easing) {
            $this->assertSame([], $this->errors($with($easing)), $easing);
        }
        foreach (['bounce', 'cubic-bezier(.3, 1)', 'cubic-bezier(a, b, c, d)', 'cubic-bezier(.3,1,.6,1) ', 'steps(4)', 'cubic-bezier(1e2, 0, 1, 1)'] as $easing) {
            $this->assertSame(['/config/layers/0/keyframes/0/easing'], $this->paths($with($easing)), $easing);
        }
        // x outside 0..1 or y outside -2..3
        foreach (['cubic-bezier(1.2, 0, .5, 1)', 'cubic-bezier(.2, 0, -.1, 1)', 'cubic-bezier(.2, 3.5, .5, 1)', 'cubic-bezier(.2, 0, .5, -2.1)'] as $easing) {
            $this->assertSame(['/config/layers/0/keyframes/0/easing'], $this->paths($with($easing)), $easing);
        }
    }

    /**
     * Test separate scale axes, skew, origin and depth (ADR 17)
     */
    public function test_scale_axes_origin_and_depth(): void
    {
        $this->assertSame([], $this->errors(['layers' => [$this->layer([
            'origin' => ['x' => 10, 'y' => 90], 'depth' => -1,
            'keyframes' => [['at' => 0, 'scale' => 1.2, 'scale_y' => 0.7, 'scale_x' => 1.1, 'skew_x' => -12]],
        ])]]));
        $this->assertSame(['/config/layers/0/keyframes/0/scale_x'], $this->paths(['layers' => [$this->layer(['keyframes' => [['at' => 0, 'scale_x' => 11]]])]]));
        $this->assertSame(['/config/layers/0/keyframes/0/scale_y'], $this->paths(['layers' => [$this->layer(['keyframes' => [['at' => 0, 'scale_y' => -1]]])]]));
        $this->assertSame(['/config/layers/0/keyframes/0/skew_x'], $this->paths(['layers' => [$this->layer(['keyframes' => [['at' => 0, 'skew_x' => 81]]])]]));
        $this->assertSame(['/config/layers/0/origin/x'], $this->paths(['layers' => [$this->layer(['origin' => ['x' => 201]])]]));
        $this->assertSame(['/config/layers/0/origin'], $this->paths(['layers' => [$this->layer(['origin' => ['z' => 1]])]]));
        $this->assertSame(['/config/layers/0/depth'], $this->paths(['layers' => [$this->layer(['depth' => 1.5])]]));
    }

    /**
     * Test loop tracks: bounded, ordered, active range, no progress (ADR 17)
     */
    public function test_loops(): void
    {
        $loop = ['duration' => 1200, 'mode' => 'pingpong', 'delay' => 200, 'active_from' => 0.2, 'active_to' => 0.8, 'keyframes' => [['at' => 0, 'y' => 0], ['at' => 1, 'y' => 110, 'opacity' => 0.7, 'easing' => 'spring']]];
        $with = fn (array $loops) => ['layers' => [$this->layer(['loops' => $loops])]];

        $this->assertSame([], $this->errors($with([$loop, ['duration' => 100], ['duration' => 30000]])));
        $this->assertSame(['/config/layers/0/loops'], $this->paths($with(array_fill(0, 5, $loop))));
        $this->assertSame(['/config/layers/0/loops/0'], $this->paths($with([['mode' => 'loop']])));
        $this->assertSame(['/config/layers/0/loops/0/duration'], $this->paths($with([['duration' => 50]])));
        $this->assertSame(['/config/layers/0/loops/0/mode'], $this->paths($with([['duration' => 500, 'mode' => 'once']])));
        $this->assertSame(['/config/layers/0/loops/0/delay'], $this->paths($with([['duration' => 500, 'delay' => 30001]])));
        $this->assertSame(['/config/layers/0/loops/0/active_to'], $this->paths($with([['duration' => 500, 'active_from' => 0.6, 'active_to' => 0.4]])));
        $this->assertSame([], $this->errors($with([['duration' => 500, 'active_from' => 0.6]])), 'active_to defaults to 1');
        $this->assertSame(['/config/layers/0/loops/0/keyframes/0'], $this->paths($with([['duration' => 500, 'keyframes' => [['at' => 0, 'progress' => 1]]]])));
        $this->assertSame(['/config/layers/0/loops/0/keyframes'], $this->paths($with([['duration' => 500, 'keyframes' => array_map(fn ($i) => ['at' => $i / 10], range(0, 6))]])));
        $this->assertSame(['/config/layers/0/loops/0/keyframes/1/at'], $this->paths($with([['duration' => 500, 'keyframes' => [['at' => 0.5], ['at' => 0.5]]]])));
        $this->assertSame(['/config/layers/0/loops/0/keyframes/0/easing'], $this->paths($with([['duration' => 500, 'keyframes' => [['at' => 0, 'easing' => 'cubic-bezier(2, 0, 1, 1)']]]])));
    }

    /**
     * Test frame playback at its own speed is only for frames layers (ADR 17)
     */
    public function test_frame_playback(): void
    {
        $frames = ['type' => 'frames', 'frames' => [['image' => ['$media' => 1]], ['image' => ['$media' => 2]]]];

        $this->assertSame([], $this->errors(['layers' => [$frames + ['playback' => 'pingpong', 'fps' => 24]]]));
        $this->assertSame([], $this->errors(['layers' => [$this->layer(['playback' => 'progress'])]]));
        $this->assertSame(['/config/layers/0/playback'], $this->paths(['layers' => [$this->layer(['playback' => 'loop'])]]));
        $this->assertSame(['/config/layers/0/playback'], $this->paths(['layers' => [$frames + ['playback' => 'reverse']]]));
        $this->assertSame(['/config/layers/0/fps'], $this->paths(['layers' => [$frames + ['playback' => 'loop', 'fps' => 61]]]));
    }

    /**
     * Test the stage aspect ratio and the camera (ADR 17)
     */
    public function test_aspect_and_camera(): void
    {
        $with = fn (array $config) => ['layers' => [$this->layer()]] + $config;

        foreach (['none', '16:9', '16:10', '4:5', '32:1'] as $aspect) {
            $this->assertSame([], $this->errors($with(['aspect' => $aspect, 'aspect_fill' => '#000'])), $aspect);
        }
        foreach (['16/9', '0:1', '100:1', 'auto'] as $aspect) {
            $this->assertSame(['/config/aspect'], $this->paths($with(['aspect' => $aspect])), $aspect);
        }
        $this->assertSame(['/config/aspect'], $this->paths($with(['aspect' => '33:9'])));
        $this->assertSame(['/config/aspect_fill'], array_values(array_unique($this->paths($with(['aspect_fill' => 'red;}'])))));

        $this->assertSame([], $this->errors($with(['camera' => [['at' => 0, 'zoom' => 1], ['at' => 1, 'x' => -20, 'y' => 10, 'zoom' => 2.5, 'easing' => 'back-in-out']]])));
        $this->assertSame(['/config/camera/1/at'], $this->paths($with(['camera' => [['at' => 0.5], ['at' => 0.2]]])));
        $this->assertSame(['/config/camera/0/zoom'], $this->paths($with(['camera' => [['at' => 0, 'zoom' => 0.4]]])));
        $this->assertSame(['/config/camera/0'], $this->paths($with(['camera' => [['zoom' => 1]]])));
        $this->assertSame(['/config/camera/0/easing'], $this->paths($with(['camera' => [['at' => 0, 'easing' => 'cubic-bezier(.5, 4, .5, 1)']]])));
        $this->assertSame(['/config/camera'], $this->paths($with(['camera' => array_map(fn ($i) => ['at' => $i / 20], range(0, 16))])));
    }

    /**
     * Test captions are bounded and end after they start
     */
    public function test_captions(): void
    {
        $this->assertSame([], $this->errors(['layers' => [$this->layer()], 'captions' => [['text' => '<p>Hi</p>', 'from' => 0.2, 'to' => 0.6, 'position' => 'top-left']]]));
        $this->assertSame(['/config/captions/0/to'], $this->paths(['layers' => [$this->layer()], 'captions' => [['text' => '<p>Hi</p>', 'from' => 0.8, 'to' => 0.2]]]));
        $this->assertSame([], $this->errors(['layers' => [$this->layer()], 'captions' => [['text' => '<p>Hi</p>', 'from' => 0.8]]]), 'to defaults to 1');
        $this->assertSame(['/config/captions'], $this->paths(['layers' => [$this->layer()], 'captions' => array_fill(0, 11, ['text' => '<p>Hi</p>'])]));
        $this->assertSame(['/config/captions/0'], $this->paths(['layers' => [$this->layer()], 'captions' => [['from' => 0]]]));
    }

    /**
     * Test layers use the shared placement rules (ADR 14)
     */
    public function test_placements(): void
    {
        $this->assertSame([], $this->errors(['layers' => [$this->layer(['placements' => [['anchor' => 'bottom-left', 'offset_x' => '20%', 'width' => '18%'], ['breakpoint' => 'mobile', 'width' => '40%']]])]]));
        $this->assertSame(['/config/layers/0/placements/0/width'], $this->paths(['layers' => [$this->layer(['placements' => [['width' => '10em']]])]]));
        $this->assertSame(['/config/layers/0/placements/0/breakpoint'], $this->paths(['layers' => [$this->layer(['placements' => [['breakpoint' => 'watch']]])]]));
        $this->assertSame(['/config/layers/0/placements/1'], $this->paths(['layers' => [$this->layer(['placements' => [[], ['breakpoint' => '']]])]]));
    }

    /**
     * Test the generated TypeScript type
     */
    public function test_typescript_types(): void
    {
        $types = (new TypeScriptGenerator($this->registry()))->generate();

        $this->assertStringContainsString('export interface SceneConfig {', $types);
        $this->assertStringContainsString('type?: "image" | "frames" | "lottie" | "model";', $types);
    }

    /**
     * Test stage_align, camera_bounds, placement focus and per-breakpoint caption positions (ADR 25)
     */
    public function test_authoring_settings(): void
    {
        $base = ['layers' => [$this->layer(['placements' => [['width' => '100%', 'fit' => 'cover', 'focus_x' => 20, 'focus_y' => 80]]])]];
        $this->assertSame([], $this->errors($base + ['stage_align' => 'center', 'camera_bounds' => 'free']));
        $this->assertSame(['/config/stage_align'], $this->paths($base + ['stage_align' => 'middle']));
        $this->assertSame(['/config/camera_bounds'], $this->paths($base + ['camera_bounds' => 'none']));
        $this->assertSame(['/config/layers/0/placements/0/focus_x'], $this->paths(['layers' => [$this->layer(['placements' => [['focus_x' => 120]]])]]));

        $caption = ['text' => '<p>Hi</p>', 'position' => 'bottom', 'positions' => [['breakpoint' => 'mobile', 'position' => 'top']]];
        $this->assertSame([], $this->errors($base + ['captions' => [$caption]]));
        $this->assertSame(['/config/captions/0/positions/0/position'], $this->paths($base + ['captions' => [['positions' => [['breakpoint' => 'mobile', 'position' => 'middle']]] + $caption]]));
        $this->assertNotSame([], $this->paths($base + ['captions' => [['positions' => [['breakpoint' => 'watch', 'position' => 'top']]] + $caption]]));
    }

    /**
     * Test the camera warns when it would show the band around the stage, unless camera_bounds is free (ADR 25)
     */
    public function test_camera_warnings(): void
    {
        $scene = new Scene(['desktop', 'tablet', 'mobile']);

        // At zoom 2 the view may move 25% each way
        $this->assertSame([], $scene->warnings(['camera' => [['at' => 0, 'zoom' => 2], ['at' => 1, 'x' => 25, 'y' => -25]]]));

        $warnings = $scene->warnings(['camera' => [['at' => 0, 'zoom' => 2], ['at' => 1, 'x' => 40]]]);
        $this->assertCount(1, $warnings);
        $this->assertSame('/camera/1', $warnings[0]['path']);
        $this->assertStringContainsString('15% past the stage\'s right edge', $warnings[0]['message']);
        $this->assertStringContainsString('camera_bounds to free', $warnings[0]['message']);

        $this->assertStringContainsString('zoom below 1', $scene->warnings(['camera' => [['at' => 0, 'zoom' => 0.8]]])[0]['message']);
        $this->assertSame([], $scene->warnings(['camera_bounds' => 'free', 'camera' => [['at' => 0, 'x' => 40]]]));
    }
}
