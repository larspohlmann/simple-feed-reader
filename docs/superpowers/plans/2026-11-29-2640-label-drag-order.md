# Label Drag Order Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The reader sorts their labels by drag & drop in the sidebar's Favorites and Kept sections (touch: only in organise mode), and that one order drives both sections, the entry pills and backups.

**Architecture:** `label` gains a `position` column, backfilled alphabetically. `PATCH /api/labels/reorder` takes the full ordered id list (exact-set guard + `PositionReorderer`, the tag recipe). The SPA keeps the server's order instead of re-sorting alphabetically, computes a move with a pure "place next to the drop neighbour" function, updates optimistically and reloads. Backups gain a `label` line kind carrying name + position.

**Tech Stack:** Symfony 8.1 / Doctrine (MySQL + SQLite), Angular 20 signals, Angular CDK drag-drop, Jest, PHPUnit.

**Spec:** GitHub issue #2640 (the agreed design), settled in the grilling session of 2026-11-29.

## Global Constraints

- One order per user, shared by Favorites, Kept and the pills. This replaces the "labels alphabetical" rule of plan `2026-11-27-2581-favorite-kept-labels.md`.
- New labels (create, `ensureNamed`, restore) go last: `MAX(position)+1` through `NextPosition`. The default "Read later" label of a new user is position 0.
- A move puts the dragged label directly before the visible label below its drop slot (moving up) or directly after the visible label above it (moving down). No other label moves. Labels the section does not show keep their places.
- Reorder only within one section. Nothing moves across sections. "Unlabeled" is always last and never draggable.
- Desktop (fine pointer) drags the whole row. Touch drags by the `drag_indicator` handle, only while organising. Reuse the sidebar's existing `dragLocked()` / `dragDelay()`; don't compute them again.
- Organise-mode ⋯ sheet: "Move up" / "Move down" for labels, with the same semantics against the visible neighbour, disabled at the ends.
- A failed reorder (422 from a stale set) reloads the labels quietly, with no toast.
- No new hover-menu items on desktop. Nothing changes on /settings/organise.
- iOS-viable endpoint: Bearer JSON in, 204 out, `application/problem+json` on 422.
- Gate cadence per CLAUDE.md "Testing": per task, the covering tests + `composer cs`/`composer stan` on changed files (backend) or the relevant spec in the container (frontend). The full set runs once, before the PR.
- Subagents: foreground commands only, no background shells or `sleep` loops. Every `src` file touched must be PHPMD-clean.

## Review Focus

1. **A label shown in only one section.** Dragging in Favorites must not move a Kept-only label. Pinned by the `placeLabel` tests with a hidden id (Task 4).
2. **A stale client** (a label created or deleted on another device) sends a non-permutation. Expect a 422 problem, and a reload in the SPA with no toast. Pinned in Task 2 (controller) and Task 4 (store).
3. **A feed or tag dragged over a label list** must not be accepted, and a label must not drop into a feed list. Pinned by the `isLabelDrag` predicate spec (Task 5). The existing `isFeedDrag` already rejects labels; Task 5 asserts that too.
4. **A backup without label lines** (the `oldest-supported` fixture, and every file before this change) still restores, with the account's existing labels ordered alphabetically. Pinned in Task 3.
5. **Two labels whose names differ only in case or accents** keep a stable order after backfill and restore (tie-break on id). Pinned in Task 1 (backfill/tally order) and Task 3.

**Ruling recorded here:** in a file from before this change, labels that only the entry parts create (no label line) are appended in the order the file names them, not alphabetically. The foundation pass cannot see those names, and label backups have only reached develop/Strato, so the format can change without compatibility work.

---

### Task 1: `position` on label, backfill, server order

**Files:**
- Modify: `backend/src/Entity/Label.php` (implements `PositionedInterface`; `#[ORM\Column(options: ['default' => 0])] private int $position = 0`; `getPosition(): int`, `setPosition(int): void`)
- Create: `backend/migrations/Version20261129120000.php`
- Modify: `backend/src/Repository/LabelRepository.php` (inject `NextPosition`; add `nextPositionForUser(int $userId): int` and `findForUser(int $userId): list<Label>` ordered `position, id`; `tallyLabels` orders `l.position, l.id` and adds `l.position` to `groupBy`)
- Modify: `backend/src/Repository/EntryLabelRepository.php:57` (`findLabelsByEntryIds` orders `label.position, label.id`; docblock "in the user's label order")
- Modify: `backend/src/Service/Library/Label/LabelEditor.php` (`persistNew` sets `nextPositionForUser` before persist, inside the name lock it already holds)
- Test: `backend/tests/Service/Library/Label/LabelEditorTest.php`, `backend/tests/Controller/Api/LabelControllerTest.php`, `backend/tests/Controller/Api/EntryLabelControllerTest.php` (or wherever the pill order is asserted today: grep `alphabetical`)

