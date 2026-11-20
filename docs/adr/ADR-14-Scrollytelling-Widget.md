# ADR 14: Scrollytelling Widget

**Status**: Accepted

**Date**: 2026-11-20

**Author**: Anderson Arruda

**Builds on**: ADR 10 (widget definitions), ADR 12 (frontend delivery), the media storage added in 0.1.0-beta.1

## Context

Landing pages often tell a story as the visitor scrolls: a picture stays in
place while text steps pass by, and the picture changes at each step. This
pattern is called scrollytelling. None of the 48 library widgets does it,
and building it from blocks plus image widgets is not possible, because the
steps need shared state (which step is active) and a scroll-driven engine.

Editors need to:

- choose whether the story moves **vertically** or **horizontally**;
- upload the images that replace each other from step to step, and replace
  them later without editing the page;
- choose the background colour and a few visual details;
- place each image freely. Images are often exported **without a
  background** (transparent WebP, AVIF or PNG), so the colour comes from CSS
  instead of pixels and the files stay small. Such an image does not fill the
  frame, so its position and size matter.

The widget must follow the rules the other widgets follow: a typed schema
validated on write (ADR 10), content in `config` and presentation in
`styles`, no free-form CSS, one render component per framework, and the
same output in every renderer (ADR 12 conformance suites).

## Decision

### A library widget named `scrollytelling`

`Scrollytelling` is added to `Library::DEFINITIONS` in the `media` category.
Every framework package ships its render component.

```php
final class Scrollytelling extends WidgetDefinition
{
    public string $name = 'scrollytelling';
    public ?string $label = 'Scrollytelling';
    public ?string $category = 'media';

    public function schema(Schema $s): Schema
    {
        return $s
            ->enum('direction', ['vertical', 'horizontal'])->default('vertical')->label('Scroll direction')
            ->enum('layout', ['side', 'overlay'])->default('side')->label('Layout')
            ->enum('text_side', ['start', 'end'])->default('start')->label('Text side')
            ->enum('transition', ['fade', 'slide', 'none'])->default('fade')->label('Image transition')
            ->integer('transition_duration')->min(0)->max(3000)->default(400)->label('Transition (ms)')
            ->color('background_color')->label('Background colour')
            ->boolean('progress')->default(false)->label('Show progress')
            ->array('steps', fn (Schema $step) => $step
                ->media('image')->required()
                ->richText('text')
                ->color('background_color')
                ->array('placements', fn (Schema $p) => $p
                    ->string('breakpoint')->maxLength(40)
                    ->enum('anchor', ['top-left', 'top', 'top-right', 'left', 'center', 'right', 'bottom-left', 'bottom', 'bottom-right'])->default('center')
                    ->string('offset_x')->pattern(self::LENGTH)->default('0')
                    ->string('offset_y')->pattern(self::LENGTH)->default('0')
                    ->string('width')->pattern(self::LENGTH)->default('80%')
                    ->enum('fit', ['contain', 'cover'])->default('contain')
                )->max(4)
            )->required()->min(2)->max(30)->label('Steps');
    }

    // A number with an optional unit: px, %, vw, vh or rem
    private const LENGTH = '^-?\d{1,4}(\.\d{1,2})?(px|%|vw|vh|rem)?$';
}
```

The exact field list may change while the renderer is built; the rules below
are the decision.

### Direction

- **Vertical**: the media frame is pinned (`position: sticky`) while the text
  steps scroll past it. The active step decides which image is shown.
- **Horizontal**: the visitor still scrolls **vertically**; the widget is
  pinned and its vertical scroll progress moves a horizontal track of steps.
  The widget never listens to or overrides the wheel, touch or keyboard, so
  scrolling the page always works as the visitor expects. Native horizontal
  scrolling (a sideways overflow) is not offered: it is hard to discover with
  a mouse wheel and conflicts with the page's own scroll.

### Images are replaced by step, and through media replace

- Each step has one `{"$media": id}` image. The engine swaps the visible image
  when the active step changes, with the chosen transition.
- Replacing a file uses the existing media replace endpoint: the media id
  stays the same, so the page does not need to be edited or republished. The
  design version is bumped and delivery payloads get the new URL, as for any
  other media.
