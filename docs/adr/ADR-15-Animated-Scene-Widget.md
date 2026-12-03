# ADR 15: Animated Scene Widget

**Status**: Accepted

**Date**: 2026-12-03

**Author**: Anderson Arruda

**Builds on**: ADR 10 (widget definitions), ADR 12 (frontend delivery), ADR 14 (scrollytelling: placement, `Schema::color()`, `validate()`)

## Context

Landing pages for services often tell a story in pictures. A page for an
ambulance service, for example:

1. a person feels sick;
2. the page moves on: the emergency call is made and the ambulance leaves;
3. the page moves on: the ambulance arrives, the crew helps the person and
   takes them to hospital;
4. the page moves on: the patient is discharged, happy.

Each chapter is a small **animated scene**: several pictures (the person,
the ambulance, a house, a street) move at the same time, and the animation
follows the visitor's scroll. When a scene ends, the page scrolls on to the
next one.

The scrollytelling widget (ADR 14) cannot do this: it swaps **one** image per
text step and has no motion inside a step. Building it from blocks is not
possible either, because the layers need one shared timeline.

Editors will bring artwork made in different ways:

- cut-out images (transparent WebP, AVIF, PNG or SVG), sometimes as a
  sequence of poses (standing, falling, lying);
- After Effects animations exported as Lottie JSON;
- characters modelled and animated in Blender, exported as glTF binary
  (`.glb`) and rendered with three.js.

The Lottie and three.js runtimes are large. A page must download them only
when one of its scenes uses them.

## Decision

### A library widget named `scene`

`Scene` is added to `Library::DEFINITIONS` in the `media` category. **One
instance is one scene.** A story is several scene instances placed one after
another on the page. Each scene works on its own, so scenes can be reordered,
reused and mixed with other widgets.

```php
final class Scene extends WidgetDefinition
{
    public string $name = 'scene';
    public ?string $label = 'Animated scene';
    public ?string $category = 'media';

    public function schema(Schema $s): Schema
    {
        return $s
            ->string('label')->maxLength(200)->label('Description')->help('Read by screen readers instead of the animation.')
            ->enum('trigger', ['scroll', 'enter', 'loop'])->default('scroll')->label('Plays')
            ->string('scroll_length')->pattern(Placement::LENGTH)->default('150vh')->label('Scroll length')
            ->integer('duration')->min(300)->max(30000)->default(4000)->label('Duration (ms)')
            ->number('static_at')->min(0)->max(1)->default(1)->label('Still frame')
            ->color('background_color')->label('Background colour')
            ->array('captions', fn (Schema $c) => $c
                ->richText('text')->required()->maxLength(2000)
                ->number('from')->min(0)->max(1)->default(0)
                ->number('to')->min(0)->max(1)->default(1)
                ->enum('position', Placement::ANCHORS)->default('bottom')
            )->max(10)->label('Captions')
            ->array('layers', fn (Schema $l) => $l
                ->enum('type', ['image', 'frames', 'lottie', 'model'])->default('image')
                ->media('media')                       // image, lottie or model
                ->array('frames', fn (Schema $f) => $f->media('image')->required())->max(60)
                ->media('poster')                      // still image for lottie and model
                ->string('alt')->maxLength(200)
                ->string('clip')->maxLength(100)       // model: animation clip name
                ->integer('z')->min(0)->max(100)->default(0)
                ->array('placements', /* same fields as scrollytelling */)->max(4)
                ->array('keyframes', fn (Schema $k) => $k
                    ->number('at')->min(0)->max(1)->required()
                    ->number('x')->min(-200)->max(200)
                    ->number('y')->min(-200)->max(200)
                    ->number('scale')->min(0)->max(10)
                    ->number('rotate')->min(-3600)->max(3600)
                    ->number('opacity')->min(0)->max(1)
                    ->number('progress')->min(0)->max(1)
                    ->enum('easing', ['linear', 'ease-in', 'ease-out', 'ease-in-out', 'step'])->default('ease-in-out')
                )->max(12)
            )->required()->min(1)->max(20)->label('Layers');
    }
}
```

The exact field list may change while the renderer is built; the rules below
are the decision.

### Height and background

The scene's height is presentation, so it is set in `styles`, like the
scrollytelling frame height (ADR 14): `--lpb-scene-height` (default
`100vh`). Editors may also set `--lpb-scene-caption-bg` and
`--lpb-scene-caption-color`. A background picture is an `image` layer with
`fit: cover`; there is no separate background field.

### Timeline and triggers

A scene has one **progress** value from 0 to 1. Every layer and caption is
described against it.

- **`scroll`** (default): the scene is pinned with `position: sticky` while
  the visitor scrolls `scroll_length`. Progress follows the scroll, forwards
  and backwards. When pinning ends, the page scrolls on to the next content,
  which gives the "page moves on to the next chapter" effect.
