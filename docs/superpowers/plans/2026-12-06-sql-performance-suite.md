# SQL performance suite Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** `composer perf` seeds a realistic MySQL dataset, runs the app's hot code paths in-kernel, `EXPLAIN`s
every statement they send, and fails on a hard-rule break or a plan that differs from the committed baseline.

**Architecture:** Pure plan-analysis classes under `tests/Performance/Plan` (unit-tested in the normal suite);
a deterministic seeder under `tests/Performance/Seed`; scenario tests under `tests/Performance/Scenario`, run by
their own PHPUnit config and bootstrap against `feedreader_test_perf_test` on the Docker MySQL, each scenario
inside DAMA's rolled-back transaction. Statements are captured from DoctrineBundle's
`doctrine.debug_data_holder` (SQL, params, types, backtrace). `bin/perf.sh` skips the run when the branch
touches no query-bearing path.

**Tech Stack:** PHP 8.5, Symfony 8.1, Doctrine DBAL 4.5 / ORM 3.6, PHPUnit 12.5, DAMA test bundle 8.6,
MySQL 8.4 (Docker, published on `127.0.0.1:33306`).

**Spec:** `docs/superpowers/specs/2026-12-06-sql-performance-suite-design.md`

## Global Constraints

- MySQL 8.4 only; no SQLite plans; no CI job; no wall-time assertion (timings printed only).
- Database: `DATABASE_URL` dbname `feedreader_test_perf`; the test env's `dbname_suffix` makes it
  `feedreader_test_perf_test`. The `feedreader` user may only create `feedreader\_test%` databases.
- The perf suite never runs under `tests/bootstrap.php` (that one drops the database); it has its own bootstrap.
- Large tables (hard rule 1): `entry`, `entry_state`, `entry_category`, `subscription_day`,
  `trending_story_entry`, `saved_search_entry`, `link_card`, `shared_link`, `canonical_item`.
- Hard rule 1: no `access_type: ALL` on a large table, any scenario. Hard rule 2: no `using_filesort` and no
  `using_temporary_table` in a **request** scenario's statement that reads `entry` when MySQL estimates more than
  10,000 rows going into the sort or temporary table (Lars, 2026-12-06).
- Baseline: a changed key or access type fails; estimated rows above **2×** baseline fails; a new fingerprint
  fails; a baselined fingerprint not emitted fails (stale).
- Allow-list entries cite `#2755` and a reason; no new issues are opened for findings.
- Optimisations found are fixed in this branch, one commit each, before/after `EXPLAIN` in the commit body;
  index changes ship as a migration for MySQL **and** SQLite (rerun `EntrySearchIndex::install()` if a
  SQLite migration rebuilds `entry` or `entry_transcript`); results stay identical.
- The committed `baseline.json` is generated only with #2753's covering index `idx_entry_feed_root` present
  (on the branch since the merge of develop, 2026-12-06).
- Reseed when the generator version, the hash of `migrations/`, or a seed date older than 7 days differs.
- Skip paths for `bin/perf.sh`: `backend/src/Repository/`, `backend/src/Entity/`, `backend/src/Enum/`,
  `backend/src/Doctrine/`, `backend/src/Pagination/`, `backend/migrations/`,
  `backend/config/packages/doctrine.yaml`, `backend/tests/Performance/`.
- House rules apply to test code: CLAUDE.md naming/verb table, `final readonly`, no abbreviations, PHPStan max,
  PSR-12, `Response::HTTP_*` never literals. Subagents: foreground commands only, no background shells or
  `until`/`sleep` loops.

## Review Focus

1. **The Docker MySQL is down or the stack belongs to another checkout** — `composer perf` fails fast naming
   `docker compose up -d`; it never falls back to SQLite or a default database. (Task 4 test.)
2. **Statements with expanded `IN (...)` lists of different lengths** — they fingerprint to one entry, so a
   100-id page and a 3-id page do not make two baseline keys. (Task 1 test.)
