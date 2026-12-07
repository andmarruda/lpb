<?php

namespace Andmarruda\Lpb\Repositories\Mongo;

use Andmarruda\Lpb\Contracts\MediaPartRepositoryInterface;
use Andmarruda\Lpb\Models\Mongo\MediaPart;
use Andmarruda\Lpb\Repositories\Concerns\ManagesMediaParts;

/**
 * MongoDB implementation of media parts (ADR 18). Without transactions
 * (a standalone server has none), a replace that fails midway leaves fewer
 * parts; the next replace or delete clears them.
 */
class MediaPartRepository implements MediaPartRepositoryInterface
{
    use ManagesMediaParts;

    public function __construct(protected MediaPart $model)
    {
    }

    private function transaction(callable $callback): void
    {
        $callback();
    }
}