**Interfaces:**
- Produces: `Label::getPosition(): int`, `Label::setPosition(int $position): void` (`PositionedInterface`), `LabelRepository::findForUser(int $userId): list<Label>`, `LabelRepository::nextPositionForUser(int $userId): int`.

- [ ] **Step 1: Write the failing tests**
  - `LabelEditorTest::testCreateAppendsAfterTheLastLabel`: a user with labels at positions 0 and 5 → `create($user, 'Zeta')->getPosition() === 6`. `ensureNamed` of a new name → also last. `ensureNamed` of an existing name keeps that label's position.
  - `LabelControllerTest::testListFollowsPositionNotName`: labels "Alpha" (position 1) and "Beta" (position 0) → `GET /api/labels` returns `['Beta', 'Alpha']`. Equal positions → id order.
  - The existing pill-order test, turned around: an entry carrying "Alpha" (position 1) and "Beta" (position 0) → its `labels` come back as `['Beta', 'Alpha']`.
- [ ] **Step 2: Run them, expect FAIL** — `php bin/phpunit --filter 'LabelEditorTest|LabelControllerTest|EntryLabelControllerTest'`
- [ ] **Step 3: Implement the entity, repository and editor changes listed above.**
- [ ] **Step 4: Write the migration.** `up` adds `position INT DEFAULT 0 NOT NULL` (SQLite: `ALTER TABLE label ADD COLUMN position INTEGER DEFAULT 0 NOT NULL`; no table rebuild, so the FTS triggers are untouched). Then it backfills, per user, 0-based ranks by `LOWER(name), id`:
  - MySQL: `UPDATE label JOIN (SELECT id, ROW_NUMBER() OVER (PARTITION BY user_id ORDER BY LOWER(name), id) - 1 AS rank_in_user FROM label) ranked ON ranked.id = label.id SET label.position = ranked.rank_in_user`
  - SQLite: `UPDATE label SET position = (SELECT COUNT(*) FROM label other WHERE other.user_id = label.user_id AND (LOWER(other.name) < LOWER(label.name) OR (LOWER(other.name) = LOWER(label.name) AND other.id < label.id)))`

  `down` drops the column. Copy `abortIfUnsupportedPlatform` / `isMySql` / `isTransactional` from `Version20261127120000`.
- [ ] **Step 5: Verify.** Run the tests from Step 1 → PASS. Migrate from empty on SQLite (a scratch `DATABASE_URL=sqlite:///…/var/migrate-check.db`, `doctrine:migrations:migrate -n`, then `doctrine:schema:validate`). Run `docker compose exec php bin/console doctrine:migrations:migrate -n` on the dev MySQL, then `SELECT user_id, name, position FROM label ORDER BY user_id, position` and confirm the ranks are alphabetical per user, starting at 0. `composer cs` and `composer stan` on the changed files.
- [ ] **Step 6: Commit** — `feat(#2640): labels carry a position, backfilled alphabetically, and list in that order`

### Task 2: Reorder endpoint

**Files:**
- Move (own commit first, boy-scout): `backend/src/Service/Library/Tag/ExactSetGuard.php` → `backend/src/Service/Foundation/Ordering/ExactSetGuard.php` (a second module now uses it; update `TagOrdering`, its test and any other references)
- Create: `backend/src/Service/Library/Label/LabelOrdering.php`
- Create: `backend/src/Dto/Label/ReorderLabelsRequest.php` (`labelIds`, same constraints as `ReorderTagsRequest`)
- Modify: `backend/src/Controller/Api/LabelController.php` (new action `reorder`, `PATCH /api/labels/reorder`, name `api_labels_reorder`, returns 204)
- Test: `backend/tests/Service/Library/Label/LabelOrderingTest.php`, `backend/tests/Controller/Api/LabelControllerTest.php`

