<?php
namespace Andmarruda\Lpb\Models\Mongo;

use Andmarruda\Lpb\Models\Concerns\UsesConfiguredConnection;
use MongoDB\Laravel\Eloquent\Model;

/**
 * A live build session of a page (ADR 16).
 */
class LiveSession extends Model
{
    use UsesConfiguredConnection;

    protected $connection = 'mongodb';
    protected $table = 'lpb_live_sessions';

    protected $fillable = ['page_id', 'started_by', 'starting_tree', 'last_tree', 'last_seq', 'ended_at'];

    // Trees have no cast so they are stored as embedded documents
    protected $casts = [
        'last_seq' => 'integer',
        'ended_at' => 'datetime',
    ];
}
