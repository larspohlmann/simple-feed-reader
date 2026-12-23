# Match a term on chosen feeds when it is saved: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A muted term on chosen feeds hides its older posts when it is saved, instead of after several maintenance ticks.

**Architecture:** `MutedTermBackfill` keeps its id-span walk for terms on all feeds. A restricted term instead reads the next 500 candidates of its feeds in id order, so the stored mark resumes it. The controller runs that walk in the request for up to 10 seconds; the tick or the worker finishes what is left.

**Tech Stack:** PHP 8.5, Symfony 8.1, Doctrine ORM 3.6, PHPUnit.

**Spec:** https://github.com/larspohlmann/simple-feed-reader/issues/3210

## As built

The final review measured the batches over the whole id range on dev MySQL: 0.8 s on 20 large feeds, 7-11 s on 30, 35 s on 60, because each batch sorts all the feeds' posts again. So there is one walk for every term, reading the lowest 500 candidates (`BATCH_SIZE`) of the next id range through `findCandidates($slice, $limit)`. The range reaches the ceiling for a term on at most 20 chosen feeds (`WHOLE_RANGE_MAX_FEEDS`) and spans 2,000 ids (`ID_SPAN`) otherwise. Both start on save for a restricted term. `sweep()` clears the entity manager once, before its first slice. Where the tasks below differ, this paragraph holds.

## Global Constraints

- The time limit on save is **10 seconds**. The deadline is checked after a slice, as in `sweep()`.
- Terms on all feeds keep `ID_SPAN = 2000` and the background run. Restricted terms use `FEED_BATCH_SIZE = 500`.
- No new index, column or migration. Measured on dev MySQL: one feed 33 ms, 300 feeds (174,681 posts scanned) 2.1 s.
- `replaceSubscription()` stays in the background: it runs inside a sweep with its own budget.
- No frontend change: the page reloads its lists after each save and polls only while `backfilling` is true.
- During a task run only the named tests plus `composer cs` and `composer stan`; the full gates run once, before the PR.

## Review Focus

- Several chosen feeds whose ids interleave across a batch boundary: no post is skipped (Task 1).
- Exactly 500 candidates: the walk ends and the term stops saying "matching…" (Task 1).
- The time limit passes during the save: the term is stored, stays `backfilling`, and the next sweep finishes it (Task 2).
- A sweep holds the term's lock during the save: the save answers normally and leaves the work to the sweep (Task 2).
- Another process deletes the term between two slices: the walk ends without an error (Task 2).

---

### Task 1: A restricted term walks its own feeds' posts

**Files:**
- Modify: `backend/src/Repository/MutedTermCandidateRepository.php`, `backend/src/Service/Library/Mute/MutedTermBackfill.php`
- Test: `backend/tests/Service/Library/Mute/MutedTermBackfillTest.php`

**Interfaces:**
- Produces: `MutedTermCandidateRepository::findFirstCandidates(MutedTermSliceModel $slice, int $limit): list<MatchableEntryModel>`, the same rows as `findCandidates()`, lowest id first, at most `$limit`. Both share one private query builder.

- [ ] **Step 1: Write the failing tests.** Candidates are posts titled `(g+) …`; bulk ones are persisted as in `testMatchFeedsForUserWalksAFeedPastAFullBatch`.

  - `testARestrictedTermReachesAFarPostInOneSlice`: one post in the chosen feed, one at id `ID_SPAN * 50 + 1` through `persistEntryAtId()`, `startRestrictedBackfill()`, then `sweep($this->deadlineIn(-1))`. Assert both are muted, `$report->caughtUp` is true, and `$recorder->queriesMatching('order by e0_.id')` has count 1.
  - `testARestrictedTermResumesAcrossInterleavedFeeds`: two chosen feeds, `FEED_BATCH_SIZE + 2` candidates alternating between them. After `sweep(deadlineIn(-1))` assert `FEED_BATCH_SIZE` muted, the mark equals the id of the last candidate in that batch, and `isBackfilling()` is true. After `sweep(deadlineIn(60))` assert all are muted and `isBackfilling()` is false.
  - `testAFullLastBatchStillFinishesARestrictedTerm`: exactly `FEED_BATCH_SIZE` candidates and a ceiling at the last of them; one `sweep(deadlineIn(-1))` leaves `isBackfilling()` false.

- [ ] **Step 2: Run them.** `cd backend && php bin/phpunit tests/Service/Library/Mute/MutedTermBackfillTest.php`. Expected: the first two FAIL (the walk stops after 2,000 ids).

