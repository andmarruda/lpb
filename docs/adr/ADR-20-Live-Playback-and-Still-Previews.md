# ADR 20: Live Playback of Scenes, Long-Page Finale, Recording Mode and Still Previews

**Status**: Proposed

**Date**: 2026-12-07

**Author**: Anderson Arruda

**Amends**: ADR 16 (live build mode)

**Builds on**: ADR 15 (animated scene widget)

## Context

Recording a promotional video of a long story page built live exposed four
problems:

1. **Scenes appear frozen.** The scene is the most impressive part of the
   build, and the video does not show it. The player already tries to play
   a scene when it is inserted (`LivePlayer.preview`). For the `scroll`
   trigger, though, `lpb:scene-seek` scrolls the **window** to the matching
   position. Inside the player the page scrolls in its own viewport, not
   the window. The next scroll read puts progress back where the viewport
   is, so the scene shows its first frame. Scenes are also played before
   their images have loaded.
2. **The finale squeezes long pages.** The `overview` finale scales the
   whole page to fit the screen. A 25,000 pixel page becomes a thin strip.
3. **Videos are hard to edit.** Whoever edits the recording does not know
   when each operation started, so cutting and speeding up the dull parts
   is guesswork.
4. **Agents cannot see their work.** An agent building a scene has no way
   to check it. Errors such as the base of a tree drawn at the top, or a
   grey crowd, were found only by taking screenshots outside the tools.

## Decision

### 1. Holding a scene while the player drives it

`lpb:scene-seek` accepts `{ progress, hold: true }`:

- With `hold`, the scene applies `progress` **without scrolling**, and
  ignores the scroll until it receives `lpb:scene-release`. After release
  it returns to following the scroll.
- Without `hold`, the event behaves as today, so the editor's scrubber is
  unchanged.

The player plays a scene when an `insert` or `update` touches it (the scene
itself or one of its layers' content):

1. scroll the scene into view;
2. wait until its visible layers have decoded (`img.decode()`), for at most
   1.5 s;
3. play progress from 0 to 1 over `sceneMs` (option, default 3000, scaled
   by the speed control but never under 1500), with `hold`;
4. hold the last frame for 600 ms;
5. go back to `static_at` and release.

Loops and frame playback (ADR 17) run during the play. The time counts as
the operation's duration in the pacing queue, so the next change waits for
the scene to finish. With reduced motion, the scene jumps to `static_at`.

### 2. A tour finale for long pages

`finale` gains `'tour'` and `'auto'`. `'auto'` becomes the default:

- `'overview'` when the page is at most 3 viewport heights tall;
- `'tour'` otherwise.

The tour scrolls the page from top to bottom at a steady speed:

- The speed is `tourSpeed` pixels per second (default 700, scaled by the
  speed control).
- It is raised if needed so the tour ends within `tourMaxMs` (default
  60,000).
- Scroll-triggered scenes play by themselves as the tour passes them. The
  tour slows down inside a scene, so the scene lasts at least 2,500 ms.
- At the end, it holds for one second and scrolls back to the top.

`true` (back to the top) and `false` keep their meaning.

### 3. Recording mode

The option `record: true`, or the query `?record=1` on the viewer page,
prepares the player for screen capture:

- the frame defaults to `16:9`;
- the control bar and mouse cursor are hidden;
- narration text is 1.4 times larger;
- the badge and the "thinking" indicator are kept.

The player gains `markers()`. It lists every operation as played: `seq`,
`op`, node id, widget, narration, and `start` and `end` in milliseconds
from the first operation played. In recording mode `Shift+M` downloads
the list as `lpb-live-markers.json`. An `onMarker` callback also gives
each marker as it ends. Video editors use the markers to cut and speed up
the parts in between. The markers measure **played** time, so they match
the recording, not the agent's real timing.

### 4. Still previews for agents

`@andmarruda/lpb-core` reads a `lpb-still` parameter from the page URL's
hash when the page loads:

```
https://site.example/preview/abc#lpb-still=01JC…@0.3
```

- The scene with that node id is scrolled to the top of the viewport and
  shown at the progress given, without pinning, and with loops at frame 0.
- Without a node id (`#lpb-still=@0.3`), every scene is shown at that
  progress.
- Behaviours do not start their entry animations.
- When every image in the viewport has decoded, core sets
  `data-lpb-ready="1"` on `<html>`, so a screenshot tool knows when to take
  the picture.

The server-side part lives in the **host application**: rendering needs a
headless browser (for example Browsershot with Chromium), and lpb does not
depend on one. The application's MCP server offers tools such as:

- `preview_scene(site_id, node_id, progress: [0, 0.3, 0.6, 1], width)`:
  returns one image per progress value, as MCP image content.
- `render_page(site_id, width, from, to)`: returns screenshots of a range
  of the page, as several images of at most one viewport each, never one
  squeezed image.

They load the signed preview URL with the hash above and wait for
`data-lpb-ready`. The agent can look at its scene at the moments that
matter and fix it before a person does.

## Alternatives considered

- **Pausing the scroll listener for the whole live session**: simpler, but
  the tour and manual scrolling of a finished page need it back. `hold`
  scopes the override to the player's own play.
- **Rendering stills on the server in PHP**: would need a second
  implementation of the renderer and of SVG, Lottie and three.js drawing.
  The real browser is the only exact renderer.
- **Exporting MP4 from the server**: still out of scope (ADR 16). Recording
  mode and markers make screen capture good enough for advertisements.

## Consequences

**Positive**:
- The build video shows every scene moving, which is the moment that sells
  the engine.
- Long pages end with a tour that shows the scenes playing, not a strip.
- Video editing becomes cutting by timestamps.
- Agents can check their own scenes, which raises the quality of
  everything they build.

**Negative**:
- Scene plays make live sessions longer when a story has many scenes.
- Still previews need Chromium on the host application's server: memory
  and one more thing to deploy.

**Mitigation**:
- `sceneMs` and the speed control shorten plays. A scene changed several
  times in a burst plays only once, after the last of those changes.
- The preview tools render on demand, one page at a time, with a timeout,
  through a queue in the host application.

## Implementation notes (0.1.1-beta.6, packages 0.0.5)

- After playing, a scene is **kept** on its still frame instead of being
  released at once. Released, a scroll-driven scene would follow the
  player's scroll position again and show its first frame, which is the
  problem this ADR fixes. Every scene the player held is released when the
  finale starts, so the tour plays them with the scroll.
- `data-lpb-held` marks a held scene, and `data-lpb-still` a scene shown by
  `#lpb-still`.
