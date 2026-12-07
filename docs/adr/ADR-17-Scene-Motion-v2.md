# ADR 17: Scene Motion v2

**Status**: Proposed

**Date**: 2026-12-07

**Author**: Anderson Arruda

**Builds on**: ADR 13 (schema evolution), ADR 15 (animated scene widget)

## Context

The first real story built with the scene widget (ADR 15), a 25,000 pixel
landing page with 66 layer files, showed what the motion model is missing:

- **Easing**: only five fixed curves. A bounce needed six keyframes per layer.
- **Squash and stretch**: `scale` is uniform, and every layer turns around
  its centre. A character cannot squash on landing, and a waving arm cannot
  swing from the shoulder like a pendulum.
- **Loops inside a scroll scene**: falling snow, a flickering fire and
  walking feet repeat on their own, whatever the scroll does. Today each
  repeat costs keyframes from the limit of 12.
- **Frame playback**: a `frames` layer only follows progress. A walk cycle
  needs its own speed, in a loop or back and forth.
- **Stage shape**: a scene fills its box. A fixed 16:10 stage with coloured
  side bands was built by hand with `cqw` and `max-width`.
- **Camera**: zooming into the whole scene, panning it, and parallax by
  depth all have to be written as keyframes on every layer.

All of these are timeline features. They belong in the shared interpolation
(`sceneLayerState` in `@andmarruda/lpb-core`), so the server-rendered still
frame and the browser stay the same.

## Decision

All new fields are **optional and additive** (ADR 13). Existing configs
render as before, so the scene's `version` stays 1 and `upgrade()` is not
needed. Renderers that do not know a field ignore it.

### 1. Easing curves and presets

`easing` on a keyframe accepts, besides the current five values:

- **`cubic-bezier(x1, y1, x2, y2)`**: x values between 0 and 1, y values
  between -2 and 3 (to allow overshoot). It is validated with a pattern and
  evaluated by the same solver CSS uses.
- **Presets**, named for what an animator asks for:

| Preset | Curve |
|---|---|
| `back-out` (overshoot) | `cubic-bezier(.34, 1.56, .64, 1)` |
| `back-in` (anticipate) | `cubic-bezier(.36, 0, .66, -.56)` |
| `back-in-out` | `cubic-bezier(.68, -.6, .32, 1.6)` |
| `bounce-out` | piecewise parabola, 3 bounces |
| `elastic-out` | damped sine, 3 oscillations |
| `spring` | critically under-damped spring, settles at t = 1 |

`bounce-out`, `elastic-out` and `spring` are functions in core, not
Béziers. The schema type of `easing` changes from `enum` to `string` with
a pattern that accepts the names and the `cubic-bezier(...)` form.

### 2. Separate scale axes and an origin per layer

- Keyframes gain **`scale_x`** and **`scale_y`** (0 to 10). They multiply
  `scale`, so `scale: 1.2, scale_y: 0.7` is a squash on a grown layer.
  Defaults: 1.
- Keyframes gain **`skew_x`** (-80 to 80 degrees), to lean a layer into its
  motion.
- Layers gain **`origin`**: `{ x, y }` in percent of the layer's own box
  (default `50, 50`), the point that scales and turns. A waving arm uses
  `origin: { x: 10, y: 90 }`. The origin does not animate.

The transform order is fixed and documented: translate, rotate, skew,
scale, all around `origin`.

### 3. Loops per layer

A layer gains **`loops`**, at most 3 tracks that repeat in **time**,
independent of the scene's progress:

```json
"loops": [
  { "duration": 1200, "mode": "loop",     "keyframes": [{ "at": 0, "y": 0 }, { "at": 1, "y": 110 }] },
  { "duration": 400,  "mode": "pingpong", "keyframes": [{ "at": 0, "opacity": 0.7 }, { "at": 1, "opacity": 1, "easing": "ease-in-out" }] }
]
```

- `duration`: 100 to 30,000 ms. `mode`: `loop` or `pingpong`. `delay`: 0
  to 30,000 ms, so copies of one layer can be out of phase.
- `active_from` and `active_to` (0 to 1, default 0 and 1): the progress
  range in which the loop runs. Outside it, the loop rests at its frame 0.
- Loop keyframes use the same fields and easings as the main keyframes, at
  most 6 per track. They do not count towards the limit of 12.
- Values **add** to the main timeline: `x` and `y` and rotation add, scale
  and opacity multiply. A walking person moves across the scene on the
  main keyframes and bobs on a loop.
- Loops run only while the scene is on screen, on the same animation frame
  as the scroll read. With reduced motion they do not run, and the still
  frame shows each loop at its frame 0.