**Interfaces:**
- Consumes: `LabelRepository::findForUser`, `PositionReorderer::reorder`, `ExactSetGuard::assertPermutation`.
- Produces: `LabelOrdering::reorder(User $user, list<int> $orderedLabelIds): void`; HTTP `PATCH /api/labels/reorder {labelIds: int[]}` → 204.

- [ ] **Step 1: Commit the move** — `refactor(#2640): the exact-set guard moves to Foundation/Ordering, which both reorders share`. Run `TagOrdering`'s tests first.
- [ ] **Step 2: Write the failing tests**
  - `LabelOrderingTest::testReorderSetsEachPositionToItsIndex`: ids `[c, a, b]` → positions `c=0, a=1, b=2`.
  - `testReorderRefusesAMissingLabel`, `testReorderRefusesAnotherUsersLabel`, `testReorderRefusesARepeatedId` → `InvalidSelectionException`.
  - `LabelControllerTest::testReorderPersistsTheOrder`: PATCH → 204, then GET lists the new order.
  - `testReorderOfAStaleSetIsAProblem`: omits one owned id → 422 `application/problem+json`. Empty `labelIds` → 422.
- [ ] **Step 3: Run them, expect FAIL** — `php bin/phpunit --filter 'LabelOrderingTest|LabelControllerTest'`
- [ ] **Step 4: Implement** `LabelOrdering::reorder`. Build the owned labels keyed by id from `findForUser`, call `assertPermutation($orderedLabelIds, array_keys($byId), 'labelIds must list exactly all of your labels.')`, then `reorderer->reorder(...)`. The controller action delegates to it (ThinControllerRule).
- [ ] **Step 5: Run the tests → PASS.** `composer cs` / `composer stan` on the changed files.
- [ ] **Step 6: Commit** — `feat(#2640): PATCH /api/labels/reorder stores the reader's label order`

### Task 3: Label order in backups

**Files:**
- Modify: `backend/src/Service/Operations/Backup/Support/BackupSchema.php` (`KIND_LABEL = 'label'`; `VERSION` stays 3, the kind is additive)
- Create: `backend/src/Service/Operations/Backup/Dto/LabelLine.php` (`name`, `position`; `fromLine`, `fromLabel(Label)`, `toBackupLine()`, modelled on `SavedSearchLine`; an empty name or one longer than `Label::NAME_MAX_LENGTH` refuses the file with `InvalidBackupException`)
- Modify:
  - `Model/BackupLineOrderModel.php`: rank `label` right after `tag` and renumber the later ranks
  - `Pass/BackupPartGuard.php`: `FOUNDATION_KINDS`
  - `BackupReader.php`: `COUNTED_KINDS` and `toDto`
  - `Dto/FooterLine.php`: `NO_COUNTS`
  - `Model/FoundationSnapshotModel.php`: a `labelLines` list after `tagLines`, in `counts()` and `part()`
  - `AccountBackupExporter.php`: `LabelRepository::findForUser`, in position order
  - `Pass/RestoreLoadPass.php`: collect the `LabelLine`s, and after the final flush apply them through `LabelOrdering::orderRestored`
- Modify: `backend/src/Service/Library/Label/LabelOrdering.php`: `orderRestored(User $user, list<string> $namesInOrder): void` (it takes plain names: Library knows no Backup DTO). It ensures each listed name exists (`LabelEditor::ensureNamed`), then sets positions: listed labels in the given order, then every other label of the user by `LOWER(name), id`. Callers pass the names sorted by the lines' `position`.
- Modify: `backend/tests/Support/BackupFieldDeclarations.php` (`Label::class => ['name' => 'name', 'position' => 'position']` and `KIND_OF[Label::class] = KIND_LABEL`, and drop the "a label on no marked article is not in the file" comment, which is no longer true. `EntryLabel` stays on `entryState`.)
- Modify: `backend/tests/Fixtures/backup/current/000-foundation.ndjson` (two `label` lines whose positions run against their alphabetical order, plus the footer count). `oldest-supported/` stays frozen.
- Test: `backend/tests/Service/Operations/Backup/GoldenBackupRestoreTest.php`, `AccountBackupExporterTest.php`, `Model/BackupLineOrderModelTest.php` (if it enumerates the ranks), `backend/tests/Service/Library/Label/LabelOrderingTest.php`

