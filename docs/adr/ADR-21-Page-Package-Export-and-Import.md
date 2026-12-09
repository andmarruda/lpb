# ADR 21: Page Package, Export and Import

**Status**: Accepted

**Date**: 2026-12-09

**Author**: Anderson Arruda

**Builds on**: ADR 07 (layout persistence), ADR 08 (draft and published content), ADR 10 (widget definitions and versioning), ADR 13 (schema evolution), ADR 18 (scene import)

## Context

A page lives in several tables: `lpb_pages`, `lpb_blocks`, `lpb_widget_instances`, `lpb_metatags`, `lpb_revisions`, `lpb_media`, `lpb_media_files` and `lpb_media_parts`. Scenes (ADR 15, ADR 18) keep their parts as separate media. Nothing in lpb moves a page from one installation to another.

Host applications need to do this, and today each one has to read lpb's tables itself. AproveitaJa has three cases:

- **Site templates.** A showcase site is exported as a template and copied into new sites. The app has its own export and copy code (`SiteTemplate`, `ExportTemplate`, `CopyTemplate`), including a workaround that saves a scene as `name.scene.svg` so its parts survive.
- **Moving an agency to its own instance** (AproveitaJa ADR 12). The app copies lpb rows table by table, finding each row through `lpb_page_id`, because lpb's tables have no tenant column.
- **Template marketplace** (planned). A template sold by one agency is installed by another, on another instance.

All three break when lpb's schema changes, and lpb is still in beta. The schema belongs to lpb, so the package format should too.

## Decision

### The package

A page package is a zip file (or the same layout in a folder) with this content:

```
manifest.json
page.json            title, slug, status, seo, metatags, template slug
tree.json            the working tree (ADR 07)
published.json       the published revision payload, when the page is published (ADR 08)
revisions/*.json     optional: revision history
media/<key>/file     original file of each media item
media/<key>/parts/*  scene parts (ADR 18), one file per part
```

`manifest.json`:

```json
{
  "format": 1,
  "lpb": "0.1.1-beta.7",
  "exported_at": "2026-12-09T15:00:00Z",
  "page": { "slug": "bella-studio", "tree_version": 41 },
  "widgets": { "scene": 3, "scrollytelling": 2, "heading": 1 },
  "media": {
    "m1": { "filename": "hero.webp", "mime_type": "image/webp", "size": 48211, "sha256": "…", "meta": { "alt": "…" }, "collection": null, "parts": ["sky", "tree"] }
  },
  "checksums": { "tree.json": "sha256…", "published.json": "sha256…" }
}
```

- `widgets` holds the definition version of each widget type used in the page (ADR 10).
- Media get **package keys** (`m1`, `m2`, …) instead of database ids. Inside `tree.json` and `published.json`, each media reference is rewritten to its key.
- `format` is the version of the package layout. It changes only when the layout changes, not with each lpb release.

### Finding media references

Widget configs refer to media by id. To rewrite these references, lpb has to know which fields hold one. Widget definition schemas mark them with `"x-lpb-media": true` (ADR 10). For a field that holds media inside free content, a widget may implement `mediaReferences(array $config): array` instead. Export fails with the node id when a field holds a media id that is not marked, so a forgotten mark shows up in tests, not as a broken image after import.

### Export

```php
Lpb::packages()->export(Page $page, ExportOptions $options): PackageFile
```

```
php artisan lpb:page:export {page} {path} [--with-revisions] [--working-only]
```

- By default the package holds the working tree and the published revision, with no history. Templates and the marketplace need no more than that.
- `--with-revisions` adds the revision history (moving a page).
- `--working-only` leaves the published revision out (a draft template).
- Only media referenced by the exported trees are included. Orphan media stay behind.

### Import

```php
Lpb::packages()->import(PackageFile $file, ImportOptions $options): Page
```

```
php artisan lpb:page:import {path} [--slug=] [--keep-ids] [--draft]
```

1. **Check.** Verify the checksums. Refuse a `format` this lpb does not know, and refuse a widget version newer than the installed definition, with a message naming the widget.
2. **Upgrade.** Run the schema evolution steps of ADR 13 on each node whose widget version is older than the installed one, as a normal load would.
3. **Store media.** Store each media item and its parts on the configured disk. If a file with the same `sha256` already exists on that disk, it may be reused (`ImportOptions::reuseMedia`). Rewrite the package keys to the new media ids.
4. **Store the page.** Create the page, tree, published revision and metatags in **one transaction**. A failure leaves no page. Files written in step 3 are deleted on failure.
5. **Validate.** Validate the result as a normal save does (schemas, `validate()`, limits).

