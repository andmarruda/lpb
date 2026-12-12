<?php
namespace Andmarruda\Lpb\Database;

use Andmarruda\Lpb\Locales\Locale;
use Andmarruda\Lpb\Models\Mongo\GlobalSetting;
use Andmarruda\Lpb\Models\Mongo\LiveOp;
use Andmarruda\Lpb\Models\Mongo\LiveSession;
use Andmarruda\Lpb\Models\Mongo\Media;
use Andmarruda\Lpb\Models\Mongo\MediaFile;
use Andmarruda\Lpb\Models\Mongo\MediaPart;
use Andmarruda\Lpb\Models\Mongo\Menu;
use Andmarruda\Lpb\Models\Mongo\Page;
use Andmarruda\Lpb\Models\Mongo\Revision;
use Andmarruda\Lpb\Models\Mongo\Template;
use Andmarruda\Lpb\Tree\BlockType;
use Andmarruda\Lpb\ValueObjects\PublishState;
use Andmarruda\Lpb\ValueObjects\TemplateStatus;

/**
 * $jsonSchema validators and indexes for the MongoDB collections.
 *
 * See docs/MONGODB_SCHEMA.md for the embedding decisions behind them.
 */
final class MongoSchema
{
    private const SLUG_PATTERN = '^[a-z0-9]+(?:-[a-z0-9]+)*$';

    private const LOCALE_PATTERN = '^[a-z]{2,3}(?:-[A-Za-z0-9]{1,8})*$';

