<?php

namespace Andmarruda\Lpb\Repositories\Mongo;

use Andmarruda\Lpb\Contracts\LiveRepositoryInterface;
use Andmarruda\Lpb\Models\Mongo\LiveOp;
use Andmarruda\Lpb\Models\Mongo\LiveSession;
use Andmarruda\Lpb\Repositories\Concerns\ManagesLiveSessions;

/**
 * MongoDB implementation of the live session repository (ADR 16).
 */
class LiveRepository implements LiveRepositoryInterface
{
    use ManagesLiveSessions;

    public function __construct(protected LiveSession $sessions, protected LiveOp $ops)
    {
    }
}