- **`enter`**: the scene is not pinned. It plays once over `duration` when
  half of it enters the viewport.
- **`loop`**: like `enter`, but it repeats while the scene is visible.

As in ADR 14, the widget never listens to or overrides wheel, touch or
keyboard input. Pinning is CSS. Progress is read once per animation frame,
and only while the scene is on screen.

### Layers

Every layer is placed in the scene frame with the scrollytelling placement
fields (anchor, offsets, width, fit, per breakpoint; emitted by `treeCss`).
Its keyframes then animate it.

- **`x`, `y`**: translation as a percentage of the scene's width and height,
  so motion scales with the screen. An ambulance crosses the screen with
  `x: -60` → `x: 160`.
- **`scale`**, **`rotate`** (degrees) and **`opacity`**.
- **`progress`**: the position inside the layer's own animation, for every
  type that has one:
  - `frames`: shows frame `round(progress × (count − 1))`. Poses swap with
    `easing: step`.
  - `lottie`: shows frame `progress × total frames`.
  - `model`: sets the time of the glTF animation `clip` to
    `progress × clip duration`.

  If no keyframe sets `progress`, the layer's own animation follows the scene
  progress from 0 to 1.
- A property not set by a keyframe keeps its value from the previous one
  (defaults: 0, 0, 1, 0, 1). Between two keyframes the value is interpolated
  with the second keyframe's easing. Before the first keyframe and after the
  last one, the nearest keyframe applies.
- Captions are shown while progress is between `from` and `to`, with a fade.

`validate()` checks that:

- keyframes are sorted by `at` and no two share an `at`;
- `media` is present for `image`, `lottie` and `model`, and `frames` (two or
  more) for `frames`;
- `poster` is present for `lottie` and `model`;
- `from` ≤ `to` for captions;
- placement breakpoints are valid (as in ADR 14).

### Layer types and their runtimes

| Type | Runtime | Download | Media |
|---|---|---|---|
| `image` | none | the image | `image/*` |
| `frames` | none | the frames; only the first one eagerly | `image/*` |
| `lottie` | `lottie-web`, **light build** | ~50 KB gzip + JSON | `application/json` (Lottie) |
| `model` | `three` + `GLTFLoader` | ~205 KB gzip + `.glb` | `model/gltf-binary` |

**The runtimes load only when used.** `@andmarruda/lpb-core` ships the
`scene` behaviour with the `image` and `frames` layers built in. Lottie and
three.js are **optional peer dependencies**. An application that wants them
installs the package and imports one entry point:

```ts
import '@andmarruda/lpb-core/scene-lottie'; // registers the "lottie" layer
import '@andmarruda/lpb-core/scene-model';  // registers the "model" layer
```

Each entry point registers its layer with a dynamic `import()` of the
runtime. The bundler splits it into its own chunk, so a page downloads it
only when it renders a scene with that layer type. A layer whose type is not
registered, or whose runtime fails to load, shows its `poster` and logs one
warning. The opt-in is explicit, because a dynamic import of a package that
is not installed breaks most bundlers.

**Lottie security.** The full `lottie-web` build runs After Effects
expressions with `eval`, and media files come from uploads. Only the light
build (`lottie_light`, no expressions) is used. Animations that depend on
expressions must be baked in After Effects before export.

**three.js rendering.**

- Each `model` layer has its own canvas, sized by its placement, with a
  transparent background, so the scene's colour and other layers show
  behind it.
- A scene allows **two** `model` layers at most, because browsers limit the
  number of live WebGL contexts.
- A context is created when the scene comes near the viewport and disposed
  when it moves far away, so a long page with many scenes stays within the
  limit.
- Rendering runs only when progress changes.
- Camera and lights use fixed defaults: a perspective camera framing the
  model's bounding box, plus one hemisphere light and one directional light.
  Scene-level camera fields can be added later with a new schema version.
- The model's own materials and animation clips are used as exported from
  Blender. Draco-compressed meshes are not supported in this version.
- Without WebGL, the `poster` is shown.

### Media types

- Lottie JSON and glTF binary are added to the media type detection:
  - JSON is accepted as Lottie only if it parses and has the top-level `v`,
    `fr`, `ip`, `op` and `layers` keys;
  - `.glb` is recognised by its `glTF` magic header.
- Neither type is in `laravel-page-builder.media.mimes` by default. Sites
  enable `application/json` and `model/gltf-binary` explicitly, as they
  would for SVG.
- Renderers check that a layer's media `mime_type` matches its type, and
  show the poster (or nothing) otherwise.
- dotLottie (`.lottie`, a zip) is not supported in this version.

