# Image lightbox (#2710)

## Intent

Pictures in an article are often shown smaller than they are, and the reader has no way to look closer.
Clicking a picture opens it large over a dimmed page, with its caption underneath. The reader can zoom in
and step to the article's other pictures without closing it. When the source offers the picture in several
sizes, the lightbox shows the size that suits the screen.

## Goals

- Clicking (tapping) a content picture in an article body opens it in a lightbox over a dimmed backdrop.
- The caption shows below the image.
- Prev/next buttons sit as overlays on the left and right edges and step through the pictures of that
  article body, in document order. Swipe and the ←/→ keys do the same.
- Pinch, double-tap and wheel/trackpad zoom, with panning while zoomed.
- The lightbox loads the version whose resolution best fits the screen width × pixel density, chosen from
  every version the source offered.
- It covers every article view: feed content, reader view and the link reader (`?link=`).
- Images in social posts in the article view open it too (Lars, 2026-12-02): the post's own media, quoted
  posts, thread replies and comments — every `app-post-media` image in the article view. Not in the
  list/magazine view (Lars, 2026-12-02): there a tap keeps opening the article.

## Non-goals

- Versions for slideshow slides: they reach the client as a single URL.
- Link-card thumbnails, and every image in the list/magazine view, post media included.
- GIFs and videos in post media: they keep their own players.
- Backfilling existing entries. Entries stored before this change have one URL per picture, so their
  lightbox shows that URL (or the linked full-size file, below). Unreleased data needs no migration.
- Changing how pictures load inline in the article body.

## Anti-goals

- No regression in the inline article: an image keeps the `src` it gets today, and the `reader-fill`
  decision stays the same. A lightbox that changes how the article itself renders has failed.
- No XSS or mixed-scheme hole: a version URL crosses `EntrySanitizer` only as absolute `http`/`https`.
- No hijacked links: a picture that links to another page still follows that link.
- No browser-only input that breaks the iOS-client constraint. The extra versions travel in the body HTML
  as plain attributes, and a native client can read them the same way.

## Approaches

Lightbox:

- **Own component on CDK Dialog.** Matches the existing dialogs and adds no dependency, but pinch-zoom and
  pan with momentum are a lot of gesture code to write and test. Rejected once Lars asked for pinch-zoom.
- **PhotoSwipe 5 (picked by Lars).** MIT-licensed, no dependencies. It brings pinch/double-tap/wheel zoom,
  pan, swipe, edge arrows, Escape, focus return, and its own `srcset` handling. The cost is one dependency
  and its stylesheet, which we restyle with tokens.
- **GLightbox and similar.** Weaker zoom, and no better fit than PhotoSwipe.

Picking the version:

- **The browser picks (chosen).** The lightbox hands PhotoSwipe the version list as `srcset`. The browser
  then fetches the right one for the screen and DPR, and fetches again after a resize or rotation.
- **TypeScript picks one URL** from `innerWidth × devicePixelRatio`. Rejected because it duplicates what
  the browser already does and handles a resize worse.

Backend: let the versions survive (chosen). In the reader view `LazyImageSources` already moves the widest
`srcset` candidate into `src` when the current `src` carries a width in its URL, so there the gain is the
cases it skips and `<picture>` sources. Feed content gains most: ingestion drops `srcset` entirely and keeps
whatever `src` the feed gives.

## Design

### Backend: carry the versions

Today `LazyImageSources` (reader view) flattens a `<picture>` to its `<img>`, adopting the widest `<source>`
rendition whose `media` the 1280px desktop viewport admits, and moves an `<img srcset>`'s widest candidate
into `src` when `src` is measurably narrower. `EntrySanitizer` then drops `srcset`. Feed content goes from the
parser through `FeedBodyHtml::fromBody` straight into `EntrySanitizer` (`IngestedEntryFactory`), never parsed
into a DOM and never base-resolved; relative media URLs are dropped.

- Every `<img>` that had candidates keeps them in **`data-srcset`**: the union of its own
  `srcset`/`data-srcset`/`data-lazy-srcset` and, inside a `<picture>`, the `w`-described candidates of every
  `<source>` whose `type` is a format browsers render (skip unknown types). Duplicates are removed by URL.
  `src` stays exactly as it is today.
  - Why `data-srcset` and not `srcset`: a real `srcset` on the inline image would let the browser choose a
    different inline rendition, and it changes `naturalWidth`, which drives `reader-fill`. That breaks the
    first anti-goal.
- `EntrySanitizer` allows `data-srcset` on `img` through a custom attribute sanitizer. The sanitizer parses
  the list with the existing `Srcset` support, keeps only absolute `http`/`https` candidates with a `w` or
  `x` descriptor, and rebuilds the string. If nothing usable is left, the attribute is dropped. Relative
  candidates are resolved against the same base URL as `src` wherever the pipeline resolves `src`. Where it
  doesn't resolve them, they are dropped, never passed through.
- Feed content needs a **new** step before `EntrySanitizer` in ingestion: parse the body, build each
  `<img>`'s `data-srcset` by the same rules (shared code with the reader step), resolving relative candidates
  against the entry URL. `src` handling stays as it is. Slideshow slides are out of scope: `SlideshowMarkup`
  builds them from a single URL, and they open in the lightbox at that URL.

### Frontend: the gallery

