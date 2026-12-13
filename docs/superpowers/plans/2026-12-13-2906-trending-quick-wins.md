# Trending quick wins (#2906, step 1) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Trending merges more (share threshold 0.30), a story's created date follows its members' joins, fallback titles stay fresh and prefer the reader's language, and the explain output stops printing "0.40 < 0.4".

**Architecture:** One constant and one format string in `HeadlineLinks`; the #2905 created-date fix in `TrendingStoryHistoryRepository::save()` plus a repair migration; `FallbackTitles` narrows its candidates to the last 12 h (in the reader's language when the story has 2+ outlets in it) and re-picks a stored title whose entry falls outside them, for both windows.

**Tech Stack:** PHP 8.5, Symfony 8.1, Doctrine DBAL native SQL (SQLite and MySQL), PHPUnit 12.

**Spec:** `docs/superpowers/specs/2026-12-13-2906-trending-quick-wins-design.md` (and, for Tasks 2–3, the #2905 plan kept at `.superpowers/trending-lab/2905-plan.md`, reproduced here where it binds).

## Global Constraints

- `HeadlineLinks::MIN_SHARE_OF_LIGHTER` = 0.30, both windows.
- The share in the near-miss text prints with 3 decimals: `'share of the lighter entry %.3f < %g'`.
- Fallback candidates: outlet members within **12 h** of the story's newest member (any member, outlet or not), in the reader's UI language when **at least 2** of the story's outlet members use it, else today's majority language; none left → every outlet member in that language.
- `FallbackChoice::STEADY_SHARE` stays 0.8. Stories without outlet members keep the most-shared card title path unchanged.
- The reader's UI language is `User::getLocale()` mapped with `FeedLanguage::tryFrom()`; an unmapped locale means no reader language.
- SQL runs unchanged on SQLite and MySQL: no `LEAST`/`GREATEST`, no two-argument `MIN`/`MAX`. Queries stay in `src/Repository/`; datetimes are naive UTC `Y-m-d H:i:s`.
- Stored `first_joined_at` only ever moves earlier; stored `last_joined_at` keeps today's rule.
- No rule keyed to words or names in the news. No LLM.
- Gate cadence (CLAUDE.md): per task, the touched tests plus `composer cs`/`composer stan` on changed files; no full legs.

## Review Focus

1. A stable titled story whose title entry is still within 12 h keeps its title across builds (no flicker) — Task 4 pins it.
2. A story whose members are all older than 12 h before its newest member except the newest social post: the pool falls back to every outlet member in the language, never to no title — Task 4 pins it.
3. A reader whose locale has no `FeedLanguage` case, or a story with exactly 1 outlet in the reader's language, gets the majority-language title — Task 5 pins both.
4. A stored story that claims nothing and has nothing joining runs no extra statement (~1,000 stories per Strato build) — Task 2 pins it.
5. The migration never moves a `first_joined_at` later and leaves memberless stories alone — Task 3 pins it.

---

### Task 1: Share threshold 0.30 and a 3-decimal near-miss share

**Files:**
- Modify: `backend/src/Service/Curation/Trending/StoryLinkSource/HeadlineLinks.php` (`MIN_SHARE_OF_LIGHTER`, the `'share of the lighter entry %.2f < %g'` format)
- Test: `backend/tests/Service/Curation/Trending/StoryLinkSource/HeadlineLinksTest.php`, plus any Trending test the lower threshold changes

**Interfaces:** none new.

- [ ] **Step 1: Adjust the tests**
  - Rename `testAWeightOfFourteenAtFortyPercentOfTheLighterEntryLinks` → `testAWeightOfFourteenAtThirtyPercentOfTheLighterEntryLinks` and make its pair sit at exactly 0.30.
  - Rename `testAShareJustUnderFortyPercentDoesNotLink` → `testAShareJustUnderThirtyPercentDoesNotLink` (a pair just under 0.30).
  - Add `testAShareBetweenThirtyAndFortyPercentLinks` (a pair at ~0.35 links — this is what changes behaviour).
  - `testAPairFailingOnlyTheShareIsANearMiss`: a pair whose share rounds to 0.30 at 2 decimals but is below 0.30 (e.g. 0.298), asserting `['share of the lighter entry 0.298 < 0.3']`.
- [ ] **Step 2: Run them, expect FAIL** — `php bin/phpunit tests/Service/Curation/Trending/StoryLinkSource/HeadlineLinksTest.php`
- [ ] **Step 3: Set the constant to 0.3 and the format to `%.3f`.**
- [ ] **Step 4: Run** `php bin/phpunit tests/Service/Curation/Trending tests/Repository/TrendingStoryHistoryRepositoryTest.php tests/Command` — PASS. Where another Trending test fails because two headlines now link, check that the new link is what 0.30 means; adjust that fixture so the test keeps pinning its own rule (not the threshold), and name each such change in the commit body.
- [ ] **Step 5: Commit** — `feat(#2906): Trending links headlines sharing 30 % of the lighter one`

### Task 2: A saved story's join times follow its members

**Files:**
- Modify: `backend/src/Repository/TrendingStoryHistoryRepository.php` (`save()`, two new private methods)
- Test: `backend/tests/Repository/TrendingStoryHistoryRepositoryTest.php`

**Interfaces:**
- `private function fitNewStoryToMembers(int $storyId): void` — `first_joined_at = MIN(joined_at)`, `last_joined_at = MAX(joined_at)` over `trending_story_entry WHERE story_id = :story`.
- `private function lowerFirstJoinToMembers(int $storyId): void` — sets `first_joined_at` to the members' `MIN(joined_at)` only where that is earlier.
- `save()` calls `fitNewStoryToMembers()` after insert + `insertMembers()` + the absorb loop for an inserted story; for a stored story it calls `lowerFirstJoinToMembers()` only when `$joining !== []` or `$assignment->claimedEntryIds !== []`.

- [ ] **Step 1: Write the failing tests** (helper `joinTimesOf(int $storyId): array{string, string}` reading `first_joined_at, last_joined_at`)
  - Extend `testANewWeekStoryTakesItsEntriesFromTheStoryItSplitOffFrom`: `self::assertSame(['2031-05-14 10:00:00', '2031-05-14 10:00:00'], $this->joinTimesOf($storyId));`
  - `testANewStoryWithARegroupedMemberIsCreatedAtThatMembersEarlierJoin` — an entry held by a week story fixture joined `'2031-05-14 09:00:00'` plus one fresh entry, saved as a new day story → `['2031-05-14 09:00:00', self::BUILT_AT]`.
  - `testANewStoryOfOnlyRegroupedMembersLastJoinedAtTheirLatestJoin` — two held entries joined `'2031-05-14 09:00:00'` and `'2031-05-14 10:00:00'` → `['2031-05-14 09:00:00', '2031-05-14 10:00:00']`.
  - `testAStoredStoryClaimingAnEarlierJoinedEntryMovesItsCreatedDateBack` — stored week story at `'2031-05-14 10:00:00'` with `$one`; another at `'2031-05-14 08:00:00'` holds `$two`; save with `$two` claimed → first `'2031-05-14 08:00:00'`, last stays `'2031-05-14 10:00:00'`.
  - `testAStoredStoryNeverMovesItsCreatedDateLater` — stored at `'2031-05-14 08:00:00'` gains a fresh member → first stays `'2031-05-14 08:00:00'`.
  - `testAStoredStoryWithNothingJoiningOrClaimedRunsNoJoinFit` — pattern of `testASaveWithNothingToClaimReadsNoOtherStory`: no `UPDATE trending_story SET first_joined_at` statement.
- [ ] **Step 2: Run, expect FAIL** on the times (`self::BUILT_AT`); the no-statement test already passes — `php bin/phpunit tests/Repository/TrendingStoryHistoryRepositoryTest.php`
- [ ] **Step 3: Implement** — one `executeStatement` each, correlated subqueries on `trending_story_entry` (`WHERE story_id = :story` is one reader's rows); `lowerFirstJoinToMembers` writes only where the member minimum is earlier.
- [ ] **Step 4: Run** `php bin/phpunit tests/Repository/TrendingStoryHistoryRepositoryTest.php tests/Service/Curation/Trending/SnapshotBuilder/TrendingSnapshotBuilderTest.php` — PASS.
- [ ] **Step 5: Commit** — `fix(#2906): a saved story's join times follow its members' joins`

### Task 3: Repair stored stories' created dates

**Files:**
- Create: `backend/migrations/Version20261213100000.php`
- Test: `backend/tests/Migrations/Version20261213100000Test.php` (in-memory SQLite, pattern of `tests/Migrations/Version20261116220000Test.php`, minimal `trending_story` and `trending_story_entry`)

- [ ] **Step 1: Write the failing tests**
  - `testAStoryCreatedAfterItsEarliestMemberJoinedMovesBack` — first `'2026-12-13 02:22:13'`, members `'2026-12-06 09:12:26'`, `'2026-12-12 10:32:17'` → first `'2026-12-06 09:12:26'`, last unchanged.
  - `testAStoryCreatedBeforeItsMembersKeepsItsDate` — first `'2026-12-01 00:00:00'`, member `'2026-12-05 00:00:00'` → unchanged.
  - `testAStoryWithoutMembersIsLeftAlone` → unchanged.
- [ ] **Step 2: Run, expect FAIL** (class missing) — `php bin/phpunit tests/Migrations/Version20261213100000Test.php`
- [ ] **Step 3: Implement.** Description `'Created dates of Trending stories follow their earliest member join (#2906).'`. `up()` aborts on platforms other than MySQL and SQLite (as `Version20261209110000::assertSupportedPlatform()`), then for both engines:

```sql
UPDATE trending_story SET first_joined_at = (SELECT MIN(member.joined_at) FROM trending_story_entry member WHERE member.story_id = trending_story.id)
WHERE first_joined_at > (SELECT MIN(member.joined_at) FROM trending_story_entry member WHERE member.story_id = trending_story.id)
```

  `down()`: the platform check, no statement (a data repair).
- [ ] **Step 4: Verify** — the test passes; `docker compose exec php bin/console doctrine:migrations:migrate --no-interaction` (dev MySQL, always migrate) and the same against a scratch SQLite copy; `doctrine:schema:validate` on both.
- [ ] **Step 5: Commit** — `fix(#2906): stored stories take their earliest member join as created date`

### Task 4: Fallback titles come from the last 12 hours and go stale

**Files:**
- Modify: `backend/src/Service/Curation/Trending/FallbackTitles.php`
- Modify: `backend/src/Service/Curation/Trending/StoryBuildPolicy/DayStoryBuildPolicy.php`, `WeekStoryBuildPolicy.php` (only if their keep closures need to change; see Step 3)
- Test: `backend/tests/Service/Curation/Trending/FallbackTitlesTest.php`, the two policy tests

**Interfaces:**
- Produces, in `FallbackTitles`: `private const int RECENT_SECONDS = 12 * 3600;` and `private static function filterCandidates(TrendingRun $run, TrendingStoryModel $group): list<StoryMemberModel>` now returning the recent pool (Task 5 extends its language choice).
- A stored story is due for a title when, besides today's conditions, its `fallbackEntryId` is not null and not among `filterCandidates()`'s entry ids. This check lives in `FallbackTitles::titled()`, so both windows share it; the day policy's closure stays `$story->titled`, the week's stays `keepsItsFallbackAgainst()`.

- [ ] **Step 1: Write the failing tests** (in `FallbackTitlesTest`, building entries with explicit times like `portStrike()`; the run's window and the story's newest member set "now")
  - `testAnOutletHeadlineOlderThanTwelveHoursBeforeTheNewestMemberIsNoCandidate` — three German outlets at `08:00`, `20:00`, `21:00` (same day, the 08:00 one the best-centred headline): the title is one of the two recent ones.
  - `testATitledStoryWhoseTitleEntryAgedOutIsTitledAgain` — stored story titled from the 08:00 entry, newest member at 21:00 → one new title, not the 08:00 one.
  - `testATitledStoryWhoseTitleEntryIsStillRecentKeepsIt` — same members, title entry at 20:00 → no new title (day keep closure `$story->titled`).
  - `testAStoryWhoseOutletsAreAllOlderThanTwelveHoursStillTakesATitle` — outlets at 01:00 and 02:00, a social post (no outlet) at 20:00 → one title from an outlet.
  - Add a day-policy case to `DayStoryBuildPolicyTest`: a titled stored story whose fallback entry aged out is re-titled.
- [ ] **Step 2: Run, expect FAIL** — `php bin/phpunit tests/Service/Curation/Trending/FallbackTitlesTest.php tests/Service/Curation/Trending/StoryBuildPolicy`
- [ ] **Step 3: Implement.** In `filterCandidates()`, after picking the language, keep outlet members whose `$run->readEffectiveTime()` ≥ the group's newest member time − `RECENT_SECONDS`; if none, return the language's outlet members. In `titled()`, extend `$due` with the staleness condition above (compute the pool once per assignment and reuse it in `resolveTitles()`, so it is not filtered twice). Scores stay centred on the whole story (`CentroidScores` over `$pool->storyEntryIds`).
- [ ] **Step 4: Run** the Step 2 command plus `tests/Service/Curation/Trending/SnapshotBuilder` — PASS.
- [ ] **Step 5: Commit** — `feat(#2906): Trending fallback titles come from the last 12 hours`

### Task 5: Fallback titles prefer the reader's language

**Files:**
- Modify: `backend/src/Service/Curation/Trending/Pass/TrendingRun.php` (new promoted `public readonly ?FeedLanguage $readerLanguage = null`, last constructor parameter)
- Modify: `backend/src/Service/Curation/Trending/TrendingGrouping.php` (`collect()` passes the reader's language; inject `UserRepository $users`)
- Modify: `backend/src/Service/Curation/Trending/FallbackTitles.php` (`filterCandidates()` language choice)
- Modify: `backend/tests/Support/TrendingWiring.php` (`grouping()` passes the repository)
- Test: `backend/tests/Service/Curation/Trending/FallbackTitlesTest.php`, `backend/tests/Service/Curation/Trending/TrendingGroupingTest.php`

**Interfaces:**
- Consumes: Task 4's `filterCandidates()`.
- `TrendingGrouping::collect(int $userId, TrendingWindow $window): TrendingRun` (unchanged signature) sets `readerLanguage` from `FeedLanguage::tryFrom($this->users->find($userId)?->getLocale() ?? '')`.
- `FallbackTitles`: `private const int READER_LANGUAGE_MIN_OUTLETS = 2;` — the reader's language replaces the majority language when at least that many outlet members carry it.

- [ ] **Step 1: Write the failing tests**
  - `TrendingGroupingTest::testTheRunCarriesTheReadersLanguage` — owner locale `'fr'` → `FeedLanguage::French`; `testAnUnknownLocaleCarriesNoReaderLanguage` — locale `'pt'` → `null`.
  - `FallbackTitlesTest::testTwoOutletsInTheReadersLanguageOutweighAGermanMajority` — 3 German + 2 English outlets on one story, owner locale `'en'` → an English title.
  - `testOneOutletInTheReadersLanguageLeavesTheMajorityTitle` — 3 German + 1 English, locale `'en'` → a German title.
  - `testATitledStoryInTheMajorityLanguageIsRetitledForTheReader` — stored story titled from a recent German entry, 2 English outlets, locale `'en'` → retitled in English (Task 4's staleness check covers it once the pool is English).
- [ ] **Step 2: Run, expect FAIL** — `php bin/phpunit tests/Service/Curation/Trending/FallbackTitlesTest.php tests/Service/Curation/Trending/TrendingGroupingTest.php`
- [ ] **Step 3: Implement** the run property, the lookup in `collect()`, and the language choice in `filterCandidates()`.
- [ ] **Step 4: Run** `php bin/phpunit tests/Service/Curation/Trending tests/Command` — PASS; `bin/console debug:container TrendingGrouping` shows the autowired repository.
- [ ] **Step 5: Commit** — `feat(#2906): Trending fallback titles prefer the reader's language`
