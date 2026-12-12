# ADR 24: Previews of One Block and of an Imported Scene Drawing

**Status**: Accepted

**Date**: 2026-12-12

**Author**: Anderson Arruda

**Amends**: ADR 20 (still previews)

**Builds on**: ADR 15 (animated scene widget), ADR 18 (scene import from a layered SVG)

## Context

The builder report of AproveitaJá (2026-12-09) puts this first: **the AI cannot see what it builds.** Two showcase pages were built by Claude through MCP. Every visual bug passed validation and only showed up in screenshots taken outside the builder:

- a scene saved without its background;
- characters overlapping;
- lights cut off by the camera;
- a sign's text overflowing;
- a sign covering a face.

An agent connected only through MCP would have shipped all of them.

ADR 20 already gives a screenshot tool most of what it needs:

- `#lpb-still=<node>@<progress>` shows a scene at a given moment;
- `data-lpb-ready="1"` on `<html>` says when the picture can be taken.

Two cases are still missing:

- **One block alone.** To check one section, a tool has to screenshot the whole page and crop it. The crop depends on the height of every block above it, and a sticky scene or a fixed header covers part of the section.
- **The imported drawing.** `import_scene_svg` splits a drawing into parts and places them (ADR 18). The agent gets no picture of the result, so it cannot tell whether a part landed in the wrong place before it builds a scene on it.

lpb does not take screenshots. Rendering needs a headless browser, which is the host's job (ADR 20). lpb's job is to give the browser a URL that shows exactly what should be in the picture.

## Decision

### 1. `#lpb-only`: show one node alone

`@andmarruda/lpb-core` reads `lpb-only` from the URL hash when the page loads, next to `lpb-still`:

```
https://site.example/preview/abc#lpb-only=01JC…
https://site.example/preview/abc#lpb-only=01JC…&lpb-still=01JD…@0.6
```

- The node is a block or a widget. Every other top-level block is hidden with `display: none`. Within the node's own block, sibling widgets stay, so the layout is the real one.
- Fixed and sticky elements outside the node are hidden. A sticky scene inside the node is shown unpinned, as `lpb-still` already does.
- The page background and the design tokens stay, so the colors are the real ones.
- `data-lpb-ready="1"` is set when the node's images have decoded, as in ADR 20.
- `<html>` gets `data-lpb-only-height`: the node's height in CSS pixels. A tool can then size its viewport to the node and take one picture, not a crop.
- An unknown id shows nothing and sets `data-lpb-ready="1"` with `data-lpb-only-missing`, so a tool fails fast instead of waiting for a timeout.

`lpb-only` and `lpb-still` work in every renderer: core, React, Vue, Svelte and Angular. The conformance suite checks it.

### 2. A preview page for an imported drawing

`MediaStorage` already keeps the original drawing of a scene import (`name.scene.svg`, used by page packages, ADR 21). lpb adds a signed route that shows it the way a scene would:

```
GET /lpb/media/{media}/scene-preview?expires=…&signature=…
```

- The page renders the **suggested scene config** of the import (`SceneSvg::scene`) through the normal scene renderer, at its still frame. Every part sits where the import placed it, over the background, at the suggested aspect ratio.
- An outline and the part's name label each layer (`?outline=1`), so an agent can see which group is which.
- The same `data-lpb-ready` signal applies.

`Lpb::media()->scenePreviewUrl($mediaId, $ttl)` returns the signed URL. The import response of lpb's editor API includes it as `preview_url`. A host that has a browser can return a picture with its import tool. A host without one can still give the URL to a person.

### 3. What stays with the host

- The browser, the queue, the timeout and the image format.
- The MCP tools (`preview_page`, `preview_block`, `preview_scene`) and their limits.
- Who may see a draft. The preview URLs are signed and short-lived, like the draft preview of ADR 20.

## Alternatives considered

- **Cropping a full-page screenshot in the host.** The crop is fragile: it depends on the layout above the node, and sticky or fixed elements cover it.
- **Rendering blocks on the server in PHP.** That would need a second renderer, which ADR 20 already rejected.
- **A thumbnail made by lpb at import time.** lpb has no raster library it can count on, and the server may have none (AproveitaJá has neither GD nor Imagick).

## Consequences

**Positive**:
- An agent can check one section or one scene moment with a single picture.
- An import can be checked before any scene is built on it.

**Negative**:
- One more hash parameter for every renderer to support.

**Mitigation**:
- The logic lives in core's DOM helpers, shared by every renderer. The conformance suite covers it.

## Tests

- `lpb-only` with a block id hides the other blocks and keeps the tokens. `data-lpb-only-height` matches the block's height.
- With a widget id, only its block shows.
- `lpb-only` with `lpb-still` shows the scene at the given progress, unpinned.
- An unknown id sets `data-lpb-only-missing` and `data-lpb-ready` at once.
- The scene preview route refuses an unsigned or expired URL. It renders every part of an import. `outline=1` labels each layer.
- Conformance: all five renderers give the same DOM for `lpb-only`.

## Implementation notes

- `#lpb-only` and the scene preview route shipped as written. A scene inside the shown node renders unpinned at its `static_at`, or at the `lpb-still` moment when both are given. The fixed and sticky elements of the node's block that lie outside the node are hidden too.
- `outline` is a signed parameter of `scenePreviewUrl()`. A query parameter added after signing would break the signature.
- The preview re-imports the stored, sanitized drawing on each request, so it always matches the current file.