    /**
     * Collection definitions keyed by collection name.
     *
     * @param string $embeddedId Key of embedded ids: '_id' when the connection
     *                           renames embedded "id" fields (the default), else 'id'
     * @return array<string, array{validator: array, indexes: array<int, array>}>
     */
    public static function collections(string $embeddedId = '_id'): array
    {
        $string = ['bsonType' => 'string'];
        $nullableString = ['bsonType' => ['string', 'null']];
        $slug = ['bsonType' => 'string', 'pattern' => self::SLUG_PATTERN];
        $order = ['bsonType' => ['int', 'long'], 'minimum' => 0];
        $nullableObject = ['bsonType' => ['object', 'null']];
        $locale = ['bsonType' => 'string', 'pattern' => self::LOCALE_PATTERN];

        return [
            (new Page())->getTable() => [
                'validator' => self::schema(['title', 'slug', 'status'], [
                    'title' => $string,
                    'slug' => $slug,
                    'locale' => $locale,
                    'status' => ['enum' => array_column(PublishState::cases(), 'value')],
                    'template_id' => $nullableString,
                    'template_slug' => ['bsonType' => ['string', 'null'], 'pattern' => self::SLUG_PATTERN],
                    'seo' => $nullableObject,
                    'metatags' => self::listOf(['name', 'content'], [
                        'name' => $string,
                        'content' => $string,
                    ]),
                    'tree_version' => ['bsonType' => ['int', 'long'], 'minimum' => 0],
                    'published_revision_id' => $nullableString,
                    'block_ids' => ['bsonType' => 'array', 'items' => $string],
                    // Language versions (ADR 22); translations are {key, value, source}
                    'locales' => self::listOf(['locale', 'slug', 'status', 'translations_version'], [
                        'locale' => $locale,
                        'slug' => $slug,
                        'title' => $nullableString,
                        'seo' => $nullableObject,
                        'missing_policy' => ['enum' => ['fallback', 'block']],
                        'status' => ['enum' => [PublishState::Draft->value, PublishState::Published->value]],
                        'published_revision_id' => $nullableString,
                        'published_tree_version' => ['bsonType' => ['int', 'long', 'null']],
                        'published_translations_version' => ['bsonType' => ['int', 'long', 'null']],
                        'translations' => self::listOf(['key', 'source'], [
                            'key' => $string,
                            'source' => $string,
                        ]),
                        'translations_version' => ['bsonType' => ['int', 'long'], 'minimum' => 0],
                    ]),
                    // $jsonSchema cannot describe a recursive tree: only root
                    // blocks and their widgets are checked here; the
                    // repositories validate every level before writing
                    'blocks' => self::listOf([$embeddedId, 'type', 'order', 'widgets', 'children'], [
                        $embeddedId => $string,
                        'type' => ['enum' => BlockType::values()],
                        'anchor' => ['bsonType' => ['string', 'null']],
                        'order' => $order,
                        'styles' => ['bsonType' => 'array'],
                        'children' => ['bsonType' => 'array'],
                        'widgets' => self::listOf([$embeddedId, 'widget', 'schema_version', 'order'], [
                            $embeddedId => $string,
                            'widget' => $string,
                            'schema_version' => ['bsonType' => ['int', 'long'], 'minimum' => 1],
                            'styles' => ['bsonType' => 'array'],
                            'order' => $order,
                        ]),
                    ]),
                ]),
                'indexes' => [
                    // Slugs are unique per language (ADR 22), for pages and their language versions
                    ['key' => ['locale' => 1, 'slug' => 1], 'name' => 'uq_pages_locale_slug', 'unique' => true],
                    [
                        'key' => ['locales.locale' => 1, 'locales.slug' => 1],
                        'name' => 'uq_pages_locales_slug',
                        'unique' => true,
                        'partialFilterExpression' => ['locales.slug' => ['$exists' => true]],
                    ],
                    ['key' => ['status' => 1], 'name' => 'idx_pages_status'],
                    ['key' => ['template_id' => 1], 'name' => 'idx_pages_template'],
                    ['key' => ['block_ids' => 1], 'name' => 'idx_pages_block_ids'],
                ],
            ],
            (new Template())->getTable() => [
                'validator' => self::schema(['name', 'slug', 'view_path', 'is_default', 'status'], [
                    'name' => $string,
                    'slug' => $slug,
                    'description' => $nullableString,
                    'view_path' => $string,
                    'is_default' => ['bsonType' => 'bool'],
                    'status' => ['enum' => array_column(TemplateStatus::cases(), 'value')],
                    'seo' => $nullableObject,
                ]),
                'indexes' => [
                    ['key' => ['slug' => 1], 'name' => 'uq_templates_slug', 'unique' => true],
                    ['key' => ['status' => 1], 'name' => 'idx_templates_status'],
                    ['key' => ['is_default' => 1], 'name' => 'idx_templates_default'],
                ],
            ],
            (new Menu())->getTable() => [
                'validator' => self::schema(['name', 'slug', 'location'], [
                    'name' => $string,
                    'slug' => $slug,
                    'location' => $string,
                    'items' => self::listOf([$embeddedId, 'label', 'url', 'target', 'order'], [
                        $embeddedId => $string,
                        'parent_id' => $nullableString,
                        'label' => $string,
                        'url' => $string,
                        'target' => ['enum' => ['_self', '_blank', '_parent', '_top']],
                        'order' => $order,
                    ]),
                ]),
                'indexes' => [
                    ['key' => ['slug' => 1], 'name' => 'uq_menus_slug', 'unique' => true],
                    ['key' => ['location' => 1, '_id' => 1], 'name' => 'idx_menus_location'],
                    ['key' => ["items.{$embeddedId}" => 1], 'name' => 'idx_menus_items_id'],
                ],
            ],
            (new Media())->getTable() => [
                'validator' => self::schema(['disk', 'path', 'filename', 'mime_type', 'size'], [
                    'disk' => $string,
                    'path' => $string,
                    'filename' => $string,
                    'mime_type' => $string,
                    'size' => ['bsonType' => ['int', 'long'], 'minimum' => 0],
                    // An empty PHP array is stored as a BSON array
                    'meta' => ['bsonType' => ['object', 'array', 'null']],
                    'collection' => $nullableString,
                ]),
                'indexes' => [
                    ['key' => ['disk' => 1, 'path' => 1], 'name' => 'uq_media_disk_path', 'unique' => true],
                    ['key' => ['mime_type' => 1], 'name' => 'idx_media_mime_type'],
                    ['key' => ['collection' => 1, 'filename' => 1], 'name' => 'idx_media_collection'],
                    ['key' => ['filename' => 1], 'name' => 'idx_media_filename'],
                ],
            ],
            (new MediaFile())->getTable() => [
                'validator' => self::schema(['media_id', 'path', 'contents'], [
                    'media_id' => $string,
                    'path' => $string,
                    'contents' => $string,
                ]),
                'indexes' => [
                    ['key' => ['media_id' => 1], 'name' => 'uq_media_files_media', 'unique' => true],
                ],
            ],
            (new MediaPart())->getTable() => [
                'validator' => self::schema(['media_id', 'name', 'path', 'mime_type', 'size'], [
                    'media_id' => $string,
                    'name' => ['bsonType' => 'string', 'pattern' => '^[a-z0-9-]{1,40}$'],
                    'path' => $string,
                    'mime_type' => $string,
                    'size' => ['bsonType' => ['int', 'long'], 'minimum' => 0],
                    'meta' => ['bsonType' => ['object', 'array', 'null']],
                    'contents' => $nullableString,
                ]),
                'indexes' => [
                    ['key' => ['media_id' => 1, 'name' => 1], 'name' => 'uq_media_parts_name', 'unique' => true],
                ],
            ],
            (new Revision())->getTable() => [
                'validator' => self::schema(['revisionable_type', 'revisionable_id', 'payload', 'status'], [
                    'revisionable_type' => $string,
                    'revisionable_id' => $string,
                    'payload' => ['bsonType' => ['object', 'array']],
                    'status' => ['enum' => array_column(PublishState::cases(), 'value')],
                    'tree_version' => ['bsonType' => ['int', 'long'], 'minimum' => 0],
                    'locale' => ['bsonType' => ['string', 'null']],
                    'created_by' => $nullableString,
                ]),
                'indexes' => [
                    ['key' => ['revisionable_type' => 1, 'revisionable_id' => 1, 'created_at' => -1], 'name' => 'idx_revisions_revisionable'],
                ],
            ],
            (new LiveSession())->getTable() => [
                'validator' => self::schema(['page_id', 'starting_tree', 'last_tree', 'last_seq'], [
                    'page_id' => $string,
                    'started_by' => $nullableString,
                    'starting_tree' => ['bsonType' => 'object'],
                    'last_tree' => ['bsonType' => 'object'],
                    'last_seq' => $order,
                ]),
                'indexes' => [
                    ['key' => ['page_id' => 1, 'ended_at' => 1], 'name' => 'idx_live_sessions_page'],
                    ['key' => ['updated_at' => 1], 'name' => 'idx_live_sessions_updated'],
                ],
            ],
            (new LiveOp())->getTable() => [
                'validator' => self::schema(['session_id', 'seq', 'op'], [
                    'session_id' => $string,
                    'seq' => ['bsonType' => ['int', 'long'], 'minimum' => 1],
                    'op' => ['bsonType' => 'object'],
                ]),
                'indexes' => [
                    ['key' => ['session_id' => 1, 'seq' => 1], 'name' => 'uq_live_ops_seq', 'unique' => true],
                ],
            ],
            (new GlobalSetting())->getTable() => [
                'validator' => self::schema(['key'], [
                    'key' => $string,
                ]),
                'indexes' => [
                    ['key' => ['key' => 1], 'name' => 'uq_global_settings_key', 'unique' => true],
                ],
            ],
        ];
    }

    /**
     * Indexes replaced by later versions, dropped when present, by collection.
     *
     * @return array<string, string[]>
     */
    public static function obsoleteIndexes(): array
    {
        return [
            // Slugs became unique per language (ADR 22)
            (new Page())->getTable() => ['uq_pages_slug'],
        ];
    }

    /**
     * Fields given to documents written before they existed, as
     * [filter, $set] by collection; applied before indexes are created.
     *
     * @return array<string, array<int, array{0: array, 1: array}>>
     */
    public static function backfills(): array
    {
        return [
            // The page's own language (ADR 22), as the SQL migration's default
            (new Page())->getTable() => [[['locale' => ['$exists' => false]], ['locale' => Locale::default()]]],
        ];
    }

    /**
     * @param string[] $required
     * @param array $properties
     * @return array
     */
    private static function schema(array $required, array $properties): array
    {
        return ['bsonType' => 'object', 'required' => $required, 'properties' => $properties];
    }

    /**
     * An optional array of embedded documents.
     *
     * @param string[] $required
     * @param array $properties
     * @return array
     */
    private static function listOf(array $required, array $properties): array
    {
        return ['bsonType' => 'array', 'items' => self::schema($required, $properties)];
    }
}
