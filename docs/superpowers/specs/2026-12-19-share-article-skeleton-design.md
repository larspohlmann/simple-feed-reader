# A shared page waits on an article skeleton (#3079)

## Intent

A page sent from outside the app — the bookmarklet, the Android share target, an `?open=` address —
lands on the plain reader route, so All items renders behind the "Send to reader" dialog, and flashes
again while `?open=` is fetched. Nothing about the list is relevant to what the user just did. The
screen should show the shape of what is coming: the article page, still loading.

## Goals

- While the address carries `share_url` or a non-empty `open` and no article is open, the shell shows
  a pending article layer: the article page's own loading placeholder (lead block and lines), empty
  title and nameplate.
- The real link page replaces it in place, with no second slide-in.
- It is there on the first render after sign-in, so All items never shows first.

## Non-goals

- Skipping the list load underneath. The list loads beneath as it does under any open article;
  holding it back would add state for little gain.
- A skeleton behind the add-feed dialog. "Find its feeds" promises no article.

## Approaches

1. **Pending article layer (picked).** A third layer kind in `ArticleLayers`, driven by the address.
   Covers the dialog and the `?open=` fetch, and hands over to the real layer by key.
2. **Dialog-only backdrop.** An opaque CDK backdrop painting the skeleton, owned by `ShareRequest`.
   Smallest, but All items still flashes during the `?open=` fetch after "Read the page". Rejected.

## Design

- `ArticleLayers` gains a `pending` layer kind. It is the whole stack when a page is on its way and
  the chain builds no layer. Depth 0, key `0` — the key the first page gets, link or entry — so the
  real layer takes over the same DOM.
- "On its way" is read off the two services that own the parameters, not the address alone:
  `ShareRequest.receive()` drops `share_url` before it opens the dialog. `ShareRequest.pending` is
  true while the address carries a share or its dialog is open; `UrlOpener.requesting` is true while
  the address has a non-empty `open`.
- The pending layer enters without the `article-enter` slide, and the page that takes over its place
  replays none. "Created still" is a fact about the overlay element, not the model: an
  `appEntersStill` directive marks its host once, at creation, and the class never changes for that
  element's life. Full-page: the `@for` keeps the element per key, so the real page inherits it.
  Split view: the pending page and a link page share one `.link-overlay` element, which survives
  the hand-over.
- A `PendingPageSource` implements `ArticlePageSource` and stays loading forever; `article-page` then
  draws its existing `article-placeholder`. No new artwork.
- It leaves when the address drops the parameter: Cancel, "Find its feeds" (`share_url` becomes
  `subscribe`), a shared text with no address (toast), a failed fetch.
- Back on the pending layer ends whatever is on its way: an entry the chain names but the list has
  not loaded (`closeEntry()`), else a share still waiting for the account
  (`ShareRequest.dropShare()`), else `open` (`UrlOpener.dropRequest()`, whose effect cleanup ends
  the fetch).
- Split view: the skeleton fills the reader pane; the list column stays as today.
- Narrow screens: the pending layer is a full-screen overlay like any article.

## Framework check

**Installed:** Angular signals (`computed`, `linkedSignal`) and the existing layer, placeholder and
query-parameter helpers (`injectQueryParameters`, `injectReplaceQueryParameters`);
using those.

**Not installed:** nothing applies — this is app-internal view state; no package would simplify it.

## Left to the builder

- The back label on the pending layer (it returns to the list).
