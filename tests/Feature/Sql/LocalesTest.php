<?php

namespace Andmarruda\Lpb\Tests\Feature\Sql;

use Andmarruda\Lpb\Tests\Feature\Concerns\LocalesScenario;
use Andmarruda\Lpb\Tests\Feature\Concerns\RegistersTestWidgets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Language versions of a page on the SQL driver
 */
class LocalesTest extends TestCase
{
    use RefreshDatabase, RegistersTestWidgets, LocalesScenario;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerTestWidgets();
    }
}
