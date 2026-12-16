# Favorite and Keep for any page in the reader (#3000)

Status: approved by Lars 2026-12-16, the rename included.

## Intent

Every page read in the reader can be a favourite or kept, also one that belongs to no feed: a link card's page, or a page
opened by address (#2999). It has to work for every user and stay small.

## Approaches

- (Picked) **Marking a page makes it a normal saved article** in the user's own saved feed (`SavedFeeds`, #1666). Lists,
  search, labels, backup and offline mode already know such articles.
- Marks on link pages without an article: lists, search, offline and backup would each need a second path.
- A separate "Saved pages" feed: one more feed in the sidebar for little gain.

## Behaviour

- The link reader has Keep and Favorite, in the place and look of the article reader's. They need the loaded page and a
  connection.
- Pressing one saves the page, sets that mark, and shows the saved article in place of the link page, at the same reading
  position. Back leads where it led before.
- Opening a link whose address is already an article in one of the user's feeds, the saved one included, shows that
  article. Not when that article is already open beneath the link: its card keeps opening the page.
- Marking such an address marks that article; no copy is made.
- Removing both marks deletes the saved article, as for every saved one (`SavedPostDiscard`).
- "Saved from feeds" becomes "Saved articles" (de "Gespeicherte Artikel", fr "Articles enregistrés",
  es "Artículos guardados").

## Design

**Backend**

- `POST /api/reader/save` with `{url, token, mark}`, `mark` being `favorite` or `kept`, answers `{entryId}`. The token is
  checked as for `POST /api/reader`: another user's link is a 404. It spends the reader budget.
- A new module `Service/Library/SavedPage` finds the user's article for the address or creates one, then sets the mark
  through `EntryStateUpdater`.
- The created entry holds the address as opened, the title, byline, excerpt, extracted text, language and lead image; its
  `SavedEntryOrigin` the site name and icon. A page that cannot be extracted is not saved and answers a problem.
- An AI summary the user has for the link moves to the article.
- A site icon found while reading an article of a saved feed is never remembered for other users, since its address can
  be private.

**Frontend**

- The link reader asks `POST /api/reader/open` beside loading the page and swaps to the article it names. A failed ask
  leaves the link page.
- `RelatedTrail` replaces the link stop by the article's, so back and the browser history keep no dead step.

## Not built

- Two tabs saving the same page at the same moment: the second gets an error, and pressing again works.
- The text is stored when saved and not refreshed later.

## Framework check

**Installed:** `symfony/validator` and `#[MapRequestPayload]` for the request, `symfony/rate-limiter` through the existing
reader limiter, the Angular router through `RelatedTrail`. **Not installed:** nothing applies; the feature reuses the
saved feeds.

## iOS client

Bearer token, JSON in, problem+json out, one request that names its result. Nothing browser-bound.
