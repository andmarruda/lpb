# Laravel Page Builder (LPB)

A page builder backend for Laravel with SQL (Eloquent) and MongoDB storage.
Laravel validates, stores and serves pages; the frontend framework (React,
Vue, Svelte or Angular packages, in a separate repository) mounts and renders
them.

- **One canonical page tree**: a nested, versioned JSON document
  (`format_version` 1) identical for both drivers.
- **Widgets defined in code** with a fluent schema builder producing JSON
  Schema 2020-12; configs validated on every write and upgraded step by step
  between widget versions.
- **Atomic tree saves** with optimistic concurrency (`tree_version`).
- **Draft and published content**: revisions only on publish, retention of
  the last 3, rollback and restore to draft.
- **Revision-keyed cache**: published payloads never need invalidation;
  publishing only moves a pointer.
- **Signed webhooks** for external frontends.
- **Live build mode**: viewers watch a page being built (by an editor or an
  AI agent) in real time, or replay the recording.
- **HTTP APIs** for delivery and the editor, plus Blade shell views for the
  Inertia and view flows.

Design decisions are recorded in [docs/adr](docs/adr) (ADR 07–16).

## Requirements

- PHP 8.2+
- Laravel 10, 11, 12 or 13
- For MongoDB: the `mongodb` PHP extension and `mongodb/laravel-mongodb` ^5.0
- For the Inertia flow: `inertiajs/inertia-laravel`

## Installation

```bash
composer require andmarruda/lpb
php artisan vendor:publish --tag=lpb-config
```

### SQL driver (MySQL, PostgreSQL, SQLite)

```bash
php artisan vendor:publish --tag=lpb-migrations-sql
php artisan migrate
```

```env
LPB_DATABASE_DRIVER=sql
LPB_SQL_CONNECTION=mysql
```

### MongoDB driver

```bash
composer require mongodb/laravel-mongodb:^5.0
```

```env
LPB_DATABASE_DRIVER=mongodb
LPB_MONGODB_CONNECTION=mongodb
```

Create the collections with their validators and indexes (safe to re-run
after every upgrade):

```bash
php artisan lpb:install-mongo
```

See [docs/MONGODB_SCHEMA.md](docs/MONGODB_SCHEMA.md) for the document structure.

### Permissions

Editor routes require an authenticated user and two Gates, which deny until
your application defines them:

```php
Gate::define('lpb.edit', fn (User $user) => $user->isEditor());
Gate::define('lpb.publish', fn (User $user) => $user->isPublisher());
```

## Widgets

A widget is a PHP definition plus one render component per frontend:

```php
use Andmarruda\Lpb\Widgets\Schema;
use Andmarruda\Lpb\Widgets\WidgetDefinition;

class Hero extends WidgetDefinition
{
    public string $name = 'hero';
    public int $version = 2;

    public function schema(Schema $s): Schema
    {
        return $s
            ->string('title')->required()->maxLength(120)->label('Title')
            ->media('image')
            ->array('buttons', fn (Schema $b) => $b->string('label')->required()->link('link'));
    }

    // Migrates a config stored at version $from to $from + 1
    public function upgrade(int $from, array $config): array
    {
        if ($from === 1 && isset($config['button'])) {
            $config['buttons'] = [$config['button']];
            unset($config['button']);
        }
        return $config;
    }
}
```

Register definitions in `config/laravel-page-builder.php`
(`widgets.definitions`) or with `Lpb::widgets()->register(Hero::class)`.

```bash
php artisan lpb:make-widget Hero --frameworks=react,vue   # definition + component stubs
php artisan lpb:types                                     # TypeScript types of every config
php artisan lpb:widgets:schema --output=widgets.json      # definitions and JSON Schemas
php artisan lpb:upgrade-content                           # rewrite stored configs to current versions
```

The built-in library (50 widgets: heading, text, image, button, tabs,
accordion, carousels, price table, countdown, form, nav menu,
scrollytelling, animated scene…) is registered
by default. Its `html` widget outputs raw HTML and is only registered with
`LPB_RAW_HTML_WIDGET=true`; enable it only when every editor is trusted.
Widgets that are no longer registered are left out of delivered payloads;
after changing which widgets are registered, run `php artisan
lpb:design:bump` so cached payloads are rebuilt.

Two library widgets tell stories while the page scrolls:

