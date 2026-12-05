<?php

namespace Andmarruda\Lpb\Repositories\Sql;

use Andmarruda\Lpb\Contracts\LiveRepositoryInterface;
use Andmarruda\Lpb\Models\Sql\LiveOp;
use Andmarruda\Lpb\Models\Sql\LiveSession;
use Andmarruda\Lpb\Repositories\Concerns\ManagesLiveSessions;

/**
 * SQL implementation of the live session repository (ADR 16).
 */
class LiveRepository implements LiveRepositoryInterface
{
    use ManagesLiveSessions;

    public function __construct(protected LiveSession $sessions, protected LiveOp $ops)
    {
    }
}
