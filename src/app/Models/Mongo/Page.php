<?php
namespace Andmarruda\Lpb\Models\Mongo;

use Andmarruda\Lpb\Models\Concerns\UsesConfiguredConnection;
use MongoDB\Laravel\Eloquent\Model;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Andmarruda\Lpb\ValueObjects\PublishState;
use Andmarruda\Lpb\Casts\SeoCast;
use Andmarruda\Lpb\ValueObjects\Slug;
use Andmarruda\Lpb\Locales\Locale;

class Page extends Model
{
    use UsesConfiguredConnection;

    protected $connection = 'mongodb';
    protected $table = 'lpb_pages';

    protected $fillable = [
        'title',
        'slug',
        'locale',
        'status',
        'template_id',
        'template_slug',
        'metatags',
        'seo',
    ];

    // blocks (nested tree), block_ids (index of every block id in the tree),
    // locales (language versions, ADR 22), tree_version and
    // published_revision_id are maintained by the repositories and the
    // publishing service, never mass assigned
    protected $attributes = [
        'status' => 'draft',
        'tree_version' => 0,
    ];

    protected $hidden = ['block_ids', 'locales'];

    // metatags and blocks have no cast: an "array" cast would store them as
    // JSON strings instead of embedded documents.
    protected $casts = [
        'status' => PublishState::class,
        'seo' => SeoCast::class . ':document',
        'tree_version' => 'integer',
    ];

    /**
     * Validate the slug through the Slug value object on write
     *
     * The explicit getter is required: without one, laravel-mongodb treats
     * the slug() method as a relation and $model->slug returns null.
     * Object caching is disabled so a Slug passed on write reads back as a string.
     *
     * @return Attribute
     */
    protected function slug(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value,
            set: fn (Slug|string $value) => Slug::from((string) $value)->value(),
        )->withoutObjectCaching();
    }

    /**
     * Validate and normalize the BCP 47 language tag on write (ADR 22);
     * the getter is explicit for the same reason as slug's.
     *
     * @return Attribute
     */
    protected function locale(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => $value,
            set: fn (string $value) => Locale::normalize($value),
        )->withoutObjectCaching();
    }

    /**
     * Published scope
     * 
     * @param \Illuminate\Database\Eloquent\Builder $query
     */
    public function scopePublished($query)
    {
        return $query->where('status', PublishState::Published->value);
    }

    /**
     * By Slug scope
     * 
     * @param \Illuminate\Database\Eloquent\Builder $query
     */
    public function scopeBySlug($query, string $slug)
    {
        return $query->where('slug', $slug);
    }

    /**
     * Draft scope
     * 
     * @param \Illuminate\Database\Eloquent\Builder $query
     */
    public function scopeDraft($query)
    {
        return $query->where('status', PublishState::Draft->value);
    }

    /**
     * Add a metatag to the page
     * 
     * @param string $name
     * @param string $content
     * @return void
     */
    public function addMetatag(string $name, string $content): void
    {
        $metatags = $this->metatags ?? [];
        $metatags[] = ['name' => $name, 'content' => $content];
        $this->metatags = $metatags;
        $this->save();
    }

    /**
     * Set or update a metatag
     * 
     * @param string $name
     * @param string $content
     * @return void
     */
    public function setMetatag(string $name, string $content): void
    {
        $metatags = $this->metatags ?? [];
        $found = false;
        foreach ($metatags as &$tag) {
            if ($tag['name'] === $name) {
                $tag['content'] = $content;
                $found = true;
                break;
            }
        }

        if (!$found) {
            $metatags[] = ['name' => $name, 'content' => $content];
        }

        $this->metatags = $metatags;
        $this->save();
    }

    /**
     * Get a metatag content by name
     * 
     * @param string $name
     * @return string|null
     */
    public function getMetatag(string $name): ?string
    {
        $metatags = $this->metatags ?? [];
        foreach ($metatags as $tag) {
            if ($tag['name'] === $name) {
                return $tag['content'];
            }
        }
        return null;
    }
}
