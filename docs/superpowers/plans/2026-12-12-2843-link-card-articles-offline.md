# #2843 Link-card articles offline Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The offline sync stores the reader articles behind Kept posts' link cards, and the reader serves them offline.

**Architecture:**
- The backend's signed-URL reader endpoint gains the `?for=offline` budget switch.
- A new IndexedDB store `linkArticles` holds one record per URL with owner entry ids.
- `ArticleDownload` adds link articles to its `articles` phase.
- `ReaderContentService` reads them back for `SignedUrl` targets through `OfflineReading`.

**Tech Stack:** Symfony 8.1 (PHP 8.5), Angular 20 signals, IndexedDB, Jest in the Docker `frontend` container, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-12-2843-link-card-articles-offline-design.md`

## Global Constraints

- `GET /api/reader?for=offline` uses the `offline_reader` limiter. Without `for`, it uses `reader`. Any other `for` value returns 400, with the same `MapQueryParameter` regexp `/^offline$/` and `validationFailedStatusCode: Response::HTTP_BAD_REQUEST` as `EntryReaderController`.
- IndexedDB `VERSION = 3`. The upgrade `oldVersion < 3` creates the `linkArticles` store, with `keyPath: 'url'`, and nothing else.
- Record shape: `OfflineLinkArticle { url: string; content: ReaderArticle; readerVersion: string | null; entryIds: number[] }`.
- The cards an entry links are `entry.linkCards`, plus each `entry.thread[i].linkCard` that is non-null, de-duplicated by `url`.
- Link articles download in the `articles` phase, after entry articles, through the same `readerQueue`, and each counts as one article in progress.
- Jest runs only inside the container. ESLint max-lines is 300 per file.

## Review Focus

1. **The same URL is linked by two Kept entries.** It is stored once with both ids, and unkeeping one entry keeps the record. Test in Task 2.
2. **An entry is unkept during the pass, after its link article was fetched.** Nothing is stored for it. Test in Task 3.
3. **A stored link article was written under an older reader version.** It is fetched again. Offline it is still served. Test in Tasks 3 and 4.
4. **Another account.** A stored link article is not served. Test in Task 4.
5. **"Delete offline copies".** It empties `linkArticles`. Test in Task 2.

---

### Task 1: The signed-URL reader endpoint takes `?for=offline`

**Files:**
- Modify: `backend/src/Controller/Api/SignedUrlReaderController.php`
- Test: `backend/tests/Controller/Api/SignedUrlReaderControllerTest.php`

Mirror `EntryReaderController`:
- Inject `#[Target] RateLimiterFactoryInterface $offlineReaderLimiter`.
- Add a `?string $for = null` query parameter, using the same `MapQueryParameter` options.
- Pick the limiter with the same ternary.

Reuse the `ReaderEndpointFixtures` helpers: `spendReaderBudget` and `spendOfflineReaderBudget`.

- [ ] **Step 1: Write the failing tests.**
  - `testOfflineReadUsesTheOfflineBudget`: with the reader budget spent, `for=offline` returns 200.
  - `testOfflineReadIsLimitedByItsOwnBudget`: with the offline budget spent, `for=offline` returns 429.
  - `testUnknownForIsABadRequest`: `for=other` returns 400.
  - `testPlainReadStillUsesTheReaderBudget`.
- [ ] **Step 2: Run them and expect FAIL.** `cd backend && php bin/phpunit tests/Controller/Api/SignedUrlReaderControllerTest.php`
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them and expect PASS.** Also run `composer cs` and `composer stan` on the changed files.
- [ ] **Step 5: Commit** `feat(#2843): the link reader takes the offline budget`

---

### Task 2: The `linkArticles` store

**Files:**
- Modify:
  - `frontend/src/app/offline/library/offline-database.ts`: VERSION 3, add the store.
  - `frontend/src/app/offline/library/offline-records.ts`: `OfflineLinkArticle`.
  - `frontend/src/app/offline/library/offline-library.service.ts`: methods below; `removeEntry` and `wipe` cover the store.
- Create, if the library file would pass 300 lines: `frontend/src/app/offline/library/link-articles.ts`, holding the store's read and write helpers, which the library delegates to.
- Tests: the matching specs.

**Interfaces, produced:**

```ts
OfflineLibrary.findLinkArticle(url: string): Promise<OfflineLinkArticle | null>;
OfflineLibrary.putLinkArticle(article: OfflineLinkArticle): Promise<void>;   // merges entryIds with a stored record
OfflineLibrary.addLinkArticleOwner(url: string, entryId: number): Promise<void>;
```

`removeEntry(entryId)` drops `entryId` from every link article and deletes records left with no ids. `wipe()` clears `linkArticles`.

