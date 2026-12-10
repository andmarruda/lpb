# ADR 23: Search and AI Discovery of Published Pages

**Status**: Accepted 2026-12-10

**Date**: 2026-12-10

**Author**: Anderson Arruda

**Builds on**: ADR 08 (draft and published content), ADR 10 (widget definitions), ADR 12 (frontend delivery), ADR 20 (still previews), ADR 22 (language versions)

## Context

lpb builds the final page, but a published page gives search engines, link previews and AI assistants very little to read:

- **The body is empty.** The shell sends `<div id="lpb-app"></div>` and the payload as JSON. The page is built in the browser. Crawlers that do not run JavaScript, which includes link preview bots (WhatsApp, Facebook, LinkedIn, Slack) and most AI crawlers, see no content at all.
- **The head is thin.** `<x-lpb::head>` writes only what `seo` holds. A page with no `seo` gets a `<title>` and `og:title`: no description, no image and no canonical. A shared link shows no preview.
- **There is no structured data.** lpb has no JSON-LD, so search engines and assistants cannot tell who publishes the page, what it offers or where it is.
- **There are no crawl files.** lpb does not produce `robots.txt`, `sitemap.xml`, `llms.txt` or a plain text version of a page.

lpb does not know who the publisher is: the business, its address, its social profiles. That data belongs to the host application. The host also decides how to treat crawlers, for example whether AI crawlers may read its sites. lpb must not make those decisions, but it must be able to produce the output from them, because it is the engine that generates the final page.

## Decision

lpb accepts generic inputs from the host and generates every artifact a crawler reads. The host fills the inputs; lpb never chooses their values.

### 1. Inputs from the host

Two new resolvers, set the same way as `Lpb::resolveLocaleUrlUsing` (ADR 22). Each receives the page record and may return null.

```php
Lpb::describePublisherUsing(fn (array $page): ?array => [...]);
Lpb::crawlerPolicyUsing(fn (?array $page): ?array => [...]);
```

**Publisher profile** (`Andmarruda\Lpb\Discovery\PublisherProfile`, validated like `SEO`). The fields follow schema.org, so lpb can write them as they are:

| Field | |
|---|---|
| `type` | a schema.org type, such as `Organization`, `LocalBusiness`, `Dentist` or `Restaurant`. lpb checks the format (`/^[A-Z][A-Za-z]+$/`), not a list |
| `name`, `description`, `site_name` | |
| `url`, `logo`, `image` | absolute URLs |
| `telephone`, `email` | |
| `address` | `street`, `locality`, `region`, `postal_code`, `country` |
| `geo` | `latitude`, `longitude` |
| `opening_hours` | list of `{ days: ["Mo", …], opens: "08:00", closes: "18:00" }` |
| `area_served` | list of place names |
| `same_as` | profile URLs (social networks, directories) |
| `price_range` | free text |

**Crawler policy** (`Andmarruda\Lpb\Discovery\CrawlerPolicy`):

```php
[
    'rules' => [
        ['user_agent' => '*', 'allow' => ['/'], 'disallow' => []],
        ['user_agent' => 'ExampleBot', 'allow' => [], 'disallow' => ['/']],
    ],
    'index' => true,     // false writes noindex on every page
    'llms' => true,      // false skips llms.txt and the markdown versions
]
```

Without a resolver, the policy allows everything and writes no extra rules. `CrawlerPolicy::KNOWN_AI_AGENTS` lists the user agents of the main AI crawlers, for the host's convenience. It only lists them and never applies them.

### 2. A complete head

`<x-lpb::head>` writes, in addition to what it writes today:

- **canonical**: `seo.canonical`, or else the page's URL from `LocaleUrls`;
- **description**: `seo.description`, or else the first 155 characters of the page's first paragraph, cut at a word;
- `og:site_name` from the profile, `og:image:width`, `og:image:height` and `og:image:alt`;
- `twitter:card`, `twitter:title`, `twitter:description` and `twitter:image`;
- `noindex` when the policy says `index: false`, and always on draft previews;
- the JSON-LD block (section 3);
- `<link rel="alternate" type="text/markdown">` to the page's markdown version (section 5), when the policy allows it.

What the host or the editor set explicitly in `seo` always wins over a derived value.

