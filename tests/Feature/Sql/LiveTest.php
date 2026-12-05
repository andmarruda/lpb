<?php

namespace Andmarruda\Lpb\Tests\Feature\Sql;

use Andmarruda\Lpb\Tests\Feature\Concerns\LiveScenario;
use Andmarruda\Lpb\Tests\Feature\Concerns\RegistersTestWidgets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Live build sessions on the SQL driver
 */
class LiveTest extends TestCase
{
    use RefreshDatabase, RegistersTestWidgets, LiveScenario;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerTestWidgets();
    }
}
