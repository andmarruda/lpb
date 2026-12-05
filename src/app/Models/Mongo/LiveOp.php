<?php
namespace Andmarruda\Lpb\Models\Mongo;

use Andmarruda\Lpb\Models\Concerns\UsesConfiguredConnection;
use MongoDB\Laravel\Eloquent\Model;

/**
 * One operation of a live build session (ADR 16), in sequence order.
 */
class LiveOp extends Model
{
    use UsesConfiguredConnection;

    const UPDATED_AT = null;

    protected $connection = 'mongodb';
    protected $table = 'lpb_live_ops';

    protected $fillable = ['session_id', 'seq', 'op'];

    protected $casts = [
        'seq' => 'integer',
    ];
}
