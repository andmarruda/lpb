# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project
uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.1-beta.10] — 2026-12-12

### Fixed
- Share images get no responsive variants. Their variants changed the design
  version, which asked for a new share image on the next publish, without
  end. `MediaStorage::upload()` takes `variants: false` in its attributes,
  and `lpb:media:variants` skips share images.

## [0.1.1-beta.9] — 2026-12-12

Fixes and additions from AproveitaJá's builder report (ADRs 24–28).

### Added
- Previews (ADR 24): a signed scene drawing preview route
  (`media/{id}/scene-preview`, `Lpb::media()->scenePreviewUrl()`, with
  `outline`), and `preview_url` in the scene SVG import answer. `Lpb::media()`.
- Scene authoring (ADR 25): `camera_bounds` (`stage`/`free`) with a save
  warning when the camera would show the band around the stage;
  `stage_align`; caption `positions` per breakpoint (a list of
  `{breakpoint, position}`); placement `focus_x`/`focus_y`. The SVG import
  reports parse errors with line, column and a hint, accepts
  `data-lpb-origin` in percent, suggests `background_color` from a
  full-size background rect and answers an `aspect_note`.
- Widgets (ADR 26): `offer_price` and `offer_currency` on price tables and
  price list items; installment prices ("12x R$ 99", "/mês") no longer
  become an offer price. Widget definitions list their CSS `variables`
  (`WidgetDefinition::variables()`, in `describe()`).
- Images (ADR 27): `priority` and `sizes` on image widgets;
  `ImageVariantGeneratorInterface` with GD, Imagick and null generators;
  `GenerateMediaVariants`; `meta.variants` in delivery;
  `lpb:media:variants`; config `media.variant_widths`, `variant_quality`,
  `variant_queue`.
- Anchors (ADR 28): block `anchor` (new migration
  `2026_12_12_100000_lpb_block_anchors`; MongoDB needs `lpb:install-mongo`
  again for the validator), unique ids per page, `warnings` on save, patch and
  publish for in-page links to missing ids, `GET editor/pages/{page}/anchors`,
  fragment URLs in `.md` and `llms-full.txt`. `WidgetDefinition::warnings()`.

### Changed
- Scene limits: 24 layers, 16 keyframes, 4 loops, 16 camera keyframes
  (from 20, 12, 3 and 12). The SVG import accepts 24 groups.
- Social icons `size` is the icon size, default 24 (was 32).
- The media part route accepts hyphens in file names.

## [0.1.1-beta.8] — 2026-12-10

### Added
- Search and AI discovery of published pages (ADR 23). lpb generates every
  artifact from generic host inputs and never decides them:
  - `Lpb::describePublisherUsing()` (`PublisherProfile`, schema.org fields,
    any schema.org type), `Lpb::crawlerPolicyUsing()` (`CrawlerPolicy`, with
    `KNOWN_AI_AGENTS` listed but never applied), `Lpb::shareImageUsing()` and
    `Lpb::extendStructuredDataUsing()`.
  - `<x-lpb::head>` writes canonical, a derived description, Open Graph and
    Twitter cards, the share image's size and alt, `noindex` on draft
    previews and by policy, the `.md` alternate and one JSON-LD graph
    (WebSite, WebPage, publisher, FAQPage from toggle and accordion, offers
    from price table and price list). Widgets contribute with
    `ProvidesStructuredData` and `ProvidesMarkdown`.
  - Server-rendered body: `PrerendererInterface`, `HttpPrerenderer`
    (`LPB_PRERENDER_URL`, cached by revision and design version, falls back
    to an empty body) and the `@lpbBody` directive, used by `lpb::shell`.
  - `Lpb::discovery()`: `markdown()`, `robots()`, `sitemap()`, `llms()`,
    `llmsFull()`; `Lpb::delivery()->allPublished()`; optional routes
    `/robots.txt`, `/sitemap.xml`, `/llms.txt`, `/llms-full.txt` and
    `/{slug}.md` (`LPB_DISCOVERY_ROUTES`).
  - Generated share images: `ShareImageCapturerInterface`,
    `HttpShareImageCapturer` (`LPB_SHARE_IMAGE_CAPTURE_URL`) and
    `ShareImages::generate()`, stored as media in the `share` collection.
  - Published payloads carry `published_at`.

### Changed
- `<x-lpb::head>` always writes a canonical link and a JSON-LD script, and
  `noindex, nofollow` for payloads that are not a published revision.

## [0.1.1-beta.7] — 2026-12-09

