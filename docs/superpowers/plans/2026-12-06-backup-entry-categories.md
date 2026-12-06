# Backup Entry Categories Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An account backup carries each entry's feed-declared categories, and a restore writes them back for the entries it creates, so category mutes match restored entries.

**Architecture:** `EntryCategoryWriter` gains an entry-plus-raw-categories entry point shared by ingest and restore. The export walk reads categories per batch (like link cards) into `EntryCompanionsModel`, and `EntryLine` writes and parses a `categories` list. `RestoreEntryLoader` hands the created entries' categories to the writer right after inserting them, before `RestoredEntryFinisher` settles (mute matching).

**Tech Stack:** Symfony 8.1 / PHP 8.5 / Doctrine.

**Spec:** `docs/superpowers/specs/2026-12-06-backup-entry-categories-design.md` (issue #2747)

## Global Constraints

- Line field: `categories` on the `entry` line, a list of `{"label": string, "scheme": string|null}` in declared order (`EntryCategory.position`); `scheme` is `null` when the category has none (stored `''`).
- Optional field: `BackupSchema::VERSION` stays `3`; a line without `categories` restores no categories.
- Restore writes categories only for entries the restore creates; an entry the instance already holds keeps its own.
- Restore normalises through `CategoryNormalizer` (trim, collapse, de-dupe on canonical key + scheme, cap 30, label 128 / scheme 255) and finds-or-creates `Category`, exactly as ingest.
- Categories are written before `RestoredEntryFinisher::finishCreated` runs.
- CLAUDE.md house rules (names, method verbs, queries in `src/Repository`, PHPMD-clean touched files, no needless comments). Commits `feat(#2747): …`, no attribution.
- Gate cadence per task: covering tests + `composer cs` / PHPStan / PHPMD on changed files. Foreground commands only.

## Review Focus

1. A line whose `categories` holds junk (non-object item, missing or non-string label, blank label) → that item is dropped, the entry still restores (Task 2 test `testCategoriesSkipMalformedItems`).
2. An entry the instance already holds with other categories → restore leaves them unchanged and adds none (Task 3 test `testAnExistingEntryKeepsItsOwnCategories`).
3. A file from before this change (no `categories`) → entries restore without categories, no error (Task 3 test `testALineWithoutCategoriesRestoresNone`).
4. The same label twice in a line, or 31 labels → de-duplicated and capped by the normaliser (Task 3 test `testRestoredCategoriesAreNormalisedLikeIngest`).
5. A category row that already exists on the instance → reused, not duplicated (Task 3 test, same).

---

### Task 1: Writer entry point for raw categories

**Files:**
- Modify: `backend/src/Service/Ingestion/Ingest/EntryCategoryWriter.php`
- Test: `backend/tests/Service/Ingestion/Ingest/EntryCategoryWriterTest.php`

**Interfaces:**
- Produces: `EntryCategoryWriter::attachCategories(list<array{0: Entry, 1: list<ParsedCategoryModel>}> $entriesWithCategories): void` — normalise, resolve, persist links; caller flushes. `attach(list<array{0: Entry, 1: ParsedEntryModel}>)` keeps its signature and delegates (`[$entry, $parsed->categories]`).

- [ ] **Step 1: Failing tests** in `EntryCategoryWriterTest`:
  - `testAttachCategoriesWritesLinksForAnEntryReference`: a persisted+flushed entry, cleared EM, `attachCategories([[$entityManager->getReference(Entry::class, $id), [new ParsedCategoryModel('Sponsored'), new ParsedCategoryModel('Tech', 'https://x.example/tax')]]])`, flush → `entry_category` rows for that entry: labels `['Sponsored', 'Tech']` at positions `[0, 1]`, second category's scheme `'https://x.example/tax'`.
  - `testAttachCategoriesReusesAnExistingCategory`: a `Category('sponsored', '')` already persisted → after attach, `category` row count unchanged and the link names it.
- [ ] **Step 2:** `php bin/phpunit tests/Service/Ingestion/Ingest/EntryCategoryWriterTest.php` → FAIL (undefined method).
- [ ] **Step 3:** Implement per Interfaces; `normalizeEach` takes the generalised pairs.
- [ ] **Step 4:** Same command plus `tests/Service/Ingestion/Ingest` → PASS; cs/stan/md on the file clean.
- [ ] **Step 5:** `git commit -m "feat(#2747): category writer takes raw categories per entry"`

---

### Task 2: Export and parse `categories` on the entry line

**Files:**
- Modify: `backend/src/Repository/EntryCategoryRepository.php`
- Modify: `backend/src/Service/Operations/Backup/Model/EntryCompanionsModel.php`
- Modify: `backend/src/Service/Operations/Backup/Dto/EntryLine.php`
- Modify: `backend/src/Service/Operations/Backup/Pass/BackupPartWalk.php` (and its factory/constructor wiring if it injects repositories)
- Modify: `backend/tests/Support/BackupFieldDeclarations.php`, `backend/tests/Service/Operations/Backup/Support/BackupSchemaCoverageTest.php`, `backend/tests/Support/FullyPopulatedAccount.php`
- Test: `backend/tests/Repository/EntryCategoryRepositoryTest.php` (create if absent), `backend/tests/Service/Operations/Backup/Dto/EntryLineTest.php`

**Interfaces:**
- Produces:
  - `EntryCategoryRepository::findDeclaredByEntryIds(list<int> $entryIds): array<int, list<ParsedCategoryModel>>` — joins `Category` for the scheme, ordered by position; scheme `''` becomes `null`; `[]` for no ids without a query.
  - `EntryCompanionsModel::__construct(list<LinkCardContent> $linkCards = [], ?EntryOrigin $origin = null, list<ParsedCategoryModel> $categories = [])`
  - `EntryLine::$categories` (`list<ParsedCategoryModel>`, default `[]`), filled from companions in `fromEntry`, written by `toBackupLine()` as `categories`, parsed in `fromLine()`.

- [ ] **Step 1: Failing tests**
  - Repository `testDeclaredCategoriesComeInPositionOrderWithTheirScheme`: entry with categories (`'Tech'`, scheme `'https://x.example/tax'`) at position 1 and `'Sponsored'` (scheme `''`) at position 0 → `[$id => [ParsedCategoryModel('Sponsored', null), ParsedCategoryModel('Tech', 'https://x.example/tax')]]` (assertEquals); an entry without categories is absent from the map.
  - `EntryLineTest::testCategoriesRoundTripThroughTheLine`: `fromLine(toBackupLine-decoded)` keeps `[('Sponsored', null), ('Tech', 'https://x.example/tax')]`, and the decoded line holds `categories: [{"label":"Sponsored","scheme":null},{"label":"Tech","scheme":"https://x.example/tax"}]`.
  - `EntryLineTest::testALineWithoutCategoriesParsesToNone`: `categories` === `[]`.
  - `EntryLineTest::testCategoriesSkipMalformedItems`: `categories: ["x", {"scheme":"s"}, {"label": 5}, {"label":"  "}, {"label":"Ok","scheme":7}]` → `[ParsedCategoryModel('Ok', null)]` (blank labels dropped here; non-string scheme read as null).
  - Coverage: `FullyPopulatedAccount` gives one entry a category with a scheme; `BackupFieldDeclarations` declares `EntryCategory` like `LinkCard` (`'entry' => 'categories', 'position' => 'categories', 'label' => 'categories.label', 'category' => ['categories.label', 'categories.scheme']`, `KIND_OF` → `KIND_ENTRY`); `BackupSchemaCoverageTest` moves `EntryCategory` out of `INSTANCE_SCOPED` and rewords `Category`'s note to say an entry line carries label and scheme and a restore finds or creates the row (as for `SharedLink`).
- [ ] **Step 2:** `php bin/phpunit tests/Repository/EntryCategoryRepositoryTest.php tests/Service/Operations/Backup/Dto/EntryLineTest.php tests/Service/Operations/Backup/Support/BackupSchemaCoverageTest.php` → FAIL.
- [ ] **Step 3:** Implement per Interfaces; `BackupPartWalk::bufferBatch` reads `findDeclaredByEntryIds($entryIds)` beside the link cards and passes them in the companions.
- [ ] **Step 4:** Step 2's command plus `tests/Service/Operations/Backup` → PASS; cs/stan/md on changed src clean.
- [ ] **Step 5:** `git commit -m "feat(#2747): backup entry lines carry their categories"`

---

### Task 3: Restore writes the created entries' categories

**Files:**
- Modify: `backend/src/Service/Operations/Backup/Pass/RestoreEntryLoader.php` (`insertBufferedEntries`)
- Modify: `backend/src/Service/Operations/Backup/Factory/RestoreEntryLoaderFactory.php` (inject `EntryCategoryWriter`)
- Modify: `docs/backup.md` (entry row: `categories`, each `label` and `scheme`, a file without it restores none, only for articles the restore creates; remove `Category` and `EntryCategory` from the left-out table)
- Test: `backend/tests/Service/Operations/Backup/AccountRestorerTest.php` (and any test that builds the loader factory by hand)

**Interfaces:**
- Consumes: Task 1 `attachCategories`; Task 2 `EntryLine::$categories`.
- Produces: after `recordCreatedIds` returns `array<string guidHash, int id>`, the loader calls `attachCategories` with `[getReference(Entry::class, $id), $line->categories]` for each fresh line with categories, then flushes, inside the existing `DbalException` → `BackupLoadFailedException::duringEntries` guard.

- [ ] **Step 1: Failing tests** in `AccountRestorerTest` (follow `testATitleTermRoundTripsAndRematchesOnlyTheWholeTitle`):
  - `testACategoryTermRoundTripsAndRematchesARestoredEntry`: entry with categories `Sponsored`, `News`, a Category term `sponsored`; backup, delete every feed, restore → the restored entry's `entry_category` labels are `['Sponsored', 'News']` in order, and `muted_entry` names that entry for the user.
  - `testAnExistingEntryKeepsItsOwnCategories`: entry with category `Sponsored`; backup; then replace that entry's categories on the instance with `Local` and restore without deleting feeds (as `testARestoreCanBeRerunAfterItself` does, `'REPLACE'`) → the entry's labels are still `['Local']`.
  - `testALineWithoutCategoriesRestoresNone`: restore an entry part whose entry line has its `categories` key removed (edit the decoded line as other tests edit lines) → entry restored, zero `entry_category` rows for it.
  - `testRestoredCategoriesAreNormalisedLikeIngest`: entry line with `categories` holding `Sponsored`, ` sponsored `, and 30 further distinct labels, with a `Category('sponsored','')` already on the instance → 30 links, one `category` row for `sponsored`.
- [ ] **Step 2:** `php bin/phpunit tests/Service/Operations/Backup/AccountRestorerTest.php` → FAIL (no category rows).
- [ ] **Step 3:** Implement per Interfaces; update docs/backup.md.
- [ ] **Step 4:** `php bin/phpunit tests/Service/Operations/Backup tests/Service/Ingestion/Ingest` → PASS; cs/stan/md clean.
- [ ] **Step 5:** `git commit -m "feat(#2747): restore writes the categories of the entries it creates"`