- `scrollytelling` (ADR 14): text steps pass a pinned image that changes at
  each step, vertically or horizontally.
- `scene` (ADR 15): one animated scene per instance, with layers (images,
  pose sequences, Lottie animations, glTF models) moved by keyframes. It
  follows the scroll while pinned, plays once when shown, or loops. A story
  is several scenes in a row. Lottie and model layers need the optional
  runtimes of `@andmarruda/lpb-core` and their file types enabled in
  `media.mimes` (see Media).
  - Motion (ADR 17): easing presets (overshoot, anticipate, bounce,
    elastic, spring) and `cubic-bezier()`, squash and stretch
    (`scale_x`, `scale_y`), a pivot per layer (`origin`), loops that repeat
    in time, frames played at their own `fps`, a fixed stage `aspect`, and a
    `camera` with parallax by layer `depth`.
  - Import (ADR 18): `POST editor/media/scene-svg` turns one layered SVG
    into one media record with a part per top-level `<g id>`, and answers
    with a scene config whose layers sit where they were drawn.

Field types: `string`, `integer`, `number`, `boolean`, `enum`, `array`,
`object`, `strings`, `media` (`{"$media": id}`, or `{"$media": id, "part": name}`
for a part of a scene SVG; resolved in payloads),
`link`, `url`, `color` (a CSS colour or `{"$var": "token"}`) and `richText`
(HTML; renderers sanitise it). A definition may also override
`validate(array $config)` for checks the schema cannot express. Modifiers: `required`, `default`,
`min`, `max`, `maxLength`, `pattern`, `label`, `help`, `translatable`.

### Languages

A page has one tree and versions in other languages (ADR 22). Each version
has its own slug, title, SEO and publication, and translations of the fields
built with `richText()` or marked `->translatable()`:

```http
PUT   /lpb/api/editor/pages/{page}/locales/en               {slug, title?, seo?, missing_policy?}
PATCH /lpb/api/editor/pages/{page}/locales/en/translations  {expected_version, set: {"<node>:/title": "Hello"}}
GET   /lpb/api/editor/pages/{page}/locales/en/report        → missing, stale and ok fields
POST  /lpb/api/editor/pages/{page}/locales/en/publish
GET   /lpb/api/pages/{slug}?locale=en                       → payload with locale, dir and alternates
```

`default_locale` (`LPB_DEFAULT_LOCALE`) is the language of existing pages.
Point hreflang URLs at your routes with
`Lpb::resolveLocaleUrlUsing(fn (array $page, string $locale, string $slug) => …)`.

### Page packages

Move a page between installations, or ship it as a template (ADR 21):

```bash
php artisan lpb:page:export landing storage/landing.zip --with-revisions
php artisan lpb:page:import storage/landing.zip --slug=landing-copy --draft
```

`Lpb::packages()->export()` and `import()` do the same in code. A package
holds the tree, the published revision, optional history, the language
versions and the media; every file is checked against the manifest on
import. lpb decides nothing about tenants: with `reuse_media`, limit which
existing media may be reused with `Lpb::reusableMediaUsing()`.

## Media

Image, video and audio widgets reference media records (`{"$media": id}`);
delivery payloads resolve them to `{id, url, mime_type, meta}`. Files can be
uploaded and replaced from the editor API (`POST /editor/media/upload`,
`POST /editor/media/{id}/replace`) or in PHP:

```php
use Andmarruda\Lpb\Media\MediaStorage;

$media = app(MediaStorage::class)->upload($request->file('photo'), ['meta' => ['alt' => 'Team']]);
app(MediaStorage::class)->replace($media['id'], $request->file('new_photo')); // same id, new file
```

Where files go is `LPB_MEDIA_DISK`:

| Value | Storage |
|---|---|
| `public` (default), `local` or any disk of `config/filesystems.php` | Laravel filesystem disk |
| `s3` | Amazon S3 (`composer require league/flysystem-aws-s3-v3`) |
| an S3-compatible disk such as Cloudflare R2 | see below |
| `database` | The database itself (`lpb_media_files`), served from `GET /lpb/api/media/{id}/{file}` |

