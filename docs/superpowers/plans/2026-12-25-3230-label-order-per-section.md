# Label Order per Section Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Favorites, Kept and Labels in the sidebar each keep their own label order.

**Architecture:** `label` gains two position columns beside `position`. A `LabelPositions` value holds the three, and a `LabelCollection` enum names the section. The reorder endpoint, the tallies and the backup line carry them; the SPA sorts each section by its own position.

**Tech Stack:** Symfony 8.1 / Doctrine (MySQL + SQLite), Angular 22 signals, CDK drag-drop, PHPUnit, Jest.

**Spec:** `docs/superpowers/specs/2026-12-25-3230-label-order-per-section-design.md`

## Global Constraints

- Collection wire values: `favorites`, `kept`, `labeled`. A missing `collection` means `labeled`.
- `position` keeps its name and is the order of Labels. Pills, label menu and rule dialog follow it.
- A new label goes last in all three orders. The migration copies `position` into both new columns.
- `GET /api/labels` lists by `position`, then id, and each label carries `positions: {labeled, favorites, kept}`.
- A reorder of one collection leaves the other two untouched, and must list exactly all labels (422 otherwise).
- `BackupSchema::VERSION` stays 3. A label line without the new keys uses `position` for all three.
- `ListCacheEffect` of the endpoint stays `None`.
- Gate cadence per CLAUDE.md "Testing": per task only the covering tests, plus `composer cs` / `composer stan` on changed files. Every touched `src` file is PHPMD-clean, with no suppression and no class made to get under a count.
- Never run `tests/bootstrap.php` or a from-empty migration against the dev database; use a scratch database. No container is stopped, restarted or recreated.
- Subagents: foreground commands only, no background shells or `sleep` loops.
- Commits: `type(#3230): lower-case summary`, no attribution lines.

## Review Focus

1. **A label hidden in the section being sorted** (no favorites carry it): it keeps its place in that section's order. Task 3, sidebar spec.
2. **A label deleted from the end of one order** leaves the three maxima different; a new label must still be last in every section. Task 1, `LabelEditorTest`.
3. **A tab from before the update** sends no `collection`. Task 1, controller test.
4. **A backup from a released version** has one `position`. Task 2, `LabelLineTest` and the golden restore.
5. **A label created in the SPA after sections were sorted** appears last in each before the reload. Task 3, store spec.

---

### Task 1: Three positions, one endpoint

**Files:**
- Create: `backend/src/Enum/LabelCollection.php`, `backend/src/Entity/LabelPositions.php`, `backend/migrations/Version20261226120000.php`
- Modify: `backend/src/Entity/Label.php`, `backend/src/Repository/LabelRepository.php`, `backend/src/Service/Library/Label/{LabelOrdering,LabelEditor}.php`, `backend/src/Service/Library/Label/Model/LabelTallyModel.php`, `backend/src/Dto/Label/ReorderLabelsRequest.php`, `backend/src/Controller/Api/LabelController.php`, `backend/src/Http/LabelJson.php`, `backend/src/Service/Operations/Backup/Dto/BackupLine/LabelLine.php` (only `getPosition()` → `getPositions()->labeled`)
- Test: `backend/tests/Entity/LabelPositionsTest.php` (new), `backend/tests/Service/Library/Label/{LabelOrderingTest,LabelEditorTest}.php`, `backend/tests/Controller/Api/LabelControllerTest.php`, `backend/tests/Support/PersistsLabels.php`

**Interfaces — produces:**
- `enum LabelCollection: string { Favorites = 'favorites'; Kept = 'kept'; Labeled = 'labeled'; }` in `App\Enum`
- `final readonly class LabelPositions` in `App\Entity`: `__construct(public int $labeled = 0, public int $favorites = 0, public int $kept = 0)`, `static fromSharedPosition(int $position): self`, `getPositionIn(LabelCollection $collection): int`, `#[\NoDiscard] withPositionIn(LabelCollection $collection, int $position): self`
- `Label::getPositions(): LabelPositions`, `Label::moveTo(LabelPositions $positions): void`. These replace `getPosition`/`setPosition`, and `Label` no longer implements `PositionedInterface`. Columns: `position`, `favorites_position`, `kept_position`, each `INT DEFAULT 0 NOT NULL`.
- `LabelOrdering::reorder(User $user, LabelCollection $collection, array $orderedLabelIds): void`
- `LabelTallyModel` gains `public LabelPositions $positions`
- `LabelRepository::nextPositionForUser(int $userId): int`: one above the highest of the three maxima, 0 without a label

