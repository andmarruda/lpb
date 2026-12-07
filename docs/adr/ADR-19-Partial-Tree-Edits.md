# ADR 19: Partial Tree Edits

**Status**: Proposed

**Date**: 2026-12-07

**Author**: Anderson Arruda

**Builds on**: ADR 11 (atomic tree save), ADR 16 (live build mode)

## Context

`PUT editor/pages/{page}/tree` replaces the whole working tree (ADR 11).
That is right for a visual editor, which holds the page in memory. It is
costly for an AI agent:

- A long story page is about **75 KB of JSON**. The agent must **write out**
  the whole tree on every save, even to change one keyframe. For an agent,
  output tokens are the slowest and most expensive part of the work. Most
  of a build session is spent copying unchanged content.
- Copying the tree by hand gives the agent many chances to change something
  by accident: a dropped layer, a reformatted rich text.
- Narration (ADR 16) is one sentence per save. A save that adds a section,
  changes a colour and fixes a caption gets one sentence for three changes.

## Decision

### A patch endpoint with node operations

```
PATCH editor/pages/{page}/tree
{
  "expected_version": 41,
  "ops": [
    { "op": "insert", "parent": "01JA…", "after": "01JB…", "node": { …node, may include children… }, "narration": "Adding the services section" },
    { "op": "set",    "id": "01JC…", "path": "/layers/3/keyframes", "value": [ … ], "narration": "The tree now grows with a bounce" },
    { "op": "update", "id": "01JD…", "config": { "title": "Emergency in minutes" } },
    { "op": "move",   "id": "01JE…", "parent": "01JA…", "after": null },
    { "op": "remove", "id": "01JF…" }
  ]
}
```

| `op` | Effect |
|---|---|
| `insert` | Adds `node` (a block or widget, with its subtree) under `parent` (`null` for the root), right after the sibling `after` (`null` for first). New ids are ULIDs from the client, as in ADR 11. |
| `update` | Merges top-level `config` keys into the node's config (a `null` value deletes the key). `styles`, when given, replaces the node's styles. A block may change `type`. |
| `set` | Sets one value inside a node's config, at a JSON pointer `path`. The parent of the target must exist; `-` appends to an array. |
| `unset` | Removes the value at `path` (an array item, or an object key). |
| `move` | Moves the node and its subtree to `parent` / `after`. |
| `remove` | Removes the node and its subtree. |

Positions use `after`, like live operations (ADR 16), not indexes. An index
shifts while earlier operations of the same request add and remove nodes.
`after` names a node the agent can see.

`set` and `unset` exist for the large configs. Changing the keyframes of one
layer of a twenty-layer scene sends the keyframes, not the scene.

### Same guarantees as a full save

The server:

1. loads the working tree;
2. applies the operations **in order**, in memory;
3. validates the **resulting tree** exactly as a full save does (schemas,
   `validate()`, limits);
4. stores it through `saveTree` with `expected_version`.

So a patch is atomic: either every operation lands or none does. It keeps
the optimistic concurrency of ADR 11. Revisions, events (`PageTreeSaved`)
and delivery caches see an ordinary save. Nothing downstream needs to know
whether the tree arrived whole or as a patch.

Errors name the operation: an unknown `id` or `parent`, or a `path` that
does not resolve, gives `{"path": "/ops/3", "message": …}`. A validation
error in the resulting tree gives the usual tree pointer, plus the index of
the last operation that touched that node.

Limits:

- `laravel-page-builder.limits.max_patch_ops` operations per request
  (default 200);
- the request body size limit of full saves.

### Response

A patch returns `tree_version` and the ids of the nodes it changed. It does
not return the tree, because the agent already knows it. `GET` of the page
still returns the whole tree when the agent needs to re-read.

### Live narration per operation

Live recording (ADR 16) keeps diffing the tree before and after the save,
so its operations are the same whichever endpoint was used. When the patch
operations carry `narration`, each sentence is attached to the first live
operation for the same node id, instead of only the first operation of the
save. Viewers see one sentence per change. A `narrate` operation (no node)
is also accepted in a patch, as with `live/say`.

### Conflicts

A patch made against an older `expected_version` is rejected with 409, like
a full save. Patches name nodes by id, so a later version may apply them
safely when the nodes they touch did not change (a rebase). That is left
out of this decision, because a wrong rebase silently mixes two editors'
work. Agents re-read and retry, as today.

### MCP

Host applications expose the endpoint as one tool, for example
`edit_page(site_id, expected_version, ops)`. `save_page` stays for the first
build and for large rewrites. The tool description tells agents to prefer
`edit_page` once a page exists.

## Alternatives considered

- **JSON Patch (RFC 6902) on the whole tree**: standard, but paths are
  array indexes (`/blocks/4/children/2/config/title`). They shift with every
  insert, and they make an agent count positions in a 75 KB document. Ids
  plus a pointer inside one node's config are stable.
- **One endpoint per operation** (the node-by-node operations of Phase 1):
  each call is its own save and its own revision, a multi-step change can
  stop half-done, and a live viewer sees every step as its own save. A
  batch in one save keeps the change atomic.
- **Sending a diff from the client and trusting it**: the server must
  validate the resulting tree anyway, so it applies the operations itself.

## Consequences

**Positive**:
- Agents write only what changes: a keyframe fix is a few hundred bytes,
  not 75 KB, which makes building faster and cheaper.
- Fewer accidental changes to content the agent did not mean to touch.
- Live viewers get one narration per change.

**Negative**:
- A second write path to test on both drivers.
- Patches still load and validate the whole tree, so the server-side cost
  of a save does not drop.

**Mitigation**:
- The patch reuses `saveTree`. Only the in-memory application of the
  operations is new code, and it is pure and tested on its own.
- Whole-tree validation stays bounded by `limits.max_nodes`.
