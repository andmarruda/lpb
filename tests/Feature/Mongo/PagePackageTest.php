<?php

namespace Andmarruda\Lpb\Tests\Feature\Mongo;

use Andmarruda\Lpb\Models\Mongo\GlobalSetting;
use Andmarruda\Lpb\Models\Mongo\Media;
use Andmarruda\Lpb\Models\Mongo\MediaFile;
use Andmarruda\Lpb\Models\Mongo\MediaPart;
use Andmarruda\Lpb\Models\Mongo\Page;
use Andmarruda\Lpb\Models\Mongo\Revision;
use Andmarruda\Lpb\Models\Mongo\Template;
use Andmarruda\Lpb\Tests\Feature\Concerns\PagePackageScenario;
use Andmarruda\Lpb\Tests\Feature\Concerns\RegistersTestWidgets;
use Tests\TestCase;

/**
 * Page packages, export and import, on the MongoDB driver
 */
class PagePackageTest extends TestCase
{
    use RegistersTestWidgets, PagePackageScenario;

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
        foreach ([Page::class, Revision::class, Template::class, Media::class, MediaFile::class, MediaPart::class, GlobalSetting::class] as $model) {
            $model::truncate();
        }
    }
}
