# Saved-search entries out of For you and Your stream — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An entry held by one of the reader's saved searches never becomes a For you candidate and is never written into the reader's `your_stream_entry`.

**Architecture:** Two candidate builders gain an exclusion; no read path changes. For you: a `NOT EXISTS` in `RecommendationCandidateRepository::poolScope()`. Your stream: `YourStreamSourceRepository::findCandidates()` removes, per entry, the accounts whose saved search holds it.

**Tech Stack:** PHP 8.5, Symfony 8.1, Doctrine ORM DQL, PHPUnit 12; MySQL and SQLite.

**Spec:** `docs/superpowers/specs/2026-12-10-2819-saved-search-entries-out-of-curation-design.md`

## Global Constraints

- A hit is a `saved_search_entry` row whose `saved_search.user_id` is the reader; no saved-searches inclusion scope is consulted.
- Exclusion only where candidates are built: `RecommendationCandidateRepository::forIds()`/`span()`, `YourStreamSourceRepository::findNewestEntries()`/`findEntries()`, and every list, count and mark-all-read read stay untouched.
- No migration, no backfill: `idx_saved_search_entry_entry (entry_id)` already exists.
- Queries stay in `src/Repository`; CLAUDE.md naming (`find…` for lookups), no comments unless a reader would get the code wrong.
- Gate cadence per task: the named tests + `composer cs`/`composer stan` on changed files. Foreground commands only, no background shells or sleep loops.

## Review Focus

- **Another user's saved search holds the entry** → it stays a candidate for this reader. Pinned in Task 1 and Task 2.
- **Two accounts share a feed, one holds the entry** → the other account still matches. Pinned in Task 2.
- **Duplicate copies, only the lowest-id copy held** → the pool still offers the other copy (collapse picks among eligible copies). Pinned in Task 1.
- **A resumed For you run whose snapshot holds an entry that joined a saved search afterwards** → it stays (`forIds` unchanged). Pinned in Task 1.
- **An entry held for every account carrying it** → no candidate, the mark still advances past it. Pinned in Task 2 (sweep test).

---

### Task 1: For you candidate pool skips the reader's saved-search hits

**Files:**
- Modify: `backend/src/Repository/RecommendationCandidateRepository.php` (`poolScope()`)
- Create test: `backend/tests/Repository/SavedSearchForYouPoolTest.php` (extends `App\Tests\DbTestCase`; set-up modelled on `tests/Repository/ForYouExclusionReadsTest.php`: a `User`, subscribed feeds, entries with recent effective dates)

**Interfaces:**
- Produces: nothing public; `newestPool(int $userId, \DateTimeImmutable $since, int $poolSize): list<TitledEntry>` keeps its signature.

- [ ] **Step 1: Write the failing tests** — a test helper `hold(User $user, Entry $entry): void` persists `new SavedSearch($user, 'term', false)` (one per user, reused) and `new SavedSearchEntry($search, $entry, new \DateTimeImmutable('2026-12-10 09:00:00'))`.
  - `testAnEntryTheReadersSavedSearchHoldsIsNotInThePool`: entries A, B; `hold(reader, A)`; `newestPool` ids === `[B]`.
  - `testAnEntryOnlyAnotherUsersSavedSearchHoldsStaysInThePool`: `hold(other, A)`; pool ids === `[A, B]` in the existing effective-date order.
  - `testAHeldLowestIdCopyDoesNotHideItsUnheldDuplicateFromThePool`: two duplicate copies of one article in two subscribed feeds (build them as `ForYouExclusionReadsTest::testAnExcludedNetworksLowestIdCopyDoesNotHideTheIncludedOneFromThePool` does); `hold(reader, lowerIdCopy)`; pool ids === `[higherIdCopy]`.
  - `testAResumedSnapshotKeepsAnEntryHeldAfterItWasTaken`: `hold(reader, A)`; `forIds($userId, [A])` ids === `[A]`.

- [ ] **Step 2: Run them to see the first three fail**

Run: `cd backend && php bin/phpunit tests/Repository/SavedSearchForYouPoolTest.php`
Expected: 3 failures (held entries still in the pool), the resumed-snapshot test passes.

- [ ] **Step 3: Implement** — in `poolScope()` add `$inner->andWhere($this->buildNotHeldBySavedSearch($aliases->entry))`, with `private function buildNotHeldBySavedSearch(string $entryAlias): string` returning `NOT EXISTS (SELECT 1 FROM App\Entity\SavedSearchEntry <member> JOIN <member>.savedSearch <search> WHERE <member>.entry = <entryAlias> AND <search>.user = :user)`. Alias names carry the entry alias (`'heldMember' . ucfirst($entryAlias)`, `'heldSearch' . ucfirst($entryAlias)`), because `poolScope` runs on the outer query and on the collapse semi-join in one statement.

- [ ] **Step 4: Run the new test and the neighbours that share `poolScope`**

Run: `cd backend && php bin/phpunit tests/Repository/SavedSearchForYouPoolTest.php tests/Repository/ForYouExclusionReadsTest.php tests/Repository/MutedEntryCurationReadsTest.php tests/Repository/ContinuationCurationReadsTest.php tests/Repository/DuplicateCollapseTest.php`
Expected: OK.

