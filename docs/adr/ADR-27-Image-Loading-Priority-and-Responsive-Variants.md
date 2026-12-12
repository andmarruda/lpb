# ADR 27: Image Loading Priority and Responsive Variants

**Status**: Accepted

**Date**: 2026-12-12

**Author**: Anderson Arruda

**Builds on**: ADR 10 (widget definitions), ADR 15 (animated scene widget), ADR 23 (server-rendered body)

## Context

AproveitaJá's builder report (#29, found in the Laços de Pets QA, 2026-12-12):

- **Every image is `loading="lazy"`**, with no `fetchpriority`. The header logo and the hero image are the page's largest paint (LCP), and they wait for layout before they start to load.
- **There is no `srcset`.** A gallery thumbnail shown at 167 px downloads the 1440 px file. Laços de Pets downloads about 5 MB on a phone.
- **There are no `width` and `height` attributes**, so the layout shifts as images arrive.

Since ADR 23, the body is rendered on the server. The browser sees the `<img>` tags in the HTML, so the attributes in this ADR take effect before any JavaScript runs.

lpb stores the media (`MediaStorage`), so it is the place that knows each image's size. It cannot count on an image library, though: AproveitaJá's server has neither GD nor Imagick.

## Decision

### 1. Loading priority

The renderers (core, and through it every framework) set loading attributes from where the image is:

| Where | Attributes |
|---|---|
| Images in the **first top-level block** | `loading="eager"`; the first of them also `fetchpriority="high"` |
| Images in a block marked as header (a nav menu with a logo, or `position: sticky/fixed` at the top) | `loading="eager"` |
| Scene layers on the first screen | `loading="eager"`. The scene's still frame is what shows before JavaScript |
| Every other image | `loading="lazy"`, `decoding="async"` |

Image widgets (`image`, `image-box`, `gallery`, `image-carousel`, `call-to-action`, `testimonial`) get an optional `priority: "auto" | "high" | "low"`. `auto` follows the table, `high` forces eager with `fetchpriority="high"`, and `low` forces lazy.

`ctx` (the widget context) carries the block's index and position, so a widget does not have to guess.

### 2. Size attributes

Every image gets `width` and `height` from its media record (`meta.width`, `meta.height`, already stored at upload). With CSS `height: auto`, the browser keeps the box and the layout does not shift. Media without a size, stored before sizes were recorded, gets none, and `lpb:media:variants` (below) fills it in.

### 3. Responsive variants

A media record gains `meta.variants`: smaller copies of the image.

```json
"variants": [
  { "width": 480, "url": ".../dog-480.webp", "type": "image/webp" },
  { "width": 960, "url": ".../dog-960.webp", "type": "image/webp" }
]
```

lpb makes them through a contract, so the host decides how:

```php
interface ImageVariantGeneratorInterface
{
    /** @return list<array{width: int, path: string, type: string}> */
    public function generate(string $disk, string $path, int $width, int $height): array;
}
```

- `GdVariantGenerator` and `ImagickVariantGenerator` are bound when the extension is loaded. They write WebP at the widths in `config('laravel-page-builder.media.variant_widths')` (default 480, 960, 1440, 1920), only those below the original width.
- `NullVariantGenerator` is bound otherwise. Images keep working as today, without `srcset`.
- A host can bind its own: for example an image service that resizes on request (imgproxy, Cloudflare Images). Then no files are stored, and `url` points at the service.
- Variants are made after upload, on the queue (`GenerateMediaVariants`), so an upload does not wait. Deleting a media deletes its variants.
- `php artisan lpb:media:variants` makes them for existing media, in batches.

### 4. `srcset` and `sizes`

With variants, the renderer writes `srcset` (variants and original) and `sizes`. `sizes` comes from the layout the renderer knows:

| Widget | `sizes` |
|---|---|
| `gallery` with `n` columns | `(max-width: 767px) {100 / min(n, 2)}vw, {100 / n}vw` |
| `image-carousel` with `k` per view | `{100 / k}vw` |
| Image in a grid block with `n` columns | `(max-width: 767px) 100vw, {100 / n}vw` |
| Scene layer | its placement width in percent of the stage, as `vw` |
| Anything else | `100vw` |

An optional `sizes` setting on image widgets overrides the table for unusual layouts. The value is validated against the `sizes` grammar.

## Alternatives considered

- **Resizing in the browser.** It saves nothing: the full file is still downloaded.
- **Making GD a requirement of lpb.** That would exclude hosts like AproveitaJá, and an image service that resizes on request is often better anyway. The contract allows both.
- **Writing `srcset` only from the host.** Only the renderer knows the layout (columns, per-view count, placement width), so it has to write `sizes`.

## Consequences

**Positive**:
- The LCP image starts loading at once. A phone downloads images at the size it shows them.
- Pages stop shifting while images load.

**Negative**:
- Variants take disk space, about 40% more per image at the default widths.
- A host without GD, Imagick or an image service gets priority and size attributes, but no `srcset`.

**Mitigation**:
- Widths are configurable, and only widths below the original are made.
- The README names the three ways to get variants.

## Tests

- In the first block, the first image gets `eager` and `fetchpriority="high"`. Images further down stay `lazy`. `priority` overrides both ways.
- `width`/`height` are written from the media record.
- With the GD generator, an upload queues variants at the configured widths, below the original only. Deleting the media deletes them. The Null generator gives no `srcset`.
- `srcset` and `sizes` for a gallery of 3, a carousel of 2, a grid image and a scene layer. A `sizes` override applies, and an invalid one is refused.
- The backfill command makes variants for media that lacks them and skips media that has them.
- Conformance: the five renderers write the same attributes.

## Implementation notes

- **Storage:** variants are stored as parts of the media record, named `w{width}`. That handles both disks and the database. Parts are already replaced and deleted with their record. `meta.variants` indexes them as `{width, height, type, part, path}`. Delivery resolves them to `{width, height, type, url}`.
- **The generator contract** is `generate(string $contents, string $mime, array $widths)`. A variant carries either `contents`, which lpb stores, or `url`, which lpb uses as is.
- **Which images:**
  - Only JPEG, PNG and WebP get variants. A GIF may be animated.
  - Page packages export no variants and no `meta.variants`. The importing site makes its own.
  - Editors cannot set `variants` through media details.
- **Fetch priority:** when the first block is a header, `fetchpriority="high"` goes to the first image of the first block that is not a header. The header stays eager. Scene layers never get high priority.
- **Fixed default sizes:** small images whose size never changes get pixel `sizes`:
  - testimonial photos: 48 px;
  - price-list and playlist thumbnails: 64 px;
  - author photo: 80 px.
- **Grid columns:** these are read from the base `grid-template-columns`. The default auto-fit grid gives `100vw`.
- **Test image:** the SQL test image now has GD with WebP.
