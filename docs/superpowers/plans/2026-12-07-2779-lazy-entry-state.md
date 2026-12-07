# Lazy Per-User Entry State Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** List rows render from content and read state alone; favorite, kept, liked, shared, labels, saved-search pills, social state, Lemmy vote and the counts arrive afterwards from `POST /api/entries/state`, with the controls dimmed, disabled and `aria-busy` until they do.

**Architecture:**
- **Backend:** a new state endpoint reuses `EntryListRepository::findCompletionRowsForUser`, where the subscription join is the access gate, and `EntryListRowEnricher`. `EntryJson` splits its row in two: the list row (content plus read state) and the state row (per-user). Every list-shaped endpoint emits the list row; the detail endpoint keeps both.
- **Frontend:** list rows are stripped of the state keys when they enter `EntryRowCache`. An `EntryStatesLoader` fetches the state for each landed page and merges it through the cache, which keeps last-known state across reloads and never lets a late response overwrite a toggle on the wire. A per-row `stateLoaded` flag drives a busy input on the controls.

**Tech Stack:** Symfony 8.1 / PHP 8.5, PHPUnit 12, Angular 20 (signals), Jest, Playwright.

**Spec:** GitHub issue #2779 (body plus the "Decided 2026-12-07" section), epic #2776 (design-revision comment). The rulings below come from the design session of 2026-12-07.

## Global Constraints

- **State keys** (moving out of list rows, into the state row): `isFavorite`, `isKept`, `isLiked`, `isShared`, `savedSearches`, `labels`, `social`, `myVote`, `score`, `likeCount`, `commentCount`.
- **Staying in list rows:** all content, `isHidden`, `isViewed`, `subscriptionId`, `source`, `poster`, `duplicates`, `foldedShares`, `discussionUrl`, `discussionHomeUrl`, `comments`, `community`, `pending`.
  - `pending` stays because the completion poll and sighted previews start from it, and moving it breaks `/complete`.
  - `community` stays so a Lemmy row can reserve its vote pill before state lands.
- **`POST /api/entries/state`**
  - Body: `{ids: list<int>}`, with `MAX_IDS = 300` (a page of 100 plus its duplicates and folded shares).
  - Response: `{states: list<EntryStateRow>}`, one per visible id. An id the user may not see is omitted, never an error.
  - JSON in, `application/problem+json` out. Bearer auth, no CSRF. It must work for the iOS client.
- **Same shape everywhere:** every list-shaped endpoint emits list rows without state keys: main list (all views, muted, For you), search, saved searches (both), your stream, trending story entries, and `/api/trending` articles and shares. `GET /api/entries/{id}` keeps the full row (list row plus state). `/complete` is unchanged.
- **No Redis in this branch;** the shape is identical with or without it.
- **Frontend controls:** until a row's state is loaded, favorite, keep, label, like and vote controls are dimmed, disabled and `aria-busy="true"`.
  - On failure, retry once, then enable with the last-known state (neutral for a fresh row).
  - A state response never overwrites a field whose patch is on the wire (`InFlightPatches.onTheWire`, `InFlightLabelChanges`).
  - A reload of a row already loaded keeps its last-known state and is not dimmed again.
- Hex colours and ad-hoc `px` are banned outside the theme. Dimming uses an existing opacity token or the `.ib:disabled` idiom (docs/design-language.md); no pulse.
- Every Jest command runs in the Docker `frontend` container. Backend per task: the touched tests, plus `composer cs`/`composer stan` on changed files. Full gates once before the PR (CLAUDE.md "Testing").
- Commits: `feat(#2779): lower-case summary` or `refactor(#2779): …`, with no attribution.

## Review Focus

