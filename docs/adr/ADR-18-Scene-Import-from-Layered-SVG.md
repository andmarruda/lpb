# ADR 18: Scene Import from a Layered SVG

**Status**: Proposed

**Date**: 2026-12-07

**Author**: Anderson Arruda

**Builds on**: ADR 15 (animated scene widget), ADR 17 (scene motion v2)

## Context

Building a scene today takes many manual steps:

1. Draw the scene as one SVG.
2. Export each group as a PNG.
3. Crop each PNG to its content.
4. Convert each one to WebP.
5. Measure each piece's position and size in the drawing and turn it into
   placement fields.
6. Upload every file.

The first full story needed **66 files**. That is slow, easy to get wrong
(a piece measured from the wrong corner appears in the wrong place), and it
runs into the host application's limit on media files per site.

The artwork usually starts as an SVG with one group per moving piece. AI
agents draw SVG well. The scene should be built **from that SVG directly**.

## Decision

### One upload, one media record, one part per layer

`POST editor/media/scene-svg` (Gate `lpb.edit`) receives one SVG file and:

1. **sanitizes** it (below);
2. takes every top-level `<g id="…">` as a **part**;
3. writes each part as its own small SVG with the **same `viewBox`** as the
   original, keeping only the `<defs>` (gradients, clip paths, patterns) the
   part refers to;
4. stores the original and its parts as **one media record**;
5. returns the media record and a **suggested scene config**, with one
   layer per part.

Because every part has the drawing's `viewBox`, a layer that covers the
whole stage shows its part **exactly where it was drawn**. Nobody has to
measure positions, crop images or convert files. The parts stay vectors:
sharp at every size and usually smaller than the WebP files they replace.

The SVG is not rasterized on the server. That needs Imagick with librsvg,
or resvg, which many hosts do not have. Browsers draw SVG natively.

### Media parts

A media record gains named **parts**: derived files that belong to it and
are deleted, replaced and counted with it. This is an additive migration
(ADR 13):

- `lpb_media_parts` (`media_id`, `name`, `path`, `mime_type`, `size`,
  `meta`, and `contents` for the database disk), unique on `media_id` +
  `name`.
- A media reference may name a part: `{ "$media": 12, "part": "tree" }`.
  The delivery `ReferenceResolver` returns the part's URL, with the parent
  record's `alt` and the part's own width and height.
- Database-disk parts are served at `media/{media}/{part}/{file}`, with the
  same immutable caching and sandboxed CSP as other media.
- Host applications count **media records**, not parts, against their
  limits. One scene is one record, however many layers it has.

Parts are the generic mechanism. Image size variants (`srcset`) and AVIF
copies can use them later without another table.

### Authoring conventions in the SVG

The import reads optional `data-lpb-*` attributes on each top-level group.
An author or agent can describe a layer in the drawing itself:

| Attribute | Becomes |
|---|---|
| `id` | the part name and the layer's key (`[a-z0-9-]`, at most 40 characters) |
| `<title>` child | the layer's `alt` (empty `alt` without a title, for decoration) |
| `data-lpb-origin="x y"` | the layer's `origin`, in the drawing's user units, converted to percent (ADR 17) |
| `data-lpb-box="x y w h"` | crops the part's `viewBox` to that box and places the layer at it, so the browser paints a smaller image |
| `data-lpb-depth="-1…1"` | the layer's `depth` (ADR 17) |
| `data-lpb-frames` | the group's child groups, in order, become the frames of a `frames` layer |
| `data-lpb-skip` | the group is not imported (guides, notes) |

The **stacking order** is the document order, the same as in the drawing.
Groups without an `id`, and content outside groups, become a part named
`base`, placed at the bottom.

The bounding box of a group cannot be measured reliably without rendering.
Transforms, strokes, filters and text all change it. So `data-lpb-box` and
`data-lpb-origin` are stated by the author, not computed. Without them the
layer covers the whole stage and turns around the stage centre. That is
correct for backgrounds and for pieces that only move.

### The suggested scene

The response contains a `scene` config, ready to be adjusted and saved:

- `aspect` is the `viewBox` ratio, reduced (for example `1600 900` gives
  `16:9`);