- A lightbox service, mounted from `ArticleBodyService.render` and released in `releaseRender` like
  `slideshows.mount` (not inside the stateless `decorateArticle`), owns the gallery. It builds the list
  **when a picture is clicked**, so lazy images are never missing and the counter is right:
  - the article's **lead image** first (Lars, 2026-12-02). It is drawn by `article-page` outside the
    body (`img.lead-image`, `appProxiedImage`), so the article page hands it to the service; it opens at
    its URL with the entry's `imageRenditions` (#1330) as `srcset` when the lead is `entry.imageUrl`, with no
    caption, and clicking it opens the lightbox too;
  - then every body image in document order, except one that has loaded, was not marked `reader-fill`
    and has no `data-srcset` version at least half the column wide (an icon or logo); every slide image
    of a slideshow figure;
  - an image not loaded yet gets a placeholder size from its `width`/`height` attributes (else 4:3 at the
    column width) and a slide refresh (`refreshSlideContent`) once it loads; if it then proves small it stays in this
    open's gallery and drops out of the next;
  - not images inside an `<a>` whose `href` points to a page. An `<a>` whose `href` is itself an image file
    (by extension: jpg, jpeg, png, webp, avif, gif) counts as a lightbox picture. When the image has no
    `data-srcset`, that file is the slide's `src` (dimensions from the inline aspect ratio, corrected with
    `updateSize` once loaded); when it has one, the `srcset` wins and the link is ignored, since a
    descriptor-less candidate cannot sit in a `w` list.
- **Social post media:** each `app-post-media` block is its own gallery of its still images, in order
  (GIFs and videos are skipped). A slide is the medium's `url` with its declared `width`/`height` (placeholder
  plus `updateSize` when missing); its caption is the medium's `alt`, since on a post it is the author's
  description, not a file name. Clicking a post image opens the lightbox and does not open or toggle
  anything underneath (`stopPropagation`, like the video slot). The same lightbox service serves both
  kinds of gallery; only one lightbox is open at a time.
- An image that only showed through the image proxy (`ImageProxyService`, `blob:` src) opens from the bytes
  the proxy already fetched (its own object URL, revoked on close), without versions: the host already
  refused direct loads, and PhotoSwipe cannot send the Bearer header `/api/image-proxy` needs.
- Each picture becomes one PhotoSwipe slide:
  - `src`: the inline `src`; `srcset`: `data-srcset`;
  - `width`/`height`: PhotoSwipe needs them before opening. Take the aspect ratio from the inline image's
    `naturalWidth`/`naturalHeight`, and the width from the widest `w` candidate (else `naturalWidth`). Then
    the zoom range reaches the largest version without upscaling a small one past its real pixels.
  - `alt`: the image's `alt`;
  - caption: a slideshow slide's own caption (its `<li>`'s caption element, a link kept clickable), else
    the slideshow's `<figcaption>` title; for any other image the enclosing `<figure>`'s `<figcaption>`;
    else `title`; else nothing. `alt`
    is not shown as a caption, because it describes the image rather than captioning it, and it is often a
    file name.
- Clicking a lightbox picture opens PhotoSwipe at that index and calls `preventDefault()` (it also cancels
  the full-size-file link). The cursor is `zoom-in` on those images. Keyboard: lightbox pictures get
  `tabindex="0"` and `role="button"` with an "Enlarge image" label, and Enter/Space opens them.
- The lightbox is created lazily: PhotoSwipe is dynamically `import()`ed on the first open, so it isn't
  in the initial bundle. It is torn down in `releaseRender` together with the other per-render resources,
  and an open lightbox closes when the article changes.

### Look

- Backdrop: a dimmed scrim from tokens (new `--lightbox-scrim`, near-opaque black in both themes; the
  picture's colours are its own, as with `--media-scrim`).
- Caption: a custom PhotoSwipe UI element placed **directly below the image's displayed bounds**,
  re-positioned on PhotoSwipe's `change`/`zoomPanUpdate`/`resize` events. It is hidden while zoomed past
  fit. PhotoSwipe's `paddingFn` reserves the caption's measured height at the bottom, so a tall image
  is fitted above it; only a caption taller than a third of the viewport (phone landscape) gets no room
  and sits at the bottom of the viewport over a scrim gradient. Text uses `--on-media-scrim`, at most 3 lines, scrolling if longer.
- Prev/next: PhotoSwipe's arrow buttons, vertically centred on the left and right edges, restyled to the
  app's icon buttons on a translucent round scrim. They are hidden with a single picture and on the
  first/last picture (no wrap-around). Close button top right, plus Escape, plus a tap on the backdrop.
  A counter ("2 / 5") sits top left.
- PhotoSwipe's stylesheet is imported once globally (`@use`d from `styles.scss`, the repo's convention, #85). Overrides live in
  `src/styles/` using tokens, so Stylelint covers them.
- The labels (close, previous, next, zoom, enlarge image, counter) are translated in every locale,
  fr/es included.

### Testing

- Backend: `EntrySanitizer` keeps a valid `data-srcset`, rebuilds a mixed one with only http/https
  candidates, and drops `javascript:`/`data:`/relative leftovers. `LazyImageSources` writes the merged
  `<picture>` and `srcset` versions into `data-srcset` and leaves `src` untouched (pin that the existing
  `src` tests still pass unchanged). Ingestion carries feed `srcset` over.
- Frontend (Jest): the collector picks fill images and slides, skips page links and small images, takes an
  image-file link as a version, and builds the caption from figcaption → title. The click handler opens at
  the right index. `releaseRender` destroys an open lightbox.
- Playwright smoke with a stubbed article (it owns its data): open, caption below the image, next/prev,
  Escape closes, focus returns to the image.
- Live check on desktop and the iPhone (safaridriver): pinch-zoom, swipe, caption placement.

## Left to the builder

- Where exactly relative `srcset` candidates get resolved in the reader and ingestion pipelines.
- The exact PhotoSwipe option set and how the custom caption element is registered.
- Icon choice for the arrows (from the existing icon set).