1. **A toggle made in the article view while the list's state request is in flight:** the late state response must not revert it. Test in Task 3 (`adoptStates` skips `onTheWire` fields and pending label changes).
2. **Page 2 appended while page 1's state is still loading:** both pages end up loaded, and page 1's late answer does not dim page 2. Test in Task 3 (the loader is per id set, not per list).
3. **Account switch with a state request on the wire:** the response is dropped. Test in Task 3.
4. **A state request for ids the user cannot see** (unsubscribed feed, a foreign id): they are omitted, with no 404 and no leak. Test in Task 1.
5. **A Lemmy row before its state lands:** the vote pill is already present (dimmed), so the row doesn't jump when the score arrives. Test in Task 4.

---

### Task 1: `POST /api/entries/state`

**Files:**
- Create: `backend/src/Dto/Entry/EntryStatesRequest.php`
- Create: `backend/src/Controller/Api/EntryStatesController.php` (route `#[Route('/api/entries/state', name: 'api_entries_states', methods: ['POST'])]`)
- Create: `backend/src/Service/Library/EntryList/EntryStates.php`
- Create: `backend/src/Http/EntryStatesJson.php`
- Modify: `backend/src/Http/EntryJson.php` to add `stateRow()`. Task 2 removes the same keys from `listRow()`.
- Test: `backend/tests/Controller/Api/EntryStatesControllerTest.php`, `backend/tests/Http/EntryJsonTest.php`

**Interfaces:**
- Produces:
  - `EntryStatesRequest { public const int MAX_IDS = 300; /** @param list<int> $ids */ public array $ids }`, validated like `CompleteEntriesRequest`: `Assert\Count(min: 1, max: self::MAX_IDS)` and `Assert\All([Type('integer'), Positive()])`.
  - `EntryStates::findForUser(int $userId, list<int> $entryIds): list<EntryListRow>`, which is `findCompletionRowsForUser` then `EntryListRowEnricher::enrich`.
  - `EntryJson::stateRow(EntryListRow $row): EntryStateRow`, keyed exactly `id` plus the state keys from Global Constraints, with the same values `listRow()` produces today. Add a phpstan type `EntryStateRow` beside `EntryRow`.
  - `EntryStatesJson::from(list<EntryListRow>): array{states: list<EntryStateRow>}`

- [ ] **Step 1: Write the failing tests** in `EntryStatesControllerTest`:
  - `testReturnsTheStateOfEachVisibleEntry`: favorite one entry, keep another, label a third. POST their ids and expect 200 with `states` holding those three ids and `isFavorite`/`isKept`/`labels` as set.
  - `testOmitsEntriesOfFeedsTheUserIsNotSubscribedTo`: an entry of another user's feed plus an unknown id `999999`. Expect 200, with `states` holding only the visible id.
  - `testRejectsAnEmptyListAndMoreThanMaxIds`: `[]` and 301 ids. Expect 422 `validation_error`.
  - `testRequiresAuthentication`: expect 401.
  - `EntryJsonTest::testStateRowCarriesExactlyTheStateKeys`: `array_keys(stateRow($row))` equals `['id','isFavorite','isKept','isLiked','isShared','savedSearches','labels','social','myVote','score','likeCount','commentCount']`, in any order.
- [ ] **Step 2: Run** `cd backend && php bin/phpunit tests/Controller/Api/EntryStatesControllerTest.php tests/Http/EntryJsonTest.php`. Expect FAIL: 404 on the route and an undefined method.
- [ ] **Step 3: Implement.** The controller is thin: `#[CurrentUser] User`, `#[MapRequestPayload] EntryStatesRequest`, returning `new JsonResponse($this->statesJson->from($this->states->findForUser($user->requireId(), $request->ids)))`. HTTP statuses use `Response::HTTP_*` only.
- [ ] **Step 4: Run** the same command and expect PASS. Run `composer cs` and `composer stan` on the new files, and PhpStorm lint on them.
- [ ] **Step 5: Commit** `feat(#2779): read entries' per-user state in one call`

### Task 2: List rows drop the state keys

