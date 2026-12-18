# Article view: placeholders, then one fade-in (#3029)

## Intent

While an article loads, the page jumps as pieces arrive. Lars wants placeholders until the
page is put together, then the content in quickly, in one step. Success: nothing on the
first screen moves after the content appears.

What jumps today: the summary and table of contents appear above the body once decoration
is done; a lead image without a declared size and every body image (no size) push the text
down when they load; a spinner card covers the pane meanwhile.

## Goals, non-goals

- Goal: every article view (entry reader view and the link reader, both on
  `<app-article-page>`) shows placeholders under the title and byline until the first
  screen is settled, then fades it all in at once.
- Non-goal: images below the first screen. They load as the reader scrolls; scroll
  anchoring keeps the reader's place.
- Anti-goal: a long, photo-heavy article stuck on placeholders for seconds.

## Approaches

- **A. Hold until the first screen is settled (picked).** Fetched + `decorated` fired +
  every image within the first screen loaded or failed, capped at ~1.5 s; then fade.
- B. Hold until fetched and decorated only — images still pop in on the first screen; does
  not fix the jumping.
- C. Hold until every image has loaded — long articles wait for the cap every time.

## Design

- **Shown at once:** page bar, title, byline/meta line. The meta line's tail (related-articles
  and discussion links) is not: it fades in with the content (Lars, live check).
- **Behind the placeholders:** `pageHead` slot, summary, TOC, paywall/failure notices,
  lead image, body, `afterBody`, and the footer (categories, related articles, comments).
  They render as today (hidden, `opacity: 0`, `inert`, still laid out, so decoration and
  image measuring work) and fade in together in ~150 ms when settled.
- **Placeholders:** the `theme/_loading-pulse.scss` pulse, shaped like a typical article
  (Lars): a lead-image block, a paragraph of 4 lines (last ~70 %), one of 5 (last ~45 %), a
  subheading bar (~55 %, with the h2's space above), one of 4 (last ~80 %), in the body's own
  type metrics. The lead block (Lars): left out when the page knows, without an extra
  request, that there will be no lead (an entry without an image, a post, an entry without a
  page); at the image's ratio when known; 16:9 when nothing is known (the link reader).
  `ArticlePageSource.expectedLeadRatio` carries this. `aria-hidden`; the `<article>` keeps
  `aria-busy` until settled. No pulse under `prefers-reduced-motion`, and no fade either.
- **Settled** = the source is not loading (an entry's load includes a post's feed body), and
  (no body, or `decorated` fired for it), and the related articles know whether they show,
  and every `img` in the content region whose box is on the first screen (`bottom > 0`,
  `top < innerHeight`) has `complete` true or fired `load`/`error`; or 1.5 s after loading
  ended, whichever comes first. A failure with no body settles as soon as loading ends. A
  new page key (an article shown in place) starts over.
- **Spinner overlay:** gone for loading. It stays for `busy` (the link reader's mark save),
  which covers a page that is already shown.
- **Refetch** (refresh button, retry, reader-content swap that sets `loading`): back to
  placeholders and the same settle rule.
- Design-language doc: `<app-skeleton>`/`<app-spinner>` "Not for" lines updated — an
  article load shows the pulse placeholders, since its shape (title, image, text) is known.

## Calls left to the builder

- Whether the settle tracking lives in a small `Pass/`-style helper or the page component.
- How many text lines (enough to fill a phone's first screen).

## Framework check

**Installed:** Angular 20.3 — `animate.enter`/`animate.leave` only act on elements entering
or leaving the DOM; the content must stay in the DOM while hidden so it can be decorated and
measured, so a CSS transition on a host class does the fade. `IntersectionObserver` is not
needed for a one-shot check; `getBoundingClientRect` against the scroller does it. The
existing `loading-pulse` mixin is the placeholder style.
**Not installed:** none considered; a skeleton library would duplicate the pulse idiom.
