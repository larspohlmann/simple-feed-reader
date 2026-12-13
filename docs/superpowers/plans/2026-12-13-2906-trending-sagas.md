# Trending sagas (#2906, step 2) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The week build joins its stories into sagas by profile similarity, with no time limit inside the window.

**Architecture:** A stateless `StorySagas` service in the Trending module root runs single-linkage over the `GroupProfiles` of the week's stories (≥ 3 outlets, similarity ≥ 0.20) and returns the joined stories; `WeekStoryBuildPolicy::match()` runs it before `StoryMatching::reshape()`.

**Tech Stack:** PHP 8.5, Symfony 8.1, PHPUnit 12.

**Spec:** `docs/superpowers/specs/2026-12-13-2906-trending-sagas-design.md`

## Global Constraints

- `StorySagas::SAGA_SIMILARITY = 0.2`, `StorySagas::MIN_OUTLETS = 3` (participating stories: `outletCount() >= 3`).
- Similarity is `GroupProfileModel::computeSimilarity()` on `GroupProfiles::build($run, $story->entryIds())`; profiles are built once and never rebuilt after a join (single linkage).
- Only stories sharing at least one profile stem are compared; no time-gap check.
- Week build only; the day build and the explain command are unchanged.
- No word or name lists, no LLM. CLAUDE.md Clean Code rules, PHPMD-clean touched files.
- Gate cadence: per task the touched tests plus cs/stan/md on changed files.

## Review Focus

1. Stories below 3 outlets pass through untouched, even when their profile matches a saga — Task 1 pins it.
2. A chain (A~B, B~C, A≁C) becomes one saga — Task 1 pins it.
3. The output order is deterministic across runs (a saga takes the position of its earliest story in the input) — Task 1 pins it.
4. A joined story's `firstSeen`/`lastSeen` span all its parts and its members are ordered by entry id like `TrendingGrouping::buildStory()` — Task 1 pins it.
5. A follow on one event ends up on the saga after the week build — Task 2 pins it.

---

### Task 1: `StorySagas` joins similar week stories

**Files:**
- Create: `backend/src/Service/Curation/Trending/StorySagas.php`
- Test: `backend/tests/Service/Curation/Trending/StorySagasTest.php`

**Interfaces:**
- Produces: `final readonly class StorySagas { public function joinSagas(TrendingRun $run, array $stories): array }` — `@param list<TrendingStoryModel> $stories`, `@return list<TrendingStoryModel>`.

- [ ] **Step 1: Write the failing tests** (build runs with `TrendingRuns::buildHeadlineRun()` or the `TrendingFixtures` + `TrendingWiring::grouping()` pattern; stories as `TrendingStoryModel` of run members)
  - `testTwoStoriesOfOneSagaDaysApartJoin` — two 3-outlet stories 4 days apart whose headlines share their rare words (profile similarity ≥ 0.20) → one story holding all members, `firstSeen` of the earlier, `lastSeen` of the later.
  - `testDissimilarStoriesStayApart` — two 3-outlet stories with unrelated headlines → both returned unchanged.
  - `testAStoryOfTwoOutletsNeverJoins` — a 2-outlet story with the same words as a 3-outlet one → both returned, unjoined.
  - `testAChainOfSimilarStoriesBecomesOneSaga` — A~B and B~C above 0.20, A~C below → one story.
  - `testASagaTakesThePlaceOfItsEarliestStory` — input [A, X, B] with A~B → output [A∪B, X].
  - `testJoinedMembersAreOrderedByEntryId`.
- [ ] **Step 2: Run, expect FAIL** — `php bin/phpunit tests/Service/Curation/Trending/StorySagasTest.php`
- [ ] **Step 3: Implement** `joinSagas()`: profile the participating stories, index them by profile stem, compare each pair sharing a stem once, union pairs at ≥ `SAGA_SIMILARITY`, then rebuild each saga as one `TrendingStoryModel` (members merged and sorted by entry id, min `firstSeen`, max `lastSeen`); non-participating stories keep their position.
- [ ] **Step 4: Run** the test, then cs/stan/md on both files — PASS/clean.
- [ ] **Step 5: Commit** — `feat(#2906): the week joins similar Trending stories into sagas`

### Task 2: The week build joins sagas before matching

**Files:**
- Modify: `backend/src/Service/Curation/Trending/StoryBuildPolicy/WeekStoryBuildPolicy.php` (inject `StorySagas`; `match()` reshapes `$this->sagas->joinSagas($run, $groups)`)
- Modify: any hand-built `WeekStoryBuildPolicy` in tests (`tests/Support/TrendingWiring.php` and the policy test)
- Test: `backend/tests/Service/Curation/Trending/SnapshotBuilder/TrendingSnapshotBuilderTest.php`, `backend/tests/Service/Curation/Trending/StoryBuildPolicy/WeekStoryBuildPolicyTest.php`

**Interfaces:**
- Consumes: Task 1's `StorySagas::joinSagas(TrendingRun $run, array $stories): array`.

- [ ] **Step 1: Write the failing tests**
  - `WeekStoryBuildPolicyTest::testTwoEventsOfOneSagaBecomeOneWeekStory` — two 3-outlet events 3 days apart with similar headlines → one assignment.
  - `TrendingSnapshotBuilderTest::testAWeekBuildMergesTheStoredEventsOfASaga` — two stored stories (one per event) from earlier builds, one followed; a week build leaves one story, which carries the follow.
  - `TrendingSnapshotBuilderTest::testTheDayBuildShowsASagaEventUnderTheSagaStory` — after the week build joined the saga, a day build places the newest event's entries in the saga's story id.
- [ ] **Step 2: Run, expect FAIL** — `php bin/phpunit tests/Service/Curation/Trending/StoryBuildPolicy/WeekStoryBuildPolicyTest.php tests/Service/Curation/Trending/SnapshotBuilder/TrendingSnapshotBuilderTest.php`
- [ ] **Step 3: Wire it.**
- [ ] **Step 4: Run** `php bin/phpunit tests/Service/Curation/Trending tests/Repository tests/Command` — PASS (adjust only fixtures whose stories now legitimately join, naming each in the commit body); cs/stan/md on changed files; `bin/console debug:container StorySagas` resolves.
- [ ] **Step 5: Commit** — `feat(#2906): the week build shows sagas`
