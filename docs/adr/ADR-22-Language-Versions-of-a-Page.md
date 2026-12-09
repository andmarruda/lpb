# ADR 22: Language Versions of a Page

**Status**: Accepted

**Date**: 2026-12-09

**Author**: Anderson Arruda

**Builds on**: ADR 07 (layout persistence), ADR 08 (draft and published content), ADR 10 (widget definitions), ADR 12 (frontend delivery), ADR 19 (partial tree edits)

## Context

A page has one language. `lpb_pages.slug` is unique across the installation. The page shell has no `<html lang>` value and no links between language versions.

Host applications need pages in several languages. AproveitaJa has made this part of its plans: each plan sets a number of languages per page. A site in Portuguese, English and Spanish would need three separate pages today, which causes three problems:

- **The layout drifts.** A change to the layout must be repeated in every copy, and the copies stop matching.
- **Slugs collide.** `/pt/servicos` and `/en/servicos` cannot both use the slug `servicos`.
- **Search engines see unrelated pages.** There are no `hreflang` links between the versions.

## Decision

### One layout, translated texts

A page keeps **one tree**, which holds the layout, styles, scene motion and media. Text fields hold the **default language**. The other languages hold only translations of those text fields.

Widget definition schemas mark translatable fields with `"x-lpb-translatable": true` (ADR 10): headings, rich text, button labels, image `alt`, captions and SEO text. A field may also mark a **media** field as translatable, for an image with text drawn in it. Its translation is then a media id.

### Locales of a page

A new table, `lpb_page_locales`, holds one row for each language of a page:

| Column | |
|---|---|
| `page_id` | |
| `locale` | BCP 47 tag, such as `pt-BR`, `en`, `es` |
| `slug` | unique per `locale`, not across the installation |
| `title`, `seo` | per language |
| `status` | `draft` or `published`, per language |
| `published_revision_id` | per language |
| `translations` | JSON map: `"<node id>:<json pointer>" → value` |
| `translations_version` | concurrency counter, as `tree_version` (ADR 11) |

- The page's own row keeps the default language. `lpb_pages` gets a `locale` column, filled from `laravel-page-builder.default_locale` for existing pages.
- The unique index on `lpb_pages.slug` becomes unique on `(locale, slug)`.
- On MongoDB, the page document gets a `locales` subdocument with the same fields.

Translations point at a node id and a pointer inside its config (as `set` in ADR 19). When the default text changes, the translation stays and is flagged **stale** (see the report below).

### Editing

```
PUT   editor/pages/{page}/locales/{locale}                 create or update the locale row (slug, title, seo)
PATCH editor/pages/{page}/locales/{locale}/translations    { "expected_version": 7, "set": { "01JC…:/title": "Emergency in minutes" }, "unset": [ … ] }
GET   editor/pages/{page}/locales/{locale}/translations
DELETE editor/pages/{page}/locales/{locale}
```

- A translation is accepted only for a field marked as translatable. Any other field is refused with its path. Layout changes still go through the tree in the default language.
- ADR 19 patches gain a `translate` operation, `{ "op": "translate", "locale": "en", "id": "01JC…", "path": "/title", "value": "…" }`, so one request can change the layout and its translations together.
- The editor gets a language switcher. In a language other than the default, only translatable fields can be edited. The rest of the page is shown read-only, with the default text as a placeholder.

### Missing and stale translations

```
GET editor/pages/{page}/locales/{locale}/report
```

The report returns every translatable field with one of three states: `missing`, `stale` (the default text changed after the translation was saved), or `ok`. For the first two states it also returns the default text. An AI agent can read the report and send the translations in one request.

A per-language setting decides what a missing translation renders:

- `fallback`: the default text. This is the default setting.
- `block`: the language cannot be published while any translation is missing.

### Publishing

Publishing is **per language**. When a language is published, a revision is written with the tree after its translations are applied, so the published page in each language is an immutable snapshot, as in ADR 08. Its cache key (ADR 09) includes the locale.

If the default layout is published again, the other languages are **not** republished on their own. Each one is reported as `layout_changed`, and the host chooses whether to republish them. This keeps an unreviewed translation from going live.

### Delivery

lpb does not choose the URL scheme. A prefix (`/en/…`), a subdomain or a separate domain is the host's choice. lpb provides:

- `Lpb::delivery()->find(string $slug, string $locale)`;
- `<html lang="…">` and `dir` in the page shell;
- `<link rel="alternate" hreflang="…">` for each **published** language, plus `x-default`. URLs come from a host resolver (`Lpb::resolveLocaleUrlUsing(fn (Page $page, string $locale): string)`);
- a `locale` value in the delivery payload of ADR 12 (headless and SSR), so React widgets can format dates and numbers.

### Package (ADR 21)

A page package carries `locales/<locale>.json`, which holds the locale row and its translations. Importing it with new node ids rewrites the node ids in translation keys.

## Alternatives considered

