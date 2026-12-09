<?php
namespace Andmarruda\Lpb\Models\Sql;

use Andmarruda\Lpb\Models\Concerns\UsesConfiguredConnection;
use Illuminate\Database\Eloquent\Model;

/**
 * A language version of a page (ADR 22): its slug, title, SEO, publication
 * and translations. On MongoDB the same fields live in the page document's
 * "locales" list.
 */
class PageLocale extends Model
{
    use UsesConfiguredConnection;

    protected $table = 'lpb_page_locales';

    protected $fillable = ['page_id', 'locale', 'slug', 'title', 'seo', 'missing_policy'];

    // Publication fields, translations and translations_version are
    // maintained by the repository with guarded writes
    protected $attributes = [
        'missing_policy' => 'fallback',
        'status' => 'draft',
        'translations_version' => 0,
    ];

    protected $casts = [
        'seo' => 'array',
        'translations' => 'array',
        'translations_version' => 'integer',
        'published_tree_version' => 'integer',
        'published_translations_version' => 'integer',
    ];
}