**Files:**
- Modify: `backend/src/Http/EntryJson.php`: `listRow()` emits no state key. `detail()` returns `listRow + stateRow + body`, so the detail is unchanged. `duplicates` and `foldedShares` recurse through `listRow`, so they lose the keys too. Update the phpstan `EntryRow` type.
- Modify: `backend/src/Service/Library/EntryList/EntryListRowEnricher.php`: add `enrichContent(list<EntryListRow> $rows, int $userId): list<EntryListRow>`, which skips the saved-search and label lookups (empty groupings). The list-shaped endpoints call it; the state endpoint and the detail keep `enrich()`. `ConnectedAccountStates` still runs in both, because `discussion` (a content field) depends on it.
- Modify the callers to use `enrichContent`: `EntryController`, `EntrySearchController`, `SavedSearchEntriesController`, `YourStreamEntriesController`, `TrendingStoryEntriesController`, `Service/Curation/Trending/TrendingStories.php:94`, `Service/Curation/Recommendation/Feed/ForYouFeed.php:48`, and the muted list path. Find each with `grep -rn "enricher->enrich\|->enrich(" backend/src`.
- Test: `EntryJsonTest`, `EntryPageTest`, `SearchPageTest`, `SavedSearchPageTest`, `TrendingJsonTest`, `RecommendationFeedJsonTest`, and the functional tests that read state keys off list rows (the backend map lists about 20: `EntryControllerTest`, `LabelControllerTest`, `EntryLikeControllerTest`, `EntryVoteControllerTest`, `SavedSearchControllerTest`, `EntrySharedTest`, `EntryLemmyTimelineTest`, `EntrySocialPostControllerTest`, `EntrySocialViewerControllerTest`, `EntryLabelControllerTest`, `SavedSearch*`, `TrendingStoryEntriesControllerTest`, and others). A test that asserted a state key on a list row now asserts it through `POST /api/entries/state`, or on the detail, keeping its intent.

- [ ] **Step 1: Write the failing tests:**
  - `EntryJsonTest::testListRowCarriesNoStateKey`: `array_intersect_key(listRow($row), array_flip(STATE_KEYS)) === []`, including inside `duplicates[0]` and `foldedShares[0]`.
  - `EntryJsonTest::testDetailStillCarriesTheState`: the detail has `isFavorite`, `labels` and `likeCount`.
  - `EntryControllerTest::testListRowsCarryNoPerUserState`: GET `/api/entries` and expect no row to have `isFavorite`, while `isHidden` and `isViewed` are present.
  - `TrendingJsonTest`: the article and its shares carry no state key.
- [ ] **Step 2: Run** them and expect FAIL.
- [ ] **Step 3: Implement** the `EntryJson` split and `enrichContent`, then move each failing functional assertion to the state endpoint or the detail.
- [ ] **Step 4: Run** `php bin/phpunit tests/Http tests/Controller/Api` and expect PASS. Run `composer cs`, `composer stan` and `composer md` on the touched `src` files.
- [ ] **Step 5: Commit** `feat(#2779): list rows leave per-user state to the state call`

### Task 3: Frontend fetches and merges the state

**Files:**
- Modify: `frontend/src/app/reader/models.ts`:
  - `export const ENTRY_STATE_KEYS = ['isFavorite','isKept','isLiked','isShared','savedSearches','labels','social','myVote','score','likeCount','commentCount'] as const;`
  - `export type EntryStateDto = Pick<EntryDto, (typeof ENTRY_STATE_KEYS)[number]> & { id: number };`
  - The list-row wire type is `Omit<EntryDto, (typeof ENTRY_STATE_KEYS)[number]>`.
  - `EntryDto` gains the client-only `stateLoaded: boolean`.