- [ ] **Step 5: cs + stan on the changed files, then commit**

```bash
cd backend && vendor/bin/phpcs src/Repository/RecommendationCandidateRepository.php tests/Repository/SavedSearchForYouPoolTest.php && vendor/bin/phpstan analyse src/Repository/RecommendationCandidateRepository.php tests/Repository/SavedSearchForYouPoolTest.php
git add backend/src/Repository/RecommendationCandidateRepository.php backend/tests/Repository/SavedSearchForYouPoolTest.php
git commit -m "feat(#2819): the For you pool skips entries the reader's saved searches hold"
```

### Task 2: Your stream candidates drop the accounts whose saved search holds the entry

**Files:**
- Modify: `backend/src/Repository/YourStreamSourceRepository.php` (`findCandidates()`, new private `findSavedSearchHolders()`)
- Modify test: `backend/tests/Repository/YourStreamSourceRepositoryTest.php`
- Modify test: `backend/tests/Service/Curation/YourStream/YourStreamSweepTest.php`

**Interfaces:**
- Consumes: nothing from Task 1.
- Produces: `findCandidates(array $userIds, array $entryIds, \DateTimeImmutable $publishedSince): list<StreamCandidateModel>` keeps its signature; each candidate's `userIds` now excludes holders, and a candidate with none left is not returned.

- [ ] **Step 1: Write the failing repository tests** in `YourStreamSourceRepositoryTest` (two users subscribed to one feed, both with the feed in Your stream — the default; a `hold(User, Entry)` helper as in Task 1):
  - `testAnAccountWhoseSavedSearchHoldsTheEntryIsNotACandidateForIt`: entry E; `hold(first, E)`; `findCandidates([first, second], [E], since)` → one candidate, `userIds === [second]`.
  - `testAnEntryHeldForEveryAccountCarryingItIsNoCandidate`: `hold(first, E)`, `hold(second, E)` → `[]`.
  - `testAnotherEntryOfTheSameAccountStaysACandidate`: entries E, F; `hold(first, E)` → candidates for E `[second]`, for F `[first, second]`.

- [ ] **Step 2: Write the failing sweep test** in `YourStreamSweepTest`, built from its existing helpers (`subscriber`, `term`, `entry`, `sweep`, `readRows`, `readMark`):
  - `testAnEntryTheAccountsSavedSearchHoldsGetsNoRowAndTheMarkPassesIt`: subscriber with term `solar`; `$hit = $this->entry('Solar panels')`; hold it for that subscriber; sweep → `readRows($user) === []`, `readMark($user) === $hit->requireId()`.

- [ ] **Step 3: Run them to see them fail**

Run: `cd backend && php bin/phpunit tests/Repository/YourStreamSourceRepositoryTest.php tests/Service/Curation/YourStream/YourStreamSweepTest.php`
Expected: the 4 new tests fail (holders still listed / row written).

- [ ] **Step 4: Implement**
  - `private function findSavedSearchHolders(array $userIds, array $entryIds): array` → `array<int, list<int>>` entry id ⇒ holding user ids. One DQL query: `SELECT DISTINCT IDENTITY(member.entry) AS entryId, IDENTITY(search.user) AS userId FROM SavedSearchEntry member JOIN member.savedSearch search WHERE member.entry IN (:entryIds) AND search.user IN (:users)`.
  - In `findCandidates`, after reading the rows, call it once with the rows' entry ids (skip the call when there are no rows), subtract holders from each row's `$userIdsByFeed[feedId]` (`array_values(array_diff(...))`), and drop rows left with no account.

- [ ] **Step 5: Run the tests plus the other `findCandidates` user**

Run: `cd backend && php bin/phpunit tests/Repository/YourStreamSourceRepositoryTest.php tests/Service/Curation/YourStream/YourStreamSweepTest.php tests/Repository/ContinuationCurationReadsTest.php`
Expected: OK.

- [ ] **Step 6: cs + stan + PHPMD on the changed src file, then commit**

```bash
cd backend && vendor/bin/phpcs src/Repository/YourStreamSourceRepository.php tests/Repository/YourStreamSourceRepositoryTest.php tests/Service/Curation/YourStream/YourStreamSweepTest.php && vendor/bin/phpstan analyse src/Repository/YourStreamSourceRepository.php tests/Repository/YourStreamSourceRepositoryTest.php tests/Service/Curation/YourStream/YourStreamSweepTest.php && vendor/bin/phpmd src/Repository/YourStreamSourceRepository.php text phpmd.xml.dist
git add backend/src/Repository/YourStreamSourceRepository.php backend/tests/Repository/YourStreamSourceRepositoryTest.php backend/tests/Service/Curation/YourStream/YourStreamSweepTest.php
git commit -m "feat(#2819): Your stream skips the accounts whose saved searches hold an entry"
```

(Use the PHPMD ruleset path `composer md` uses if it differs.)

### Pre-PR (controller, once): final whole-branch review, `/simplify`, then the full gate set per CLAUDE.md "Gate cadence" — backend side only (cs, stan, md, tramp, both test legs, `infection:diff`, `composer perf`, PhpStorm lint); no frontend change.
