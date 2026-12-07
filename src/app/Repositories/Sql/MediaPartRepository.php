<?php

namespace Andmarruda\Lpb\Repositories\Sql;

use Andmarruda\Lpb\Contracts\MediaPartRepositoryInterface;
use Andmarruda\Lpb\Models\Sql\MediaPart;
use Andmarruda\Lpb\Repositories\Concerns\ManagesMediaParts;

/**
 * SQL implementation of media parts (ADR 18).
 */
class MediaPartRepository implements MediaPartRepositoryInterface
{
    use ManagesMediaParts;

    public function __construct(protected MediaPart $model)
    {
    }

    private function transaction(callable $callback): void
    {
        $this->model->getConnection()->transaction($callback);
    }
}