```php
// config/filesystems.php — Cloudflare R2
'r2' => [
    'driver' => 's3',
    'key' => env('R2_ACCESS_KEY_ID'),
    'secret' => env('R2_SECRET_ACCESS_KEY'),
    'region' => 'auto',
    'bucket' => env('R2_BUCKET'),
    'endpoint' => env('R2_ENDPOINT'), // https://<account>.r2.cloudflarestorage.com
    'url' => env('R2_PUBLIC_URL'),     // public bucket or custom domain
    'use_path_style_endpoint' => true,
],
```

`laravel-page-builder.media.disks` lists extra disks editors may choose per
upload. Types are detected from the file contents (`media.mimes`; SVG is not
allowed by default because it can carry scripts) and limited to
`media.max_size` KB. Scene animations need two more types, also off by
default: `application/json` (accepted only when the JSON is a Lottie
animation) and `model/gltf-binary` (`.glb`). Uploads get generated names, so replacing a file
changes its URL; replacing or deleting media bumps the design version so
cached payloads pick up the new URL. Database-stored files are served with
`nosniff` and a sandboxing Content-Security-Policy; keep them below ~12 MB on
MongoDB (16 MB document limit).

**Responsive variants** (ADR 27). After an upload, a queued job
(`GenerateMediaVariants`) makes smaller WebP copies of JPEG, PNG and WebP
images at `media.variant_widths` (480, 960, 1440, 1920 by default; only
widths below the original). They are stored next to the original, replaced
and deleted with it, and delivered as `meta.variants`
(`[{width, height, type, url}]`), which renderers write as `srcset` with a
`sizes` taken from the layout. Image widgets have a `priority`
(`auto`/`high`/`low`) and an optional `sizes` override. Three ways to get
variants:

- GD or Imagick with WebP is loaded: lpb uses it on its own.
- An image service that resizes on request (imgproxy, Cloudflare Images):
  bind `ImageVariantGeneratorInterface` and return `url` instead of
  `contents`; nothing is stored.
- Neither: `NullVariantGenerator`; images keep working, without `srcset`.

`php artisan lpb:media:variants` makes them for existing images (and fills
in a missing width and height); `--force` makes them again. An empty
`variant_widths` turns them off; `LPB_MEDIA_VARIANT_QUEUE` picks the queue.

**Scene drawing previews** (ADR 24). The scene SVG import answers with a
`preview_url`: a signed, expiring page that shows the drawing as a scene,
each layer outlined, numbered and named. In PHP:
`Lpb::media()->scenePreviewUrl($id, seconds: 600, outline: true)`. A
headless browser can take its picture once `<html>` has `data-lpb-ready`.

## The page tree

```json
{
  "format_version": 1,
  "page": { "id": "…", "slug": "home", "title": "Home", "seo": {}, "metatags": [] },
  "template": { "id": "…", "slug": "landing" },
  "revision_id": "01JB…",
  "design_version": 7,
  "blocks": [
    {
      "id": "01JB…", "type": "flex",
      "styles": [{ "breakpoint": null, "state": null, "props": { "gap": "24px" } }],
      "widgets": [{ "id": "01JB…", "widget": "hero", "schema_version": 2, "config": { "title": "Welcome" }, "styles": [] }],
      "children": []
    }
  ]
}
```

- Blocks are `flex` or `grid`; each holds `widgets` (rendered first) and
  `children`. Node ids are ULIDs; new nodes bring client-generated ids.
- Styles are variants per breakpoint (`desktop`, `tablet`, `mobile` by
  default) and state (`hover`, `focus`, `active`) with kebab-case CSS
  properties; values may be `{"$var": "token"}`.
- Trees are limited to `limits.max_depth` levels (10) and `limits.max_nodes`
  nodes (1000).
- A block may have an `anchor`, the element id in-page links point at
  (`#contato`). Ids (block anchors and anchor widgets) must be unique on a
  page. Saves, patches and publishes answer with `warnings` when a link
  points at an id the page lacks, or a widget reports one (a scene camera
  past the stage, for instance); `GET editor/pages/{page}/anchors` lists the
  ids. The page's markdown gives each anchored section its fragment URL.
- `GET editor/widgets` lists each widget's `variables`: the CSS custom
  properties it reads (`--lpb-color-primary`, `--lpb-link-color`, …), which a
  node's styles may set to recolor one widget.