- Only image media are rendered: renderers skip a step image whose
  `mime_type` is not `image/*`. SVG stays off unless the site enables it in
  `laravel-page-builder.media.mimes`.

### Background colour and transparent images

- `background_color` on the widget sets the default; a step may override it,
  and the colour transitions together with the image. This is what makes
  transparent images work: the backdrop is CSS, not pixels.
- Colours accept the same values as style props (hex, `rgb()`, `hsl()`,
  `transparent`) or a design token, written as `{"$var": "color-primary"}`.
  A new `Schema::color()` builder method declares such a field: a string of
  at most 40 characters or a `$var` reference. The value is checked with the
  same unsafe-value rule as `StyleValidator` (no `; { } < > \` or comments),
  and the editor shows a colour picker for it.

### Image placement

Each step lists `placements`, one per breakpoint at most:

- `breakpoint` is omitted or `null` (all sizes), or a key of
  `laravel-page-builder.breakpoints`, like style variants. The smallest
  matching breakpoint wins, as in styles.
- `anchor` picks one of nine points in the frame; `offset_x` and `offset_y`
  move the image from that point; `width` sets its size; `fit` is `contain`
  for cut-out images and `cover` for full-bleed photos.
- Lengths are a number plus `px`, `%`, `vw`, `vh` or `rem`, checked by the
  schema pattern. No free-form CSS is accepted per step.

Placement lives in `config`, not in `styles`, because it belongs to one step
and style variants apply to the whole widget instance. Placement depends on
breakpoints, so it is emitted by `treeCss` in `@andmarruda/lpb-core`, next to
the node's style variants: one rule per step and breakpoint, scoped to the
widget's node class, setting custom properties that the image reads
(`--lpb-scrolly-ax`, `-ay`, `-ox`, `-oy`, `-w`, `-h`, `-fit`). Every
framework already injects that stylesheet, so the same values produce the
same CSS everywhere. Unitless lengths are pixels.

### Other visual details go in `styles`

Everything that applies to the whole widget (text colour, fonts, text panel
background, padding, height of the media frame, border radius) is set through
the normal `styles` variants, with breakpoints and states (ADR 10). The
widget's stylesheet reads these custom properties, which editors may also set
in `styles`:

| Property | Default | Use |
|---|---|---|
| `--lpb-scrolly-frame-height` | `100vh` | Height of the pinned media frame |
| `--lpb-scrolly-step-gap` | `60vh` | Space between text steps |
| `--lpb-scrolly-panel-bg` | `transparent` | Background of the text panel |
| `--lpb-scrolly-panel-width` | `40%` | Width of the text column in `side` layout |

### Config checks that depend on site config

The schema is static, so it cannot know the site's breakpoint keys.
`WidgetDefinition` gets an optional hook:

```php
/** @return array<int, array{path: string, message: string}> */
public function validate(array $config): array { return []; }
```

It runs after JSON Schema validation, in the same place, and reports errors
in the same format (JSON pointer and message). `Scrollytelling` uses it to
check breakpoint keys and to allow one placement per breakpoint at most.
Other widgets can use it for checks the schema cannot express.

### One engine, shared by every framework

Like every built-in widget, the markup is written once in
`@andmarruda/lpb-core` as virtual nodes, and the scroll logic is a shared
`scrolly` behaviour run by `enhance()` in plain DOM code (ADR 12). Framework
packages need no widget-specific code:

- **Mode**: the behaviour sets `data-lpb-mode` (`vertical` or
  `horizontal`) on the widget; the stylesheet pins and animates only when it
  is present.
- **Active step**: in vertical mode, one `IntersectionObserver` watching the
  text steps cross the middle of the viewport. In horizontal mode, the
  active step follows progress.
- **Progress**: the widget's position is read once per animation frame,
  only while it is on screen, and exposed as `--lpb-scrolly-progress`
  (0 to 1) for the track and the progress bar.
- **Horizontal movement**: CSS scroll-driven animations (a named
  `view-timeline` on the widget) where the browser supports them; otherwise
  the track's transform follows `--lpb-scrolly-progress`.
- **Pinning**: CSS `position: sticky`, no JavaScript.
- **Control**: dispatching `lpb:scrolly-goto` with `{ step }` on the widget
  shows that step; the widget dispatches `lpb:scrolly-step` (bubbling) when
  the active step changes. Editors use these to preview steps.

### Performance

- The first step's image loads eagerly; the others use `loading="lazy"`, and
  the behaviour stops deferring the next step's image when a step becomes
  active.
- Media `meta.width` and `meta.height` are rendered as `width` and `height`
  attributes, so images reserve their space and do not shift the layout.
- Steps are limited to 30. The editor shows the total size of the step images
  and warns above a configurable budget.
- Transparent WebP or AVIF is the recommended format for cut-out images; the
  editor says so next to the upload field.

### Accessibility and fallbacks

- All steps and their text are in the DOM in reading order. Without
  JavaScript, or before it loads (server-rendered pages), the widget shows the
  steps as a plain list, each with its own image.
- At the narrowest default breakpoint (767px and below), the `side` layout
  puts the text over the image, as `overlay` does.
- Each image uses the media record's `alt`; an image without `alt` is marked
  decorative (`alt=""`) and the editor warns about it.
- With `prefers-reduced-motion: reduce`, transitions are turned off and the
  horizontal direction falls back to vertical.
- The widget never traps scroll or focus.

### Editor

Scroll-driven content is hard to edit in place. The property panel shows the
steps as a list; selecting a step dispatches `lpb:scrolly-goto` on the canvas so the
editor sees that step with its image, colour and placement, and a scrubber
previews the whole story. Placement can be edited with fields or by dragging
the image on the canvas, which writes back to the active breakpoint's
placement.

### Conformance

`Scrollytelling::example()` is part of the renderer conformance suite, which
checks that every framework renders the same markup. Browser tests (the
end-to-end suite, for each framework) check pinning, the active step while
scrolling, image placement per breakpoint, horizontal movement and the
reduced-motion fallback.

## Implementation status

Implemented: the widget definition, `Schema::color()`, the `validate()`
hook, the renderer, placement CSS, the `scrolly` behaviour and the styles,
in every framework package.

Waiting for the editor UI (no editor components exist yet; ADR 12): the
step list with preview, the scrubber, dragging images on the canvas, the
colour picker, the image size budget warning, the WebP/AVIF hint and the
missing-`alt` warning.

## Alternatives considered

- **GSAP ScrollTrigger**: mature and capable, but adds a large dependency to
  every renderer for one widget, and its licence differs from the MIT
  packages. Rejected.
- **Scrollama**: small and MIT, but vertical only and built around step
  callbacks; the remaining work (horizontal track, preloading, editor
  preview) would still be ours. Its approach (`IntersectionObserver` on
  steps) is adopted instead.
- **CSS scroll-driven animations only**: no JavaScript at all, but browser
  support is not complete and it cannot tell the editor which step is active.
  Used for horizontal progress where available, not as the only engine.
- **A free CSS field per step**: maximum freedom, but bypasses validation,
  can break the page and opens a CSS injection path. Rejected in favour of
  typed placement fields plus normal `styles`.
- **Composing existing blocks** (a sticky block with image widgets): no shared
  state between widgets and no way to swap images by step. Rejected.

## Consequences

**Positive**:
- A common landing-page pattern is available without custom code.
- Transparent images with a CSS backdrop keep pages light.
- Images can be replaced without republishing the page.
- The scroll engine is written and tested once in `@andmarruda/lpb-core`.
- The new `validate()` hook and `Schema::color()` are available to every
  widget.

**Negative**:
- One more render component per framework package.
- Placement fields add a per-step, per-breakpoint structure that the editor
  must present clearly.
- Horizontal mode depends on JavaScript or on scroll-driven animations; old
  browsers get the vertical list.
- Step text is rich text only; steps cannot contain other widgets.

**Mitigation**:
- The render components only render markup; the logic is in the shared
  controller.
- Placement defaults (`center`, no offset, `80%`, `contain`) work for most
  images, so editors only change them when needed.
- If steps with nested widgets are needed later, they can be added with a
  new schema `version` and an `upgrade()` step (ADR 10).