**Interfaces:**
- Consumes: `LabelRepository::findForUser`, `Label::getPosition`, `LabelEditor::ensureNamed`.
- Produces: `LabelLine`, `BackupSchema::KIND_LABEL`, `LabelOrdering::orderRestored(User $user, list<string> $namesInOrder): void`.

- [ ] **Step 1: Write the failing tests**
  - `AccountBackupExporterTest`: an account with "Beta" (position 0) and "Alpha" (position 1), "Alpha" on no entry → the foundation carries `label` lines `Beta`, `Alpha` with their positions, and the footer counts `label: 2`.
  - `GoldenBackupRestoreTest` `current`: after restore, `findForUser` lists the fixture's labels in their line order, including one that no entry carries.
  - `GoldenBackupRestoreTest` `oldest-supported`: still restores. An account that already had labels "b", "A" before the restore lists them `A`, `b`.
  - `LabelOrderingTest::testOrderRestoredPutsListedFirstThenTheRestAlphabetically`: names `['Zed']` with existing labels "beta", "Alpha", "Zed" → `Zed, Alpha, beta`. Case-only twins "a" and "A" order by id.
- [ ] **Step 2: Run them, expect FAIL** — `php bin/phpunit --filter 'Backup|LabelOrderingTest'`
- [ ] **Step 3: Implement the changes listed under Files.**
- [ ] **Step 4: Run them → PASS**, plus `BackupSchemaCoverageTest`. `composer cs` / `composer stan` on the changed files.
- [ ] **Step 5: Commit** — `feat(#2640): backups carry every label with its position, and a restore keeps that order`

### Task 4: SPA keeps the server's order; reorder plumbing

**Files:**
- Modify: `frontend/src/app/reader/labels/label-order.ts`. Replace `byLabelName` with:
  - `byLabelOrder(order: ReadonlyMap<number, number>): (left: LabelPill, right: LabelPill) => number`. Unknown ids sort last, ties by id.
  - `placeLabel(fullOrder: readonly number[], visible: readonly number[], previousIndex: number, currentIndex: number): number[]`. The algorithm: if the indexes are equal, return `fullOrder`. Otherwise reorder `visible` with `moveItemInArray`. Moving up, insert the moved id before `visible'[currentIndex + 1]` in `fullOrder` minus the moved id. Moving down, insert it after `visible'[currentIndex - 1]`.
- Modify: `frontend/src/app/reader/labels/labels.api.ts` (`reorder(labelIds: number[]): Observable<void>`, `PATCH /api/labels/reorder`)
- Modify: `frontend/src/app/reader/labels/labels.store.ts`:
  - `reload` keeps the response order and `listUncounted` appends without sorting.
  - New `order = computed(() => Map id→index)`.
  - New `reorder(labelIds: number[]): void`: reorders `storedLabels` at once, then `reloadAfter(this.api.reorder(labelIds), () => this.reload())` from `feeds/manage/reload-after.ts`, with no toast.
  - Update the class docblock: "in the reader's order".
- Modify: `frontend/src/app/reader/entry/entry-pills/entry-pills.component.ts:60` (sort by `byLabelOrder(labels.order())`), `state/entry-row-cache.ts:191` and `state/in-flight-label-changes.ts:42` (drop the sort: the pills sort at render)
- Test: `labels/label-order.spec.ts`, `labels/labels.store.spec.ts`, `entry/entry-pills/entry-pills.component.spec.ts`, and the existing specs of the two state files where they assert alphabetical order

**Interfaces:**
- Produces: `placeLabel`, `byLabelOrder`, `LabelsStore.order: Signal<ReadonlyMap<number, number>>`, `LabelsStore.reorder(labelIds: number[]): void`, `LabelsApi.reorder`.

- [ ] **Step 1: Write the failing specs**
  - `placeLabel`, with full order `[A, B, X, C]` and visible `[A, B, C]` (X hidden):
    - (2→0) → `[C, A, B, X]`
    - (2→1) → `[A, C, B, X]`
    - (0→2) → `[B, X, C, A]`
    - (0→1) → `[B, A, X, C]`
    - (1→1) → unchanged
  - `byLabelOrder`: known ids by map value, unknown last.
  - Store: `reload` keeps `[Beta, Alpha]` as served. `create` appends last. `reorder([2, 1])` shows the new order before the request settles, PATCHes `{labelIds: [2, 1]}`, and GETs the tallies after success and after a 422, with no toast call.
  - Pills: an entry `[Alpha, Beta]` with the store order `Beta, Alpha` renders `Beta` first.
