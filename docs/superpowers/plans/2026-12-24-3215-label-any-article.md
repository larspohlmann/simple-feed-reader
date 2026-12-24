# Label Any Article Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Any article can carry a label, and a Labels block below Kept in the sidebar lists everything labelled.

**Architecture:** `entry_label` gains the date a label was added. A new `labeled` entry view lists by that date through the
existing keyset list, and a label protects its entry like a favorite. In the frontend `labeled` becomes a third
`LabelCollection`, so the sidebar block, heading, export and label menu are reused.

**Tech Stack:** Symfony 8.1, Doctrine ORM and Migrations (MySQL and SQLite), Angular 22 signals, Jest, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-24-3215-label-any-article-design.md`

## Global Constraints

- Work only in the worktree `.claude/worktrees/3215-label-any-article`, branch `feature/3215-label-any-article`. Never
  touch the main checkout, its containers or the dev database.
- `backend/vendor` is a real copy, never a symlink. Jest and `npm run check` run in a throwaway `node` container that
  mounts the worktree's `frontend`, never in the stack's `frontend` container.
- Per task: only the tests covering the change, plus `composer cs`, `composer stan` and, for touched `src` files,
  `composer md`. The full gates run once, before the PR.
- Every query must be right on MySQL and SQLite.
- Existing API fields keep their name and meaning; additions only. Spelling on the wire is `labeled`.
- No `tests/PhpStan` edits, no new ignores or baselines, no new comments unless the code would be misread without one.
- Commits: `type(#3215): lower-case summary`, no Claude attribution.
- Label folders and "Unlabeled" under Favorites and Kept do not change.

## Review Focus

1. An article with two labels: counted once in the Labels total, listed once by its latest label, and gone from the list
   only when the last label goes. (Tasks 4, 5, 6)
2. Labelling an article that "mark all read" had read: it stays read. (Task 1)
3. A label whose name is a number, such as "2024": a backup restores it with its date. (Task 2)
4. Several articles labelled in the same second: paging neither skips nor repeats one, in both orders. (Task 4)
5. The extra button on every row and in the article bar of a 375 px phone: one uncut row, no overlapping tap areas.
   (Task 8)

---

### Task 1: Store when a label was added

**Files:**
- Create: `backend/migrations/Version20261224150000.php`
- Modify: `backend/src/Entity/EntryLabel.php`, `backend/src/Repository/EntryLabelRepository.php`,
  `backend/src/Service/Library/Label/EntryLabeling.php`, `backend/src/Controller/Api/EntryLabelController.php`,
  `backend/tests/Performance/Seed/CurationSeeder.php`, `backend/tests/Support/FullyPopulatedAccount.php`, every test that
  calls `new EntryLabel(...)` or inserts into `entry_label`
- Create: `backend/src/Service/Library/Label/Model/NamedLabelModel.php`
- Test: `EntryLabelingTest`, `EntryLabelControllerTest`, `SavedStateMoverTest`

**Interfaces:**
- Produces:
  - `EntryLabel::__construct(Label $label, Entry $entry, \DateTimeImmutable $labeledAt)`, `getLabeledAt(): \DateTimeImmutable`;
    column `labeled_at DATETIME NOT NULL`
  - `NamedLabelModel(public string $name, public \DateTimeImmutable $labeledAt)`, `final readonly`
  - `EntryLabelRepository::addMissing(array $labeledAtByEntryId): void`, typed
    `array<int, array<int, \DateTimeImmutable>>` (entry id, label id, date); a stored pair keeps its date
  - `EntryLabeling::attach(Label $label, EntryListRow $row): void`, `detach(Label $label, Entry $entry): void`
  - `EntryLabeling::attachByName(User $user, array $labelsByEntryId): void`, typed `array<int, list<NamedLabelModel>>`
  - `EntryLabelRepository::moveToEntries()` keeps its signature and carries each date

- [ ] **Step 1: Write the failing tests**
  - `EntryLabelingTest::testAttachStampsTheClocksNow`: with a `MockClock` at `2026-12-24T10:30:00+01:00`, the stored
    `labeled_at` is `2026-12-24 09:30:00`.
  - `testAttachingAgainKeepsTheFirstDate`: attach, move the clock one day, attach again; the date is the first one.
  - `testLabellingAnArticleWithoutStateCreatesItsState`: one `entry_state` row afterwards, `is_hidden` false, no marks.
  - `EntryLabelControllerTest::testLabellingAnArticleReadByMarkAllReadLeavesItRead`: subscription `markedReadUntil` after the
    entry's date, no state row; `PUT` the label; `GET /api/entries/{id}` still reports `isHidden: true`.
  - `EntryLabelControllerTest::testAnArticleThatIsNeitherFavoriteNorKeptTakesALabel`: `PUT` answers 204, the entry lists it.
  - `SavedStateMoverTest::testAMovedLabelKeepsItsDate`, and `testATargetAlreadyLabelledKeepsItsOwnDate`.
- [ ] **Step 2: Run them, expect FAIL** — `php bin/phpunit --filter 'EntryLabelingTest|EntryLabelControllerTest|SavedStateMoverTest'`
- [ ] **Step 3: Implement.** `attach` calls `EntryStateResolver::resolve($label->getUser(), $row)`, then stores the clock's now.
  The controller passes `EntryListRepository::getRowForUser()` to `attach`. Dates go into native SQL through
  `NaiveUtc::format()`.
- [ ] **Step 4: Write the migration**, on the pattern of `Version20261220120000` (platform check, rerunnable on MySQL, not
  transactional there, never reads `$schema`).
  - Fill rule, exact: the later of `favorited_at` and `kept_at` of the label owner's `entry_state`, else the one that is
    set, else `entry.effective_date`. MySQL `GREATEST` and SQLite `MAX(a, b)` return null when either is null.
  - MySQL: add the column nullable, fill the null rows, then `MODIFY labeled_at DATETIME NOT NULL`.
  - SQLite: rebuild `entry_label` with the column, copying rows through the fill rule, with both foreign keys and both
    indexes (`IDX_8ABD334E33B92F39`, `idx_entry_label_entry`) as in `Version20261127120000`.
  - `down()` drops the column.
- [ ] **Step 5: Verify the migration on both engines.** From empty: `doctrine:migrations:migrate`, then
  `doctrine:schema:validate` says in sync, on a scratch SQLite file and on a scratch MySQL database named
  `feedreader_test_wt3215mig`. With data: migrate to the previous version, insert four labelled entries (favorite only,
  kept later than favorite, favorite later than kept, neither), migrate, and quote the four resulting dates. Run `down`
  and `up` once more. Drop the scratch databases.
- [ ] **Step 6: Run the tests of Step 2 plus every test file changed for the constructor, expect PASS**
- [ ] **Step 7: Commit** — `feat(#3215): store when a label was added`

---

### Task 2: Backups carry the label dates

**Files:**
- Modify: `backend/src/Service/Operations/Backup/Dto/BackupLine/EntryStateLine.php`,
  `backend/src/Service/Operations/Backup/Pass/BackupPartWalk.php`,
  `backend/src/Service/Operations/Backup/Pass/RestoreEntryLoader.php`, `backend/src/Repository/EntryLabelRepository.php`,
  `backend/tests/Support/BackupFieldDeclarations.php`, `docs/backup.md` (the `entryState` row)
- Create: `backend/src/Service/Operations/Backup/Dto/BackupLine/BackedUpLabel.php`
- Test: `EntryStateLineTest`, `BackupLineGoldenTest`, `GoldenBackupRestoreTest`, `RestoreEntryLoaderTest`,
  `AccountRestorerTest`, `BackupSchemaCoverageTest`

**Interfaces:**
- Consumes: `NamedLabelModel`, `EntryLabeling::attachByName()` from Task 1.
- Produces:
  - `BackedUpLabel(public string $name, public ?\DateTimeImmutable $labeledAt)`, `final readonly`
  - `EntryStateLine::$datedLabels`, `list<BackedUpLabel>`, replacing `$labels`; `fromState(EntryState, string $feedUrl,
    array $datedLabels)`
  - `EntryStateLine::toNamedLabels(\DateTimeImmutable $effectiveDate): list<NamedLabelModel>`
  - `EntryLabelRepository::findDatedLabelsByEntryIds(int $userId, array $entryIds): array<int, list<NamedLabelModel>>`

- [ ] **Step 1: Write the failing tests**
  - `EntryStateLineTest`: a line with `"datedLabels": [{"name": "2024", "labeledAt": "2026-12-01T08:00:00+00:00"}]` reads and
    writes unchanged; an old line with `"labels": ["Work"]` reads as `BackedUpLabel('Work', null)`; a name that is empty or
    longer than 60 characters is still dropped by `requireRestorable()`.
  - `testAnUndatedLabelTakesTheLaterMarkDate`: `favoritedAt` 2026-10-01, `keptAt` 2026-10-05 gives 2026-10-05; only one set
    gives that one; neither gives the effective date.
  - `AccountRestorerTest::testALabelOnAnUnmarkedArticleComesBackWithItsDate`: label "2024" on an article that is neither
    favorite nor kept; export, wipe, restore; same name, same `labeled_at`.
  - The golden restore of an older file still passes with its file unchanged.
- [ ] **Step 2: Run them, expect FAIL** — `php bin/phpunit tests/Service/Operations/Backup`
- [ ] **Step 3: Implement.** `resolveWire()` turns the legacy `labels` list into `datedLabels` items without a date, as
  `nestLegacyMarks()` does for marks; a file never writes `labels`.
- [ ] **Step 4: Update `docs/backup.md`:** `datedLabels` holds `name` and `labeledAt`; a file with the older `labels` list
  restores by the fill rule; an older app version reading a new file restores no labels on articles.
- [ ] **Step 5: Run Step 2 again, expect PASS**
- [ ] **Step 6: Commit** — `feat(#3215): back up when a label was added`

---

### Task 3: A label keeps its article

**Files:**
- Modify: `backend/src/Repository/ProtectedEntryDql.php`, `backend/src/Repository/SavedPostRepository.php`
  (`findFlagged`), the class docblocks there and in `SavedPostRescue.php` that list what protects an entry
- Test: `RetentionRepositoryTest`, `EntryPrunerTest`, `SavedPostRepositoryTest`, `SavedPostRescueTest`,
  `EntryStatesControllerTest` or the test covering `SavedPostDiscard`

**Interfaces:**
- Consumes: `EntryLabel` with its date (Task 1). Produces no new names.

- [ ] **Step 1: Write the failing tests**
  - `EntryPrunerTest::testALabelledArticleOutlivesTheAgeLimit`, and `testItGoesOnceItsLastLabelIsRemoved`.
  - `RetentionRepositoryTest::testAnyUsersLabelProtectsTheEntry`.
  - `SavedPostRepositoryTest::testALabelledEntryIsFlaggedAndAnotherUsersLabelIsNot`.
  - `SavedPostRescueTest::testALabelledPostMovesToTheSavedFeedWithItsLabelAndDate`.
  - Taking Keep off a saved web page that carries a label does not delete it; without a label it still does.
- [ ] **Step 2: Run them, expect FAIL**
- [ ] **Step 3: Implement.** Protection is one more `NOT EXISTS` on `EntryLabel` by entry, served by `idx_entry_label_entry`.
  `findFlagged` adds the entries of the feed carrying a label of `:user`.
- [ ] **Step 4: Run them, expect PASS**
- [ ] **Step 5: Commit** — `feat(#3215): keep a labelled article through clean-up and unsubscribe`

---

### Task 4: The `labeled` view

**Files:**
- Modify: `backend/src/Enum/EntryView.php`, `backend/src/Repository/LabelScope.php`, `EntryScopePredicates.php`,
  `EntryListSort.php`, `EntryQuery.php`, `EntryListRowMarks.php`, `EntryListRowHydrator.php`,
  `backend/src/Http/EntryListPageJson.php`
- Create: `backend/src/Repository/EntryLabelDql.php`
- Test: `LabelScopeTest`, `EntryListSortTest`, `EntryLabelScopeTest`, `EntryListTest`,
  `tests/Performance/Scenario/EntryListScenarioTest.php`

**Interfaces:**
- Produces:
  - `EntryView::Labeled = 'labeled'`; it does not hide muted entries
  - `EntryListSort::LabeledAt` (latest label of the reader) and `EntryListSort::ScopedLabelAt` (the label bound as
    `:labelScopeId`), both computed; `forView(Labeled)` is `LabeledAt`; `EntryQuery::ordering()` picks `ScopedLabelAt` for
    the labeled view narrowed to a label
  - `EntryLabelDql::buildLatestInstant(EntryAliases $aliases, string $aliasPrefix = ''): string`,
    `buildScopedInstant(...)` with the same parameters, `buildLabeledByReaderCondition(EntryAliases $aliases): string`
  - `EntryListRowMarks::$latestLikeAt` is renamed `$computedSortInstant`, as it now holds a like or a label date

- [ ] **Step 1: Write the failing tests** (`EntryLabelScopeTest`, through the API)
  - `view=labeled` lists every article with a label of the caller, newest label first, `order=oldest` reversed; an article
    with two labels appears once, at its later date; another user's label lists nothing.
  - `view=labeled&label=<id>` lists that label's articles by that label's date, also when a newer second label exists.
  - `view=labeled&label=unlabeled` and `view=all&label=<id>` answer 422 on `label`.
  - `view=favorites&label=<id>` keeps its order by favorite date.
  - Five articles labelled in the same second, `limit=2`: three pages hold all five once, in both orders, for the whole list
    and for one label.
  - A labelled article hidden by a muted word is listed.
  - `EntryListSortTest`: both new cases are computed and throw a `LogicException` without an instant.
- [ ] **Step 2: Run them, expect FAIL**
- [ ] **Step 3: Implement.** The labeled view restricts by an uncorrelated `e.id IN (SELECT …)` over the reader's label rows,
  so the database starts from the labels, not from every subscribed entry; copies in the collapse scope get their own
  aliases. `EntryListPageJson` takes the sort from `$query->ordering()`.
- [ ] **Step 4: Add perf scenarios** `testListLabeled`, `testListLabeledSecondPage`, `testListOneLabel` on the pattern of
  `testListLiked`. Run them on MySQL and quote the timings; run the same list on SQLite with `EXPLAIN QUERY PLAN` and
  confirm it starts from `label`/`entry_label`.
- [ ] **Step 5: Run the tests, expect PASS**
- [ ] **Step 6: Commit** — `feat(#3215): list every labelled article by label date`

---

### Task 5: Counts and export

**Files:**
- Modify: `backend/src/Repository/LabelRepository.php`, `backend/src/Service/Library/Label/Model/LabelTalliesModel.php`,
  `backend/src/Http/LabelJson.php`, `backend/src/Service/Library/SavedListExport/SavedListScopeResolver.php`,
  `backend/src/Service/Library/SavedListExport/Model/SavedListScopeModel.php`
- Test: `LabelControllerTest`, `SavedListScopeResolverTest`, `SavedListWalkTest`, `SavedListExportBookmarksTest`

**Interfaces:**
- Consumes: `EntryView::Labeled` (Task 4).
- Produces: `GET /api/labels` gains top-level `labeledCount: int`; `LabelTalliesModel::$labeledCount`. `articleCount`
  counts every article in subscribed feeds that carries the label.

- [ ] **Step 1: Write the failing tests**
  - `LabelControllerTest::testCountsSplitByCollectionAndCountEachArticleOnce`: the "Work" tally becomes `2, 1, 3`, as the
    article that left both lists counts; `labeledCount` is 3.
  - An article with two labels: each `articleCount` 1, `labeledCount` 1. After unsubscribing without a rescue: 0.
  - Export with `view=labeled` holds all labelled articles, export name "Labels"; with a label "Labels – Work"; with
    `label=unlabeled` 422.
- [ ] **Step 2: Run them, expect FAIL**
- [ ] **Step 3: Implement**; the total counts thread roots only, as the Favorites and Kept totals do.
- [ ] **Step 4: Run them, expect PASS**
- [ ] **Step 5: Commit** — `feat(#3215): count and export labelled articles`

---

### Task 6: The Labels list in the frontend

**Files** (under `frontend/src/app/reader`):
- Modify: `models.ts` (`EntryView`), `query/query.ts`, `query/entry-query.ts`, `query/selection-params.ts`,
  `query/mark-read-target.ts`, `labels/labels.models.ts`, `labels/labels.store.ts`, `labels/label-folder.ts`,
  `shell/list-heading.service.ts`, `list/list-header/list-header.component.ts`, `shell/entry-state-actions.service.ts`,
  `frontend/public/i18n/{en,de,fr,es}.json`
- Test: the sibling specs

**Interfaces:**
- Consumes: `view=labeled`, `labeledCount` (Tasks 4, 5).
- Produces:
  - selection kind `labeled`, `OrderedList & { label?: number }`; `LabelCollection = 'favorites' | 'kept' | 'labeled'`
  - `COLLECTIONS.labeled = { icon: 'label', toggleKey: 'reader.labels.toggleLabeled', countField: 'articleCount' }`
  - `LabelsStore.labeledCount: Signal<number>`; `LabelTalliesResponse.labeledCount: number`

- [ ] **Step 1: Write the failing specs**
  - `selection-params`: `?view=labeled` gives `{ kind: 'labeled' }`; with `label=3` `{ kind: 'labeled', label: 3 }`; with
    `label=unlabeled` `{ kind: 'labeled' }`.
  - `entry-query`: `{ kind: 'labeled', label: 3 }` gives `{ view: 'labeled', label: 3 }`. No mark-all-read target.
  - `list-heading`: titled "Labels" with `labeledCount`; with a label, its name, glyph and `articleCount`.
  - `labels.store`: `labeledCount` comes from the response and resets on an identity change.
  - `entry-state-actions`: in the whole Labels list, taking off one of two labels keeps the row and taking off the last
    marks it leaving; in a label's list, taking off that label marks it leaving; a failed request puts it back.
- [ ] **Step 2: Run them, expect FAIL**
- [ ] **Step 3: Implement.** The `BySelectionKind` tables fail to compile until each has a `labeled` arm: heading icon `label`,
  no feed list, count tracks the list. Texts:
  - `reader.labeled`: en "Labels", de "Labels", fr "Libellés", es "Rótulos"
  - `reader.labels.toggleLabeled`: en "Show or hide your labels", de "Labels ein- oder ausklappen", fr "Afficher ou masquer
    les libellés", es "Mostrar u ocultar los rótulos"
- [ ] **Step 4: Run them, expect PASS**
- [ ] **Step 5: Commit** — `feat(#3215): open the list of labelled articles`

---

### Task 7: The Labels block in the sidebar

**Files:**
- Modify: `frontend/src/app/reader/shell/sidebar/sidebar-collection.component.ts`, `sidebar.component.html`,
  `docs/features.md` (labels and export bullets)
- Test: `sidebar-collection.component.spec.ts`, `sidebar.component.spec.ts`, `frontend/e2e/sidebar-views-groups.spec.ts`

**Interfaces:**
- Consumes: `COLLECTIONS.labeled`, `LabelsStore.labeledCount` (Task 6).

- [ ] **Step 1: Write the failing specs**
  - The sidebar shows Favorites, Kept, Labels in this order, also while organising; offline, Labels is inert.
  - For `labeled`: the head links to `view=labeled` and shows `labeledCount`, nothing at 0; every label is a folder, one
    without articles shows no number; there is no Unlabeled folder; dragging, edit, export and delete work as in Kept.
  - Favorites and Kept still leave out labels with no articles there and still show Unlabeled.
  - Deleting the label whose Labels folder is open opens `view=labeled`.
- [ ] **Step 2: Run them, expect FAIL**
- [ ] **Step 3: Implement**; the third `<app-sidebar-collection collection="labeled">` takes the same inputs as `favorites`.
- [ ] **Step 4: Run them, expect PASS**
- [ ] **Step 5: Commit** — `feat(#3215): labels entry in the sidebar`

---

### Task 8: The label button and pills on every article

**Files:**
- Delete: `frontend/src/app/reader/labels/labellable.ts`
- Modify: `entry/entry-actions/entry-actions.component.{ts,html}`,
  `entry/entry-corner-flags/entry-corner-flags.component.{ts,html}`,
  `article/reader-view/reader-view.component.{ts,html}`, `entry/entry-pills/entry-pills.component.ts` (all under
  `frontend/src/app/reader`), `docs/design-language.md` (the label button paragraph)
- Test: the sibling specs, `frontend/e2e/article-bar-label-mobile.spec.ts`, and any e2e spec that counts or places action
  buttons on an unmarked article

**Interfaces:**
- Consumes: selection kind `labeled` (Task 6). `EntryMetaComponent.labelsShown` stays: it keeps pills off compact tiles.

- [ ] **Step 1: Write the failing specs**
  - An entry that is neither favorite nor kept shows the label button in the row actions, the corner buttons and the article
    bar, and its pills in the row and the article header.
  - A pill links to `view=favorites` in a Favorites list, `view=kept` in a Kept list and `view=labeled` in every other list
    and with no list on screen, also for a favorite article.
- [ ] **Step 2: Run them, expect FAIL**
- [ ] **Step 3: Implement**; remove the `labelsShown` signals and `@if`s, and give the reader-view mode button the static
  `mobile-icon-only` class.
- [ ] **Step 4: Extend the phone e2e:** the article bar test runs for a kept and for an unmarked article, with the same
  assertions. Add one for a magazine card's action row at 375 px: every button is inside the card and no two boxes overlap.
- [ ] **Step 5: Run the specs, expect PASS**
- [ ] **Step 6: Commit** — `feat(#3215): label button and pills on every article`

---

### Before the PR

- [ ] Final whole-branch review, then `/simplify`.
- [ ] Live check of the worktree's frontend on its own port, light and dark, desktop and 375 px: list, magazine, article,
  sidebar, organising. The Labels list needs this branch's backend, so it runs against a scratch database, never the dev
  database. Screenshots go to Lars.
- [ ] The full gate set of CLAUDE.md once, started concurrently where the rules allow; both e2e suites against this
  branch's code need the shared stack, so ask Lars before pointing it at the worktree.
- [ ] PR into `develop` with `Closes #3215`. No merge without Lars's go.