Ids:

- **Default:** new ids for the page, nodes, revisions and media. This lets one package be imported many times into one installation, which is the template case.
- **`--keep-ids`:** keeps the page, node and revision ids, and fails if any of them already exists. This is for moving a page, where caches, links and the host's own rows refer to those ids.

Slug: `--slug` sets a new slug. Without it, a slug that is already taken fails the import. The default does not silently add a suffix, because the host usually owns the URL.

`--draft` imports the page as a draft even when the package has a published revision.

### Host hooks

lpb has no tenant column (upstream proposal U2), so the host decides where an imported page belongs:

- `ImportOptions::beforeStore(callable)` runs inside the transaction, with the new page and its media. The host attaches its own rows there, so a failure on either side rolls back both.
- The event `PagePackageImported` fires after commit, with the page and the package manifest.
- `ExportOptions::filterMedia(callable)` lets the host leave out media that belong to another tenant.

### API

`POST editor/pages/{page}/export` returns the zip. `POST editor/pages/import` accepts one. Both are behind the editor authorization gate. The upload is limited by `laravel-page-builder.limits.max_package_mb` (default 200).

### Both drivers

The format is the same for the SQL and MongoDB drivers. A page exported from one driver imports into the other. Tests run the round trip on both.

## Alternatives considered

- **Hosts copy rows themselves (today).** Each host repeats the work and breaks on every lpb schema change. It also needs to know internals, such as how scene parts are stored.
- **A database dump per page.** Tied to one driver and one schema version, and it cannot rewrite media ids.
- **Media by URL in the package, not by file.** Smaller packages, but an import would depend on the source still serving the files. A marketplace package must work alone.
- **A suffix on slug conflicts.** Convenient, but the host owns the URL, and a silent change of URL is worse than a clear error.

## Consequences

**Positive**:
- One tested way to copy a page, owned by the package that owns the schema.
- Hosts drop their own copy code. In AproveitaJa, template export and copy become thin wrappers, and the agency move (ADR 12 there) calls export and import for each page instead of copying lpb tables.
- Packages survive lpb upgrades through ADR 13's schema evolution.

**Negative**:
- Every widget that stores media must mark its fields. Third-party widgets that do not mark them fail on export.
- `--keep-ids` imports can fail on id collisions, which hosts must handle.

**Mitigation**:
- The export check names the widget and field, and `make:widget` generates the mark for media fields.
- A shared test helper (`assertPackageRoundTrip`) lets widget authors check their widgets.

## Open questions

- [x] Should a package hold more than one page (a site with several pages), or does the host zip packages together? **One page per package; hosts zip several.**
- [x] Should menus (`lpb_menus`, `lpb_menu_items`) and global settings be exportable, in the same package or a separate site package? **Not exported.**
- [x] Signed packages for the marketplace (who made it, not changed), or is that left to the host? **Left to the host.**

## Implementation notes

