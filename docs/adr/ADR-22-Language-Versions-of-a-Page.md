# ADR 22: Language Versions of a Page

**Status**: Proposed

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

- [ ] Per-language layout overrides, such as hiding a block in one language: in this ADR or later?
- [ ] Right-to-left languages: is `dir` enough, or do widgets need mirrored styles?
- [ ] Should menus (`lpb_menu_items`) get translations in this ADR too?