- **One full page per language, linked by a group id.** This is simpler to store, and each language could have its own layout. But layouts drift. The common case is that every language looks the same, and that is the case AproveitaJa sells. A per-language layout can come later as an override.
- **Translations inside the tree**, with each text field holding a `{ "pt-BR": …, "en": … }` map. Every widget and renderer would have to handle maps, the tree would grow with each language, and one language could not be saved without a lock on the whole tree.
- **A separate translation service (gettext or string tables).** It is detached from the page and its revisions, so publishing would no longer be a snapshot.

## Consequences

**Positive**:
- A layout change is made once and reaches every language.
- AI translation becomes one report and one request per language.
- Search engines get correct `hreflang` and `lang` values.

**Negative**:
- Every widget must mark its translatable fields. Unmarked text stays in the default language in every version.
- Publishing has one more dimension. Hosts need to show the state of each language.

**Mitigation**:
- The report lists unmarked string fields as warnings while widgets are being developed. `make:widget` marks text fields as translatable by default.

## Open questions

- [x] Per-language layout overrides, such as hiding a block in one language: **later**. Every language shares the layout of the default language.
- [x] Right-to-left languages: **`dir` only**, derived from the locale (script subtag first, such as `Arab` or `Hebr`, then the language, such as `ar`, `he`, `fa` or `ur`). Widgets do not get mirrored styles; hosts can style on `[dir=rtl]`.
- [x] Menus: **not translated** in this ADR.

## Implementation notes