### Added
- Page packages (ADR 21): a page with its tree, published revision,
  optional history, language versions and media, in one zip or directory
  that imports on any driver.
  - `Lpb::packages()->export()` and `import()`, with `ExportOptions`
    (`withRevisions`, `workingOnly`, `filterMedia`) and `ImportOptions`
    (`slug`, `keepIds`, `draft`, `reuseMedia`, `localeSlugs`,
    `beforeStore`, `reusableMedia`).
  - Commands `lpb:page:export` and `lpb:page:import`; endpoints
    `POST editor/pages/{page}/export` and `POST editor/pages/import`.
    Importing anything that goes live also needs `lpb.publish`.
  - Every file is checked against the manifest's checksums; scene SVGs are
    sanitized again on import; revisions keep only their blocks and are
    validated.
  - `Schema::media()` marks fields with `x-lpb-media`; widgets with free
    content return their references from `mediaReferences()`.
  - `Lpb::reusableMediaUsing()`: which existing media an import may reuse is
    the host's decision (tenants, sites); lpb matches files by content only.
  - `AssertsPackageRoundTrip` for widget authors. Config
    `limits.max_package_mb` (default 200). `ext-zip` is suggested; without
    it packages are directories.
- Language versions of a page (ADR 22): one tree, translated fields.
  - Each language has its own slug, title, SEO, status and published
    revision. Fields built with `richText()` or marked `->translatable()`
    (`x-lpb-translatable`) are translated; the library widgets mark their
    texts.
  - Editor endpoints under `editor/pages/{page}/locales`: versions,
    translations (`PATCH` with `expected_version`), a report of missing,
    stale and up-to-date fields, and publish and unpublish per language.
    The `block` policy refuses to publish missing or stale translations;
    `fallback` shows the default text.
  - The tree patch (ADR 19) gains a `translate` operation.
  - Delivery: `GET pages/{slug}?locale=`, a `/{locale}/{slug}` web route,
    and payloads with `locale`, `dir` and `alternates` (`x-default`
    included; URLs from `Lpb::resolveLocaleUrlUsing()`). The Blade shell
    renders `<html lang dir>`, hreflang links and `og:locale`.
  - Config `default_locale` (`LPB_DEFAULT_LOCALE`). Additive migration:
    `lpb_pages.locale` with slugs unique per language, `lpb_revisions.locale`
    and the `lpb_page_locales` table; on MongoDB run
    `php artisan lpb:install-mongo`.
  - Unpublishing or archiving a page takes every language offline;
    deleting it sends `page.deleted` for every language.
- Frontend packages: `@andmarruda/lpb-*` 0.0.6 put `lang` and `dir` on the
  page, format counters in its language and read language versions.

### Fixed
- Deleting a page with nested blocks failed on MySQL (the cascade into the
  self-referencing blocks table).
- Live session operations go out in one key order on every database.
- The test workflow resolves dependencies for PHP 8.2 and runs on 8.2 and
  8.4.

## [0.1.1-beta.6] — 2026-12-07

### Added
- Scene motion v2 (ADR 17). Every field is optional, so existing scenes
  render as before.
  - Easing presets (`back-in`, `back-out`, `back-in-out`, `bounce-out`,
    `elastic-out`, `spring`) and `cubic-bezier(x1, y1, x2, y2)`.
  - Keyframes: `scale_x`, `scale_y` (squash and stretch) and `skew_x`.
  - Layers:
    - `origin`, the pivot in percent of the layer;
    - `depth`, for parallax;
    - up to 3 `loops` that repeat in time;
    - `playback` (`loop`, `pingpong`) with `fps` for frames.
  - Scenes: `aspect` (a fixed stage ratio) with `aspect_fill`, and `camera`
    keyframes (`x`, `y`, `zoom`).
- Scene import from a layered SVG (ADR 18).
  - `POST editor/media/scene-svg` sanitizes one drawing and stores it as
    **one** media record. Each top-level `<g id>` becomes a part, which
    keeps the drawing's `viewBox`, so the layer sits where it was drawn.
  - It answers with the media record and a suggested scene config.
  - Optional `data-lpb-box`, `data-lpb-origin`, `data-lpb-depth`,
    `data-lpb-frames` and `data-lpb-skip` attributes describe layers in the
    drawing. A `<title>` gives a layer its alt text.
  - Media part references: `{"$media": 12, "part": "tree"}`. Parts are
    served at `media/{media}/{part}/{file}` on the database disk.
  - New table `lpb_media_parts` (additive migration) and the same MongoDB
    collection (`php artisan lpb:install-mongo`).
  - New dependency `enshrined/svg-sanitize`. Config:
    `media.scene_svg.enabled` and `media.scene_svg.max_bytes`.
