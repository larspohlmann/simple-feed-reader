# SQLite: partial idx_entry_parent and fresh statistics after migrations Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** On SQLite, thread-root queries (`parent_id IS NULL`) can no longer be planned from `idx_entry_parent`, and an upgrade never leaves the planner on stale statistics.

**Architecture:** DBAL cannot express a partial index on SQLite (`SQLitePlatform::supportsPartialIndexes()` is false, and `SQLiteSchemaManager` never reads an index's `WHERE`), so the mapping stays a plain `idx_entry_parent` and the partial shape is SQLite-only DDL with one home, `App\Doctrine\EntryParentIndex`, applied by a migration and by `tests/bootstrap.php` (as `EntrySearchIndex` is). Because introspection ignores the `WHERE`, `doctrine:schema:validate` sees plain-vs-plain and passes. A Doctrine listener on `onMigrationsMigrated` runs `PlannerStatisticsRepository::refresh()` (already SQLite-only, `analysis_limit = 400`) after every non-dry-run migrate that executed something.

**Tech Stack:** Symfony 8.1, Doctrine ORM/DBAL 4, doctrine/migrations (events come through the EntityManager's EventManager, `DependencyFactory::getEventManager()`), SQLite 3.53 / MySQL 8.

**Spec:** GitHub issue #2772 (`gh issue view 2772`).

## Global Constraints

- SQLite index text exactly `CREATE INDEX idx_entry_parent ON entry (parent_id) WHERE parent_id IS NOT NULL`.
- MySQL keeps the plain `idx_entry_parent`; the new migration changes nothing there.
- `Entry.php`'s `#[ORM\Index(name: 'idx_entry_parent', columns: ['parent_id'])]` stays as is (a `where` option would make `schema:validate` fail on both engines: the comparator's `samePartialIndex` sees mapped-with-where vs introspected-without).
- The statistics refresh goes through `PlannerStatisticsRepository::refresh()`; no second `ANALYZE` site.
- Commits `type(#2772): lower-case summary`; no attribution lines.
- Gate cadence per CLAUDE.md: per task only the covering tests plus `composer cs`/`composer stan` on changed files.

## Review Focus

1. **A later SQLite migration that rebuilds `entry`** (DBAL's table-copy ALTER) recreates `idx_entry_parent` from introspection — plain again, silently. Task 1 adds the CLAUDE.md gotcha next to the FTS one.
2. **`doctrine:migrations:migrate --dry-run` on a production install** must not run `ANALYZE` — Task 2 tests it.
3. **MySQL migration leg:** a skipped migration must still be recorded as executed, and `schema:validate` stays green — Task 1 Step 6 runs the leg on Docker MySQL.
4. **Child lookups and the `fk_entry_parent` cascade** still need the index: `parent_id = ?` must use the partial index — Task 1 pins it with `EXPLAIN QUERY PLAN`.
5. **The native SQLite suite** must run on the production shape, not the metadata shape — Task 1 applies the partial index in `tests/bootstrap.php`.

---

### Task 1: SQLite builds idx_entry_parent as a partial index

**Files:**
- Create: `backend/src/Doctrine/EntryParentIndex.php`
- Create: `backend/migrations/Version20261207130000.php`
- Modify: `backend/tests/bootstrap.php` (next to the `EntrySearchIndex::install()` loop)
- Modify: `CLAUDE.md` (Gotchas, the FTS5 bullet)
- Test: `backend/tests/Doctrine/EntryParentIndexTest.php`, `backend/tests/Migrations/Version20261207130000Test.php`

**Interfaces:**
- Produces: `final readonly class EntryParentIndex` with `public const string NAME = 'idx_entry_parent'`, `public static function installPartial(): array` (`list<string>`: `DROP INDEX IF EXISTS idx_entry_parent`, then the partial CREATE from Global Constraints) and `public static function installFull(): array` (`list<string>`: the DROP, then `CREATE INDEX idx_entry_parent ON entry (parent_id)`). Docblock: one line saying DBAL cannot map the partial shape, so a SQLite migration that rebuilds `entry` runs `installPartial()` again.

- [ ] **Step 1: Write the failing tests**
  - `EntryParentIndexTest` (plain `TestCase`, in-memory `pdo_sqlite`, an `entry (id INTEGER PRIMARY KEY, parent_id INTEGER DEFAULT NULL)` table with a plain `idx_entry_parent`; fill 200 rows, 195 with `parent_id NULL`, then `ANALYZE`):
    - `testInstallPartialLeavesOnlyParentedEntriesInTheIndex`: after running `installPartial()`, `SELECT sql FROM sqlite_master WHERE name = 'idx_entry_parent'` equals the Global Constraints text.
    - `testThreadRootsArePlannedWithoutTheIndex`: after `installPartial()` + `ANALYZE`, the `detail` column of `EXPLAIN QUERY PLAN SELECT id FROM entry WHERE parent_id IS NULL` contains no `idx_entry_parent`.
    - `testChildLookupStillUsesTheIndex`: same setup, `EXPLAIN QUERY PLAN SELECT id FROM entry WHERE parent_id = 5` contains `idx_entry_parent`.
    - `testInstallFullRestoresThePlainIndex`: after `installPartial()` then `installFull()`, the `sqlite_master` sql equals `CREATE INDEX idx_entry_parent ON entry (parent_id)`.
  - `Version20261207130000Test` (pattern of `Version20261206120000Test`, `require_once` the migration):
    - `testUpMakesTheIndexPartialOnSqlite` / `testDownMakesItPlainAgain`: `sqlite_master` sql as above.
    - `testMySqlKeepsThePlainIndex`: connection `DriverManager::getConnection(['driver' => 'pdo_mysql', 'serverVersion' => '8.0.36'])` (no server needed for the platform); `up(new Schema())` throws `Doctrine\Migrations\Exception\SkipMigration`.
- [ ] **Step 2: Run them to verify they fail**
  Run: `php bin/phpunit tests/Doctrine/EntryParentIndexTest.php tests/Migrations/Version20261207130000Test.php` → errors: class `EntryParentIndex` / migration file not found.
- [ ] **Step 3: Implement** `EntryParentIndex` (Interfaces above) and the migration: description `Partial idx_entry_parent on SQLite (#2772).`; `up`/`down` first `skipIf(DatabasePlatform-is-MySQL, 'MySQL has no partial indexes; it keeps the plain idx_entry_parent.')` (check via `AbstractMySQLPlatform` as the sibling migrations do), then `addSql` each statement of `installPartial()` / `installFull()`; `isTransactional()` true (SQLite only reaches the DDL).
- [ ] **Step 4:** In `tests/bootstrap.php`, run `EntryParentIndex::installPartial()` on `$sqlite` after the search index loop; extend that loop's comment to name both. In `CLAUDE.md` Gotchas, extend the FTS5 bullet: such a migration also runs `EntryParentIndex::installPartial()`, as DBAL's rebuild recreates the index without its `WHERE`.
- [ ] **Step 5: Run the tests** → PASS. Break-test each pin: drop the `WHERE` in `installPartial()` (quote the two FAILs), restore from a scratchpad copy; remove the `skipIf` (quote the MySQL FAIL), restore. Also run `php bin/phpunit tests/Repository/EntryListTest.php` → PASS (suite on the new bootstrap shape).
- [ ] **Step 6: Migration leg, both engines.** SQLite: `DATABASE_URL=sqlite:///%kernel.project_dir%/var/migration-check.db`, `rm -f var/migration-check.db`, `bin/console doctrine:migrations:migrate --no-interaction`, `bin/console doctrine:schema:validate` → both OK; `sqlite3 var/migration-check.db "SELECT sql FROM sqlite_master WHERE name='idx_entry_parent'"` → the partial text. MySQL: `docker compose exec php bin/console doctrine:migrations:migrate --no-interaction` (the dev DB, migrate only, never drop it) → the version reported as skipped, then `doctrine:migrations:status` lists it as executed, and `doctrine:schema:validate` OK.
- [ ] **Step 7: Lint and commit** — `composer cs`, `composer stan` on the changed files → clean.

  ```bash
  git add backend/src/Doctrine/EntryParentIndex.php backend/migrations/Version20261207130000.php backend/tests/bootstrap.php backend/tests/Doctrine/EntryParentIndexTest.php backend/tests/Migrations/Version20261207130000Test.php CLAUDE.md
  git commit -m "perf(#2772): sqlite indexes only parented entries in idx_entry_parent"
  ```

### Task 2: Planner statistics refresh after every migrate run

**Files:**
- Create: `backend/src/Doctrine/PlannerStatisticsAfterMigrationListener.php`
- Test: `backend/tests/Doctrine/PlannerStatisticsAfterMigrationListenerTest.php`

**Interfaces:**
- Consumes: `App\Repository\PlannerStatisticsRepository::refresh(): void`; `App\Tests\Support\PlannerProbeTable`.
- Produces: `#[AsDoctrineListener(event: Doctrine\Migrations\Events::onMigrationsMigrated)] final readonly class PlannerStatisticsAfterMigrationListener`, constructor `(PlannerStatisticsRepository $plannerStatistics)`, `public function onMigrationsMigrated(MigrationsEventArgs $event): void` — returns on `$event->getMigratorConfiguration()->isDryRun()`, else `refresh()`. (doctrine/migrations does not dispatch the event for an empty plan, so no plan check.)

- [ ] **Step 1: Write the failing tests** — `KernelTestCase` on the SQLite test database, following `tests/Service/Operations/Worker/RefreshPlannerStatisticsHandlerTest.php` for the probe table setup and teardown. Dispatch through the real wiring: `self::getContainer()->get('doctrine.orm.entity_manager')->getEventManager()->dispatchEvent(Events::onMigrationsMigrated, new MigrationsEventArgs($connection, new MigrationPlanList([], Direction::UP), $configuration))`.
  - `testAMigrateRunRefreshesThePlannerStatistics`: `PlannerProbeTable::createAnalyzedAtTwoRowsThenFilled`, dispatch with `new MigratorConfiguration()` → `readStatistics` is `['102 15']`.
  - `testADryRunLeavesThemAlone`: same, `(new MigratorConfiguration())->setDryRun(true)` → `['2 1']`.
- [ ] **Step 2: Run them to verify they fail**
  Run: `php bin/phpunit tests/Doctrine/PlannerStatisticsAfterMigrationListenerTest.php` → the first FAILs with `['2 1']`; the second passes (it guards the dry-run branch, break-tested in Step 4).
- [ ] **Step 3: Implement** the listener (Interfaces above). Docblock one line: the app otherwise refreshes statistics only daily, and an index a migration added has none until then.
- [ ] **Step 4: Run the tests** → PASS. Break-test: drop the dry-run guard → quote the FAIL of `testADryRunLeavesThemAlone`; restore. Then end-to-end on the Task 1 SQLite file: `sqlite3 var/migration-check.db "DELETE FROM sqlite_stat1"`, `bin/console doctrine:migrations:migrate prev --no-interaction` then `migrate --no-interaction` (same `DATABASE_URL`) → `SELECT count(*) FROM sqlite_stat1` > 0 (on an empty database `ANALYZE` writes rows only for non-empty tables; if 0, insert one feed + entry row first and quote what you did).
- [ ] **Step 5: Lint and commit** — `composer cs`, `composer stan` on the changed files → clean.

  ```bash
  git add backend/src/Doctrine/PlannerStatisticsAfterMigrationListener.php backend/tests/Doctrine/PlannerStatisticsAfterMigrationListenerTest.php
  git commit -m "perf(#2772): refresh sqlite planner statistics after a migrate run"
  ```

### Controller check after the tasks (not an implementer step)

Re-copy ganesh's database into `backend/var/ganesh-copy/` (the probes mutated the old copy), migrate the copy with this branch (the listener runs `ANALYZE`), then time the issue's eight operations with `ops.php` and check `EXPLAIN QUERY PLAN` of the thread-root queries: every number near the issue's last column, no thread-root plan on `idx_entry_parent`.
