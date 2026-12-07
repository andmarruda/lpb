<?php
namespace Andmarruda\Lpb\Models\Sql;

use Andmarruda\Lpb\Models\Concerns\UsesConfiguredConnection;
use Illuminate\Database\Eloquent\Model;

/**
 * A named derived file of a media record (ADR 18), such as one layer of a
 * scene SVG; contents are kept only for the "database" disk.
 */
class MediaPart extends Model
{
    use UsesConfiguredConnection;

    protected $table = 'lpb_media_parts';

    protected $fillable = ['media_id', 'name', 'path', 'mime_type', 'size', 'meta', 'contents'];

    protected $hidden = ['contents'];

    protected $casts = [
        'size' => 'integer',
        'meta' => 'array',
    ];
}