### 3. Structured data

The head writes one `<script type="application/ld+json">` with an `@graph`:

- `WebSite` and `WebPage`: name, url, `inLanguage`, description, `primaryImageOfPage`, and the language versions from ADR 22;
- the **publisher** from the profile, with `@type` as the host set it, linked as `publisher` of the `WebSite`;
- the **widgets' contributions**, gathered from the tree.

A widget definition may have a `structuredData(array $config, StructuredDataContext $context): ?array` method. The library gives it to:

| Widget | Output |
|---|---|
| `toggle`, `accordion` | `FAQPage` with one `Question` per item, when the page has at least two |
| `video` | `VideoObject`, only when name, thumbnail and upload date are all known |
| `price-table`, `price-list` | `Offer` items under the publisher's `makesOffer` |

lpb writes no `Review` or `AggregateRating` from testimonials. Search engines do not accept ratings a business publishes about itself. A host that has ratings from a real review source can add them through the extension point:

```php
Lpb::extendStructuredDataUsing(fn (array $graph, array $page): array => $graph);
```

The graph is part of the delivery payload (`structured_data`), cached with it by design version (ADR 12), so the head does not build it on every request.

### 4. Server-rendered body

The published HTML carries the page's markup inside `#lpb-app`. The frontend packages hydrate it instead of building it again.

- **The renderer stays in JavaScript.** `@andmarruda/lpb-core` already builds the page as a VNode tree (`renderPage`, `renderToString`). lpb-react, lpb-vue and the others render the same tree, so the server markup and the client markup match.
- **Each frontend package exports `prerender(payload, options): string`.** lpb-core renders plain widgets. lpb-react renders with `react-dom/server`, so the host's own React widgets render too. Vue, Svelte and Angular do the same with their server renderers.
- **The PHP side asks for the HTML through a contract**, `PrerendererInterface::render(array $payload): ?string`. lpb ships:
  - `NullPrerenderer`, the default, which keeps today's empty body;
  - `HttpPrerenderer`, which posts the payload to a Node render endpoint (`laravel-page-builder.prerender.url`). It has a timeout (default 3 s) and returns null on any failure. A failed render never blocks publishing; the page falls back to the empty body.
- **A new Blade directive**, `@lpbBody`, writes `<div id="lpb-app">…</div>` with the prerendered HTML when there is any, and the payload script. `lpb::shell` uses it.
- **Content hidden by interaction is in the markup.** Closed accordion panels, other tabs and later slides are in the HTML, hidden with `hidden` or CSS, not left out. The conformance package gets a check for this.
- **Scenes render at their still frame** (ADR 20), so the text of a scene is readable without JavaScript.

The prerendered HTML is cached with the payload, by revision and design version.

### 5. Markdown version of a page

`PageMarkdown::render(array $payload): string` turns a published page into clean markdown, in PHP, without the renderer:

- headings by level, paragraphs from rich text, lists, buttons and links as markdown links, image `alt` texts, FAQ items as question headings with their answers, prices as lines;
- a widget may have `toMarkdown(array $config): ?string`. Without it, lpb writes the widget's translatable text fields in order (ADR 22 already marks them);
- it uses the language version asked for.

It is what `llms-full.txt` and the per-page `.md` alternate are made of.

### 6. Crawl files

Generators that return text. The host decides where to serve or write them:

```php
Lpb::discovery()->robots(?array $page = null): string      // from the crawler policy, with the Sitemap line
Lpb::discovery()->sitemap(array $pages): string            // published pages and language versions, hreflang links, lastmod = published_at
Lpb::discovery()->llms(array $pages): string               // llms.txt: profile name and description, then one link per page with its description
Lpb::discovery()->llmsFull(array $pages): string           // every page's markdown, one after the other
```

When lpb serves pages itself (`routes.pages`), it can also serve `/robots.txt`, `/sitemap.xml`, `/llms.txt`, `/llms-full.txt` and `/{slug}.md`. This is behind `laravel-page-builder.discovery.routes` and is off by default, so it does not take over routes a host already has.

### 7. Share image

The image for `og:image` comes from, in order:

