<?php
namespace Andmarruda\Lpb\Models\Sql;

use Andmarruda\Lpb\Models\Concerns\HasUlidKey;
use Andmarruda\Lpb\Models\Concerns\UsesConfiguredConnection;
use Illuminate\Database\Eloquent\Model;

/**
 * A live build session of a page (ADR 16).
 */
class LiveSession extends Model
{
    use HasUlidKey, UsesConfiguredConnection;

    protected $table = 'lpb_live_sessions';

    protected $fillable = ['page_id', 'started_by', 'starting_tree', 'last_tree', 'last_seq', 'ended_at'];

    protected $casts = [
        'starting_tree' => 'array',
        'last_tree' => 'array',
        'last_seq' => 'integer',
        'ended_at' => 'datetime',
    ];
}