- Partial tree edits (ADR 19).
  - `PATCH editor/pages/{page}/tree` applies `insert`, `update`, `set`,
    `unset`, `move`, `remove` and `narrate` operations in one atomic save,
    with the same validation and version check as a full save.
  - Each operation may carry its own live narration.
  - Config `limits.max_patch_ops` (default 200).
- ADR 20: live playback of scenes, a tour finale for long pages, recording
  mode and stills for screenshots, implemented in the frontend packages.
- Frontend packages: `@andmarruda/lpb-*` 0.0.5 render scene motion v2 and
  play scenes in the live player.

## [0.1.1-beta.5] — 2026-12-05

### Added
- Live build mode (ADR 16). While a live session is open on a page, every
  save of its tree is recorded as operations (insert, update, move, remove,
  page title, narration), for viewers to follow live or replay later.
  - Editor API: `POST` and `DELETE editor/pages/{page}/live`, and
    `POST editor/pages/{page}/live/say` for narration without a save.
    `PUT editor/pages/{page}/tree` accepts an optional `narration`
    (at most 280 characters).
  - Viewer API: `GET live/{token}`, a signed, expiring URL. It answers as
    Server-Sent Events (`Accept: text/event-stream`), or as JSON for
    polling with `?after={seq}`.
  - Config `live`: `ttl`, `max_minutes`, `retention_days`,
    `stream_seconds`, `poll_ms`.
  - `php artisan lpb:live:prune` deletes old sessions.
  - New tables `lpb_live_sessions` and `lpb_live_ops` (additive migration),
    and the same MongoDB collections (`php artisan lpb:install-mongo`).
  - `PageTreeSaved` event, dispatched after every successful tree save on
    both drivers, restores included.
- Frontend packages: `@andmarruda/lpb-*` 0.0.4 add `<LpbLive>`, which follows a session or replays a finished
  page.

### Fixed
- The `tests/Unit/Media` and `tests/Unit/Live` directories were not part of
  the Unit suite.

## [0.1.1-beta.4] — 2026-12-03

### Added
- `scene` library widget (ADR 15). One animated scene per instance; a story
  is several scenes in a row.
  - Layers: images, pose sequences (frames), Lottie animations or glTF
    models, moved by keyframes from 0 to 1 (position in percent of the
    scene, scale, rotation, opacity, animation progress, easing).
  - Triggers: plays with the scroll while pinned, once on enter, or in a
    loop.
  - Timed captions, a still frame for reduced motion and no-JavaScript
    rendering, and posters for Lottie and model layers.
  - 50 library widgets in total.
- Lottie JSON (`application/json`) and glTF binary (`model/gltf-binary`)
  are detected from file contents. JSON is accepted only when it is a
  Lottie animation. Neither type is allowed by default: add them to
  `media.mimes`.
- ADR 16 (live build mode) accepted.
- Frontend packages: `@andmarruda/lpb-*` 0.0.3 render the `scene` widget.

### Changed
- Image placement fields and checks moved to a shared `Placement` class,
  used by `scrollytelling` and `scene`. The schema and behaviour of
  `scrollytelling` are unchanged. `Scrollytelling::LENGTH` and
  `Scrollytelling::ANCHORS` are now `Placement::LENGTH` and
  `Placement::ANCHORS`.
- Uploads are checked for size before their type is detected.

## [0.1.1-beta.3] — 2026-11-20

### Added
- `scrollytelling` library widget (ADR 14): steps whose images replace each
  other while the page scrolls, vertically or horizontally, with a
  background colour per widget and per step, and per-breakpoint image
  placement (anchor, offsets, width, contain or cover) for images without a
  background. 49 library widgets in total.
- `Schema::color()`: a CSS colour or a `{"$var": "token"}` reference,
  checked with the style value rule; `LpbColor` in generated TypeScript.
