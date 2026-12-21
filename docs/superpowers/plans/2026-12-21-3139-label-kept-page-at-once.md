# Label a page right after keeping it: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** After Keep or Favorite on a page in the link reader, the saved article shows quickly, at the same place, with its toolbar and corner buttons (the label button among them) in view.

**Architecture:** The article layer gets a way to be seated at a position that its hide-on-scroll logic does not read as scrolling. The client hands the link page's cached text to the saved entry before swapping to it. On the server a decorator remembers the last page each user opened, and only saving reads it.

**Tech Stack:** Angular 22 signals, RxJS, Jest, Playwright; Symfony 8.1, `symfony/cache`, PHPUnit.

**Spec:** GitHub issue #3139 (`gh issue view 3139`).

## Framework check

**Installed:** `symfony/cache` pool and `#[AsDecorator]` for the remembered page; the existing IndexedDB reader cache and RxJS for the hand-over. **Not installed:** nothing applies.

## Global Constraints

- The loading overlay of #3007 stays.
- Reloading an article (`POST /api/reader`) always fetches the page; only saving may reuse an extraction.
- A remembered page belongs to one user: never served to another. One page per user, for 3600 seconds.
- Only an ok extraction is remembered.
- A cache is a decorator behind the interface its consumers use; callers do not know it exists.
- CLAUDE.md binds: Clean Code naming, no comment unless a future reader would get the code wrong without it, one line each.
- Per task run only the tests covering the touched code, and cs/stan on changed files. Jest runs only as `docker compose exec -T frontend …`.
- Never stop, restart or recreate a container. Playwright needs a scratch config outside the repo without `globalSetup`.
- Foreground commands only. Commits: `type(#3139): lower-case summary`, no attribution lines.

## Review Focus

- The content is still short when the position is put back, so the browser clamps it, then it grows: the toolbar stays in view (Task 1).
- The user scrolls down after the position was put back: the toolbar hides as before (Task 1).
- The browser store is missing, blocked or slow: the swap still happens, within 2 seconds, and the article loads as today (Task 2).
- The user already had an article of this address with its own cached text: that text is not overwritten (Task 2).
- The user opens page A, then page B, and keeps A: A's text is saved, not B's (Task 3).

---

### Task 1: Putting the reading position back leaves the toolbar in view

**Files:**
- Modify: `frontend/src/app/reader/article/article-layer/article-layer.component.ts`
- Modify: `frontend/src/app/reader/article/reading/article-scroll-restore.service.ts`
- Modify: `frontend/src/app/reader/article/article-page/article-page.component.ts` (the `restore.connect` call)
- Test: the `.spec.ts` beside each of the first two

**Interfaces:**
- Produces: `ArticleLayerComponent.seatAt(top: number): void`; in the restore service `export interface SeatedLayer { readonly scroller: Signal<ScrollHost | undefined>; seatAt(top: number): void }` and `connect(layer: Signal<SeatedLayer | undefined>): void`.