3. **A statement whose backtrace has no `App\Repository` frame** (raw `Connection` use in a service) — origin
   falls back to the first `App\` frame; never "unknown". (Task 1 test.)
4. **Run twice on one seed** — the second run passes against the baseline the first wrote; estimates stay within
   2×. (Task 4 verification, Task 9 again.)
5. **A write scenario leaks into the dataset** — after mark-read and prune scenarios, a count of hidden
   `entry_state` rows and of `entry` rows equals the seeded count. (Task 7 and 8 tests.)

---

## File Structure

```
backend/
  bin/perf.sh                                   skip check, DB URL derivation, reseed, run phpunit
  phpunit.perf.xml.dist                         suite = tests/Performance/Scenario, bootstrap below, DAMA + timings ext.
  phpunit.dist.xml                              exclude tests/Performance/Scenario from the default suite
  composer.json                                 scripts perf, perf:update
  tests/Performance/
    bootstrap.php                               env guard, reseed when marker differs, no drop otherwise
    baseline.json                               committed plan snapshot (Task 9)
    Plan/                                       pure analysis — part of the normal suite
      TablePlan.php  StatementPlan.php  PlanReader.php
      StatementFingerprint.php  QueryOrigin.php
      HardRules.php  AllowList.php  ScenarioKind.php
      BaselineEntry.php  BaselineComparison.php  BaselineFile.php
      Fixtures/*.json                           real EXPLAIN FORMAT=JSON outputs
    Seed/
      PerfDataset.php  SeedMarker.php  SeedRandom.php  BulkInserter.php  SeedContext.php  AreaSeederInterface.php
      UsersAndFeedsSeeder.php  EntriesSeeder.php  ReadingStateSeeder.php  TagsAndMutesSeeder.php
      CurationSeeder.php  TrendingAndStreamSeeder.php  SocialAndHistorySeeder.php
    Scenario/
      PerfTestCase.php  CapturedStatement.php  PerfRun.php  PerfTimingsExtension.php
      CountsScenarioTest.php  EntryListScenarioTest.php  CurationListScenarioTest.php
      SearchScenarioTest.php  MarkReadScenarioTest.php  ActivityScenarioTest.php
      PruneScenarioTest.php  BackgroundSweepScenarioTest.php
docs/performance-suite.md
CLAUDE.md
```

Tests in `tests/Performance/Plan` mirror the class names (`PlanReaderTest` etc.) in the same folder.

---

### Task 1: Plan analysis library

**Files:**
- Create: `backend/tests/Performance/Plan/{TablePlan,StatementPlan,PlanReader,StatementFingerprint,QueryOrigin,ScenarioKind,AllowList,HardRules,BaselineEntry,BaselineComparison,BaselineFile}.php`
- Create: their `…Test.php` siblings and `Fixtures/*.json`

**Interfaces (Produces):**
- `final readonly class TablePlan(string $table, string $accessType, ?string $key, list<string> $usedKeyParts, int $rowsExaminedPerScan)`
- `final readonly class StatementPlan(list<TablePlan> $tables, bool $usingFilesort, bool $usingTemporaryTable)`; `readsTable(string $table): bool`
- `PlanReader::parsePlan(string $explainJson): StatementPlan` — walks every nested `table` node (nested loops,
  subqueries, `materialized_from_subquery`, `union_result`, `attached_subqueries`, DML `update`/`delete` blocks);
  filesort/temporary are true if any `ordering_operation`/`grouping_operation`/`duplicates_removal` in the tree
  sets them. MySQL's own alias (`e0_`) is reported as the `table_name` it shows; `TablePlan::$table` is the real
  table name — read it from the plan's `table_name` when that is a real table; for aliases, resolve via the
  statement's `FROM`/`JOIN … alias` map (`StatementFingerprint::tableAliases(string $sql): array<string,string>`).
- `StatementFingerprint::fromSql(string $sql): string` — collapse whitespace; `IN (?, ?, …)` → `IN (?+)`;
  string and number literals → `?`; `VALUES (…), (…)` → `VALUES (…)+`.
- `StatementFingerprint::key(string $origin, string $fingerprint): string` → `"{$origin} " . substr(sha1($fingerprint), 0, 10)`.
- `QueryOrigin::fromBacktrace(list<array{class?: string, function?: string}> $backtrace): string` → first
  `App\Repository\` frame as `ShortClass::method`; else first `App\` frame; else throws `\LogicException`.
- `enum ScenarioKind: string { case Request = 'request'; case Background = 'background'; }`
- `AllowList::isAllowed(string $origin, string $rule): bool`, entries as a `const` array in the class:
  `['origin' => 'RetentionRepository::feedIdsOverCap', 'rule' => 'full-scan', 'reason' => '…', 'issue' => '#2755']`.
  Starts empty; Task 9 fills it only with inherent background scans.
- `HardRules::violations(ScenarioKind $kind, string $origin, StatementPlan $plan): list<string>` — messages
  like `full scan of entry`, `filesort on a request reading entry`, `temporary table on a request reading entry`.
- `final readonly class BaselineEntry(string $fingerprint, StatementPlan $plan)`; `toArray()`/`fromArray()`
  (allowed: this is test code, `NoToArrayInServicesRule` covers `App\Service` only).
- `BaselineComparison::compare(string $scenario, array<string, BaselineEntry> $expected, array<string, BaselineEntry> $actual): list<string>`
  — messages: `{scenario}: {origin} — {table}: key A → B`, `… access ref → ALL`, `… rows 1.2k → 168k`
  (ratio > 2.0), `new statement {key}`, `stale baseline statement {key}`.
- `BaselineFile::read(string $path): array<string, array<string, BaselineEntry>>`,
  `BaselineFile::write(string $path, array<string, array<string, BaselineEntry>> $scenarios): void` —
  keys sorted, `JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES`, trailing newline, so the diff reads well.

- [ ] **Step 1: Capture fixtures.** On the Docker MySQL dev DB (read-only `EXPLAIN` only), save
  `EXPLAIN FORMAT=JSON` for: the unread-per-subscription query (nested loop + group), an entry-list page
  (ordering with filesort), a `NOT EXISTS` DELETE (`CanonicalItemRepository::deleteUnreferenced`), a query with
  `IN (…)` subquery materialisation, and a forced full scan (`SELECT … FROM entry IGNORE INDEX (PRIMARY) WHERE title LIKE '%x%'`).
  Save to `Fixtures/{unread-per-subscription,entry-list-page,delete-not-exists,in-subquery,full-scan}.json`.
- [ ] **Step 2: Write failing tests.**
  - `PlanReaderTest::testItReadsEveryTableOfANestedLoop` — unread fixture → tables include `subscription`,
    `entry`, `entry_state` with their keys; `usingTemporaryTable` as the fixture shows.
  - `testItFindsFilesortInTheOrderingOperation` — entry-list fixture → `usingFilesort === true`.
  - `testItReadsTheTablesOfADeleteWithASubquery` — delete fixture → `canonical_item` and `entry` present.
  - `testItReadsAMaterialisedSubquery` — in-subquery fixture → the materialised table present.
  - `StatementFingerprintTest::testInListsOfAnyLengthShareAFingerprint` — `IN (?, ?)` and `IN (?, ?, ?, ?)` equal.
  - `testLiteralsAndWhitespaceDoNotChangeTheFingerprint`.
  - `testItMapsAliasesToTables` — `FROM entry e0_ INNER JOIN entry_state e1_` → `['e0_' => 'entry', 'e1_' => 'entry_state']`.
  - `QueryOriginTest::testTheFirstRepositoryFrameNamesTheStatement`, `testItFallsBackToTheFirstAppFrame`,
    `testItThrowsWithoutAnAppFrame`.
  - `HardRulesTest::testAFullScanOfALargeTableIsAViolation` (full-scan fixture, Background → 1 message);
    `testAFullScanOfASmallTableIsNot` (`feed` with ALL → none); `testFilesortCountsOnlyForRequests`
    (entry-list fixture: Request → message, Background → none); `testAnAllowedOriginIsNotReported`.
  - `BaselineComparisonTest`: same → `[]`; key changed → message naming both keys; rows 2.1× → message;
    rows 1.9× → none; extra actual key → `new statement`; missing actual key → `stale baseline statement`.
  - `BaselineFileTest::testWriteThenReadRoundTrips` and `testOutputIsSortedAndEndsWithANewline` (tmp file).
- [ ] **Step 3: Run** `php bin/phpunit tests/Performance/Plan` → FAIL (classes missing).
- [ ] **Step 4: Implement** the classes above.
- [ ] **Step 5: Run** `php bin/phpunit tests/Performance/Plan` → PASS; `composer cs` and
  `vendor/bin/phpstan analyse tests/Performance` clean.
- [ ] **Step 6: Commit** `test(#2755): plan analysis for the SQL performance suite`.

### Task 2: Seeder core and perf bootstrap

**Files:**
- Create: `backend/tests/Performance/Seed/{PerfDataset,SeedMarker,SeedRandom,BulkInserter,UsersAndFeedsSeeder,EntriesSeeder,ReadingStateSeeder,TagsAndMutesSeeder}.php`
- Create: `backend/tests/Performance/bootstrap.php`, `backend/phpunit.perf.xml.dist`
- Modify: `backend/phpunit.dist.xml` (add `<exclude>tests/Performance/Scenario</exclude>`)

**Interfaces (Produces):**
- `SeedRandom(int $seed = 2755)` wrapping `Random\Randomizer(new Mt19937($seed))`: `pickInt(int $min, int $max): int`,
  `isChance(float $probability): bool`, `pickFrom(list<T> $values): T`.
- `BulkInserter(Connection $connection)`: `insertRows(string $table, list<string> $columns, iterable<list<mixed>> $rows, int $chunk = 1000): void`
  — multi-row `INSERT` per chunk; returns nothing; ids are assigned by the seeders (explicit ids, starting at 1),
  so seeders know foreign keys without reading back.
- `interface AreaSeederInterface { public function seed(SeedContext $context): void; }` in `Seed/`, with
  `SeedContext` (`Seed/SeedContext.php`, per-pass object: `BulkInserter $inserter`, `SeedRandom $random`,
  `\DateTimeImmutable $seededOn`, and the id ranges the earlier seeders publish: `mainUserId`,
  `otherUserIds`, `feedIds`, `subscriptionIdsByUser`, `entryIdRange`, `rootEntryIds`).
- `SeedMarker`: table `perf_seed_marker(generator_version VARCHAR(20), migrations_hash CHAR(40), seeded_on DATE)`;
  `isCurrent(Connection $connection, string $generatorVersion, string $migrationsHash, \DateTimeImmutable $today): bool`
  (false when table missing, any value differs, or `seeded_on` older than 7 days); `record(...)`.
- `PerfDataset::GENERATOR_VERSION = '1'`; `PerfDataset::seed(Connection $connection, \DateTimeImmutable $today): void`
  runs the area seeders in order, then `ANALYZE TABLE` on every table in the schema, then records the marker.
- Shape (main user = 1, others = 2–4): users 4; feeds 980 (≈15 % on a network, `network` among
  mastodon/bluesky/lemmy, ≈3 % profile feeds); subscriptions 902/200/20/10, with `marked_read_until` on ≈10 %;
  entries ≈170 000 over 980 feeds, per-feed counts skewed (a few feeds over the retention cap, many small),
  `effective_date`/`created_at` spread over the retention window ending at `$today`, ≈1.5 % with `parent_id`
  set to an earlier root of the same feed, ≈12 500 canonical items shared by ≈7 % of entries across feeds,
  url-hash duplicates across feeds for ≈3 %; entry_state for the main user ≈4 000 rows (read/hidden,
  favorite, kept, viewed); muted entries ≈550 and ≈10 muted terms; a tag tree of 23 tags, 3 levels, with
  `subscription_tag` ≈1 100. Column lists come from `migrations/` and `src/Entity`; every NOT NULL column gets
  a plausible value.
- `bootstrap.php`: requires autoload, boots Dotenv, refuses unless `APP_ENV=test` and the URL is MySQL with a
  dbname starting `feedreader_test_perf`; if `SeedMarker::isCurrent` is false: `doctrine:database:drop --force --if-exists`,
  `doctrine:database:create`, `doctrine:migrations:migrate --no-interaction`, then `PerfDataset::seed`
  (boot a test kernel to get the `Connection`). It never drops a current dataset.
- `phpunit.perf.xml.dist`: copy of `phpunit.dist.xml`'s `<php>` block, `bootstrap="tests/Performance/bootstrap.php"`,
  one suite `tests/Performance/Scenario`, extensions DAMA + `App\Tests\Performance\Scenario\PerfTimingsExtension`
  (Task 3 creates it; add the line in Task 3).

- [ ] **Step 1: Write failing tests** (normal suite, no MySQL): `SeedRandomTest::testTheSameSeedGivesTheSameSequence`;
  `SeedMarkerTest` on SQLite via `DbTestCase`: `testAMissingTableIsNotCurrent`, `testADifferentHashIsNotCurrent`,
  `testASeedOlderThanSevenDaysIsNotCurrent`, `testARecordedMarkerIsCurrent`.
- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** → PASS.
- [ ] **Step 5: Seed for real** (foreground):
  `APP_ENV=test DATABASE_URL="mysql://feedreader:<pw>@127.0.0.1:33306/feedreader_test_perf?serverVersion=8.4&charset=utf8mb4" php tests/Performance/bootstrap.php`
  (password from `docker compose exec -T php printenv DATABASE_URL`). Expected: finishes under ~2 min; then
  `SELECT COUNT(*) FROM entry` ≈170k and `SELECT COUNT(*) FROM subscription WHERE user_id = 1` = 902.
  A second invocation returns at once (marker current).
- [ ] **Step 6: Commit** `test(#2755): seed a realistic MySQL dataset for the performance suite`.

### Task 3: Harness and the counts scenario — the spike

**Files:**
- Create: `backend/tests/Performance/Scenario/{PerfTestCase,CapturedStatement,PerfRun,PerfTimingsExtension,CountsScenarioTest}.php`
- Modify: `backend/phpunit.perf.xml.dist` (timings extension)

**Interfaces:**
- Consumes: Task 1 (all), Task 2 dataset (main user id 1).
- Produces:
  - `final readonly class CapturedStatement(string $sql, list<mixed> $params, list<mixed> $types, string $origin)`.
  - `abstract class PerfTestCase extends KernelTestCase`:
    `protected function captureStatements(callable $scenario): list<CapturedStatement>` — clears
    `doctrine.debug_data_holder`, runs `$scenario`, reads `getData()['default']`, keeps `SELECT`, `UPDATE`,
    `DELETE`, `INSERT … SELECT` (drops `SAVEPOINT`, `RELEASE`, `SET`, plain `INSERT … VALUES`, transaction
    control), records wall ms with `PerfRun::recordTiming(string $scenario, float $milliseconds)`;
    `protected function assertPlans(string $scenario, ScenarioKind $kind, list<CapturedStatement> $statements): void`
    — `EXPLAIN FORMAT=JSON` each (same params/types), `HardRules` → fail with all messages joined; then, when
    `PERF_UPDATE_BASELINE=1`, hands the entries to `PerfRun::recordEntries(string $scenario, array<string, BaselineEntry> $entries)` for the
    extension to write; otherwise `BaselineComparison` against `tests/Performance/baseline.json` → fail with
    all messages. A missing baseline file in compare mode fails with "run composer perf:update".
    Identical keys within a scenario (same statement run per feed) collapse to the entry with the highest rows.
    `protected function mainUser(): User` (id 1).
  - `PerfTimingsExtension` (PHPUnit `Extension`): on `ExecutionFinished` prints a table `scenario | ms` headed
    "Timings (informational, not asserted)", and in update mode writes the collected entries with `BaselineFile::write`
    (whole-file rewrite, so removed scenarios disappear).
- `CountsScenarioTest::testCountsPoll` (Request): `SurfaceTallies::buildTallies` for the main user (read its
  signature in `src/Service/Curation/Trending/SurfaceTallies.php`); this covers all of `SubscriptionTallyReader`
  and the trending unopened tally.

- [ ] **Step 1: Verify capture source.** In `CountsScenarioTest`, assert the captured list is non-empty and the
  origins include `UnreadCountRepository::perSubscription` and `SubscriptionEntryCountRepository::forUser`. If
  `doctrine.debug_data_holder` carries no backtrace in the test env, extend `App\Tests\Support\QueryRecorder`
  to record params, types and `debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS)` instead, keeping its existing API.
- [ ] **Step 2: Spike — the #2753 plan.** The branch carries #2753's covering index `idx_entry_feed_root`
  (`feed_id, parent_id, effective_date, canonical_item_id`, migration `Version20261206120000`). Run the scenario
  with `PERF_UPDATE_BASELINE=1` into a scratch baseline; expected: the `entry` plan of both counts origins uses
  `idx_entry_feed_root`. Then `DROP INDEX idx_entry_feed_root ON entry` on the perf DB by hand, explain the two
  counts statements again; expected: key `idx_entry_parent` for both, as on the dev DB before #2753. If not,
  tune Task 2's shape (per-feed skew, reply share, more entries; dev DB distributions may be read read-only)
  and reseed (bump `GENERATOR_VERSION`). If no shape does it: **stop and report**.
- [ ] **Step 3: Prove the baseline catches it.** With the index still dropped, run compare mode against the
  scratch baseline. Expected: FAIL naming `UnreadCountRepository::perSubscription` and
  `SubscriptionEntryCountRepository::forUser` with `key idx_entry_feed_root → idx_entry_parent`. Quote the
  output in the report. Recreate the index (or reseed). Do not commit the scratch baseline.
- [ ] **Step 4: Stability.** Two update-mode runs in a row on one seed produce identical keys and rows within 2×.
  If rows wobble beyond that, set `STATS_SAMPLE_PAGES=100` on the large tables at the end of `PerfDataset::seed`
  and re-check.
- [ ] **Step 5: Commit** `test(#2755): capture and explain the counts poll`.

### Task 4: `composer perf` and the skip check

**Files:**
- Create: `backend/bin/perf.sh`
- Modify: `backend/composer.json` (`"perf": "bin/perf.sh"`, `"perf:update": "bin/perf.sh --force --update"`)

**Interfaces:** `bin/perf.sh [--force] [--update]`
- Skip: unless `--force`, collect `git diff --name-only origin/develop...HEAD`, `git diff --name-only HEAD`,
  `git ls-files --others --exclude-standard`; if none starts with a Global-Constraints skip path, print
  `composer perf: no query-bearing file changed since origin/develop — skipped (use --force to run).` and exit 0.
- DB: `PERF_DATABASE_URL` if set, else take the php container's `DATABASE_URL`
  (`docker compose exec -T php printenv DATABASE_URL`), swap host:port for `127.0.0.1:33306` and dbname for
  `feedreader_test_perf`. If MySQL is unreachable (`php -r` PDO connect), print
  `Docker MySQL not reachable on 127.0.0.1:33306 — start the stack: docker compose up -d` and exit 1.
- Run: `APP_ENV=test DATABASE_URL=… [PERF_UPDATE_BASELINE=1] php vendor/bin/phpunit -c phpunit.perf.xml.dist`.
- Must work from a worktree (native PHP; nothing goes through the bind-mounted container except reading the URL).

- [ ] **Step 1:** `shellcheck bin/perf.sh` clean.
- [ ] **Step 2: Verify skip:** on a scratch branch with only a docs change, `composer perf` prints the skip line, exit 0.
- [ ] **Step 3: Verify unreachable:** `PERF_DATABASE_URL=mysql://x:y@127.0.0.1:1/feedreader_test_perf composer perf -- --force` → the hint, exit 1.
- [ ] **Step 4: Verify run:** `composer perf -- --force` runs the counts scenario (it fails on the missing
  baseline with "run composer perf:update" — expected at this point).
- [ ] **Step 5: Commit** `build(#2755): composer perf runs the suite only when queries change`.

### Task 5: Remaining seed areas

**Files:** Create `backend/tests/Performance/Seed/{CurationSeeder,TrendingAndStreamSeeder,SocialAndHistorySeeder}.php`;
modify `PerfDataset.php` (register them, bump `GENERATOR_VERSION` to `'2'`).

Shape: `entry_category` ≈280k over ≈41k categories; 13 saved searches with ≈11.5k `saved_search_entry` rows;
one completed recommendation run with ≈2 500 items for the main user; Your stream enabled for the main user
with ≈20 words and ≈600 `your_stream_entry` rows; ≈7 000 trending stories (main user) with ≈20k
`trending_story_entry` and ≈17k placements, some due for an AI title; ≈33k `subscription_day` rows (last 60
days); ≈8 700 shared links, ≈12k link cards, ≈8k share enrichments (some pending, on social feeds); labels if
`LabelRepository::countTalliesForUser` needs them; `entry_transcript` ≈750.

- [ ] **Step 1:** Reseed; row counts within 20 % of the shape above (one `SELECT COUNT(*)` per table, quoted).
- [ ] **Step 2:** The normal suite's `tests/Performance/Plan` and `Seed` tests still pass.
- [ ] **Step 3: Commit** `test(#2755): seed curation, trending, stream and history data`.

### Task 6: Reader list, curation and search scenarios

**Files:** Create `Scenario/{EntryListScenarioTest,CurationListScenarioTest,SearchScenarioTest,ActivityScenarioTest}.php`.

All `ScenarioKind::Request`, main user. One test method per scenario; the scenario name is
`{ShortTestClass}::{method}`.
- `EntryListScenarioTest`: `EntryListRepository::listForUser` (`src/Repository/EntryListRepository.php:47`) for
  all items, one big feed, a top-level tag (descendants), a feed group, a network, unread, favorites, kept,
  viewed, liked; for all items also page 2 via the first page's cursor; `listMutedForUser`; `countLikedForUser`.
- `CurationListScenarioTest`: `ForYouFeed::page`; `YourStreamEntryRepository::listMembers`;
  `SavedSearchTallies` list; `SavedSearchEntries::list` all and one; `TrendingStories::forReader`;
  `TrendingStoryEntries::list` for one story.
- `SearchScenarioTest`: `LikeEntrySearch::search` with a common word and a rare one.
- `ActivityScenarioTest`: `ReadingActivityCounter` (the `/api/reading/activity` path),
  `LabelRepository::countTalliesForUser`, `RecommendationForYouSummaryProvider`.

Read each entry point's signature from the file the spec's inventory names; build arguments from the seeded ids.

- [ ] **Step 1:** Run `composer perf -- --force --update` into a scratch baseline (not committed); every test
  passes the hard rules **or** fails with a message — list every hard-rule failure in the report (they feed Task 9).
- [ ] **Step 2: Commit** `test(#2755): explain the reader's list, curation and search paths`.

### Task 7: Mark-read scenarios

**Files:** Create `Scenario/MarkReadScenarioTest.php`. `ScenarioKind::Request`.

One method per scope: `MarkReadService::mark` for all items, a feed, a tag, a network, a group;
`MarkEntriesReadService` with 50 ids; For you (`ForYouMarkReadService`); Your stream; one saved search; search
(`SearchMarkReadService`); a trending story. Each runs in DAMA's transaction.

- [ ] **Step 1: Leak test:** `testMarkReadLeavesTheDatasetAsSeeded` — in a fresh test after the others (use
  `#[Depends]` or order by name), the count of `entry_state` rows with `is_hidden = 1` for the main user equals
  the value right after seeding (store it in the marker table at seed time as `hidden_states`).
- [ ] **Step 2:** Scratch update run; report hard-rule failures.
- [ ] **Step 3: Commit** `test(#2755): explain mark-read in every scope`.

### Task 8: Background scenarios

**Files:** Create `Scenario/{PruneScenarioTest,BackgroundSweepScenarioTest}.php`. `ScenarioKind::Background`.

- `PruneScenarioTest::testPrune`: `EntryPruner::prune` (`src/Service/Ingestion/Retention/EntryPruner.php:45`);
  `testSubscriptionHistory`: `SubscriptionHistoryRecorder`.
- `BackgroundSweepScenarioTest`: `TrendingSnapshotBuilder` for the main user (LLM collaborators are already
  stubbed in `config/services_test.yaml`); `StoryTitleTask` due lookup; `YourStreamBackground` and
  `YourStreamWordBuilder`; `SettledCeiling` + one `SavedSearchMembershipsTickSweep` tick; the refresh lookups —
  `EntryDuplicateAttacher::findCopiesByUrlHash`, the url-hash lookup per feed, and
  `ShareEnrichmentRepository::hasPendingForFeed` for a social feed.
- [ ] **Step 1: Leak test:** `testPruneLeavesTheDatasetAsSeeded` — `entry` row count equals the seeded count
  (store `entry_rows` in the marker).
- [ ] **Step 2:** Scratch update run; report hard-rule failures.
- [ ] **Step 3: Commit** `test(#2755): explain the worker's prune and sweeps`.

### Task 9: Optimise what the suite found, then commit the baseline

For each hard-rule failure from Tasks 6–8, and each statement whose `EXPLAIN ANALYZE` on the dev DB reads far
more rows than it returns, in order of the dev DB's total time (spec inventory):

- [ ] **Step 1 (per finding):** decide fix vs allow-list. Allow-list only a scan inherent to a background job
  (reason + `#2755`). Otherwise fix the query or index:
  - a functional test first if the change could alter results (existing tests must stay green);
  - an index change ships as a migration for MySQL and SQLite plus the `#[ORM\Index]` on the entity, so
    `doctrine:schema:validate` stays clean;
  - commit `perf(#2755): <what>` with before/after `EXPLAIN` (access, key, rows) and dev-DB
    `EXPLAIN ANALYZE` times in the body.
- [ ] **Step 2: Merge** `origin/develop` into the branch; reseed if `migrations/` changed (the marker does it).
  Confirm `idx_entry_feed_root` exists on the perf DB (`SHOW INDEX FROM entry`) before generating.
- [ ] **Step 3: Generate** `composer perf:update`; commit `tests/Performance/baseline.json` and the allow-list
  with `test(#2755): baseline of the hot query plans`.
- [ ] **Step 4: Prove:** `composer perf -- --force` passes twice in a row. Then drop the covering index on the
  perf DB by hand, rerun → FAIL naming both counts origins (quote it), recreate it (or reseed).
- [ ] **Step 5: Prove each hard rule live once:** temporarily `IGNORE INDEX` a request statement to force a full
  scan → FAIL `full scan of entry`; revert. Quote the output.

### Task 10: Documentation and workflow

**Files:** Create `docs/performance-suite.md`; modify `CLAUDE.md`.

- `docs/performance-suite.md`: what it checks; running (`composer perf`, `--force`, `perf:update`); the
  skip paths; reading a failure (each message kind from Task 1 with an example); when updating the baseline is
  right (intended plan change, reviewed in the `baseline.json` diff) and when it is not (fix the query/index);
  adding a scenario; adding an allow-list entry (reason + issue); the dataset and reseed rules; MySQL 8.4 only.
- `CLAUDE.md`: under Backend commands add `composer perf` and `composer perf:update` one-liners; in "Gate
  cadence → Once, before the PR" add `composer perf` (skips itself when no query changed); not in CI.
- [ ] **Step 1: Commit** `docs(#2755): how to run and read the SQL performance suite`.