- Modify: `frontend/src/app/reader/reader-api.ts`: `entryStates(ids: readonly number[]): Observable<EntryStateDto[]>` (POST `/api/entries/state`, unwraps `states`).
- Modify: `frontend/src/app/reader/state/held-item.ts` and `entry-row-cache.ts`:
  - A list row entering the cache drops any state key it carries.
  - It takes the existing record's state fields and `stateLoaded` when the record exists, or neutral defaults with `stateLoaded: false` when it doesn't. Neutral defaults: false, `[]`, null, and 0 for the counts.
  - A detail response (`EntryBodyService`, `fetchUnlistedEntry`) writes with `stateLoaded: true`.
- Add `EntryRowCache.adoptStates(states: readonly EntryStateDto[], requested: readonly number[]): void`:
  - Sets each state field unless `inFlight.onTheWire(id, field)` or a label change is pending for that row (`labels`).
  - Sets `stateLoaded: true`.
  - Marks requested ids missing from `states` as loaded with what they have.
- Add `EntryRowCache.settleStates(ids: readonly number[]): void`, which sets `stateLoaded: true` with no other change (failure after the retry).
- Create: `frontend/src/app/reader/state/entry-states-loader.ts`, `@Injectable({providedIn: 'root'}) EntryStatesLoader`:
  - `load(ids: readonly number[]): void` requests only ids with `stateLoaded === false` or never requested, in chunks of 300.
  - It retries once, then calls `settleStates`.
  - It drops responses after an identity change (`core/auth/session-identity`, `onIdentityChange`).
- Modify: `frontend/src/app/reader/state/entries.store.ts`: after `rows.cached(page.items)` in `load()` and `loadMore()`, call `loader.load(heldIds)`, where `heldIds` are the `HeldItem.ids` of the new page (rows, duplicates, folded shares, story articles). Do the same where trending pages land (`trending-page.ts` / its store).
- Modify: `frontend/src/testing/entry-testing.ts`: `anEntry` sets `stateLoaded: true`. Add `anEntryState(overrides)`.
- Modify: `frontend/src/app/settings/muted-terms/muted-terms-api.ts`: `MutedPostDto` drops `social`; the muted list shows the network from the feed (`entryNetwork` already falls back).
- Test: `entry-row-cache.spec.ts`, `entry-states-loader.spec.ts`, `entries.store.spec.ts`, `reader-api.spec.ts`