### Still frame, accessibility and fallbacks

- Every layer's position at a given progress comes from a pure function in
  `@andmarruda/lpb-core`, shared by the renderer and the behaviour. The
  server-rendered or pre-JavaScript markup shows the scene at `static_at`
  (default 1, the end of the scene). Without JavaScript the scene is a
  meaningful picture, not an empty box.
- With `prefers-reduced-motion: reduce`, nothing moves:
  - the scene is shown at `static_at`, without pinning;
  - every caption is listed below it in order;
  - Lottie and model layers show their posters.
- The scene has `role="img"` with `label` as its accessible name. Captions
  are in the DOM in order, with `aria-hidden` only on the copies shown over
  the animation.
- The widget never traps scroll or focus.

### Performance

- The first frame of `frames` layers, and the posters load
  eagerly. Other frames, Lottie JSON and `.glb` files load when the scene
  comes near the viewport (`IntersectionObserver` with a root margin of one
  viewport).
- Media `meta.width` and `meta.height` are rendered as attributes, so layers
  reserve their space.
- Transforms and opacity only: the behaviour animates with `transform` and
  `opacity`, which the browser composites without layout.
- The editor shows each scene's total download size and warns above a
  configurable budget.

### Control events

Like the scrollytelling widget:

- dispatching `lpb:scene-seek` with `{ progress }` on a scene shows that
  moment;
- the scene dispatches `lpb:scene-progress` (bubbling, throttled to
  animation frames) as progress changes.

The editor uses them for a scrubber and keyframe editing. The live mode
(ADR 16) uses them to preview a scene while it is being built.

### Editor

Waiting for the editor UI, as in ADR 14:

- a layer list;
- a timeline with keyframes per layer;
- a scrubber that seeks the canvas;
- recording a keyframe by dragging a layer on the canvas at the current
  progress;
- the size budget warning.

### Conformance

`Scene::example()` joins the renderer conformance suite. End-to-end tests
check:

- pinning and progress while scrolling;
- interpolation at chosen progress values;
- frame swaps;
- reduced motion;
- loading a Lottie layer and a model layer only when they are present.

## Implementation status

Implemented in the Laravel package:

- the widget definition, with `validate()` and `example()`;
- the shared `Placement` class (also used by the scrollytelling widget);
- `MediaType`, which recognises Lottie JSON and glTF binary from file
  contents.

Placement constants live in `Placement` (`Placement::LENGTH`,
`Placement::ANCHORS`).

Implemented in `@andmarruda/lpb-core` 0.0.3:

- the renderer, the shared interpolation (`sceneLayerState`), the `scene`
  behaviour and the styles;
- the `scene-lottie` and `scene-model` entry points, loaded as separate
  chunks (sizes above measured with Vite);
- renderer conformance in every framework package, and end-to-end tests.

Waiting: the editor UI.

## Alternatives considered

- **Extending scrollytelling** with layers per step: mixes two different
  models (text steps with swapped images versus layered motion on one
  timeline) and would make both harder to edit. Rejected.
- **GSAP ScrollTrigger**: capable, but a large dependency with a different
  licence for every page (as in ADR 14). Rejected.
- **CSS scroll-driven animations only**: cannot drive Lottie or three.js,
  cannot report progress to the editor, and support is incomplete. They may
  later move `image` layers when available, as an optimisation.
- **Bundling Lottie and three.js in core**: every page would pay for them.
  Rejected in favour of opt-in entry points.
- **Video** (MP4 scrubbed by scroll): simple to author, but heavy, not
  transparent in every browser, poor to scrub on mobile and not editable per
  layer. Editors can still place a `video` widget next to scenes.
- **Rive**: a good runtime for interactive characters, but another
  authoring tool. It can be added later as one more layer type with its own
  entry point, without changing the schema's shape.

## Consequences

**Positive**:
- Story-driven landing pages (like the ambulance example) can be built
  without custom code, chapter by chapter.
- Artwork from image editors, After Effects and Blender all fit one model.
- Pages pay only for the runtimes they use.
- The interpolation function is written and tested once, and gives the same
  still frame in the server-rendered markup and in the browser.

**Negative**:
- The schema is the largest in the library: layers, keyframes and
  placements nested three levels deep.
- Two optional runtimes to track for updates and security.
- WebGL context limits cap 3D layers per scene, and dispose/recreate costs
  some time when scrolling back to a 3D scene.
- Lottie animations that rely on expressions do not play as authored.

**Mitigation**:
- `example()` and editor presets (walk across, enter from the left, fade in,
  pose sequence) cover the common motions, so most layers need two or three
  keyframes.
- Runtimes are peer dependencies with tested version ranges.
- Posters keep every scene meaningful when a runtime is missing, blocked or
  slow.
