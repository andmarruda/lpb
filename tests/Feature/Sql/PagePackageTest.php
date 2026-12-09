<?php

namespace Andmarruda\Lpb\Tests\Feature\Sql;

use Andmarruda\Lpb\Tests\Feature\Concerns\PagePackageScenario;
use Andmarruda\Lpb\Tests\Feature\Concerns\RegistersTestWidgets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Page packages, export and import, on the SQL driver
 */
class PagePackageTest extends TestCase
{
    use RefreshDatabase, RegistersTestWidgets, PagePackageScenario;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerTestWidgets();
    }
}