- one layer per part in stacking order (no `alt` for a group without a
  `<title>`: the scene is one image for screen readers):
  - `type` `image` (or `frames`);
  - `media` the part reference;
  - one placement `anchor: top-left`, `width: 100%`, `fit: contain` (the
    part has the stage's ratio, so it fills it), or the position and width
    from `data-lpb-box`;
  - `z`, `alt`, `origin` and `depth` from the conventions;
  - no keyframes.

The agent then adds keyframes to this config and saves the page. Importing
creates no page content by itself.

Re-importing a changed drawing uses `POST editor/media/{media}/replace`.
Parts with the same `id` keep their name, so existing layers point at the
new artwork, and their keyframes are kept.

### Sanitizing

SVG is code. Every import is cleaned on the server before anything is
stored:

- parsing:
  - with `LIBXML_NONET`;
  - with no DTD and no entity expansion;
  - within element (20,000) and depth (64) limits;
- removed:
  - `<script>` and `<foreignObject>`;
  - every `on*` attribute;
  - animation elements (`<animate>`, `<set>`) that target `href`;
- `href` and `xlink:href` kept only when they point to:
  - a fragment (`#id`) in the same file;
  - a `data:` image of type PNG, JPEG, WebP or AVIF;
- CSS in `<style>` and `style=""`:
  - `@import` removed;
  - every `url()` that is not a `#fragment` removed;
- the result is re-serialized. The original upload is not stored as it
  came.

The library [`enshrined/svg-sanitize`](https://github.com/darylldoyle/svg-sanitizer)
does the element and attribute allowlist. It becomes a `require` of the
package. The rules above that it does not cover (CSS, `data:` types, size
limits) are applied after it.

The import is enabled by `laravel-page-builder.media.scene_svg.enabled`
(default `true`). Its size limit is `scene_svg.max_bytes` (default 2 MB).
Because every import is sanitized, it works even when `image/svg+xml` is
not in the generic `media.mimes` list.

### Limits

- At most `Scene::MAX_LAYERS` (20) parts. Extra groups are an error naming
  them, not a silent cut.
- Parts are served as `image/svg+xml` through `<img>`, so no script or
  style from them can reach the page, even if sanitizing missed something.

### MCP

Host applications expose the endpoint as one tool, for example
`import_scene_svg(site_id, svg)`, returning the media id and the suggested
scene. An agent goes from drawing to scene in two calls (import, then
`save_page` or `edit_page` from ADR 19) instead of 66 uploads.

## Alternatives considered

- **Rasterize each group to WebP on the server**: the format the author
  produced by hand today. It needs native image libraries, loses
  sharpness, and usually makes larger files than vectors. Kept as a
  possible later option for parts with heavy filters.
- **One file, layers shown with `:target`** (`scene.svg#tree` in each
  `<img>`, the "SVG stack" technique): no derived files at all, and one
  download. Support differs between browser engines, and every layer would
  decode the whole drawing. Splitting is predictable.
- **Inline SVG in the page**: no requests at all, but the scene's markup
  would live in page content, the sanitizing would protect the page
  instead of an isolated image, and big drawings would bloat every tree
  save.
- **A zip "scene package"** of ready-made images: fewer uploads, but the
  author still crops and positions every piece.

## Consequences

**Positive**:
- A scene goes from 66 files and a measuring session to one SVG.
- Layers are vectors, positioned exactly as drawn.
- One media record per scene, so per-site media limits stop being a
  problem for stories.
- Parts are a reusable base for `srcset` and AVIF.

**Negative**:
- A new dependency (`enshrined/svg-sanitize`) and a new table.
- Full-stage layers are painted at the stage size. Many of them use more
  graphics memory than cropped images.
- Very complex drawings (thousands of paths, blur filters) can be slower to
  paint than a bitmap.

**Mitigation**:
- `data-lpb-box` crops parts that are small in the drawing, so they paint
  at their own size.
- The editor's scene size budget (ADR 15) also counts the parts' element
  count, and warns about filters.

## Implementation notes

- `enshrined/svg-sanitize` does not allow animation elements, so every
  `<animate>`, `<set>`, `<animateMotion>` and `<animateTransform>` is removed,
  not only those that target `href`. Animation belongs in the scene's
  keyframes.
- Replacing a scene SVG record (`POST editor/media/{media}/replace`) answers
  like the import, `{media, scene}`, so the agent gets the new suggested
  scene. Other records keep the plain media response.
