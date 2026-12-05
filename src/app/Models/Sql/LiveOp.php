<?php
namespace Andmarruda\Lpb\Models\Sql;

use Andmarruda\Lpb\Models\Concerns\UsesConfiguredConnection;
use Illuminate\Database\Eloquent\Model;

/**
 * One operation of a live build session (ADR 16), in sequence order.
 */
class LiveOp extends Model
{
    use UsesConfiguredConnection;

    const UPDATED_AT = null;

    protected $table = 'lpb_live_ops';

    protected $fillable = ['session_id', 'seq', 'op'];

    protected $casts = [
        'seq' => 'integer',
        'op' => 'array',
    ];
}