```php
use Andmarruda\Lpb\Contracts\PageRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageTreeRepositoryInterface;
use Andmarruda\Lpb\Contracts\PublishingServiceInterface;

$page = app(PageRepositoryInterface::class)->create(['title' => 'Home', 'slug' => 'home']);

$trees = app(PageTreeRepositoryInterface::class);
$tree = $trees->getWorkingTree($page['id']);
$tree['blocks'] = [/* … */];
$trees->saveTree($page['id'], $tree, $tree['tree_version']); // TreeVersionConflictException if someone saved first

$publishing = app(PublishingServiceInterface::class);
$revision = $publishing->publish($page['id'], by: (string) auth()->id());
$publishing->rollback($page['id'], $olderRevisionId);
```

Status changes only through the publishing service (`publish`, `unpublish`,
`archive`, `unarchive`, `rollback`, `restoreToDraft`); pages are created as
drafts.

## Delivery

```php
use Andmarruda\Lpb\Delivery\PageDeliveryService;

$payload = app(PageDeliveryService::class)->published('home'); // null when not published
```

Payloads are cached under `lpb:content:{revisionId}:{designVersion}`
(immutable) behind a short pointer `lpb:pointer:{site}:{locale}:{slug}`
that publishing events rewrite. `php artisan lpb:design:bump` (also run
automatically when a template changes) gives every page a new content key.

### Three ways to boot a page

| Flow | Use | How |
|---|---|---|
| Inertia | React / Vue / Svelte with Inertia | `return Lpb::inertia('home');` — the template's `view_path` is the root view, the payload is the `page` prop |
| View | Any framework without Inertia, including Angular | `return Lpb::view('home');` or `LPB_PAGES_ROUTE=/{slug}` — the shell embeds the payload and the framework mounts it |
| External | Next, Nuxt, SvelteKit, Angular SSR | Delivery API plus webhooks |

A shell view renders the `<head>` server-side, and the body with the page
markup when a prerenderer is set (see below):

```blade
<head>
    <x-lpb::head :page="$lpb" />
    @vite('resources/js/app.js')
</head>
<body>
    @lpbBody
</body>
```

The default shell is `lpb::shell` (`php artisan vendor:publish --tag=lpb-views`).
`@lpbBody` writes `<div id="lpb-app">` and the payload script; `@lpbPayload`
alone still works.

### Search and AI discovery

lpb generates what crawlers, link previews and AI assistants read (ADR 23).
The host gives the inputs; lpb never chooses them:

```php
use Andmarruda\Lpb\Facades\Lpb;

// Who publishes the pages, written as schema.org data (any schema.org type)
Lpb::describePublisherUsing(fn (array $page) => [
    'type' => 'Dentist', 'name' => 'Clínica Sorriso', 'url' => 'https://sorriso.example/',
    'telephone' => '+5519999990000',
    'address' => ['street' => 'Rua das Flores, 100', 'locality' => 'Campinas', 'region' => 'SP', 'country' => 'BR'],
    'opening_hours' => [['days' => ['Mo', 'Tu', 'We', 'Th', 'Fr'], 'opens' => '08:00', 'closes' => '18:00']],
    'same_as' => ['https://instagram.com/sorriso'],
]);

// How crawlers may read them (default: everything allowed).
// CrawlerPolicy::KNOWN_AI_AGENTS lists AI crawlers; lpb never applies it.
Lpb::crawlerPolicyUsing(fn (?array $page) => ['rules' => [['user_agent' => '*', 'allow' => ['/']]], 'index' => true, 'llms' => true]);

// A share image when seo.og_image is empty
Lpb::shareImageUsing(fn (array $page) => ['url' => 'https://cdn.example/share.png', 'width' => 1200, 'height' => 630]);

// Add to every page's schema.org graph
Lpb::extendStructuredDataUsing(fn (array $graph, array $page) => $graph);
```

- **Head** (`<x-lpb::head>`): canonical (seo, the language version's URL or
  `LocaleUrls`), a description derived from the first paragraph when seo has
  none, Open Graph and Twitter cards with the share image's size, `noindex`
  on draft previews and when the policy says so, the `.md` alternate, and one
  JSON-LD graph: WebSite, WebPage, the publisher and the widgets'
  contributions. Toggle and accordion items become an FAQPage; price tables
  and price lists become the publisher's offers. lpb writes no reviews or
  ratings. Widgets add their own by implementing `ProvidesStructuredData`.
- **Server-rendered body**: set `LPB_PRERENDER_URL` to a Node endpoint that
  answers `{"html": …}` for `{"payload": …}` using the frontend packages'
  `prerender()`; the client hydrates with `mountPage()`. Any failure leaves
  the body empty, as before. Or bind your own `PrerendererInterface`.
