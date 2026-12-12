# ADR 25: Scene Authoring Fixes from the Builder Report

**Status**: Accepted

**Date**: 2026-12-12

**Author**: Anderson Arruda

**Amends**: ADR 15 (animated scene widget), ADR 17 (scene motion v2), ADR 18 (scene import from a layered SVG)

## Context

AproveitaJá's builder report (2026-12-09, updated to 2026-12-12) comes from scenes built by Claude through MCP: Bella Studio, Happy Paws, Somnus Colchões and Laços de Pets. Each item below cost the agent a workaround or a failed import.

| # | Issue |
|---|---|
| 7 | The camera can pan past the stage, and the empty band around it shows. The motion guide documents the limit; nothing enforces it |
| 13 | "The file is not a well-formed SVG" gives no line or column. The cause was one unescaped `&` |
| 14 | `data-lpb-origin` has no stated unit. It is drawing (viewBox) units, not percent |
| 15 | The suggested config of an import gives the reduced ratio (`8:5`) and no background. The guide speaks of `16:10` with a band color, so the agent thought they differed |
| 16 | Layer keyframe `x`/`y` are labeled "% of width/height". They are percent of the stage, as the camera's labels already say |
| 18 | The limits (20 layers, 3 loops, 12 keyframes) shaped the choreography |
| 26 | A `cover` placement always crops at the center, so a wide photo on a phone loses its subject. Somnus works around it with `contain` at 260–400% width and a negative offset per photo |
| 33 | A scroll scene's stage is sticky at `top: 0`, so a landscape picture on a portrait screen leaves one dark band below it. Laços de Pets works around it with a 100svh stage, art anchored to the bottom at 200–260% per picture, and captions moved into the band |

Item 4 of the report (poses counted as layers) is already solved: a group with `data-lpb-frames` is one layer of up to 60 frames (ADR 18).

## Decision

### 1. The camera stays on the stage (#7)

The camera's position is clamped where it is applied, in `sceneCameraState`. At zoom `z`, the visible window is `100 / z` percent of the stage, so its center can move only within `50 / z` of the stage's edges. Past that, the band would show.

- At runtime, every renderer clamps. A scene that asks for more than the stage stops at the edge.
- At save time, a keyframe past the edge is accepted, with a warning in the response's `warnings` (the same shape as the language report, ADR 22): "The camera at 0.6 shows 12% past the stage's right edge; it stops at the edge."
- `camera_bounds: "stage" | "free"`, default `stage`. `free` keeps today's behavior for a scene that wants the band, for example one that pans into a colored void.

### 2. Better import errors and units (#13, #14, #15)

- **Parse errors** pass libxml's first error through: line, column and message. For example: "The SVG is not well formed at line 14, column 31: xmlParseEntityRef: no name. An `&` in text must be written `&amp;`." Common causes get a hint: a bare `&`, an undeclared namespace prefix, a missing closing tag.
- **`data-lpb-origin`** accepts drawing units (`"420 310"`, today's meaning) and percent of the group's box (`"50% 100%"`). The error message and the schema help say "viewBox units, or percent with %".
- **Suggested config**:
  - `aspect` stays the reduced ratio (`8:5`), and the import response adds `aspect_note: "8:5 is the same as 16:10"` when the drawing's own size reduces;
  - `background_color` is filled from the drawing when its first base element is a rect that covers the viewBox with a solid fill. That is how a drawing's background is usually painted.

### 3. Labels (#16)

Layer keyframes say "X (% of the stage)" and "Y (% of the stage)", like the camera. That is a label change only: the schema and the stored values do not change.

### 4. A focal point for `cover` (#26)

Placements (ADR 14 and 15) gain `focus_x` and `focus_y`, from 0 to 100, default 50. With `fit: cover`, they become the image's `object-position`. Each breakpoint's placement has its own, so a phone can keep the subject in frame:

```json
{ "breakpoint": "mobile", "fit": "cover", "focus_x": 30, "focus_y": 60 }
```

They apply to scrollytelling media too, which share `Placement`.

### 5. Stage alignment and caption positions per breakpoint (#33)

- `stage_align: "top" | "center" | "bottom"`, default `top`. It is where a sticky scroll stage sits in the viewport when the stage is shorter than the screen. `center` splits the band above and below. `bottom` puts the band above, where captions can go.
- Captions get an optional `positions` map by breakpoint (`{ "mobile": "top" }`), next to `position`. The breakpoints are the same ones placements use.

### 6. Limits reviewed with real scenes (#18)

The four showcase scenes are the measure. Happy Paws needed 14 layers. Somnus used every keyframe slot on two layers. Laços de Pets wanted a fourth loop for a wagging tail on top of breathing and blinking.

| Limit | Today | New |
|---|---|---|
| Layers | 20 | 24 |
| Keyframes per layer | 12 | 16 |
| Loops per layer | 3 | 4 |
| Camera keyframes | 12 | 16 |

The node limit of a page (ADR 11) still bounds the whole tree, so the payload cannot grow without bound. The schema version of the scene widget does not change: the new limits accept every stored scene.

## Alternatives considered

- **Refusing camera keyframes past the edge at save time.** That would break scenes that are already saved. The clamp makes them look right instead, and the warning tells the agent why.
- **`object-position` as free CSS.** A free CSS string reopens CSS injection, which the style validation closed. Two numbers are enough.

## Consequences

**Positive**:
- The workarounds in Somnus and Laços de Pets can be replaced by plain settings.
- An agent fixes a broken import in one try.

**Negative**:
- Scenes that relied on the band showing past the stage change. These are scenes with no `camera_bounds`, made before this ADR.

**Mitigation**:
- The changelog states the change. A scene that wants the old behavior sets `camera_bounds: "free"`.

## Tests

- The camera state clamps at zoom 1, 2 and 4. `free` does not clamp. A keyframe past the edge saves with a warning.
- A bare `&` gives line, column and the `&amp;` hint.
- `data-lpb-origin` accepts units and percent, and refuses a mix.
- An import with a full-size background rect suggests its fill as `background_color`.
- `focus_x`/`focus_y` become `object-position` in every renderer, per breakpoint.
- `stage_align` sets the stage's position in every renderer. Caption `positions` apply per breakpoint.
- A scene with 24 layers, 16 keyframes and 4 loops validates; one over any of these does not.

## Implementation notes

- **Caption positions are a list,** `positions: [{breakpoint, position}]`, not a map keyed by breakpoint. Widget schemas have no free-form map type. The renderers use one entry per breakpoint.
- **`focus_x` and `focus_y` have no default.** When they are unset, a cover placement keeps its anchor as the object position, which was the behavior before this ADR.
- **The camera clamp** uses `max(0, 50 - 50 / zoom)` in both PHP and the renderers. The PHP side warns. The renderers clamp after interpolating between keyframes.
- **`aspect_note`** is given whenever the drawing's size reduces to a different ratio, for example 1600:900 to 16:9.
