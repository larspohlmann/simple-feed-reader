# Trending badge: the 24h tab's story count — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The sidebar's Trending badge shows how many stories the reader sees in Trending's 24h tab, opened or not, instead of the stories of the sidebar's window they have not opened.

**Architecture:** `TrendingStories` counts the Day window's ranked stories that keep at least one row the reader can see, the very filter `StoryCardSource::buildCards()` applies, so badge and 24h page cannot disagree. A new `GET /api/trending/count` replaces `/api/trending/unopened`; the frontend's `TrendingUnopenedStore` becomes a window-less `TrendingCountStore` holding a number. The Trending page header's count pill is unchanged: each tab shows its own story count (`ListHeadingService.countByKind.trending`), which on the 24h tab now equals the badge.

**Tech Stack:** Symfony 8.1 / PHP 8.5, Doctrine DBAL; Angular 20 signals, Jest, Playwright.

**Spec:** GitHub issue #3075 (body + Lars's ruling in this session: "Simplify it. Show the absolute number of trending stories i can see in the 24h tab"; the header pill of both Trending tabs keeps showing that tab's own count).

## Global Constraints

- The badge window is always `TrendingWindow::Day`; no `window` parameter on the new endpoint.
- Response shape: `{"stories": <int>}`. Route `GET /api/trending/count`, name `api_trending_count`.
- Trending switched off: `0`, and no query runs (as `tallyUnopened` does today, D39).
- Visibility = `EntryListRepository::rowsByIdsForUser()` rows and their duplicates, the same input `rowsByEntryId()` uses. No `enrichContent()` on the count path (it filters nothing).
- Opening a story or an article never reloads the badge; hiding a story, muting, network exclusions, subscription changes, boot and the poll still do.
- Every `unopened` / `Unopened` name in Trending code and tests goes (`recommendation-run-history.component.ts`'s "unopened month" is unrelated and stays).
- CLAUDE.md Clean Code rules apply; commits `feat(#3075): …` / `refactor(#3075): …`, no attribution lines.
- Gate cadence: per task, the tests named below + `composer cs`/`composer stan` on changed files, or the touched Jest specs in the container. No full legs.

## Review Focus

1. A story whose every entry the reader muted: left out of the 24h page, so it must not count — pinned in Task 1.
2. Badge vs 24h header pill drifting apart: pinned by Task 1's parity assertion (`count === count(forReader(Day)->cards)`) across every scenario that asserts the count.
3. A story only in the week: never counted, even when the sidebar links to the week — pinned in Task 1's controller test.
4. Reading an article must leave the badge alone (the old reload path in `entry-state-actions.service.ts`) — pinned in Task 2.
5. Account switch / Trending switch-off: badge back to 0 without a request — pinned in Task 2's store spec.

---

### Task 1: Backend — count the 24h tab's visible stories

**Files:**
- Modify: `backend/src/Service/Curation/Trending/TrendingStories.php` (replace `tallyUnopened`)
- Modify: `backend/src/Service/Curation/Trending/Model/ShownEntriesModel.php` (add `countStoriesAmong`)
- Delete: `backend/src/Service/Curation/Trending/Model/TrendingUnopenedModel.php`, `backend/src/Http/TrendingUnopenedJson.php`
- Create: `backend/src/Http/TrendingCountJson.php`
- Modify: `backend/src/Controller/Api/TrendingController.php` (`unopened` action → `count`)
- Rename: `backend/tests/Controller/Api/TrendingUnopenedControllerTest.php` → `TrendingCountControllerTest.php`
- Modify: `backend/tests/Controller/Api/TrendingHiddenControllerTest.php:41-42`, `backend/tests/Service/Curation/Trending/TrendingStoriesTest.php` (lines 192, 474, 538, 603, 610, 701), `backend/tests/Service/Curation/Trending/TrendingInclusionTest.php:59`, `backend/tests/Performance/Scenario/CountsScenarioTest.php:36`
- Test: `backend/tests/Service/Curation/Trending/Model/ShownEntriesModelTest.php` (create if absent)

**Interfaces:**
- Produces: `TrendingStories::countDayStories(User $user): int`; `ShownEntriesModel::countStoriesAmong(list<int> $visibleEntryIds): int`; `TrendingCountJson::from(int $stories): array{stories: int}`; `GET /api/trending/count` → `{"stories": int}`.

- [ ] **Step 1: Write the failing tests**

`ShownEntriesModelTest::testCountsTheStoriesWithAVisibleEntry`: `new ShownEntriesModel([1 => [10 => null, 11 => 'h'], 2 => [20 => null], 3 => [30 => null]])`, `countStoriesAmong([11, 30, 99])` === `2`; `countStoriesAmong([])` === `0`.

`TrendingCountControllerTest` (ENDPOINT `/api/trending/count`, `seedStories` unchanged — three qualifying Day stories, one of them viewed, one Week story):
- `testCountsTheStoriesOfTheDayOpenedOrNot`: `['stories' => 3]`.
- `testIgnoresAWindowParameter`: `?window=week` still `['stories' => 3]` (the old 422 test is deleted).
- `testCountsNothingWhenTheReaderSwitchedTrendingOff`: `['stories' => 0]`.
- `testOpeningAStoryLeavesTheCountAlone`: the card-led fixture of the old `testAStoryOnlyPostsCarryCountsUntilItsLeadIsOpened`; `['stories' => 1]` before and after `markViewed($user, $lead)`.

`TrendingStoriesTest`:
- Every `tallyUnopened($this->reader, TrendingWindow::Day)->unopened` becomes `countDayStories($this->reader)`, same expected value, and each such assertion is followed by `self::assertSame(<that value>, \count($this->storiesFor(TrendingWindow::Day)))` (parity with the 24h page).
- The `TrendingWindow::Week` tallies (lines 474, 538, 701) are deleted; their list assertions stay.
- New `testAStoryWhoseEveryEntryTheReaderMutedIsNeitherShownNorCounted`: two Day stories over three subscribed feeds; mute every entry of one with `muteEntry`/`persistMutedTerm` (as `testAnOlderMemberTheReaderMutedKeepsADayStoryOutOfTheWeek` does); `storiesFor(Day)` has 1 card and `countDayStories` === `1`.

`TrendingInclusionTest:59` and `TrendingHiddenControllerTest:41-42` move to the new method/endpoint with the same counts (`['stories' => 1]`). `CountsScenarioTest::testTrendingBadgePoll` calls `$stories->countDayStories($user)`.

- [ ] **Step 2: Run them to verify they fail**

Run: `cd backend && php bin/phpunit tests/Controller/Api/TrendingCountControllerTest.php tests/Service/Curation/Trending tests/Controller/Api/TrendingHiddenControllerTest.php`
Expected: FAIL — undefined method `countDayStories`/`countStoriesAmong`, 404 on `/api/trending/count`.

- [ ] **Step 3: Implement**

`countDayStories(User $user): int` returns `0` without a query when `isTrendingEnabled()` is false; otherwise ranks the Day window (`ranked()`), takes `shownEntriesByStory(Day, $storyIds)`, loads `rowsByIdsForUser($userId, $shown->entryIds())`, and returns `$shown->countStoriesAmong(<ids of those rows and their duplicates>)`. The "rows and their duplicates" flattening exists in `rowsByEntryId()`; share it (one private static over `list<EntryListRow>`) rather than writing it twice. `TrendingCountJson::from()` returns `['stories' => $stories]`. The controller action `count(#[CurrentUser] User $user): JsonResponse`. Delete the two `Unopened` classes.

- [ ] **Step 4: Run the tests and the gates on changed files**

Run: the Step 2 command, then `composer cs` and `composer stan` (warm cache), `composer md` on the touched `src` files.
Expected: all green; PHPMD clean for every touched `src` file.

- [ ] **Step 5: Commit**

```bash
git add -A backend
git commit -m "feat(#3075): the trending badge counts the stories the 24h tab shows"
```

### Task 2: Frontend — a window-less count store and badge

**Files:**
- Rename: `frontend/src/app/reader/trending/trending-unopened.store.ts` (+ `.spec.ts`) → `trending-count.store.ts` (+ `.spec.ts`)
- Rename: `frontend/src/testing/trending-unopened-testing.ts` → `trending-count-testing.ts`
- Modify: `trending.models.ts` (drop `TrendingUnopened`, add `TrendingCount { stories: number }`), `trending-window.ts` (drop `NO_TRENDING_UNOPENED`, `sameTrendingUnopened`), `trending-api.ts` (+ spec), `trending-hide-action.ts` (+ spec)
- Modify: `reader/shell/reader-shell.component.{ts,html}`, `shell/sidebar/sidebar.component.{ts,html}`, `shell/sidebar/sidebar-views.component.{ts,html}`, `shell/sidebar-counts-poll.service.ts`, `shell/reader-boot-loads.service.ts`, `shell/story-overlay.service.ts`, `shell/entry-state-actions.service.ts`, `state/network-exclusions.store.ts`, `feeds/manage/subscription-reload.service.ts`, `settings/muted-terms/muted-terms-section.component.ts`, and every spec in the `grep -rln unopened frontend/src` list
- Modify: `frontend/e2e/sidebar-views-groups.spec.ts:73-74`

**Interfaces:**
- Consumes: Task 1's `GET /api/trending/count` → `{"stories": int}`.
- Produces: `TrendingApi.count(): Observable<TrendingCount>`; `TrendingCountStore` with `readonly stories: Signal<number>` (an `accountSignal<number>(0)`), `load(): void`, `reloadIfStale(): void`; inputs `trendingStories = input(0)` on `SidebarComponent` and `SidebarViewsComponent`; `stubTrendingCount()` / `provideTrendingCountStub()`.

- [ ] **Step 1: Write the failing specs**

`trending-count.store.spec.ts` (`describe('TrendingCountStore (#3075)')`, url `https://api.test/api/trending/count`, no `TrendingWindowService` provider):
- `asks nothing until it is loaded`: no request after `TestBed.tick()`, `stories()` === `0`.
- `loads the stories of the 24h tab`: `load()`, the request carries no `window` param, flush `{ stories: 3 }`, `stories()` === `3`.
- `asks again on a poll tick only once its answer is stale`: keep the existing case with `{ stories: n }`.
- `asks nothing and shows nothing while Trending is off`, and `clears on switch-off`: keep the existing switch cases, expecting `0`.
- The window-follow cases (D40) are deleted.

`trending-api.spec.ts`: `count()` GETs `/api/trending/count` with no params.
`entry-state-actions.service.spec.ts`: the case expecting a badge reload after a view becomes `viewing an entry leaves the trending badge alone` — `load` not called after the save.
`sidebar.component.spec.ts`: `trendingStories` `5` renders `.trending .count` "5"; `0` renders no `.count`.
Remaining specs: rename stubs/imports only.

- [ ] **Step 2: Run them to verify they fail**

Run: `docker compose exec -T frontend npx jest src/app/reader/trending src/app/reader/shell/entry-state-actions.service.spec.ts src/app/reader/shell/sidebar`
Expected: FAIL — module `trending-count.store` not found.

- [ ] **Step 3: Implement**

The store drops `TrendingWindowService`, the window-follow `effect`, the `answered` flag and the custom `equal`; it keeps `StaleGatedLoad`, `onIdentityChange` and `onTrendingSwitch`, and `load()` maps the response to `stories`. Remove the `trendingUnopened.load()` from `viewOptimistically`'s `onSaved` (and the injection if unused). Every other `load()`/`reloadIfStale()` call site keeps its call on the renamed store. The sidebar template reads `trendingStories()`. The e2e route stubs `/api/trending/count` with `{ stories: everyView ? 8 : 0 }`.

- [ ] **Step 4: Run the specs**

Run: the Step 2 command, then `docker compose exec -T frontend npx jest $(git diff --name-only -- 'frontend/src/**/*.spec.ts' | sed 's#^frontend/##')`.
Expected: PASS; `grep -rn -i unopened frontend/src frontend/e2e` returns only `recommendation-run-history.component.ts`.

- [ ] **Step 5: Commit**

```bash
git add -A frontend
git commit -m "feat(#3075): the sidebar shows the 24h tab's story count, whatever was opened"
```

### Before the PR (controller, once)

Final whole-branch review, `/simplify`, then the full gate set per CLAUDE.md, including `composer perf` (the badge poll now runs the list row query) and a live check: on the 24h tab, sidebar badge and header pill show the same number, and opening a story changes neither.