- `WidgetDefinition::validate()`: checks the JSON Schema cannot express (such
  as values that depend on the site's config), run after schema validation
  and reported with the same JSON pointers.

## [0.1.0-beta.1] "Kessel Run" — 2026-11-01

First open beta of the Laravel package. The HTTP API and the canonical page
format are stable enough to build on; database migrations may still change
until `v0.1.0` (ADR 13). Full description:
[docs/releases/0.1.0-beta.1-kessel-run.md](docs/releases/0.1.0-beta.1-kessel-run.md).

### Added

#### Page tree
- One canonical, nested page tree (`format_version` 1), identical on SQL and
  MongoDB: `flex` and `grid` blocks holding `widgets` and `children`, ULID
  node ids (client-generated ids are kept), per-node style variants by
  breakpoint and state with `$var` design tokens.
- MongoDB stores the tree nested in the page document, with an indexed
  `block_ids` list.
- Depth and node limits (`limits.max_depth`, `limits.max_nodes`).
- `tree_version` incremented by every change to snapshot content.

#### Widgets
- Widgets defined in code: `WidgetDefinition` with a fluent `Schema` builder
  producing JSON Schema 2020-12 (`string`, `integer`, `number`, `boolean`,
  `enum`, `array`, `object`, `strings`, `media`, `link`, `url`, `richText`).
- Configs validated with opis/json-schema on every write, errors reported as
  JSON pointers; step-by-step `upgrade()` between widget versions, applied on
  read.
- Built-in library of 48 widgets with labels, categories and example
  configs; the raw `html` widget is opt-in (`LPB_RAW_HTML_WIDGET`).
- Commands: `lpb:make-widget`, `lpb:types`, `lpb:widgets:schema`,
  `lpb:upgrade-content`.

#### Editing and publishing
- Atomic `saveTree` with optimistic concurrency (409 with the current
  version on conflict, all-or-nothing validation).
- `PublishingService`: publish, unpublish, archive, unarchive, rollback,
  restore to draft, unpublished-changes flag and retained revisions (last 3
  by default, never the served one).
- Events: `PagePublished`, `PageUnpublished`, `PageArchived`,
  `PageRolledBack`, `PageSlugChanged`, `PageDeleted`, `TemplateChanged`,
  `MediaChanged`, `DesignVersionBumped`.

#### Delivery
- `PageDeliveryService`: published payloads cached under
  `lpb:content:{revisionId}:{designVersion}` behind a short pointer
  `lpb:pointer:{site}:{locale}:{slug}`; previews from the working tree.
- Design version in global settings; `lpb:design:bump`, also automatic on
  template changes and media replacement or deletion.
- Signed (HMAC-SHA256, `X-Lpb-Signature`), queued and retried webhooks for
  publish, unpublish, archive, rollback, page deletion, slug changes and
  design bumps.

#### Media
- `MediaStorage`: upload, replace (same id, new file and URL), delete and
  URLs for any filesystem disk (local, public, S3, Cloudflare R2 or other
  S3-compatible storage) or the `database` disk, served from
  `GET /lpb/api/media/{id}/{file}`.

#### HTTP and views
- Delivery API: pages (with ETags), menus by location, signed previews,
  database-stored media.
- Editor API: widgets, pages (tree, publishing, revisions, rollback, restore,
  preview token), templates, menus, media upload and replace; protected by
  configurable middleware and the `lpb.edit` / `lpb.publish` Gates.
- Blade shell: `<x-lpb::head>`, `@lpbPayload`, the publishable `lpb::shell`;
  `Lpb::view()`, `Lpb::inertia()` and an optional pages route.
- `docs/openapi.yaml`.

#### Compatibility and tooling
- PHP 8.2+, Laravel 10–13; SQLite, MySQL 8.4 and MongoDB 7 test suites on
  PHP 8.2 and 8.3; GitHub Actions workflow.

### Changed
- Pages are created as drafts; status changes only through the publishing
  service (`transition()` and status changes through `update()` were removed).
- Revisions are created only on publish and store the working tree snapshot
  with its `tree_version`.
- `CacheKey` reworked into `CacheKey::content()` and `CacheKey::pointer()`.

### Removed
- `extra_css` and `extra_js` on pages.
- Unused `table_prefix` and `performance` configuration.

### Security
- Gates deny editing and publishing until the application defines them.
- Link, menu and widget URL fields accept only http(s), mailto, tel and
  relative URLs; style values cannot escape their CSS declaration;
  `$dynamic` references are rejected until specified.
- Uploads: types detected from the file contents, size limit, generated
  names, SVG off by default; database-stored files served with `nosniff`
  and a sandboxing Content-Security-Policy.
- Media records can only point at allowed disks and relative paths without
  traversal; editors change only media details, not the stored file.
- Widgets that are no longer registered are left out of delivered payloads.

[0.1.0-beta.1]: https://github.com/andmarruda/lpb/releases/tag/v0.1.0-beta.1
