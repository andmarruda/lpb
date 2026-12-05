<?php

namespace Andmarruda\Lpb\Tests\Feature\Mongo;

use Andmarruda\Lpb\Models\Mongo\LiveOp;
use Andmarruda\Lpb\Models\Mongo\LiveSession;
use Andmarruda\Lpb\Models\Mongo\Page;
use Andmarruda\Lpb\Tests\Feature\Concerns\LiveScenario;
use Andmarruda\Lpb\Tests\Feature\Concerns\RegistersTestWidgets;
use Tests\TestCase;

/**
 * Live build sessions on the MongoDB driver
 */
class LiveTest extends TestCase
{
    use RegistersTestWidgets, LiveScenario;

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
