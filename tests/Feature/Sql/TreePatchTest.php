<?php

namespace Andmarruda\Lpb\Tests\Feature\Sql;

use Andmarruda\Lpb\Tests\Feature\Concerns\RegistersTestWidgets;
use Andmarruda\Lpb\Tests\Feature\Concerns\TreePatchScenario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Partial tree edits on the SQL driver
 */
class TreePatchTest extends TestCase
{
    use RefreshDatabase, RegistersTestWidgets, TreePatchScenario;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerTestWidgets();
    }
}
