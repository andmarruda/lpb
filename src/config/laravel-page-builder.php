<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Database Driver
    |--------------------------------------------------------------------------
    |
    | Choose which driver to use: 'sql' or 'mongodb'
    |
    | - 'sql': Uses MySQL/PostgreSQL/SQLite with Eloquent
    | - 'mongodb': Uses MongoDB with embedded documents for maximum performance
    |
    */
    'database_driver' => env('LPB_DATABASE_DRIVER', 'sql'),

    /*
    |--------------------------------------------------------------------------
    | Database Connection Names
    |--------------------------------------------------------------------------
    |
    | Specify the connection names defined in your config/database.php
    |
    */
    'connections' => [
        'sql' => env('LPB_SQL_CONNECTION', env('DB_CONNECTION', 'mysql')),
        'mongodb' => env('LPB_MONGODB_CONNECTION', 'mongodb'),
    ],


    /*
    |--------------------------------------------------------------------------
    | Default Locale
    |--------------------------------------------------------------------------
    |
    | BCP 47 language of a page's own tree (ADR 22), given to new pages and,
    | through the migration default, to pages that existed before. Other
    | languages of a page hold only translations of its text fields.
    |
    */
    'default_locale' => env('LPB_DEFAULT_LOCALE', 'en'),

    /*
    |--------------------------------------------------------------------------
    | Cache Settings
    |--------------------------------------------------------------------------
    |
    | Delivery cache (ADR 09): pointers (slug -> served revision) live for
    | 'ttl' seconds and are rewritten by publishing events; content entries
    | are immutable (keyed by revision and design version) and live for
    | 'content_ttl' seconds, or forever when null. 'store' is a cache store
    | from config/cache.php (null for the default store).
    |
    */
    'cache' => [
        'enabled' => env('LPB_CACHE_ENABLED', true),
        'store' => env('LPB_CACHE_STORE'),
        'ttl' => env('LPB_CACHE_TTL', 3600),
        'content_ttl' => env('LPB_CACHE_CONTENT_TTL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Widgets Settings
    |--------------------------------------------------------------------------
    |
    | Configure the widgets system paths and namespaces
    |
    */
    'widgets' => [
        'path' => env('LPB_WIDGETS_PATH', app_path('Widgets')),
        'namespace' => env('LPB_WIDGETS_NAMESPACE', 'App\\Widgets'),

        // The built-in widget library (heading, image, button, tabs, price
        // table, ...; see Andmarruda\Lpb\Widgets\Library\Library)
        'library' => env('LPB_WIDGET_LIBRARY', true),

        // The library's "html" widget outputs editor-provided HTML without
        // sanitising; enable it only when every editor is trusted
        'raw_html' => env('LPB_RAW_HTML_WIDGET', false),

        // WidgetDefinition classes registered at boot; more can be added
        // with Lpb::widgets()->register(Hero::class). A definition with the
        // name of a library widget replaces it.
        'definitions' => [],

        // Where lpb:make-widget writes render component stubs, per framework
        'frontend_path' => env('LPB_WIDGETS_FRONTEND_PATH', resource_path('js/lpb/widgets')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Media
    |--------------------------------------------------------------------------
    |
    | Where uploaded images, videos and audio are stored: any filesystem disk
    | of config/filesystems.php (local, public, s3, or an S3-compatible bucket
    | such as Cloudflare R2), or "database" to keep the files in the database
    | and serve them from the package's media route. 'disks' lists other
    | disks editors may choose per upload. max_size is in KB. SVG is not
    | allowed by default: it can carry scripts. Add 'application/json'
    | (Lottie animations only; other JSON is refused) and
    | 'model/gltf-binary' (.glb models) to use them in scene layers.
    |
    | scene_svg: importing a layered SVG as a scene (ADR 18), one media
    | record with one part per layer. Every import is sanitized, so it works
    | without image/svg+xml in 'mimes'. max_bytes is in bytes.
    |
    | variant_widths: smaller WebP copies of uploaded JPEG, PNG and WebP
    | images (ADR 27), listed in srcset. Only widths below the original are
    | made. They are made on the queue (variant_queue, or the default) with
    | GD or Imagick when loaded; bind ImageVariantGeneratorInterface to use
    | an image service instead. An empty list turns variants off.
    |
    */
    'media' => [
        'disk' => env('LPB_MEDIA_DISK', 'public'),
        'disks' => [],
        'directory' => env('LPB_MEDIA_DIRECTORY', 'lpb'),
        'max_size' => (int) env('LPB_MEDIA_MAX_SIZE', 10240),
        'mimes' => [
            'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif',
            'video/mp4', 'video/webm', 'video/ogg', 'video/quicktime',
            'audio/mpeg', 'audio/ogg', 'audio/wav', 'audio/webm', 'audio/aac',
        ],
        'scene_svg' => [
            'enabled' => env('LPB_SCENE_SVG', true),
            'max_bytes' => (int) env('LPB_SCENE_SVG_MAX_BYTES', 2 * 1024 * 1024),
        ],
        'variant_widths' => [480, 960, 1440, 1920],
        'variant_quality' => (int) env('LPB_MEDIA_VARIANT_QUALITY', 80),
        'variant_queue' => env('LPB_MEDIA_VARIANT_QUEUE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Page Tree Limits
    |--------------------------------------------------------------------------
    |
    | Maximum block nesting depth and maximum number of nodes (blocks plus
    | widget instances) per page. Larger trees are rejected on write.
    | max_patch_ops: operations per partial edit (PATCH .../tree, ADR 19).
    | max_package_mb: size of an uploaded page package, and of its unpacked
    | files (ADR 21).
    |
    */
    'limits' => [
        'max_depth' => (int) env('LPB_MAX_DEPTH', 10),
        'max_nodes' => (int) env('LPB_MAX_NODES', 1000),
        'max_patch_ops' => (int) env('LPB_MAX_PATCH_OPS', 200),
        'max_package_mb' => (int) env('LPB_MAX_PACKAGE_MB', 200),
    ],

    /*
    |--------------------------------------------------------------------------
    | Breakpoints
    |--------------------------------------------------------------------------
    |
    | Style variants target a breakpoint by key; the value is the maximum
    | width in pixels (null for the base breakpoint).
    |
    */
    'breakpoints' => [
        'desktop' => null,
        'tablet' => 1024,
        'mobile' => 767,
    ],

    /*
    |--------------------------------------------------------------------------
    | Revisions
    |--------------------------------------------------------------------------
    |
    | Published revisions kept per page; the published one is never pruned.
    |
    */
    'revisions' => [
        'keep' => (int) env('LPB_REVISIONS_KEEP', 3),
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP Routes
    |--------------------------------------------------------------------------
    |
    | Delivery (public) and editor (protected by middleware and the lpb.edit
    | and lpb.publish Gates) JSON APIs, and the optional page route of the
    | view flow (e.g. '/{slug}', disabled when null).
    |
    */
    'routes' => [
        'enabled' => env('LPB_ROUTES_ENABLED', true),
        'prefix' => env('LPB_ROUTES_PREFIX', 'lpb/api'),
        'middleware' => ['api'],
        'pages' => env('LPB_PAGES_ROUTE'),
        'pages_middleware' => ['web'],
    ],

    'editor' => [
        'middleware' => ['web', 'auth'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Preview
    |--------------------------------------------------------------------------
    |
    | Lifetime in seconds of the signed preview URLs issued by the editor.
    |
    */
    'preview' => [
        'ttl' => (int) env('LPB_PREVIEW_TTL', 3600),
    ],

    /*
    |--------------------------------------------------------------------------
    | Live mode (ADR 16)
    |--------------------------------------------------------------------------
    |
    | ttl: lifetime in seconds of the signed viewer URLs.
    | max_minutes: a session with no saves for this long ends by itself.
    | retention_days: lpb:live:prune deletes sessions older than this.
    | stream_seconds: length of one SSE response; the browser reconnects.
    | poll_ms: how often an open stream checks for new operations.
    |
    */
    'live' => [
        'ttl' => (int) env('LPB_LIVE_TTL', 86400),
        'max_minutes' => (int) env('LPB_LIVE_MAX_MINUTES', 120),
        'retention_days' => (int) env('LPB_LIVE_RETENTION_DAYS', 30),
        'stream_seconds' => (int) env('LPB_LIVE_STREAM_SECONDS', 25),
        'poll_ms' => (int) env('LPB_LIVE_POLL_MS', 500),
    ],

    /*
    |--------------------------------------------------------------------------
    | Inertia
    |--------------------------------------------------------------------------
    |
    | Page component rendered by Lpb::inertia().
    |
    */
    'inertia' => [
        'component' => env('LPB_INERTIA_COMPONENT', 'Lpb/Page'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Default Shell
    |--------------------------------------------------------------------------
    |
    | Vite entry points loaded by lpb::shell, the shell used when a page has
    | no template or its view_path does not exist.
    |
    */
    'shell' => [
        'assets' => ['resources/js/app.js'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhooks
    |--------------------------------------------------------------------------
    |
    | Endpoints notified on publish, unpublish, archive, rollback and design
    | bumps. Payloads are signed with HMAC-SHA256 in X-Lpb-Signature.
    |
    */
    'webhooks' => [
        'endpoints' => array_filter(explode(',', (string) env('LPB_WEBHOOK_ENDPOINTS', ''))),
        'secret' => env('LPB_WEBHOOK_SECRET'),
        'queue' => env('LPB_WEBHOOK_QUEUE'),
        'tries' => 5,
        'backoff' => [10, 60, 300, 900],
        'timeout' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | Search and AI Discovery (ADR 23)
    |--------------------------------------------------------------------------
    |
    | prerender.url: a Node endpoint that renders the page body with the
    | frontend packages' prerender(); empty keeps the body empty (built in the
    | browser). discovery.routes: serve /robots.txt, /sitemap.xml, /llms.txt,
    | /llms-full.txt and /{slug}.md next to routes.pages. share_image: the
    | generated share image; capture_url is an endpoint that takes the
    | picture, and generate takes it on every publish of a page lpb serves.
    |
    */
    'prerender' => [
        'url' => env('LPB_PRERENDER_URL'),
        'timeout' => (float) env('LPB_PRERENDER_TIMEOUT', 3),
    ],

    'discovery' => [
        'routes' => env('LPB_DISCOVERY_ROUTES', false),
    ],

    'share_image' => [
        'capture_url' => env('LPB_SHARE_IMAGE_CAPTURE_URL'),
        'generate' => env('LPB_SHARE_IMAGE_GENERATE', false),
        'width' => 1200,
        'height' => 630,
    ],

];
