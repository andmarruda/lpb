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
        $this->assertSame(['/config/layers'], $this->paths(['layers' => array_fill(0, 21, $this->layer())]));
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
        $this->assertSame(['/config/layers/0/keyframes'], $this->paths(['layers' => [$this->layer(['keyframes' => array_map(fn ($i) => ['at' => $i / 20], range(0, 12))])]]));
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
}