1. `seo.og_image`;
2. the host's resolver, `Lpb::shareImageUsing(fn (array $page): ?array => ['url' => …, 'width' => …, 'height' => …, 'alt' => …])`;
3. **a generated image**, when `laravel-page-builder.share_image.generate` is on: the still preview of ADR 20 takes the first viewport at 1200×630 and stores it as media in the `share` collection. It is made again on publish when the revision or the design version changed. It needs Chromium on the server, as still previews already do;
4. otherwise none, and the head writes `twitter:card` as `summary`.

## What lpb does not decide

- who the publisher is, or what type of business it is;
- which crawlers may read the pages, and whether AI crawlers may;
- whether a page is indexed (beyond `noindex` on draft previews);
- where crawl files are written or served on the host's domains;
- default texts or images.

## Alternatives considered

- **A PHP renderer for the body**: a second renderer of every widget, kept in step with the JavaScript one by hand. It would drift, and host widgets written in React could not render.
- **Prerender only for bots (dynamic rendering)**: serving different HTML to crawlers than to people is close to cloaking and search engines discourage it. Everyone gets the same HTML.
- **JSON-LD written by the frontend packages**: crawlers that do not run JavaScript would miss it. It belongs in the server-rendered head.
- **A fixed list of AI crawlers blocked or allowed by lpb**: that is a policy decision. lpb only offers the list.

## Consequences

- Published pages show their content to every crawler and link preview bot. The first paint no longer waits for JavaScript.
- Hosts that set no resolver get a better head (derived description, canonical, twitter tags, WebSite and WebPage data) and nothing else changes.
- Server rendering needs a Node process on the host. lpb works without one and falls back to today's behaviour.
- Widget authors can add structured data and markdown; widgets that do not still appear in the markdown through their translatable fields.
- The delivery payload grows by the structured data graph. Prerendered HTML is cached next to it.

## Tests

- `PublisherProfile` and `CrawlerPolicy`: validation, absolute URLs, unknown keys refused.
- Head: every new tag, explicit `seo` winning over derived values, `noindex` from the policy and on previews, escaping of JSON-LD (`</script>` in a text).
- Structured data: each library widget's output, FAQ only with two or more items, no review markup, the extension point.
- Prerender: conformance check that `prerender` markup equals the hydrated markup for every library widget in lpb-react, lpb-vue and lpb-core; hidden content present in the HTML; `HttpPrerenderer` falls back on timeout and on error.
- Markdown: each widget kind, language versions, fallback to translatable fields.
- Crawl files: robots from a policy, sitemap with hreflang and lastmod, llms.txt and llms-full.txt; discovery routes off by default.
- Share image: order of sources, regeneration only when the revision or design changed.

## Open questions

- Should `PageMarkdown` also be offered to the frontend packages, for hosts without PHP delivery? Not needed now.
- The `.md` alternate link and `llms.txt` are conventions, not standards. They cost little, and lpb follows them while they are in use.

## Implementation notes

- **The graph is built when the head renders, not stored in the payload.**
  The publisher profile can change without a publish (a new address, new
  hours), and a payload cached by revision would keep the old one. Building
  it is cheap: one pass over the tree.
- **The library's video widget adds nothing.** Its config has no title or
  upload date, which search engines require for `VideoObject`. A host that
  knows them can add the node through `extendStructuredDataUsing`.
- **Generated share images go through a capture contract**,
  `ShareImageCapturerInterface`, with `HttpShareImageCapturer` posting
  `{url, width, height}` to `share_image.capture_url`. The browser stays on
  the host's servers. Hosts that export pages elsewhere call
  `shareImages()->generate()` once the page is reachable; the listener on
  `PagePublished` is for pages lpb serves (`share_image.generate`).
- **A payload is a draft when it has no `revision_id`** (previews, live
  sessions): the head writes `noindex, nofollow` and no `.md` alternate.
- **`allPublished()` lists pages whose own language is published**, with
  each of their published language versions.
- **The frontend packages export `prerender` from a `/server` entry**
  (`@andmarruda/lpb-react/server`, `-vue/server`, `-svelte/server`) so client
  bundles do not carry the server renderers; `mountPage` hydrates. lpb-core
  exports `prerender` and `isPrerendered`. Angular uses the core renderer:
  its page component builds the DOM itself, so it replaces the markup on
  the client instead of hydrating it.
