# ADR 16: Live Build Mode

**Status**: Accepted

**Date**: 2026-12-03

**Author**: Anderson Arruda

**Builds on**: ADR 07 (page tree), ADR 11 (atomic tree save), ADR 12 (frontend delivery), the signed preview URLs of 0.1.0-beta.1

## Context

LPB pages are increasingly built by AI agents through the editor API: an
agent reads the working tree, changes it and saves it with `PUT
editor/pages/{page}/tree`. Watching this happen is the best demonstration
of the product. Sites built with LPB want to use it as **promotional
material**:

- a page that shows an AI building a landing page in real time, block by
  block;
- a recording of that session, to replay as an advertisement at any time.

What a viewer should see:

- the page starts empty (or from a starting point);
- blocks slide in;
- headings are typed with a caret;
- images fade in;
- colours and styles are applied visibly;
- an optional side panel shows the agent's narration ("Adding the
  emergency section…").

There must be controls for speed and looping, and frames sized for video
(16:9, 9:16).

Saves arrive in bursts. An agent may save ten changes in a second and then
think for twenty seconds. Showing raw saves would look jerky. The viewer
must pace what it receives.

## Decision

### One stream of operations, two sources

The live mode is built around a list of **operations** with increasing
sequence numbers. The same player in `@andmarruda/lpb-core` animates every
operation, whatever its source:

| Source | Where the operations come from |
|---|---|
| **Live** | A **live session** on a page: every tree save during the session is turned into operations on the server and streamed to viewers |
| **Replay** | The operations of a past live session, or operations generated in the browser from any tree (`timelineFromTree`) |

A recorded live session can therefore be replayed as an advertisement, and a
finished page can be "built" again without any recording.

### Operations

Each operation changes one node of the canonical tree (ADR 07):

```json
{ "seq": 42, "op": "insert", "path": "01JB…", "parent": "01JA…", "index": 2, "kind": "widget",
  "node": { "id": "01JB…", "widget": "heading", "schema_version": 1, "config": { "text": "Emergency in minutes" }, "styles": [] },
  "narration": "Adding the hero heading", "at": "2026-12-03T14:02:11Z" }
```

| `op` | Meaning |
|---|---|
| `insert` | A block or widget was added at `parent` / `index`, without its children (children come as their own inserts, in reading order) |
| `update` | A node's `config` or `styles` changed; carries the new values of the changed top-level keys only |
| `move` | A node moved to a new `parent` / `index` |
| `remove` | A node and its subtree were removed |
| `page` | Page fields shown on screen (title) changed |
| `end` | The session ended |

The server computes operations by comparing the tree before and after each
save, by node id (ids are stable ULIDs, ADR 11):

- a new id is an `insert`;
- a missing id is a `remove`;
- a changed parent or index is a `move`;
- changed `config` or `styles` keys are an `update`.

One save produces its operations in one transaction, so viewers never see
half of a save.

### Live sessions

- `POST editor/pages/{page}/live` (Gate `lpb.edit`) starts a session and
  returns its id, a **viewer URL** and the starting tree. Only one session
  per page is active at a time. Starting a new one ends the previous one.
- `DELETE editor/pages/{page}/live` ends it and appends `end`.
- While a session is active, `saveTree` records operations for it. Pages
  without an active session pay nothing: one indexed lookup per save.
- `PUT editor/pages/{page}/tree` accepts an optional `narration` (string, at
  most 280 characters). It is attached to the first operation of that save.
  Agents use it to explain what they are doing. Editors and non-live saves
  ignore it.
- Sessions end on their own after `live.max_minutes` (default 120) without
  saves.
- Operations are kept for `live.retention_days` (default 30) after the
  session ends, so recordings can be replayed. `php artisan lpb:live:prune`
  deletes older ones; it is scheduled by the application.

Storage, on both drivers:

- `lpb_live_sessions` (`id`, `page_id`, `started_by`, `started_at`,
  `ended_at`, `starting_tree`);
- `lpb_live_ops` (`session_id`, `seq`, `op` as JSON, `created_at`), unique
  on `session_id` + `seq`.

