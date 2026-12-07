<?php

namespace Andmarruda\Lpb\Tests\Feature\Sql;

use Andmarruda\Lpb\Tests\Feature\Concerns\RegistersTestWidgets;
use Andmarruda\Lpb\Tests\Feature\Concerns\SceneSvgScenario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Scene import from a layered SVG and media parts on the SQL driver
 */
class SceneSvgTest extends TestCase
{
    use RefreshDatabase, RegistersTestWidgets, SceneSvgScenario;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerTestWidgets();
    }
}
