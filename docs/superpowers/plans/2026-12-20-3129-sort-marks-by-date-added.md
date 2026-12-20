# Sort Kept, Favorites and Liked by the date added — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Kept, Favorites and Liked list by when the reader added the mark, not by publish date.

**Architecture:** `entry_state.is_favorite`/`is_kept` become nullable `favorited_at`/`kept_at` (null = no). Three new
`EntryListSort` cases order and keyset-page the three views; Liked's instant is the newest of three like sources,
computed in DQL through a new `LATEST_INSTANT` function. The API keeps its booleans.

**Tech Stack:** PHP 8.5, Symfony 8.1, Doctrine ORM/Migrations, MySQL + SQLite.

**Spec:** `docs/superpowers/specs/2026-12-20-3129-sort-marks-by-date-added-design.md` (issue #3129)

## Global Constraints

- Commits: `type(#3129): lower-case summary`, no attribution lines.
- Both engines are production engines: every query and the migration must run on MySQL and SQLite.
- Datetimes are naive UTC; marking stamps `ClockInterface::now()`.
- API wire unchanged: `isFavorite`/`isKept`/`isLiked` booleans stay in `EntryJson` and `EntryStateJson`.
- House rules from `CLAUDE.md` (naming verbs, `final readonly`, queries only in `src/Repository`, PHPMD-clean files
  you touch, no comments unless a reader would get the code wrong).
- Gate cadence per task: the tests covering what you touched, plus `composer cs` and `composer stan` on the changed
  files. Foreground commands only — no background shells, no `sleep`/`until` loops. No full suite, no infection.

## Review Focus

1. Re-marking an already favourited/kept entry (client sends `isFavorite: true` again) keeps the original date —
   otherwise re-saving reshuffles the list. Pinned in Task 1.
2. A Liked entry liked only on the network (no `entry_state` row, or a row with null `liked_at`) still sorts by its
   social like / upvote date, and a downvote never counts. Pinned in Task 4.
3. Paging: a page boundary between two entries with the same added date must not skip or repeat (id tiebreak).
   Pinned in Tasks 3 and 4.
4. Old backup files with `isFavorite`/`isKept` booleans and no dates still restore their marks. Pinned in Task 5.
5. The migration fills existing marks with the entry's `effective_date` and leaves unmarked rows null. Verified in
   Task 2 by migrating a copy on both engines.

---

### Task 1: Dates replace the flags in the domain

**Files:**
- Modify: `backend/src/Entity/EntryMarks.php`, `backend/src/Entity/EntryState.php`,
  `backend/src/Service/Library/Reading/EntryStateUpdater.php`, `backend/src/Service/Library/SavedPosts/SavedStateMover.php` (only if it breaks)
- Test: `backend/tests/Entity/EntryMarksTest.php`, `backend/tests/Entity/EntryStateTest.php`, the existing
  `EntryStateUpdater` test

**Interfaces — Produces:**
- `EntryMarks(?\DateTimeImmutable $favoritedAt, ?\DateTimeImmutable $keptAt, ?\DateTimeImmutable $likedAt)`;
  `isFavorite(): bool`, `isKept(): bool`; `withFavoritedAt(\DateTimeImmutable $when)` (keeps an existing date),
  `withoutFavorite()`, `withKeptAt(\DateTimeImmutable $when)` (keeps an existing date), `withoutKept()`;
  `withMergedFrom()` keeps the earlier of each date. `withFavorite(bool)`/`withKept(bool)` are deleted.
- `EntryState`: properties `favoritedAt`/`keptAt` mapped to `favorited_at`/`kept_at` (`DATETIME_IMMUTABLE`,
  nullable), the `isFavorite`/`isKept` properties gone; `isFavorite()`/`isKept()` stay as `null !== …`;
  `getFavoritedAt()`, `getKeptAt()`. Table indexes `idx_entry_state_user_favorited_at (user_id, favorited_at)` and
  `idx_entry_state_user_kept_at (user_id, kept_at)`.

- [ ] **Step 1: Failing tests** in `EntryMarksTest`:
  `testFavoritingAnUnmarkedEntryStampsTheGivenInstant` (`withFavoritedAt($t)->favoritedAt == $t`),
  `testFavoritingAgainKeepsTheFirstInstant` (`withFavoritedAt($t1)->withFavoritedAt($t2)->favoritedAt == $t1`),
  `testUnfavoritingClearsTheInstant`, the same three for kept, and
  `testMergeKeepsTheEarlierFavoritedAndKeptInstants`. In the `EntryStateUpdater` test:
  `isFavorite: true` stores the mocked clock's now; `isFavorite: false` stores null.
- [ ] **Step 2:** Run them (`php bin/phpunit tests/Entity/EntryMarksTest.php` and the updater test) — FAIL.
- [ ] **Step 3:** Implement the interfaces above; `EntryStateUpdater::applyMarks()` maps `true` to
  `withFavoritedAt($this->clock->now())` and `false` to `withoutFavorite()` (same for kept). Fix every compile
  break the old constructor leaves in `src` and `tests` that is not a query (queries are Task 3).
- [ ] **Step 4:** Rerun — PASS. `composer cs` / `composer stan` on the changed files.
- [ ] **Step 5:** Commit `feat(#3129): store when an entry was favourited or kept instead of a flag`.

### Task 2: Migration

**Files:**
- Create: `backend/migrations/Version20261220120000.php`

- [ ] **Step 1:** Write the migration in the style of `Version20261216120000.php` (per-platform branches, no
  `$schema` reads, `isTransactional()` false on MySQL, skip when `favorited_at` already exists). `up()`:
  add `favorited_at`/`kept_at` (`DATETIME DEFAULT NULL` on both); `UPDATE entry_state SET favorited_at =
  (SELECT e.effective_date FROM entry e WHERE e.id = entry_state.entry_id) WHERE is_favorite = 1`, same for kept;
  drop `is_favorite` and `is_kept`; create the two indexes from Task 1. `down()` reverses it: add the flags
  `NOT NULL DEFAULT 0` (SQLite `BOOLEAN DEFAULT 0 NOT NULL`), set them from `… IS NOT NULL`, drop the indexes and
  date columns.
- [ ] **Step 2:** Verify on SQLite: copy the dev SQLite DB if there is one, else migrate an empty one with
  `DATABASE_URL` pointed at a scratch file; `bin/console doctrine:migrations:migrate -n` then
  `bin/console doctrine:schema:validate` — both green; spot-check a favourited row got its entry's effective date.
- [ ] **Step 3:** Verify on MySQL: `docker compose exec php bin/console doctrine:migrations:migrate -n` (the dev DB
  must be migrated anyway) and `doctrine:schema:validate` — green; same spot-check.
- [ ] **Step 4:** Commit `feat(#3129): migrate the favourite and kept flags to dates`.

### Task 3: Queries read the dates; Kept and Favorites sort by them

**Files:**
- Modify (flag → `… IS NOT NULL` / `IS NULL`): `MutedEntryDql.php`, `MutedEntrySql.php` (native column names),
  `EntryReadMarkRepository.php` and `EntryStateRepository.php` (drop `is_favorite, is_kept` from the native INSERT
  column lists and their values), `SavedPostRepository.php`, `ProtectedEntryDql.php`, `EntryStateRepository.php`
  (counts), `EntryScopePredicates.php`, `RecommendationCandidateRepository.php`, `RecommendationItemRepository.php`,
  `LabelRepository.php`, `ReadingHistoryRepository.php`, all under `backend/src/Repository/`.
- Modify: `EntryProjection.php`, `EntryListRowMarks.php`, `EntryListRowHydrator.php`, `EntryListSort.php`,
  `backend/src/Http/EntryJson.php`.
- Test: `backend/tests/Repository/EntryListSortTest.php`, `EntryListTest.php`, `ReadingHistoryRepositoryTest.php`,
  `EntryListRowMarksTest.php`

**Interfaces — Produces:**
- `EntryListRowMarks`: `isFavorite`/`isKept` bools replaced by `?\DateTimeImmutable $favoritedAt`, `$keptAt`, with
  `isFavorite()`/`isKept()` methods (as `isViewed()`). `EntryJson` reads the methods.
- `EntryListSort::FavoritedAt` (`es.favoritedAt`) and `EntryListSort::KeptAt` (`es.keptAt`); `forView()` maps
  `EntryView::Favorites`/`Kept` to them; `requireInstant()` throws `LogicException` on a null instant, as `ViewedAt`.
- `EntryProjection` selects `es.favoritedAt AS esFavoritedAt`, `es.keptAt AS esKeptAt` in place of the flags
  (same change in `RecommendationItemRepository`).
- `ReadingHistoryRepository` orders favorites by `es.favoritedAt DESC` and kept by `es.keptAt DESC`; update its
  class docblock line that says EntryState has no favorited-at.

- [ ] **Step 1: Failing tests:** `EntryListSortTest` — `forView(Favorites) === FavoritedAt`,
  `forView(Kept) === KeptAt`, the order columns, and `requireInstant` returning the row's date / throwing on null.
  `EntryListTest` — `testFavoritesListByTheDateFavoritedNewestFirst`: three entries published 1, 2, 3 days ago,
  favourited in the order newest-published first; the list returns them most-recently-favourited first, and with
  `ListOrder::OldestFirst` the reverse; `testFavoritesPagingAcrossEqualDatesSkipsNothing`: three entries favourited
  at the same instant, `limit: 2`, page 2 via the returned cursor holds exactly the third. Same for kept (one
  ordering test suffices). `ReadingHistoryRepositoryTest` — favorites come back most-recently-favourited first.
- [ ] **Step 2:** Run them — FAIL.
- [ ] **Step 3:** Implement; replace every flag condition listed above, removing the `:true`/`:false`/`:flagged`/
  `:protectedFlag`/`:notInteracted` parameters that become unused. `RecommendationCandidateRepository`'s
  "not interacted" becomes `favoritedAt IS NULL AND keptAt IS NULL`.
- [ ] **Step 4:** Run the new tests plus every test file under `tests/Repository` and `tests/Http` that the changed
  classes are named in (`grep -l`) — PASS. cs/stan on changed files. `grep -rnE "isFavorite|isKept|is_favorite|is_kept" src`
  shows only the boolean accessors, `EntryJson`/`EntryStateJson`, the request DTOs and `EntryStateChangeModel`.
- [ ] **Step 5:** Commit `feat(#3129): sort kept and favourites by the date added`.

### Task 4: Liked sorts by its newest like

**Files:**
- Create: `backend/src/Doctrine/LatestInstantFunction.php`; register under `dql.datetime_functions` as
  `LATEST_INSTANT` in `backend/config/packages/doctrine.yaml`.
- Modify: `EntryListSort.php`, `EntryLikeDql.php`, `EntryProjection.php`, `EntryListRowMarks.php`,
  `EntryListRowHydrator.php`
- Test: `backend/tests/Doctrine/LatestInstantOnSqliteTest.php` (pattern: `SearchFoldOnSqliteTest`),
  `backend/tests/Doctrine/LatestInstantRenderingTest.php` (pattern: `NormalizeWordBoundariesRenderingTest`),
  `EntryListSortTest.php`, `EntryListTest.php`

**Interfaces — Produces:**
- `LATEST_INSTANT(a, b, …)` (two or more arguments, each a scalar expression or parenthesised subselect): the newest
  non-null argument, null if all are null. MySQL: `GREATEST(COALESCE(a, '1000-01-01 00:00:00'), …)` wrapped in
  `NULLIF(…, '1000-01-01 00:00:00')`; SQLite: the same with `MAX(…)`. If DQL refuses subselects as function
  arguments, the arguments become correlated `MAX` subqueries inside `COALESCE`; report which worked.
- `EntryLikeDql::buildLatestLikeInstant(EntryAliases $aliases): string` — `LATEST_INSTANT` over the reader's local
  `liked_at` on the entry, `MAX(socialLike.likedAt)` for the reader on the entry's canonical item, and
  `MAX(upvote.votedAt)` for the reader's up-votes on it (reuse `buildUpvoteCondition`). The local like must come
  from a subquery or the already joined `es` alias — check which alias the list query has.
- `EntryListSort::LikedAt`, `forView(Liked)` maps to it; its `orderColumn()` is that expression.
- `EntryProjection::orderedBy()` also selects the order expression `AS sortInstant` when the sort is `LikedAt`
  (`EntryListSort::isComputed(): bool`, true only for `LikedAt`), so other lists pay nothing.
- `EntryListRowMarks::$latestLikeAt` (`?\DateTimeImmutable`, set only on a list ordered by `LikedAt`); the hydrator
  parses the `sortInstant` string as UTC; `requireInstant()` for `LikedAt` reads it and throws on null.

- [ ] **Step 1: Failing tests:** SQLite and rendering tests for `LATEST_INSTANT` — newest of three, skips nulls,
  all-null gives null. `EntryListTest::testLikedListByTheNewestLikeNewestFirst`: entry A liked locally today,
  entry B with only a social like yesterday (no local like), entry C with only an upvote 2 days ago and a local like
  3 days ago, entry D with a downvote today and a local like 4 days ago → order A, B, C, D. Plus a paging test with
  equal instants, as in Task 3.
- [ ] **Step 2:** Run — FAIL.
- [ ] **Step 3:** Implement the interfaces above.
- [ ] **Step 4:** Run the new tests and the `EntryList*` repository tests — PASS; cs/stan on changed files.
- [ ] **Step 5:** Commit `feat(#3129): sort liked by the newest like`.

### Task 5: Backups carry the dates

**Files:**
- Modify: `backend/src/Service/Operations/Backup/Dto/BackupLine/EntryStateLine.php`,
  `backend/src/Service/Operations/Backup/Factory/RestoredEntryStateFactory.php`
- Test: `backend/tests/Service/Operations/Backup/Factory/RestoredEntryStateFactoryTest.php`, the backup round-trip
  test that covers `EntryStateLine`

**Interfaces — Produces:** `EntryStateLine` gains `?\DateTimeImmutable $favoritedAt = null`, `$keptAt = null`;
`fromState()` writes the dates and `false` for the legacy `isFavorite`/`isKept` (kept, defaulting `false`, only so
older files still read). The factory restores `favoritedAt ?? (isFavorite ? $entry->getEffectiveDate() : null)`,
same for kept. `BackupSchema::VERSION` stays: the change is additive.

- [ ] **Step 1: Failing tests:** `testRestoresTheFavoritedAndKeptDates`;
  `testALegacyFavoriteFlagRestoresWithTheEntryPublishDate` (line with `isFavorite: true`, no date → the entry's
  effective date); a round trip of a favourited + kept state keeps both dates.
- [ ] **Step 2:** Run — FAIL. **Step 3:** Implement. **Step 4:** Run — PASS; cs/stan.
- [ ] **Step 5:** Commit `feat(#3129): back up the favourite and kept dates`.

### Task 6: Docs

- [ ] Update every doc that describes the Kept/Favorites/Liked order or `entry_state` flags
  (`grep -rniE "is_favorite|is_kept|kept.*(order|sort)|favorit.*(order|sort)" docs frontend/src/assets 2>/dev/null`),
  and any help/settings text saying these lists sort by publish date. Commit `docs(#3129): …` if anything changed.