- **Markdown and crawl files**: `Lpb::discovery()->markdown($payload)`,
  `robots($sitemaps)`, `sitemap($payloads)`, `llms($payloads)` and
  `llmsFull($payloads)`, with `Lpb::delivery()->allPublished()` for every
  published page and language. Widgets write their own markdown with
  `ProvidesMarkdown`; the others are written from their translatable fields.
  `LPB_DISCOVERY_ROUTES=true` serves `/robots.txt`, `/sitemap.xml`,
  `/llms.txt`, `/llms-full.txt` and `/{slug}.md` next to `LPB_PAGES_ROUTE`.
- **Generated share image**: bind a `ShareImageCapturerInterface` (or set
  `LPB_SHARE_IMAGE_CAPTURE_URL` to an endpoint that answers image bytes for
  `{url, width, height}`), then call
  `Lpb::discovery()->shareImages()->generate($payload, $url)` once the page
  is reachable, or set `LPB_SHARE_IMAGE_GENERATE=true` to take it on every
  publish of a page lpb serves. The picture is taken again only when the
  revision or the design version changed.

### HTTP API

Under `/lpb/api` (see [docs/openapi.yaml](docs/openapi.yaml)):

- Delivery: `GET pages/{slug}` (with ETag), `GET menus/{location}`,
  `GET preview/{token}` (signed, expiring URL), `GET live/{token}` (live
  sessions, SSE or JSON).
- Editor: widgets, pages (tree, publish, unpublish, archive, unarchive,
  revisions, rollback, restore, preview token, live sessions), templates,
  menus and media (including the scene SVG import), language versions
  (`pages/{page}/locales`) and page packages (`pages/{page}/export`,
  `pages/import`).
  `PUT pages/{page}/tree` saves the whole tree; `PATCH pages/{page}/tree`
  applies operations by node id (`insert`, `update`, `set`, `unset`,
  `move`, `remove`, `narrate`) in one atomic save (ADR 19), so agents send
  only what changes.
  Validation errors carry JSON pointers into the tree
  (`/blocks/0/widgets/1/config/title`); conflicts return 409 with
  `current_version`.

### Live build mode

Show a page being built in real time (for example by an AI agent), or
replay the recording later as an advertisement (ADR 16):

```http
POST   /lpb/api/editor/pages/{page}/live       → 201 {id, url, expires_at}
PUT    /lpb/api/editor/pages/{page}/tree       {tree, expected_version, narration?}
POST   /lpb/api/editor/pages/{page}/live/say   {text}
DELETE /lpb/api/editor/pages/{page}/live
```

While a session is open, every save of the page's tree is recorded as
operations (insert, update, move, remove). Viewers open the signed `url`
with `<LpbLive>` from the frontend packages: it streams with Server-Sent
Events and falls back to polling (`?after={seq}`). Settings live under
`live` in the config (`ttl`, `max_minutes`, `retention_days`,
`stream_seconds`, `poll_ms`). Schedule `php artisan lpb:live:prune` to
delete old recordings.

### Webhooks

```env
LPB_WEBHOOK_ENDPOINTS=https://front.example/api/revalidate
LPB_WEBHOOK_SECRET=change-me
```

On publish, unpublish, archive, rollback and design bumps a queued job POSTs
`{event, site, locale, slug, revision_id, design_version}` with
`X-Lpb-Signature: t={time},v1={hex HMAC-SHA256 of "{time}.{body}"}`.
Receivers can verify it with
`Andmarruda\Lpb\Webhooks\WebhookSignature::verify($body, $header, $secret)`.

## Testing

Unit tests need no database or Laravel application:

```bash
composer test
```

Integration suites install the package into a fresh Laravel application in
Docker and run the unit and feature tests against a real database:

```bash
composer test:sqlite   # SQLite
composer test:mysql    # MySQL 8.4
composer test:mongo    # MongoDB 7 with lpb:install-mongo applied
composer test:all      # all three
```

Most feature tests are shared scenarios in `tests/Feature/Concerns` that run
identically on every driver.

MySQL `JSON` columns and MongoDB documents may return object keys in a
different order than they were written; values and list order are preserved.

## License

MIT

## Credits

Created by Anderson Arruda
