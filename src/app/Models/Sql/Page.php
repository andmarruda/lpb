<?php 
namespace Andmarruda\Lpb\Models\Sql;

use Andmarruda\Lpb\Models\Concerns\UsesConfiguredConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Andmarruda\Lpb\ValueObjects\PublishState;
use Andmarruda\Lpb\Casts\SeoCast;
use Andmarruda\Lpb\ValueObjects\Slug;
use Andmarruda\Lpb\Locales\Locale;

class Page extends Model
{
    use HasFactory, HasUuids, UsesConfiguredConnection;

    protected $table = 'lpb_pages';

    protected $fillable = [
        'title',
        'slug',
        'locale',
        'status',
        'template_id',
        'seo',
    ];

    // tree_version and published_revision_id are not fillable: they are
    // maintained by the repositories and the publishing service
    protected $attributes = [
        'status' => 'draft',
        'tree_version' => 0,
    ];

    protected $casts = [
        'status' => PublishState::class,
        'seo' => SeoCast::class,
        'tree_version' => 'integer',
    ];

    /**
     * Validate the slug through the Slug value object on write
     *
     * @return Attribute
     */
    protected function slug(): Attribute
    {
        return Attribute::set(fn (Slug|string $value) => Slug::from((string) $value)->value());
    }

    /**
     * Validate and normalize the BCP 47 language tag on write (ADR 22)
     *
     * @return Attribute
     */
    protected function locale(): Attribute
    {
        return Attribute::set(fn (string $value) => Locale::normalize($value));
    }

    /**
     * Template relationship
     *
     * @return BelongsTo
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class, 'template_id', 'id');
    }

    /**
     * Blocks relationship
     *
     * @return HasMany
     */
    public function blocks(): HasMany
    {
        return $this->hasMany(Block::class, 'page_id', 'id')->orderBy('order')->orderBy('id');
    }

    /**
     * Metatags relationship
     * 
     * @return HasMany
     */
    public function metatags(): HasMany
    {
        return $this->hasMany(Metatag::class, 'lpb_page_id', 'id');
    }

    /**
     * Scope Published pages
     * 
     * @param \Illuminate\Database\Eloquent\Builder $query
     */
    public function scopePublished($query)
    {
        return $query->where('status', PublishState::Published->value);
    }

    /**
     * Scope by Slug
     * 
     * @param \Illuminate\Database\Eloquent\Builder $query
     */
    public function scopeBySlug($query, string $slug)
    {
        return $query->where('slug', $slug);
    }

    /**
     * Language versions other than the page's own (ADR 22)
     *
     * @return HasMany
     */
    public function locales(): HasMany
    {
        return $this->hasMany(PageLocale::class, 'page_id', 'id')->orderBy('locale');
    }

    /**
     * Scope by draft status
     * 
     * @param \Illuminate\Database\Eloquent\Builder $query
     */
    public function scopeDrafts($query)
    {
        return $query->where('status', PublishState::Draft->value);
    }
}
