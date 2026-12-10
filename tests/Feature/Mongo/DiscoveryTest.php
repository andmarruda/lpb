<?php

namespace Andmarruda\Lpb\Tests\Feature\Mongo;

use Andmarruda\Lpb\Models\Mongo\GlobalSetting;
use Andmarruda\Lpb\Models\Mongo\Media;
use Andmarruda\Lpb\Models\Mongo\MediaFile;
use Andmarruda\Lpb\Models\Mongo\MediaPart;
use Andmarruda\Lpb\Models\Mongo\Page;
use Andmarruda\Lpb\Models\Mongo\Revision;
use Andmarruda\Lpb\Models\Mongo\Template;
use Andmarruda\Lpb\Tests\Feature\Concerns\DiscoveryScenario;
use Tests\TestCase;

/**
 * Search and AI discovery of published pages on the MongoDB driver
 */
class DiscoveryTest extends TestCase
{
    use DiscoveryScenario;

    protected function setUp(): void
    {
        parent::setUp();

        $this->truncate();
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