- **Code.** `Andmarruda\Lpb\Packages`: `PagePackages` (`Lpb::packages()`), `ExportOptions`, `ImportOptions`, `PackageFile`, `PackageReader`, `PackageWriter`, `PackageLayout` and `MediaReferences`. The event is `PagePackageImported`; errors are `PagePackageException` (422). Commands `lpb:page:export` and `lpb:page:import`; the import command also takes `--reuse-media`.
- **Signatures.** `export(string|array $page, ?ExportOptions $options = null, ?string $path = null): PackageFile`: a path ending in `.zip` writes a zip, any other path a directory, and no path a temporary zip. `import(PackageFile $file, ?ImportOptions $options = null): array` returns the page record, as the repositories do. Options are constructor arguments (`new ImportOptions(slug: 'x', draft: true)`), plus `ExportOptions::filterMedia()` and `ImportOptions::beforeStore()` for the callables.
- **Marks.** `Schema::media()` adds `"x-lpb-media": true`, so every library widget, every custom widget and every `make:widget` media field is marked without extra work. `WidgetDefinition::mediaReferences(array $config): array` returns extra JSON pointers, relative to the config. The export walks each config next to its schema (objects, lists, `anyOf`/`oneOf`/`allOf`, `additionalProperties`). A `{"$media": ...}` found anywhere else fails the export with the node id, the widget and the path. A reference to media that no longer exists also fails.
- **filterMedia.** It cannot remove a reference without breaking the config, so a reference to media the filter rejects fails the export with the node and path. The filter is a guard that no media of another tenant ever leaves.
- **Layout.** `page.json` holds the id, title, slug, status, SEO, metatags, template slug and tree_version. `tree.json` holds `format_version` and `blocks`. `published.json` and `revisions/0001.json`, … hold the revision as `{id, tree_version, created_by, created_at, payload}`. `revisions/` leaves out the published revision. Media files are `media/<key>/file` and `media/<key>/parts/<name>.<ext>`. `checksums` lists every file except the manifest, media included. Only listed files can be read, and a new folder such as `locales/` only has to be listed. Keys are given in order of first use (working tree, then published, then history), so two exports of the same input match.
- **Export.** Every exported tree goes through the ADR 13 upgrade first, and `widgets` holds the installed definition versions. A widget that is not registered fails the export.
- **Import.** The import refuses a newer manifest `format`, a newer tree `format_version`, a widget that is missing or newer than installed (from the manifest or any node), and any checksum mismatch. Older configs are upgraded with `WidgetRegistry::upgrade()`. The working tree is validated before any file is written. Then the media are stored, and the page, tree, SEO, named metatags, revisions and publication are written with `saveTree` (normal validation). The published payload is validated with `TreeValidator`; older history revisions are kept as they are. The source `tree_version` is carried over, so "unpublished changes" means the same thing after the import. The template is attached by slug when the target has an active one, and left empty otherwise. Metatags with only a `property` are skipped, because no repository can write them.
- **Media on import.** A file goes through the same checks as an upload: the type is detected from the contents and must be in `media.mimes`, within `media.max_size`. A record with parts must be a scene SVG. It is imported again through `SceneSvg` (sanitized; the import gives the same result each time) and must give the same part names, so a package cannot bring in an unsanitized SVG. `reuseMedia` matches records on the target disk by type, size, sha256 and part names.
- **Ids.** New ULIDs for the nodes are mapped the same way in every tree, so revisions and the working tree still match. `keepIds` also keeps the revision `created_at`. It fails when the page id or a revision id already exists; a node id that belongs to another page fails through `saveTree`. Ids from one driver may not suit the other: for example, a UUID page id from SQL is stored as a string `_id` on MongoDB.
- **Transactions.** On SQL, the page writes and `beforeStore` run in one transaction. On MongoDB they run in order, and a failure deletes the page (which fires `PageDeleted`, because the page briefly existed) and its revisions. On both drivers, the media written by a failed import are deleted, files included. `PagePublished` (delivery pointer, webhooks) and then `PagePackageImported` fire after the import is stored.
- **API.** `POST editor/pages/{page}/export` takes `with_revisions` and `working_only`, and needs `lpb.edit`. `POST editor/pages/import` takes `file`, `slug`, `keep_ids`, `draft` and `reuse_media`, and needs `lpb.edit`. A package with a published revision also needs `lpb.publish`, unless it is imported as a draft, because the import publishes the page. `limits.max_package_mb` (default 200) limits both the upload and the unpacked size of a zip.
- **Zip.** `ext-zip` is in composer `suggest`, not `require`: directory packages work without it. The Docker test images install it.
- **Tests.** `Andmarruda\Lpb\Testing\AssertsPackageRoundTrip::assertPackageRoundTrip($widget, $config)` lets widget authors run the round trip. The shared scenario runs on both drivers, and one fixture package (`tests/Fixtures/Packages/landing`) is imported and exported again on each, which checks that the format does not depend on the driver.

### Review fixes

- Revisions keep only their blocks from a package. Their page part (title, SEO, metatags, template) is rebuilt from the page as stored, the way a publish builds it. Every revision is validated before anything is written, history included, since rollback can serve any of them; errors name the file (`revisions/0001.json/blocks/...`).
- The tree is saved before the template is attached, so packages that name a template import.
- Without `keepIds`, revision authors are cleared: user ids of another installation mean nothing here.
- A failed import on MongoDB deletes only the revisions it wrote, and removes the page without `PageDeleted` (`PageRepositoryInterface::discard()`), since nobody heard of it.
- Media reuse matches by content only. Which existing media an import may reuse (a tenant's, a site's) is the host's decision: `Lpb::reusableMediaUsing(fn (array $candidate, array $entry): bool)` or `ImportOptions::reusableMedia()`. lpb decides no scope; without a filter any identical file on the disk may be reused.
- Revisions are exported as delivery serves them: widgets no longer registered are left out and references to deleted media are removed. The working tree must still be whole.
- Malformed blocks are refused as invalid packages (422), and directory packages refuse any path whose real location is outside the package.
