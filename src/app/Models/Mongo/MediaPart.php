<?php
namespace Andmarruda\Lpb\Models\Mongo;

use Andmarruda\Lpb\Models\Concerns\UsesConfiguredConnection;
use MongoDB\Laravel\Eloquent\Model;

/**
 * A named derived file of a media record (ADR 18), such as one layer of a
 * scene SVG; contents are kept only for the "database" disk.
 */
class MediaPart extends Model
{
    use UsesConfiguredConnection;

    protected $connection = 'mongodb';
    protected $table = 'lpb_media_parts';

    protected $fillable = ['media_id', 'name', 'path', 'mime_type', 'size', 'meta', 'contents'];

    protected $hidden = ['contents'];

    // meta has no cast so it is stored as an embedded document.
    protected $casts = [
        'size' => 'integer',
    ];
}