This is an additive migration (ADR 13).

### Transport: Server-Sent Events, with short polling as fallback

The viewer only receives; it never sends. The transport is **Server-Sent
Events (SSE)**, with **short polling** as fallback, both at one endpoint:

```
GET /lpb/api/live/{token}            Accept: text/event-stream → SSE
GET /lpb/api/live/{token}?after=41   Accept: application/json  → {"ops": [...], "next": 57, "ended": false}
```

- **SSE**: each operation is sent as `event: op` with `id: {seq}`.
  - The browser reconnects on its own and sends `Last-Event-ID`; the stream
    resumes after that sequence number, so nothing is lost or repeated.
  - A comment line is sent every 10 seconds as a heartbeat.
  - The response sets `X-Accel-Buffering: no` and `Cache-Control: no-cache`
    so nginx and proxies do not buffer it.
- **Bounded streams**: with PHP-FPM, every open stream holds a worker. A
  stream is therefore kept open for at most `live.stream_seconds` (default
  25), checking for new operations every `live.poll_ms` (default 500),
  then closed with `retry: 1000`. The browser reconnects and resumes. A
  promotional page has few viewers, so this costs little. Sites on
  Octane, FrankenPHP or RoadRunner can raise `live.stream_seconds`.
- **Short polling**: the player switches to polling every 2 seconds, with
  `?after={seq}`, when `EventSource` is not available or a stream fails
  twice in a row (a proxy that buffers or cuts streams).
- **Token**: like preview URLs, a signed, expiring route (`live.ttl`,
  default 24 hours) whose token encrypts the session id. It gives read-only
  access to that session's operations and starting tree, and nothing else.
  The viewer sees the working tree, which may be unpublished: this is the
  purpose of the URL, and it can be shared with the same care as a preview
  link.
- **Media**: media references in operations are resolved when operations
  are read, with the delivery `ReferenceResolver`, so the viewer gets URLs.

**WebSockets were not chosen.** Laravel needs Reverb or Pusher running as an
extra service, and the two-way channel would be unused. A `LiveBroadcaster`
contract keeps the door open: a later optional driver can broadcast the
same operations through Laravel broadcasting (Reverb) for sites that already
run it, with no change to the operation format.

### The player

`@andmarruda/lpb-core` gains:

- `connectLive(url)`: the transport described above. It yields the
  starting tree and then operations.
- `timelineFromTree(tree, options)`: generates `insert` operations for a
  finished tree, in reading order, with optional narration per block, for
  replays without a recording.