- [ ] **Step 1: Write the failing tests.**
  - `stores and finds a link article`.
  - `merges owners when a second entry stores the same url`.
  - `adds an owner`.
  - `removing one owner keeps a shared link article`.
  - `removing the last owner deletes it`.
  - `wipe clears link articles`.
  - `upgrades a version 2 database and keeps its stores`: open v2, write an item, reopen as v3, and the item is still there.
- [ ] **Step 2: Run them and expect FAIL.** `docker compose exec -T frontend npx jest src/app/offline/library`
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them and expect PASS.**
- [ ] **Step 5: Commit** `feat(#2843): offline storage for link-card articles`

---

### Task 3: The sync downloads link-card articles

**Files:**
- Modify: `frontend/src/app/offline/articles/article-download.service.ts`
- Create: `frontend/src/app/offline/articles/linked-cards.ts`, exporting `linkedCards(entry: EntryDto): LinkCardDto[]`. It returns the de-duplicated cards with an `http(s)` URL and a non-empty `readerToken`.
- Test: `article-download.service.spec.ts` and `linked-cards.spec.ts`.

**Interfaces:**
- Consumes the Task 2 library methods.
- Consumes Task 1's endpoint: `GET {base}/api/reader` with `params: { url, token, for: 'offline' }`.

**Plan.** For each wanted entry and each of its `linkedCards`:
- A stored record that is current (`isCurrentArticle`) and already owned by the entry needs no action.
- A stored record that is current but not owned is claimed with `addLinkArticleOwner`, at plan time.
- Otherwise the card goes into the articles phase, unless it is known to be unextractable under the current reader version. Key that by URL, in its own map.
- Per URL, the fetch happens once per pass, even when several entries link it. All of those entries become owners.

The `articles` phase total is the entry articles plus the link-article fetches. The texts phase's `upcoming.articles` uses the same total.

**Store step:**
1. `readerQueue.next()`.
2. `sendWhileRateLimited(fetch)`.
3. On `status !== 'ok'`, remember the URL as unextractable and stop.
4. Re-check `pass.isStillWanted(id)` for each owner and keep only the owners still wanted.
5. Store only if any owner is left.

- [ ] **Step 1: Write the failing tests.**
  - `linkedCards`:
    - `takes post and thread cards`.
    - `drops duplicates`.
    - `drops cards without a token or with a non-http url`.
  - Download:
    - `stores the article behind a kept post's link card` (`for=offline`, and both url and token are sent).
    - `counts link articles in the articles phase`.
    - `fetches a url linked by two entries once and owns it for both`.
    - `claims a current stored link article without fetching`.
    - `refetches a link article from an older reader version`.
    - `does not store for an entry unkept during the fetch` (Review Focus 2).
    - `remembers an unextractable link for the session`.
    - `stops when the pass is interrupted`.
- [ ] **Step 2: Run them and expect FAIL.** `docker compose exec -T frontend npx jest src/app/offline/articles`
- [ ] **Step 3: Implement.** Keep `article-download.service.ts` under 300 lines. If it would pass that, move the link-article planning into a small `link-article-plan.ts` beside it.
- [ ] **Step 4: Run them and expect PASS.**
- [ ] **Step 5: Commit** `feat(#2843): the offline sync stores link-card articles`

---

### Task 4: The reader serves stored link articles

**Files:**
- Modify:
  - `frontend/src/app/offline/reading/offline-reading.service.ts`:
    - `findLinkArticle(url)`.
    - `updateLinkArticle(url, content)`: replaces the content and the version on an existing record, and does nothing when none is stored.
  - `frontend/src/app/reader/article/content/reader-content.service.ts`:
    - `findLocal` for a `SignedUrl` target asks `offlineReading.findLinkArticle(target.url)`.
    - `reload` of a `SignedUrl` with an ok result calls `updateLinkArticle`.
- Test: the matching specs.

**Read rules.** `findLinkArticle` follows `findArticle`:
- Readable only when `isOwnedByAccount()` passes.
- Served when it is current, or while the server cannot re-extract it. Reuse the private `isServable`, taking an `{ readerVersion }`.

- [ ] **Step 1: Write the failing tests.**
  - `serves a stored link article`.
  - `serves a stale link article while unreachable`.
  - `does not serve a stale link article while reachable`.
  - `does not serve another account's link article`.
  - `the reader opens a link card from the stored copy`: no HTTP call.
  - `a reload replaces the stored link article`.
- [ ] **Step 2: Run them and expect FAIL.** `docker compose exec -T frontend npx jest src/app/offline/reading src/app/reader/article/content`
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run them and expect PASS.**
- [ ] **Step 5: Commit** `feat(#2843): the reader opens stored link-card articles offline`
