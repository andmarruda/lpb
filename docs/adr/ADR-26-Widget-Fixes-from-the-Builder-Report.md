# ADR 26: Widget Fixes from the Builder Report

**Status**: Accepted

**Date**: 2026-12-12

**Author**: Anderson Arruda

**Amends**: ADR 10 (widget definitions), ADR 14 (scrollytelling widget), ADR 23 (structured data of offers)

## Context

AproveitaJá's builder report (2026-12-09, updated to 2026-12-12) lists widget bugs found while Claude built client pages through MCP. Each one cost a workaround: a second widget, a style the agent could not reach, or a page that read badly on a phone.

| # | Widget | Issue |
|---|---|---|
| 5 | heading | A `font-family` set on the node does not apply. The node's styles go on the widget's wrapper, and `.lpb-heading` sets the heading font on the inner `h1`–`h6` |
| 6 | text | Links inside rich text show in the browser's default blue, whatever the section's colors |
| 21 | scrollytelling | With `layout: side` on a phone, the text card is fixed white at 88% opacity. The section's white text on it is unreadable. In the reported page the two columns did not stack either: the text column was about 90 px wide |
| 22 | price-table, price-list | "12x R$ 99" becomes `"price": "99"` in the page's `Offer` data, though the full price is about R$ 1,188 |
| 24 | price-table | The card body is transparent. On a dark section its text takes the section's light color over the white header |
| 25 | button, icon-list, icon-box | A `background` style paints the wrapper, not the button. Only `--lpb-color-primary` recolors the button or the icons, and nothing says so |
| 27, 30 | animated-headline | Its `h1`/`h2` keeps the browser's own size: 2em of the widget's `font-size`, so 30 px shows 60 px. A `font-size` in a `mobile` variant does not reach it either |
| 28 | social-icons | No icons: each link shows the network's first two letters ("In" for Instagram reads as LinkedIn), as 8 px text in a 22 px target |
| 31 | animated-headline | With `typing`, the cursor sits at the right edge of the widest word, far from a short one |
| 32 | image-box, icon-box | Only the title is a link (22 px tall on a phone). The card is not clickable |

Two bugs share a cause, #5 and #27/30. A node's styles apply to the widget's wrapper (`.lpb-w-{name}`), but the inner element sets its own font or size, which wins.

## Decision

### 1. Typography goes on the wrapper; the inner element inherits (#5, #27, #30)

For every widget whose main element is a heading or text (`heading`, `animated-headline`, `text-path`, the titles of `icon-box`/`image-box`/`call-to-action`/`price-table`):

- the default font moves to the wrapper, at zero specificity: `:where(.lpb-w-heading) { font-family: var(--lpb-font-heading) }`;
- the inner element uses `font: inherit` for family, size, weight and line height. `.lpb-heading` and `.lpb-animated-headline` get `font-size: 1em`.

A node's `font-family`, `font-size` and their breakpoint variants then apply as written. The tag (`h1`, `h2`) stays for meaning and outline only. AproveitaJá already ships this rule for `heading` in its own CSS (`.lpb-heading{font-size:1em}` with per-tag sizes on the wrapper). lpb adopts it, and the per-tag default sizes stay as `:where` rules, so a node size always wins.

### 2. Links in rich text (#6)

```css
.lpb-rich-text a { color: var(--lpb-link-color, currentColor); text-decoration: underline; text-underline-offset: .15em; }
```

The default is the color of the text around the link, underlined: readable on any section. A host or a node can set `--lpb-link-color`. Hovered and visited links keep that color.

### 3. Scrollytelling text card (#21)

- The card takes its own pair of colors: `--lpb-scrolly-card-bg`, default `color-mix(in srgb, var(--lpb-color-background) 88%, transparent)`, and `--lpb-scrolly-card-color`, default `var(--lpb-color-text)`. The background and its text always match, whatever the section's colors.
- The phone layout stacks text over the media in **every** mode (`vertical`, `horizontal`, and with no JavaScript). The reported page kept two columns, so a mode-specific rule overrides the 767 px rule. The fix starts by reproducing it at 390 px in each mode.

### 4. Price data apart from the price text (#22)

`price-table` gains an optional `offer_price` (a number) and `offer_currency` (ISO 4217). So does each item of `price-list`. The shown `price` text does not change. When `offer_price` is set, the `Offer` in structured data uses it (ADR 23), instead of parsing the text:

