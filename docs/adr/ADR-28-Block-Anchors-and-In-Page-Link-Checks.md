# ADR 28: Block Anchors and In-Page Link Checks

**Status**: Accepted

**Date**: 2026-12-12

**Author**: Anderson Arruda

**Amends**: ADR 07 (page layout persistence model), ADR 11 (atomic tree save)

## Context

AproveitaJá's builder report (#17): a one-page site's menu links to its sections (`#servicos`, `#contato`). For that, the agent adds an `anchor` widget at the top of each section and writes the matching `#id` in the menu by hand. Nothing checks either side:

- a typo in the menu (`#contatos`) saves without a word, and the link silently does nothing;
- an anchor widget deleted with its section leaves a menu link pointing at nothing;
- two anchors with the same id save, and the second one never receives a link.

An anchor widget also takes a place in the widget list of its block, and it is easy to lose when blocks are moved.

## Decision

### 1. An anchor on a block

Blocks gain an optional `anchor`: the same pattern as the anchor widget's id (`^[A-Za-z][A-Za-z0-9_-]*$`, at most 100 characters).

```json
{ "id": "01JC…", "type": "flex", "anchor": "contato", "styles": [], "widgets": [], "children": [] }
```

- The renderers write it as the block element's `id`. It moves with the block.
- It is part of the block, so `patch_page`-style partial edits (ADR 19) set it like any other block field.
- With language versions (ADR 22), anchors are not translatable: a `#contato` link must work in every language. A translated version of the page shares the source's anchors.
- The `anchor` widget stays, for anchors in the middle of a block.

### 2. Checks on save

The tree validator (ADR 11) collects every id on the page: block anchors and anchor widgets.

- **Error**: two equal ids on one page. The response names both paths.
- **Warning**: a link to `#id` (in a button, menu item, heading, box, rich text or any link field) when no block or anchor on the page has that id. The save goes through, and the response's `warnings` say: "The link at /blocks/0/widgets/1/config/items/2/link/url points to #contatos, which is not on the page. The ids on the page are: servicos, sobre, contato."

The warning names the ids that exist, so an agent fixes a typo in one step. Links to `#` alone and to `#top` are not checked.

The warnings use the shape of the language report (ADR 22): `{ path, message }`. They are returned by the full save, the partial edit (ADR 19) and the publish response.

### 3. Anchors for editors and hosts

- `GET /lpb/api/editor/pages/{id}/anchors` lists the page's ids with the path of each, so an editor can offer them in a link field.
- `llms-full.txt` and the Markdown version (ADR 23) give each anchored section's heading its fragment URL, so an assistant can cite a section, not only the page.

## Alternatives considered

- **Refusing the save on a missing target.** Pages are built in steps: an agent often writes the menu before the sections. A warning keeps the work moving and still names the problem.
- **Generating ids from headings.** They change when the text changes, which breaks links made from outside the page.

## Consequences

**Positive**:
- One-page menus can be checked, and they keep working when sections move.
- The anchor widget is needed only inside a block.

**Negative**:
- Validation reads every link field once more on each save.

**Mitigation**:
- The validator already walks every widget's config to check link URLs (ADR 10). The id check runs in the same walk.

## Tests

- A block's `anchor` is written as its element `id` in every renderer.
- Two equal ids, between blocks or between a block and an anchor widget, are refused with both paths.
- A link to a missing `#id` saves, with a warning that lists the existing ids. `#` and `#top` give no warning.
- A partial edit that removes an anchored block warns about the links left pointing at it.
- The anchors endpoint lists block and widget anchors with their paths.
- A translated version keeps the source's anchors.

## Implementation notes

- **Warnings:** the `warnings` key is in the response only when there are warnings.
- **Duplicate ids:** the error is on the second occurrence. The message names the first occurrence's path.
- **Widget anchors:** an anchor widget's `config.id` counts as an id, both for uniqueness and as a link target.
- **Migration:** this ADR adds one, `2026_12_12_100000_lpb_block_anchors`. On MongoDB, the blocks validator accepts `anchor`; run `lpb:install-mongo` again to update it.