### 4. Frame playback with its own speed

A `frames` layer gains **`playback`**:

- `progress` (default): today's behaviour, following `progress`.
- `loop` or `pingpong`: plays at **`fps`** (1 to 60, default 12) while
  the scene is on screen, like a loop track. A `progress` keyframe is
  ignored for such a layer.

The first frame is still the poster and the still frame.

### 5. Stage aspect ratio

The scene gains:

- **`aspect`**: `none` (default, today), or a ratio `W:H` with whole
  numbers up to 32 (`16:9`, `16:10`, `4:5`).
- **`aspect_fill`**: the colour of the bands around the stage (default the
  `background_color`).

With an aspect, the stage is the largest box of that ratio inside the
scene's frame, centred, and the band fills the rest. Layer placement and
`x`/`y` refer to the stage, not the frame, so a story looks the same on any
screen width. It is pure CSS (`aspect-ratio` with `max-width` and
`max-height`), so it costs nothing at runtime.

Per-breakpoint aspects (a portrait cut on phones) are left for a later
decision. They need per-breakpoint keyframes too, which is a larger change.

### 6. Camera and depth

- The scene gains **`camera`**: keyframes with `at`, `x`, `y` (percent of
  the stage), `zoom` (0.5 to 4) and `easing`, at most 12. The camera moves
  the whole stage: one `transform` on a wrapper.
- Layers gain **`depth`** (-1 to 1, default 0). The camera's `x` and `y`
  move a layer by `(1 - depth) ×` the camera offset, and zoom scales by
  `1 + (zoom - 1) × (1 - depth)`. Depth 1 is the far background (barely
  moves), -1 is the near foreground (moves twice as much). That is
  parallax without keyframes per layer.
- A layer's own keyframes are applied inside the camera, so existing
  scenes without `camera` behave as before.

### Limits and validation

`validate()` adds:

- loop keyframes sorted by `at`, and `active_from` ≤ `active_to`;
- camera keyframes sorted by `at`;
- `fps` only on `frames` layers with `playback` `loop` or `pingpong`;
- the `cubic-bezier` y values in range.

### Not in this decision

These were requested with the items above and are kept for separate ADRs,
because they add new runtimes or new layer types:

- a `particles` layer (snow, confetti, sparks drawn on a canvas);
- caption options (offset, size, enter animation, type variants);
- `srcset`, AVIF variants and decoding the next scene ahead of time.

The SVG import (ADR 18) gives vector layers, which already lowers the
weight of most scenes.

## Alternatives considered

- **A free-form expression field** (`"y": "sin(t * 6) * 10"`): flexible,
  but it is code in content, hard to validate and hard for the editor to
  show. Loops with presets cover the real cases.
- **Spring physics with mass, stiffness and damping**: an animator's tool,
  but the result depends on time, not on progress, so it cannot be
  scrubbed backwards by scroll. A spring preset that settles at t = 1 can.
- **CSS animations for loops**: cheaper, but they cannot add to the
  transform set by the main timeline on the same element without an extra
  wrapper per loop, and the still frame would differ from the browser.
- **A version 2 schema with `scale` replaced by `scale_x`/`scale_y`**: cleaner,
  but it needs an `upgrade()` and breaks existing agents' prompts for no
  gain. `scale` stays as the uniform factor.

## Consequences

**Positive**:
- Bounces, squashes, waves, walk cycles and falling snow take two or three
  keyframes instead of a dozen.
- Long scroll stories keep their motion while the visitor stops scrolling.
- Fixed-ratio stages look the same at every width.

**Negative**:
- The scene schema, already the largest, grows again.
- Loops and frame playback need an animation frame loop while the scene is
  visible, even when the visitor does not scroll.

**Mitigation**:
- Every new field is optional; `example()` gains one bouncing layer, one
  loop and one camera move, and the widget's MCP description lists the
  presets so agents use them instead of extra keyframes.
- The frame loop runs only for visible scenes that have loops or playing
  frames, and stops with reduced motion.

## Implementation notes (0.1.1-beta.6)

- `fps` is accepted on every layer (it has a default of 12, which editors
  fill in) and is only used by `frames` layers whose `playback` is `loop`
  or `pingpong`. `playback` other than `progress` is still refused on other
  layer types.
- The camera moves a full-stage wrapper (`.lpb-scene__cam`) around each
  layer, so a layer's own keyframes stay inside the camera. Positive camera
  `x` and `y` pan the view right and down: layers move the other way.
- `scale_x`, `scale_y` and `skew_x` are emitted as custom properties only
  when they differ from 1 and 0, so scenes without them render as before.