- `LivePlayer`: applies operations to a `TreeStore` (the editor's store)
  and animates each change on the real rendered page:
  - **insert**: the node enters (fade and slide, or scale for media);
  - text fields (`string` and `richText` config values) are typed character
    by character with a caret;
  - **update**: a changed style flashes and transitions; a changed text is
    retyped from the first differing character;
  - **move**: the node animates from its old position to the new one (FLIP);
  - **remove**: the node fades out;
  - scenes (ADR 15) and scrollytelling widgets are previewed through their
    `lpb:scene-seek` and `lpb:scrolly-goto` events;
  - the viewport scrolls smoothly to keep the current change in view.
- **Pacing**: operations go into a queue and each plays for at least a
  minimum duration, scaled by its size (text length). When the queue grows
  (a burst of saves), playback speeds up, up to a limit, until it catches
  up. When the queue is empty, the page rests and the narration panel shows
  a "thinking" indicator.
- **Controls**: speed (0.5× to 4×), pause, loop (replays only), and
  `frame` (`responsive`, `16:9`, `9:16`, `1:1`), which renders the page
  inside a fixed-size frame scaled to fit, ready for screen recording.
- **Narration panel**: optional, positioned left or right, styled with
  design tokens. It is outside the page tree, so it never changes the page
  being built.

Each framework package exposes a thin `<LpbLive>` component (`url` or
`tree`, plus the options above). It mounts the package's own renderer, so
the build looks exactly like the final page (ADR 12).

### Accessibility

- With `prefers-reduced-motion: reduce`, operations are applied without
  animation, and text appears whole instead of being typed.
- The narration panel is an `aria-live="polite"` region.
- The page being built is marked `aria-busy="true"` until `end`.

### Not included

- **Exporting video files** (MP4) from the server. Recording is done from
  the browser with screen capture. A headless-browser export can be added
  later on top of the `frame` option.
- **Viewer interaction** (chat or prompts to the agent from the live page).
  This would need a two-way channel and is a separate decision.
- **Live sessions on templates or menus.**

## Alternatives considered

- **WebSockets (Reverb or Pusher)**: lowest latency and two-way, but an
  extra long-running service to deploy, and two-way is not needed. Kept as
  an optional future driver behind `LiveBroadcaster`.
- **Short polling only**: simplest and works everywhere, but adds up to the
  polling interval of latency and makes a request every few seconds even
  when nothing changes. Kept as the fallback.
- **Long polling**: no gain over bounded SSE streams, and it loses the
  browser's built-in reconnection with `Last-Event-ID`.
- **Streaming full trees instead of operations**: simpler on the server,
  but each update is large, and the player would have to diff trees anyway
  to know what to animate. Diffing once on the server also gives
  recordings for free.
- **Recording the agent's own tool calls**: tied to one agent and protocol.
  Tree saves are the one path every editor and agent already uses.

## Consequences

**Positive**:
- Any agent or editor that saves trees can be watched live, with no changes
  except the optional `narration`.
- Recorded sessions become replayable advertisements, and finished pages can
  be "built" again without a recording.
- No new infrastructure: plain HTTP behind the existing nginx and PHP.
- The player uses the real renderer and the editor's store, so the build
  matches the published page.

**Negative**:
- Two new tables or collections, and a tree diff on every save during a
  session.
- PHP-FPM workers are held by open streams, bounded by
  `live.stream_seconds`.
- The pacing is an interpretation: the viewer does not show the agent's real
  timing during bursts.

**Mitigation**:
- The diff runs only while a session is active, and only over the nodes of
  one page (at most `limits.max_nodes`).
- Stream duration and poll interval are configurable. Polling and a future
  broadcasting driver remove the held workers when needed.
- Each operation keeps its real time (`at`), so a replay can also run in
  "real timing" mode.

## Implementation notes (0.1.1-beta.5)

Implemented as decided, with these refinements found while building it:

- **Positions are `after`, not `index`.** Each `insert` and `move` names the
  node's previous sibling in the new tree (`null` for the first). Applying
  the operations in order, each node placed right after its sibling, always
  gives the new tree; indexes shift as siblings are inserted and removed in
  the same save. Only nodes outside the longest run of siblings whose order
  did not change are moved. Removals come last, so a node rescued from a
  removed block is moved out before the block goes.
- **`update` carries the node's full content** (`config` and `styles`, or
  `type` and `styles` for a block), not only the changed keys. Configs are
  small, and the player retypes only what differs.
- **Narration without changes** is a `narrate` operation. Agents can also
  narrate without saving with `POST editor/pages/{page}/live/say`.
- **Ending a session** sets `ended_at`; viewers get `"ended": true` (JSON)
  or `event: end` (SSE) once they have every operation. There is no `end`
  operation.
- **Ordering**: recordings of a page are serialized with a cache lock (when
  the cache store supports locks). Each recording diffs the session's
  `last_tree` against the current working tree, so concurrent saves and
  restores keep their order and none is lost. `PageTreeSaved` is dispatched
  by both drivers after every successful save, including restores.
- **Storage**: `lpb_live_sessions` keeps `starting_tree`, `last_tree` and
  `last_seq` (no `started_at`: `created_at` is used). Pruning deletes
  sessions not updated for `live.retention_days`, with their operations.
- **Signature**: the viewer route checks its signature while ignoring the
  `after` cursor, so polling URLs stay valid.
- **Heartbeat** is an `event: ping`, not a comment line, so the player can
  tell a quiet stream from one a proxy buffers.
- **`LiveBroadcaster`** is not added yet; it will come with the optional
  broadcasting driver.