- [ ] **Step 2: Run them, expect FAIL** — `docker compose exec -T frontend npx jest src/app/reader/labels src/app/reader/entry/entry-pills src/app/reader/state`
- [ ] **Step 3: Implement the changes listed above.**
- [ ] **Step 4: Run them → PASS.**
- [ ] **Step 5: Commit** — `feat(#2640): the reader keeps the server's label order and can reorder it`

### Task 5: Sidebar drag & drop and Move up/down

**Files:**
- Modify: `frontend/src/app/reader/drag-payload.ts` (`isLabelDrag(data: unknown): data is LabelTally`, duck-typed on `favoriteCount`)
- Modify: `frontend/src/app/reader/shell/sidebar/sidebar-collection.component.ts` / `.html` / `.scss`
  - Inputs `dragLocked = input(false)` and `dragDelay = input<DragStartDelay>(…)`, fed by the sidebar's existing computeds in all four `<app-sidebar-collection>` usages in `sidebar.component.html`.
  - The labelled rows sit in one `cdkDropList` wrapper (`[cdkDropListEnterPredicate]="isLabelDrag"`, `(cdkDropListDropped)="onLabelDrop($event)"`). Each label row is `cdkDrag` with `[cdkDragData]="label"`, `[cdkDragDisabled]="dragLocked()"` and `[cdkDragStartDelay]="dragDelay()"`. While organising, a `cdkDragHandle` span sits before the icon, with the same markup as `sidebar-feed-row.component.html:3-9`.
  - The Unlabeled row renders after the wrapper, outside the drop list, with a `handle-gap` while organising.
  - The rows look exactly as they do now when nothing is dragged. The wrapper must not change the sublist layout.
  - `onLabelDrop` calls `labels.reorder(placeLabel(allIds, visibleIds, previousIndex, currentIndex))`. `visibleIds` are this collection's labelled folders.
  - `openSheet` for a label adds `moveUp` / `moveDown` (keys `reader.moveTagUp` / `reader.moveTagDown`, which read "Move up/down" in all four languages; reuse them, no new keys), each disabled at its end. They call `placeLabel` with `index → index ∓ 1`.
- Test: `frontend/src/app/reader/drag-payload.spec.ts` (create if absent), `shell/sidebar/sidebar-collection.component.spec.ts`

**Interfaces:**
- Consumes: `placeLabel`, `LabelsStore.reorder`, `LabelsStore.labels`.

- [ ] **Step 1: Write the failing specs**
  - `isLabelDrag` accepts a `LabelTally` and rejects a `SubscriptionDto` and a `Tag`. `isSubscriptionDrag` rejects a `LabelTally`.
  - Collection component:
    - Organising → each label row has a handle and the Unlabeled row has none.
    - Not organising on a coarse pointer (`dragLocked` true) → the rows' `cdkDrag` is disabled.
    - A `cdkDropListDropped` event (2→0) on Favorites, whose visible labels exclude a Kept-only label → `reorder` is called with the order from the `placeLabel` case above.
    - The sheet's `moveUp` on the first label is disabled. `moveDown` on the first label calls `reorder` with it after the second visible label.
- [ ] **Step 2: Run them, expect FAIL** — `docker compose exec -T frontend npx jest src/app/reader/drag-payload src/app/reader/shell/sidebar/sidebar-collection`
- [ ] **Step 3: Implement the changes listed above.**
- [ ] **Step 4: Run them → PASS**
- [ ] **Step 5: Live check** at `https://localhost:4200` in the built-in browser:
  - Desktop: drag a label in Favorites. The order holds after a reload, and Kept reflects it. A click still navigates. A dragged feed cannot enter the label list.
  - Mobile viewport with a coarse pointer: no drag outside organise mode. In organise mode the handle drags, and Move up/down work.

  Screenshots for Lars.
- [ ] **Step 6: Commit** — `feat(#2640): drag labels in Favorites and Kept to reorder them`