- **Code.** `Andmarruda\Lpb\Locales`: `Locale` (BCP 47 validation, normalization such as `pt_br` → `pt-BR`, `dir()`, `default()`), `TranslatableFields` (which config paths of a widget are translatable), `Translations` (keys, hashes, applying translations to a tree) and the `PageLocales` service. Storage is behind `PageLocaleRepositoryInterface`, with SQL and MongoDB implementations. Errors are `TranslationsVersionConflictException` (409) and `MissingTranslationsException` (409, with the `missing` keys).
- **Config.** `laravel-page-builder.default_locale` (`LPB_DEFAULT_LOCALE`, default `en`).
- **Marks.** `Schema::richText()` emits `"x-lpb-translatable": true`. Other fields use `->translatable()`; `->translatable(false)` marks a string as not translatable, which silences the report warning for it. On a link field the mark goes on its `label`. Every library widget marks its text fields; icons, code, language, addresses, names, durations, colors and similar values are marked `false`. The `make:widget` stub marks its title field. A translatable field may hold a string, a list of strings or a media reference (`{"$media": ...}`). Fields are walked in schema property order, so results never depend on the key order a database returns.
- **Keys and hashes.** A key is `<NODE ID>:<json pointer>` relative to the node config, with the node id in upper case. Each translation stores `source`, a sha1 of the default value (as canonical JSON with sorted keys) when it was saved. The report marks a translation `stale` when the current default value hashes differently.
- **Storage.** `translations` is stored as a list of `{key, value, source}`, not as a JSON map. Keys hold `:` and `/`, and MySQL reorders JSON object keys, so a list keeps the data independent of the database. Readers turn it into a map by key. `dir` is derived, not stored.
- **Migration.** `2026_12_09_100000_lpb_page_locales` is additive (ADR 13). `lpb_pages.locale` (string 35) defaults to `default_locale` when the migration runs, so existing pages get it. `uq_pages_slug` is replaced by `uq_pages_locale_slug (locale, slug)`. `lpb_revisions.locale` is nullable, and null means the page's own language. The new table `lpb_page_locales` has a cascading foreign key to the page and the unique indexes `uq_page_locales_page_locale (page_id, locale)` and `uq_page_locales_locale_slug (locale, slug)`. Besides the columns of the decision, it holds `missing_policy` and the `published_tree_version` and `published_translations_version` of the served revision. The migration has a `down`.
- **MongoDB.** The page document gets `locale` and a `locales` array with the same fields. Indexes are `uq_pages_locale_slug` and a partial unique multikey `uq_pages_locales_slug` on `locales.locale, locales.slug`. Re-running `lpb:install-mongo` drops `uq_pages_slug` and sets `locale` on pages that have none. See `docs/MONGODB_SCHEMA.md`.
- **Slugs.** A slug is unique in its language across pages and language versions: the page's own slug in its own locale, and every language version slug. The indexes cover each table or array; the service checks the two against each other. A page cannot change its own locale to one it already has a version for, and a version cannot use the page's own locale (422).
- **API.** Besides the four routes of the decision: `GET editor/pages/{page}/locales` (all versions with their state), `GET .../locales/{locale}`, `GET .../report`, `POST .../publish` and `POST .../unpublish`. `PUT` answers 201 when it creates the version, needs a slug to create one, and takes `slug`, `title`, `seo` and `missing_policy`. It bumps `translations_version`, so a client holding an older version is told to reload. `PATCH .../translations` takes `expected_version`, `set` and `unset`, and refuses unmarked fields, unknown nodes and values of the wrong type with their path. Reading and translating need `lpb.edit`; publishing needs `lpb.publish`. The page endpoints accept `locale` on create and update, list it in summaries and list the versions in the detail. `POST .../preview-token` takes `locale`. The import endpoint takes `locale_slugs`.
- **Report.** It returns `locale`, `missing_policy`, `translations_version`, `tree_version`, a `summary` (counts of `ok`, `stale`, `missing`), the `fields` with their state and default value, `orphans` (translations whose node or field no longer exists) and `warnings` (unmarked string fields).
- **Tree patches.** `translate` ops are checked against the patched tree before anything is saved, then saved after the tree, each language against its current `translations_version` (retried up to three times). The response adds `translations`, the new version by locale. A patch of translations only leaves the tree and its version as they are. A `translate` op with a null `value` removes the translation. The tree and the translations are not one transaction: if the tree save fails nothing is written, but a translation save that fails after a successful tree save leaves the tree saved.
- **Publishing.** A language is published from the working tree with its translations applied, as `publish` does for the default language; the host decides when the layout is ready. An archived page cannot be published in any language (409). With `block`, missing translations refuse the publish (409, with the keys). The snapshot carries the language's slug, title, SEO, `locale` and `dir`. A revision records its `locale`, and pruning keeps `revisions.keep` revisions per language. The state of each version reports `status`, `published_revision_id`, `layout_changed` (the page's `tree_version` moved since this language was published, so it serves an older layout) and `has_unpublished_changes` (translations changed since). Archiving a page withdraws every language; rollback and restore refuse a language revision (422). `PagePublished`, `PageUnpublished` and `PageSlugChanged` gain `locale` and `translation`; `PageDeleted` gains `locale` and the version slugs, so pointers of every language are cleared. Webhooks send `locale`: the version's locale, or `default` for the page's own language.
- **Delivery.** `PageDeliveryService::published($slug, $locale)` and `Lpb::delivery()->find($slug, ?$locale)`. Without a locale the slug is looked up in `default_locale` first. With one, the page whose own locale it is wins, then a published version. `GET pages/{slug}?locale=pt-BR`. The `/{locale}/{slug}` web route and `Lpb::view($slug, $locale)` / `Lpb::inertia($slug, $locale)` serve a version. The payload gets `locale`, `dir` and `alternates` (`[{locale, url}]`, every published language plus `x-default`, the page's own language). Alternates are cached for a short time under `lpb:locales:{site}:{page}` and cleared by every publish event, and they are part of the ETag. Revisions published before this ADR get the page's locale and `ltr` when served. The preview token can be `pageId|locale`, and the preview applies the translations to the working tree.
- **URLs.** `Lpb::resolveLocaleUrlUsing(fn (array $page, string $locale, string $slug): string)`. The resolver gets the page record, not a model, because the drivers have different models. The default resolver returns `url('/{slug}')` for the page's own language and `url('/{locale}/{slug}')` for the others. Pass `null` to restore it.
- **Shell.** `<html lang dir>` comes from the payload, falling back to the app locale and `ltr`. The head renders `<link rel="alternate" hreflang>` for each alternate and `og:locale`.
- **Packages (ADR 21).** `page.json` gains `locale`. Each version is `locales/<locale>.json` (row fields and translations) and, when published, its revision; both are listed in the checksums. The manifest lists `locales` only when there are some, so an older package or one without versions still imports. Keys are rewritten with the new node ids and renumbered in the same order on each export. Only the served revision of a language travels, not its history. `ImportOptions(localeSlugs: ['pt-BR' => 'x'])` and `lpb:page:import --locale-slug=pt-BR=x` rename versions whose slug is taken; a taken slug otherwise fails the import. The test fixture `tests/Fixtures/Packages/landing/page.json` gained `locale`.
- **Not in this ADR.** The editor language switcher belongs to `lpb-frontend`; the API above is what it needs. Per-language layout overrides, mirrored styles and translated menus are left for later.
- **Tests.** The shared `LocalesScenario` runs on both drivers: slugs, validation, media translations, the report, publish and delivery, the block policy, `translate` patches, shell and preview, archive and delete, and the package round trip. Unit tests cover `Locale`, `Translations`, the schema mark and the `translate` op. Migration and `lpb:install-mongo` tests cover the default locale of existing pages and the upgrade of older installs.

### Review fixes

- Importing a package needs `lpb.publish` (unless imported as a draft) when it puts anything live: `published.json` or a language version with a published revision (`PagePackages::publishes()`).
- The migration stores the normalized default locale (`pt_BR` becomes `pt-BR`), as the MongoDB upgrade does.
- Stale translations: outside lists they are still applied, so fixing a typo in the default text does not revert a page to the default language. Inside list items, whose keys are indexes, a stale translation may belong to another item after a reorder, so the default text is kept. The `block` policy refuses a publish with missing or stale translations.
- Unpublishing a page takes its language versions offline too, like archive: taking a page offline takes all of it.
- Deleting a page sends one `page.deleted` webhook per language, with that language's slug.
- Packages carry a translation's source hash across the change of media ids, when it was up to date, so imported media translations are not reported stale.
- On SQL, `PUT locales/{locale}` bumps `translations_version` in the database, so a concurrent PATCH keeps its bump.
- A page's own revisions are delivered with the page's current language and direction, even if it changed after the publish.
- A slug lookup in any language picks the oldest page, so delivery does not depend on database order.
