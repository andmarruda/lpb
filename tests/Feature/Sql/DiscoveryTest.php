<?php

namespace Andmarruda\Lpb\Tests\Feature\Sql;

use Andmarruda\Lpb\Tests\Feature\Concerns\DiscoveryScenario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Search and AI discovery of published pages on the SQL driver
 */
class DiscoveryTest extends TestCase
{
    use RefreshDatabase, DiscoveryScenario;
}