- [ ] **Step 3: Implement.** For a term with `feedIds !== null`, a slice asks `findFirstCandidates()` for everything between the mark and the ceiling. The mark moves to the ceiling when fewer than `FEED_BATCH_SIZE` rows came back, else to the last row's id. A term with no feed left still finishes in one slice. `findCandidates()` keeps serving terms on all feeds; drop whatever it no longer needs.

- [ ] **Step 4: Keep `testAChangeBetweenTwoSlicesCountsForBoth` honest.** Its first slice now finishes the walk. Give the dropped feed more than `FEED_BATCH_SIZE` candidates so the change really falls between two slices, and assert `isBackfilling()` is true before the change.

- [ ] **Step 5: Run the file again (PASS), then `composer cs` and `composer stan`.**

- [ ] **Step 6: Commit.** `perf(#3210): walk only the chosen feeds of a muted term`

### Task 2: Saving a restricted term matches it at once

**Files:**
- Modify: `backend/src/Repository/MutedTermRepository.php`, `backend/src/Service/Library/Mute/MutedTermBackfill.php`, `backend/src/Controller/Api/MutedTermController.php`
- Test: `backend/tests/Service/Library/Mute/MutedTermBackfillTest.php`, `backend/tests/Controller/Api/MutedTermControllerTest.php`

**Interfaces:**
- Consumes: Task 1's walk.
- Produces: `MutedTermRepository::findStored(int $termId): ?MutedTerm`, a query with `Query::HINT_REFRESH`, so a managed term takes the stored values and a deleted one gives null.
- Produces: `MutedTermBackfill::matchChosenFeedsNow(MutedTerm $term): void`, with `public const int SAVE_SECONDS = 10`. It does nothing for a term on all feeds.

- [ ] **Step 1: Write the failing service tests.**

  - `testMatchingNowFinishesARestrictedTermAndKeepsTheUnitOfWork`: after the call the post is muted, `$term->isBackfilling()` is false on the same instance, and `$this->entityManager->contains()` is true for the term and for its user.
  - `testMatchingNowLeavesATermOnAllFeedsToTheSweep`: nothing muted, `isBackfilling()` true.
  - `testMatchingNowStopsAtItsTimeLimit`: `FEED_BATCH_SIZE + 1` candidates and an `onFlush` listener calling `$this->clock->sleep(MutedTermBackfill::SAVE_SECONDS)`. Assert `FEED_BATCH_SIZE` muted and `isBackfilling()` true; a following `sweep(deadlineIn(60))` mutes the last one.
  - `testMatchingNowRunsAnotherSliceWithinItsTimeLimit`: the same with `sleep(SAVE_SECONDS - 1)`; all are muted in one call.
  - `testMatchingNowGivesWayToARunningSlice`: hold `MutedTermLock::buildName($termId)`; the call returns, nothing is muted, `isBackfilling()` stays true.
  - `testATermDeletedBetweenTwoSlicesEndsTheWalk`: `FEED_BATCH_SIZE + 1` candidates; after the first slice's flush delete the row with DBAL. The call returns without an exception.

- [ ] **Step 2: Write the failing API tests.**

  - `testARestrictedTermIsMatchedWhenItIsAdded`: subscribe, persist a `(g+)` post in the feed, POST with `allFeeds: false` and its subscription id. Assert 201, `backfilling` false, `mutedCount` 1.
  - `testAnAddedFeedIsMatchedWhenItIsSaved`: PATCH a restricted term with a second feed holding a `(g+)` post. Assert `backfilling` false and `mutedCount` 2.
  - `testCreateListAndDelete` stays as it is: a term on all feeds still answers `backfilling: true`, `mutedCount: 0`.

- [ ] **Step 3: Run both files.** Expected: the new tests FAIL, `matchChosenFeedsNow` undefined.

- [ ] **Step 4: Implement.** A slice loads its term through `findStored()` under the lock and no longer calls `EntityManager::clear()`, which would detach the caller's term and user. `create()` and `changeFeeds()` call `matchChosenFeedsNow($term)` right after the editor, then read `countHiddenByTermForUser()`; `create()` answers with that count instead of 0.

- [ ] **Step 5: Run both files plus `tests/Service/Library/Mute`, `tests/Service/Operations/Worker/BackfillMutedTermsTest.php` and `tests/Service/Operations/Maintenance/MaintenanceSweep/MutedTermsTickSweepTest.php` (PASS), then `composer cs`, `composer stan` and `composer md`.** Update an existing assertion only where it pinned "restricted terms wait for the sweep".

- [ ] **Step 6: Commit.** `feat(#3210): match a term on chosen feeds when it is saved`

### Before the PR

Whole-branch review, `/simplify`, then the backend gates once, started concurrently: cs, stan, md, tramp, both test legs, `infection:diff` (not beside the native SQLite leg), `composer perf`, PhpStorm lint. No frontend gates: nothing there changes.