- [ ] **Step 1: Write the failing tests**
  - `LabelPositionsTest`: `fromSharedPosition(4)` is 4 in every collection; `withPositionIn` changes only the named collection, for each of the three (data provider).
  - `LabelOrderingTest::testReorderMovesTheNamedCollectionOnly` (data provider over the three): labels at shared positions 0..3; after reordering one collection its positions are the request's indexes and the other two are unchanged after `entityManager->clear()`.
  - `LabelEditorTest`: existing append tests on `getPositions()`. New: a label at `new LabelPositions(1, 7, 3)` → the next created label is 8 in all three.
  - `LabelControllerTest`: `testReorderOfFavoritesLeavesTheOtherOrders` PATCHes `{collection: 'favorites', labelIds}`, then GET keeps the list order and returns the changed `positions.favorites` with `kept` and `labeled` as before. `testReorderPersistsTheOrder` (no `collection`) still passes and leaves `positions.favorites` alone. `malformedReorderBodies` gains `'unknown collection'` with otherwise valid ids of the reader → 422 problem. The tally assertions gain `positions`.
- [ ] **Step 2: Run them, expect FAIL** — `cd backend && php bin/phpunit --filter 'LabelPositionsTest|LabelOrderingTest|LabelEditorTest|LabelControllerTest'`
- [ ] **Step 3: Implement.** `LabelOrdering::reorder` keeps the exact-set guard, moves each label with `withPositionIn`, and flushes through `EntityManagerInterface`. `orderRestored` gives every label `fromSharedPosition($index)` for now. `ReorderLabelsRequest` gains `public LabelCollection $collection = LabelCollection::Labeled`. `tallyLabels` selects and groups by the two new columns.
- [ ] **Step 4: Write the migration**, modelled on `Version20261129120000`: add both columns (one `ALTER` on MySQL, two on SQLite), then `UPDATE label SET favorites_position = position, kept_position = position`. `down` drops both.
- [ ] **Step 5: Verify.** Step 1's tests pass, and so does `--filter Backup`. Migrate from empty and run `doctrine:schema:validate` on a scratch SQLite file and a scratch MySQL database `verify_3230` (dropped afterwards). Prove the copy: on each scratch database, migrate to the previous version, insert a user with labels at positions 0, 1, 2, migrate up, and select the three columns. Then run the plain `doctrine:migrations:migrate --no-interaction` in the php container on the dev database.
- [ ] **Step 6: Commit** — `feat(#3230): a label has a position in Favorites, Kept and Labels, reordered one at a time`

### Task 2: Backups carry the three orders

**Files:**
- Create: `backend/src/Service/Library/Label/Model/RestoredLabelModel.php`
- Modify: `backend/src/Service/Operations/Backup/Dto/BackupLine/LabelLine.php`, `backend/src/Service/Operations/Backup/Pass/RestoreLoadPass.php`, `backend/src/Service/Library/Label/LabelOrdering.php`, `docs/backup.md` (the `label` row)
- Test: `LabelLineTest`, `BackupLineGoldenTest`, `BackupLineSerializerTest`, `RestoreLoadPassTest`, `GoldenBackupRestoreTest`, `LabelOrderingTest`, `backend/tests/Support/BackupFieldDeclarations.php`, `backend/tests/Fixtures/backup/current/000-foundation.ndjson` (`oldest-supported/` stays frozen)

**Interfaces:**
- Consumes: `LabelPositions`, `LabelCollection`, `Label::moveTo`.
- Produces: `LabelLine(string $name, int $position, ?string $color, ?string $icon, ?int $favoritesPosition = null, ?int $keptPosition = null)` with `positions(): LabelPositions`; `RestoredLabelModel(public string $name, public LabelStyle $style, public LabelPositions $positions)`; `LabelOrdering::orderRestored(User $user, list<RestoredLabelModel> $restoredLabels): void`.