- [ ] **Step 1: Write the failing layer tests** (full screen, using the spec's `scrollTo`/`goFullscreen`)
  - `keeps the toolbar and the corner actions when seated at a remembered position (#3139)`: `layer.seatAt(400)`, dispatch `scroll`; `.bar` and `.corner-actions` lack `hidden`, the scroller's `scrollTop` is 400.
  - `keeps the toolbar when a clamped seat is repeated on grown content (#3139)`: the scroller clamps to 200 on the first `seatAt(400)`, not on the second, with a `scroll` event after each; `.bar` lacks `hidden`.
  - `still retracts the toolbar when the user scrolls on from a seat (#3139)`: `seatAt(400)`, then `scrollTo(500)`; `.bar` has `hidden`.
- [ ] **Step 2: Run them, see them fail** — `docker compose exec -T frontend npx jest src/app/reader/article/article-layer`
- [ ] **Step 3: Implement `seatAt`** — set the scroller's `scrollTop`, then take the value read back from it as `lastToolbarScrollTop`. Nothing when there is no scroller.
- [ ] **Step 4: Make the restore seat the layer** — both writes of `scroller.scrollTop` in `startRestore` go through `layer.seatAt(pending.top)`; adapt the spec's `connect` call to a `SeatedLayer` and assert `seatAt` was called with 640.
- [ ] **Step 5: Run both specs and `article-page.component.spec.ts`** — all pass.
- [ ] **Step 6: Commit** — `fix(#3139): putting the reading position back leaves the toolbar in view`

### Task 2: The saved article opens with the text already on screen

**Files:**
- Modify: `frontend/src/app/reader/article/content/reader-content.service.ts`
- Modify: `frontend/src/app/reader/shell/page-article-swap.service.ts`
- Test: the `.spec.ts` beside each
- Create: `frontend/e2e/keep-linked-page.spec.ts`

**Interfaces:**
- Consumes: Task 1's behaviour, in the e2e spec.
- Produces: `ReaderContentService.handToEntry(target: SignedUrl, entryId: number): Observable<void>`; emits once, never errors, answers within `CACHE_WAIT_MS`.

- [ ] **Step 1: Write the failing `handToEntry` tests**
  - `hands a link page's text to the entry saved from it`: `cacheGet` answers `ARTICLE` for the `url:` key and null for 12; `cachePut` called with `(12, ARTICLE)`.
  - `leaves the text an entry already has`: `cacheGet` answers for both keys; `cachePut` not called.
  - `hands nothing over when the page is not stored`: `cachePut` not called, still emits.
  - `does not hold the swap back when the store hangs`: `cacheGet` never resolves; emits after 2000 ms of fake time.
  - `hands nothing to another account`: `userId` changes while `cacheGet` is pending; `cachePut` not called.
- [ ] **Step 2: Run, see them fail** — `docker compose exec -T frontend npx jest src/app/reader/article/content/reader-content`
- [ ] **Step 3: Implement `handToEntry`** — reuse `findLocal` for the link's copy. A rejected store also just emits.
- [ ] **Step 4: Write the failing swap tests** — provide a `ReaderContentService` stub whose `handToEntry` returns a `Subject<void>`.
  - `waits for the page's text before showing the saved article`: after `saved` and `held` answered, `replaceTop` is not called and `saving()` is still set; after the hand-over emits, `replaceTop` is called with `ARTICLE`. `handToEntry` got `(LINK, 12)`.
  - Existing saving tests get a stub that emits at once.
- [ ] **Step 5: Implement in `savePage`** — hold the entry and hand the text over at the same time, go on when both answered. `showArticleOf` stays as it is.
- [ ] **Step 6: Run both specs** — all pass.
- [ ] **Step 7: Write the e2e spec** at `{ width: 390, height: 844 }` with all routes stubbed through `e2e/support/reader`: open a link card's long page, scroll down several hundred px, press Keep in the corner. Expect `app-reader-view` with the page's text, the scroll position within 2 px of where it was, the label button in `.corner-actions` visible without scrolling, and no request to `/api/entries/*/reader`. The browser cache stores only with an account id from `/api/me` and a `Reader-Version` response header, so the stubs must send both.
- [ ] **Step 8: Run it** with a scratch config (see Global Constraints), then once more with Task 1's `seatAt` replaced by a plain `scrollTop` write to see it fail; restore the code.
- [ ] **Step 9: Commit** — `feat(#3139): a saved page opens with the text already on screen`

### Task 3: Saving reuses the page the user just opened

**Files:**
- Move: `backend/src/Service/Content/LinkCard/LinkArticleReader.php` → `…/LinkCard/LinkArticleReader/LinkArticleReader.php` (its test moves alike)
- Create: `…/LinkCard/LinkArticleReader/LinkArticleReaderInterface.php`, `…/LinkCard/LinkArticleReader/CachedLinkArticleReader.php`
- Modify: `backend/config/services.yaml` (interface alias), `backend/config/packages/cache.yaml` (pool `opened_article.cache`, filesystem, `default_lifetime: 3600`; array adapter under `when@test`)
- Modify: `backend/src/Controller/Api/SignedUrlReaderController.php`, `backend/src/Service/Library/SavedPage/SavedPages.php`
- Test: `backend/tests/Service/Content/LinkCard/LinkArticleReader/CachedLinkArticleReaderTest.php`, `backend/tests/Controller/Api/SavePageControllerTest.php`

**Interfaces:**
- Produces:
  - `LinkArticleReaderInterface::extract(User $user, string $url): ExtractionResultModel`: always reads the page.
  - `LinkArticleReaderInterface::extractRecent(User $user, string $url): ExtractionResultModel`: may answer with what `extract()` read for this user a short time ago. The uncached reader's just extracts.

- [ ] **Step 1: Move the class, add the interface and `extractRecent`**; controller and `SavedPages` depend on the interface, `SavedPages` calls `extractRecent`, the controller keeps `extract`.
- [ ] **Step 2: Write the failing decorator tests** (`ArrayAdapter`, a counting inner reader)
  - `testAPageJustOpenedIsNotReadAgain`: `extract` then `extractRecent`, same user and URL: inner read once, results equal (`publishedAt` and `preview` included).
  - `testOpeningAlwaysReadsThePage`: `extract` twice: inner read twice, and `extractRecent` answers the second result.
  - `testAnotherUsersPageIsNeverAnswered`, `testAnotherAddressIsRead` (open A, open B, `extractRecent` A gives A's own text), `testAFailedReadIsNotRemembered`, `testAnotherReaderVersionReadsAgain`.
- [ ] **Step 3: Implement `CachedLinkArticleReader`** — `#[AsDecorator(LinkArticleReader::class)]`, constructor `(LinkArticleReaderInterface $inner, CacheItemPoolInterface $openedArticles, string $readerVersion)` with `ReaderOutputVersionPass::PARAMETER`, as `ReaderVersionHeaderListener` injects it. One item per user; the key carries the user id and the reader version, so a release that changes the model never reads an old one. The item holds the opened URL and the result, and answers only for exactly that URL.
- [ ] **Step 4: Write the functional tests** in `SavePageControllerTest`. The array pool is reset between requests, so these two put a `FilesystemAdapter` over a temporary directory in its place and remove the directory afterwards.
  - `testKeepingAPageJustOpenedReadsItOnce`: `POST /api/reader`, then save: `extractor->calls` has one item, and the saved entry holds the text.
  - `testReloadingAPageReadsItAgain`: `POST /api/reader` twice: two calls.
- [ ] **Step 5: Run** `php bin/phpunit` on the decorator test, `LinkArticleReaderTest`, `SavePageControllerTest`, `SignedUrlReaderControllerTest`, `ReaderOutputVersionPassTest`; `composer cs` and `composer stan` (after `bin/console cache:warmup`), `composer md`. All pass.
- [ ] **Step 6: Commit** — `feat(#3139): saving a page reuses what opening it read`