- [ ] **Step 1: Write the failing specs:**
  - `entry-row-cache.spec.ts`:
    - `strips state keys from a list row and starts it unloaded`: cache a row whose wire carries `isFavorite: true`; expect `isFavorite === false` and `stateLoaded === false`.
    - `keeps last-known state on a reload`: adopt state `{isFavorite: true}`, re-cache the same row, and expect `isFavorite === true` and `stateLoaded === true`.
    - `adoptStates never overwrites a field on the wire`: start a favorite toggle (`saveState` still pending), adopt `{isFavorite: false}`, and expect `isFavorite === true`.
    - `adoptStates skips labels while a label change is pending`.
    - `adoptStates marks requested ids missing from the answer as loaded`.
  - `entry-states-loader.spec.ts`:
    - `requests each unloaded id once, in chunks of 300`: 650 ids give 3 calls of 300, 300 and 50.
    - `retries once, then settles`: two errors give two calls, then `settleStates` with those ids.
    - `drops an answer that lands after an identity change`.
    - `a late page-1 answer does not touch page-2 rows`: loaders for ids A and B run, A's answer lands after B's, and both end loaded with their own values.
  - `entries.store.spec.ts`: `fetches state for a landed page and for an appended page`, where the ids include a duplicate's id.
  - `reader-api.spec.ts`: `entryStates POSTs ids and unwraps states`.
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/reader/state src/app/reader/reader-api.spec.ts` and expect FAIL.
- [ ] **Step 3: Implement** as specified above.
- [ ] **Step 4: Run** the same command and expect PASS. Then run the specs of every file whose types changed (`docker compose exec -T frontend npx tsc -p tsconfig.spec.json --noEmit` must be clean).
- [ ] **Step 5: Commit** `feat(#2779): load per-user state after the rows render`

### Task 4: Controls wait for the state

**Files:**
- Modify: `frontend/src/app/shared/flag-toggle/flag-toggle.directive.ts`: an input `appFlagToggleBusy: boolean` that, when true, sets `disabled`, `aria-busy="true"` and the class `.busy`. Style it in `styles/_flag-toggle.scss` with the `.ib:disabled` opacity idiom.
- Modify the templates to pass `!entry().stateLoaded`:
  - `entry-actions.component.html`: favorite, keep, label button and like slot.
  - `entry-corner-flags.component.html`.
  - `reader-view.component.html`: keep and favorite.
  - `entry-like.component`: input `busy`, which disables, sets `aria-busy` and dims.
  - `vote-pill.component`: input `busy`, inert and dimmed arrows, using the existing inert style.
- Modify `list/entry-meta/entry-meta.component.html`: the vote pill shows when `entry().community !== null || entry().score !== null`, busy while the state isn't loaded. The comment bubble waits for `stateLoaded`, rendering nothing before it.
- Modify `docs/design-language.md`: one short entry under the loading idioms, "controls whose state loads after the row: dimmed, disabled, aria-busy until it lands; no pulse".
- Test: `flag-toggle.directive.spec.ts` (new or existing), `entry-actions.component.spec.ts`, `entry-like.component.spec.ts`, `vote-pill.component.spec.ts`, `entry-meta.component.spec.ts`

- [ ] **Step 1: Write the failing specs:**
  - `entry-actions`: `favorite and keep are disabled and aria-busy until state loads`. With `stateLoaded: false`, the buttons have `disabled` and `aria-busy="true"`, and a click does not call `actions.favorite`. With `true`, they are enabled and have no `aria-busy`.
  - `entry-like`: `busy disables the like button`.
  - `entry-meta`: `a Lemmy row shows a busy vote pill before its state lands` (`community` set, `score: null`, `stateLoaded: false` gives a pill that is present and busy).
  - `entry-meta`: `no comment bubble before state lands`.
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/reader/entry src/app/reader/list/entry-meta src/app/reader/vote-pill src/app/shared/flag-toggle` and expect FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the same command and expect PASS.
- [ ] **Step 5: Commit** `feat(#2779): dim per-user controls until their state lands`

### Task 5: e2e stubs follow the new shape

**Files:**
- Modify: `frontend/e2e/support/reader.ts`: add `stubEntryStates(page: Page, entries: readonly EntryDto[]): Promise<void>`, which routes `POST **/api/entries/state` and answers `{states}` with the state keys of the given entries for the requested ids. `stubOneArticle` and the other helpers that stub list rows (`e2e/support/icon-rows.ts`: `stubMagazine`, `stubArticle`) call it with the entries they serve.
- Modify: each Playwright spec that serves list rows through its own route and asserts a state-driven control or pill (the frontend map lists them: `social-counts`, `social-replies`, `icons-follow-text-size`, `icon-lead-slots`, `like-glyph-size`, `classic-theme`, `magazine-airy-style`, `magazine-thumb-meta-row`, `row-meta-below-image`, `trending-story-title`, `saved-searches-combined`, `saved-search-layout`, `magazine-compact-actions-flush`, `corner-cluster-mobile`, `link-card-reader`, `crosspost-composer`, `muted-terms`): call `stubEntryStates` alongside its list stub.

- [ ] **Step 1:** With the Docker stack up from this checkout, run `cd frontend && npm run e2e` and record the failing specs, all from missing state.
- [ ] **Step 2:** Add `stubEntryStates` and wire it into the helpers and specs above.
- [ ] **Step 3:** Run `npm run e2e` and expect all specs to pass. Every failure gets fixed, whether or not it looks related (CLAUDE.md, failing e2e).
- [ ] **Step 4: Commit** `test(#2779): e2e stubs answer the state call`
