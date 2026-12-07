<?php

namespace Andmarruda\Lpb\Tests\Feature\Mongo;

use Andmarruda\Lpb\Models\Mongo\GlobalSetting;
use Andmarruda\Lpb\Models\Mongo\Media;
use Andmarruda\Lpb\Models\Mongo\MediaFile;
use Andmarruda\Lpb\Models\Mongo\MediaPart;
use Andmarruda\Lpb\Models\Mongo\Page;
use Andmarruda\Lpb\Models\Mongo\Revision;
use Andmarruda\Lpb\Tests\Feature\Concerns\RegistersTestWidgets;
use Andmarruda\Lpb\Tests\Feature\Concerns\SceneSvgScenario;
use Tests\TestCase;

/**
 * Scene import from a layered SVG and media parts on the MongoDB driver
 */
class SceneSvgTest extends TestCase
{
    use RegistersTestWidgets, SceneSvgScenario;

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
        foreach ([Page::class, Revision::class, Media::class, MediaFile::class, MediaPart::class, GlobalSetting::class] as $model) {
            $model::truncate();
        }
    }
}
