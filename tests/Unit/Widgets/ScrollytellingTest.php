<?php

namespace Andmarruda\Lpb\Tests\Unit\Widgets;

use Andmarruda\Lpb\Validation\ConfigValidator;
use Andmarruda\Lpb\Widgets\Library\Scrollytelling;
use Andmarruda\Lpb\Widgets\TypeScriptGenerator;
use Andmarruda\Lpb\Widgets\WidgetRegistry;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the scrollytelling widget (ADR 14)
 */
class ScrollytellingTest extends TestCase
{
    private function registry(): WidgetRegistry
    {
        return (new WidgetRegistry(new Container(), new ConfigValidator()))
            ->register(new Scrollytelling(['desktop', 'tablet', 'mobile']));
    }

    private function step(array $extra = []): array
    {
        return ['image' => ['$media' => 1]] + $extra;
    }

    /**
     * @return array Errors of a config
     */
    private function errors(array $config): array
    {
        return $this->registry()->check('scrollytelling', $config, null)[2];
    }

    /**
     * Test the example is valid, including the definition's own checks
     */
    public function test_example_is_valid(): void
    {
        $this->assertSame([], $this->errors((new Scrollytelling())->example()));
    }

    /**
     * Test the number of steps and the step image are enforced
     */
    public function test_steps(): void
    {
        $this->assertSame('/config/steps', $this->errors(['steps' => [$this->step()]])[0]['path']);
        $this->assertSame('/config/steps', $this->errors(['steps' => array_fill(0, 31, $this->step())])[0]['path']);
        $this->assertSame('/config/steps/1', $this->errors(['steps' => [$this->step(), ['text' => '<p>No image</p>']]])[0]['path']);
        $this->assertSame([], $this->errors(['steps' => [$this->step(), $this->step()], 'direction' => 'horizontal']));
        $this->assertSame('/config/direction', $this->errors(['steps' => [$this->step(), $this->step()], 'direction' => 'diagonal'])[0]['path']);
    }

    /**
     * Test placement lengths accept a number with an optional unit only
     */
    public function test_placement_lengths(): void
    {
        foreach (['0', '12px', '-5%', '2.5rem', '30vw', '100vh'] as $valid) {
            $config = ['steps' => [$this->step(['placements' => [['offset_x' => $valid, 'width' => $valid]]]), $this->step()]];
            $this->assertSame([], $this->errors($config), $valid);
        }
        foreach (['calc(10px + 1em)', '10em', 'red', '10px;', '12345px', ''] as $invalid) {
            $config = ['steps' => [$this->step(['placements' => [['width' => $invalid]]]), $this->step()]];
            $this->assertSame('/config/steps/0/placements/0/width', $this->errors($config)[0]['path'], $invalid);
        }
        $config = ['steps' => [$this->step(['placements' => [['anchor' => 'middle']]]), $this->step()]];
        $this->assertSame('/config/steps/0/placements/0/anchor', $this->errors($config)[0]['path']);
    }

    /**
     * Test placement breakpoints must be site breakpoints, one placement each
     */
    public function test_placement_breakpoints(): void
    {
        $config = ['steps' => [$this->step(['placements' => [['breakpoint' => 'watch']]]), $this->step()]];
        $this->assertSame([['path' => '/config/steps/0/placements/0/breakpoint', 'message' => 'Breakpoint must be empty or one of: desktop, tablet, mobile.']], $this->errors($config));

        $config = ['steps' => [$this->step(), $this->step(['placements' => [['anchor' => 'top'], ['breakpoint' => '', 'anchor' => 'left']]])]];
        $this->assertSame('/config/steps/1/placements/1', $this->errors($config)[0]['path']);

        $config = ['steps' => [$this->step(['placements' => [['breakpoint' => 'mobile'], ['breakpoint' => 'mobile']]]), $this->step()]];
        $this->assertSame('/config/steps/0/placements/1', $this->errors($config)[0]['path']);

        $config = ['steps' => [$this->step(['placements' => [[], ['breakpoint' => 'tablet'], ['breakpoint' => 'mobile']]]), $this->step()]];
        $this->assertSame([], $this->errors($config));
    }

    /**
     * Test colours are generated as LpbColor in TypeScript types
     */
    public function test_typescript_types(): void
    {
        $types = (new TypeScriptGenerator($this->registry()))->generate();

        $this->assertStringContainsString('export type LpbColor = string | { $var: string };', $types);
        $this->assertStringContainsString('  background_color?: LpbColor;', $types);
        $this->assertStringContainsString('export interface ScrollytellingConfig {', $types);
    }
}
