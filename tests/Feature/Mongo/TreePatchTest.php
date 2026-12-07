<?php

namespace Andmarruda\Lpb\Tests\Feature\Mongo;

use Andmarruda\Lpb\Models\Mongo\LiveOp;
use Andmarruda\Lpb\Models\Mongo\LiveSession;
use Andmarruda\Lpb\Models\Mongo\Page;
use Andmarruda\Lpb\Tests\Feature\Concerns\RegistersTestWidgets;
use Andmarruda\Lpb\Tests\Feature\Concerns\TreePatchScenario;
use Tests\TestCase;

/**
 * Partial tree edits on the MongoDB driver
 */
class TreePatchTest extends TestCase
{
    use RegistersTestWidgets, TreePatchScenario;

    protected function setUp(): void
    {
        parent::setUp();

        $this->truncate();
        $this->registerTestWidgets();
    }

    protected function tearDown(): void
    {
        $this->truncate();

        parent::tearDown();
    }

    protected function truncate(): void
    {
        foreach ([Page::class, LiveSession::class, LiveOp::class] as $model) {
            $model::truncate();
        }
    }
}