```json
{ "price": "12x R$ 99", "offer_price": 1188, "offer_currency": "BRL" }
```

Without it, parsing stays as today, with one change: text with an installment marker (`12x`, `x de`, `/mês`, `per month`) gives no `price`. A wrong price is worse than none.

### 5. Price-table card surface (#24)

`.lpb-price-table` gets `background: var(--lpb-color-background)` and `color: var(--lpb-color-text)`. The header keeps `--lpb-color-surface`. The card reads the same on a light or a dark section.

### 6. Each widget states the color variables it reads (#25)

Widget definitions (ADR 10) gain `variables`: the CSS custom properties the widget reads, each with what it colors.

```json
"variables": [
  { "name": "--lpb-color-primary", "label": "Button background" },
  { "name": "--lpb-color-primary-contrast", "label": "Button text" }
]
```

lpb's editor API returns them with the definition, so a host's widget list (AproveitaJá's `list_widgets`) shows them. A node's styles may set the variables its widget declares. The values are validated like colors (`#hex`, `rgb()`, `hsl()` or `{"$var": token}`). So one button can be recolored without changing the theme. Other custom properties stay refused, as today.

### 7. Animated headline cursor (#31)

With `typing`, only the active word takes space: the inactive words are absolutely positioned inside the words box. The box is as wide as the active word, and the cursor (`::after` on the active word) sits right after its text. `fade` and `slide` keep the widest-word box, so the line does not jump.

### 8. Social icons (#28)

- An inline SVG icon for every network in the `network` enum, from the same icon set as the `icon` widget, so there is no new dependency. `aria-label` keeps the network's name. The two-letter text is removed.
- Each link is at least 44 × 44 px (WCAG 2.5.5). The icon size is a setting, default 24 px.
- A network the icon set lacks falls back to a generic link icon, never letters.

### 9. Whole-card links (#32)

When `link` is set on `icon-box` or `image-box`, the title's link stretches over the card (`.lpb-box__title a::after { content: ""; position: absolute; inset: 0 }`, with the card `position: relative`). There is one link in the accessibility tree, the title, as before. Links inside the description stay above the stretched link (`position: relative; z-index: 1`).

## Alternatives considered

- **Moving node styles from the wrapper to the inner element.** That would change how every stored style applies, for every widget. Inheriting fixes the same bugs without moving anything.
- **A free `css` field per node.** That reopens the CSS injection that style validation closed (ADR 10). Declared variables give the same control within a known list.

## Consequences

**Positive**:
- The workarounds in the showcase pages can go: separate link widgets, labelled buttons in place of social icons, a smaller font set to get the right size.
- Offer data matches what the business charges.

**Negative**:
- Pages that relied on a headline at 2em of its widget's size will render smaller.

**Mitigation**:
- The changelog names the change. A page that wants the old size sets the font size it wants on the node, which now works.

## Tests

- A node `font-family` and `font-size`, with a `mobile` variant, reach `heading`, `animated-headline` and the box titles in every renderer.
- A link in rich text takes the surrounding color, underlined. `--lpb-link-color` overrides it.
- Scrollytelling `side` at 390 px stacks in every mode. Card text and background come from the card's variables.
- `offer_price` goes to the `Offer`. "12x R$ 99" without it gives no price.
- The price-table body has a background on a dark section.
- The widget definitions list `variables`. A node may set a declared variable, and an undeclared one is refused.
- The typing cursor sits after a short word.
- Every social network renders an SVG in a target of at least 44 px.
- Clicking anywhere on a linked box follows the link. A link in its description still works.
- Conformance: the five renderers give the same DOM for each fix.

## Implementation notes

- **§6 custom properties:** nodes could already set any `--custom` property, so nothing new is refused. This ADR only adds `variables` to widget definitions (`Library\Variables`, returned by `describe()`). The renderers now also accept custom property names with mixed case and `_`.
- **§3 scrollytelling:** the root cause was CSS specificity. The phone rule used one class and the desktop rules used two. The phone rule now uses the same two-class selectors.
- **§8 social icons:** `size` is the icon size, and its default is now 24 (it was 32). The tap target is at least 44 px.
- **§4 offer price:** only PHP uses it, for JSON-LD offers.