- [ ] **Step 1: Write the failing tests**
  - `LabelLineTest`: a label at `new LabelPositions(2, 0, 5)` writes `{"kind":"label","name":"Work","position":2,"color":null,"icon":null,"favoritesPosition":0,"keptPosition":5}`; a line with `position: 3` alone has `positions()` equal to `LabelPositions::fromSharedPosition(3)`; a line with 0 for a new key keeps the 0.
  - `LabelOrderingTest`: `testOrderRestoredKeepsEachCollectionsOwnOrder`: restored A (0,2,1), B (1,0,2), C (2,1,0) plus an unlisted "Read later" → Labels A,B,C; Favorites B,C,A; Kept C,A,B; "Read later" is 3 in all. The existing `orderRestored` tests keep their expectations with shared positions, and one passes its labels out of position order.
  - `GoldenBackupRestoreTest`: the `current` fixture's two lines get opposite orders in Favorites; the restore keeps both orders. `oldest-supported` still restores.
- [ ] **Step 2: Run them, expect FAIL** — `php bin/phpunit --filter 'Backup|LabelOrderingTest|RestoreLoadPassTest'`
- [ ] **Step 3: Implement.** `orderRestored` first sorts the restored labels by their Labels position, so a name listed twice keeps its first place, style and positions; it then numbers each collection 0..n-1: the listed labels by their position there, then the rest alphabetically. The sort leaves `RestoreLoadPass`, which passes the lines on as models. The restore path stops using `LabelChangeModel`.
- [ ] **Step 4: Run them → PASS**, with `composer cs` and `composer stan` on the changed files.
- [ ] **Step 5: Commit** — `feat(#3230): backups carry each label's place in the three sections`

### Task 3: The sidebar sorts each section on its own

**Files:**
- Modify: `frontend/src/app/reader/labels/{labels.models,labels.api,labels.store,label-order}.ts`, `frontend/src/app/reader/shell/sidebar/sidebar-collection.component.ts`, the shared `aLabelTally` fixture, `docs/design-language.md` ("Collection blocks")
- Test: `labels/{label-order,labels.store}.spec.ts`, `shell/sidebar/sidebar-collection.component.spec.ts`, `entry/entry-pills/entry-pills.component.spec.ts`

**Interfaces:**
- Consumes: the API of Task 1.
- Produces: `LabelTally.positions: LabelPositions` with `type LabelPositions = Record<LabelCollection, number>`; `sortByPosition(labels: readonly LabelTally[], collection: LabelCollection): LabelTally[]` (stable, no tie-break); `LabelsApi.reorder(collection: LabelCollection, labelIds: number[])`; `LabelsStore.reorder(collection: LabelCollection, labelIds: number[]): void`.

- [ ] **Step 1: Write the failing specs**
  - `label-order.spec.ts`: `sortByPosition` sorts by the named collection and does not mutate its input; equal positions keep the given order.
  - `labels.store.spec.ts`: `reorder('favorites', [2, 1])` PATCHes `{collection: 'favorites', labelIds: [2, 1]}`, changes `positions.favorites` at once and leaves `labels()`, `order()`, `positions.kept` and `positions.labeled` as they were; `reorder('labeled', [2, 1])` changes `labels()` and `order()`. `create` puts the label one above the highest position in each collection, 0 when it is the first.
  - `sidebar-collection.component.spec.ts`: with positions that differ, each of the three collections lists its own order; a drop in Favorites calls `reorder('favorites', …)` with an id list built from the Favorites order, a hidden label keeping its place there; Move up / Move down do the same in Kept.
  - `entry-pills.component.spec.ts`: pills follow Labels in a Favorites list too.
- [ ] **Step 2: Run them, expect FAIL** — `docker compose exec -T frontend npx jest src/app/reader/labels src/app/reader/shell/sidebar/sidebar-collection.component.spec.ts src/app/reader/entry/entry-pills`
- [ ] **Step 3: Implement.** `labels()` is the labels sorted by `labeled`. `reorder` rewrites only the named collection's positions; superseding a load on its way and reloading afterwards stay. The component sorts with `sortByPosition(this.labels.labels(), this.collection())` once, for the rows and for `placeLabel`.
- [ ] **Step 4: Run them → PASS.** Then `docker compose exec -T frontend npm run typecheck:spec`, and ESLint and Prettier on the changed files. One Jest process at a time.
- [ ] **Step 5: Commit** — `feat(#3230): Favorites, Kept and Labels each keep their own label order in the sidebar`

### Before the PR

Final whole-branch review, `/simplify`, the full gate set once, and a live check on http://localhost:4200: drag a label in Favorites, reload, and see Kept and Labels unchanged. Leave the dev account's orders as they were found.
