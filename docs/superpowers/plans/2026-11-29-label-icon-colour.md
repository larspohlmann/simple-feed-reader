# Label icon and colour Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A label carries an optional icon and colour, set in an *Edit label…* dialog and drawn on entry pills, the Favorites/Kept sidebar rows and the label menu (#2646).

**Architecture:** `Label` stores a `LabelStyle` (nullable colour + icon) like `Tag` does; every label JSON shape emits both; `PATCH /api/labels/{id}` replaces name and style together. The SPA renders labels through `app-tag-glyph` with `label` as the fallback glyph, and the inline rename gives way to a dialog built like the tag form.

**Tech Stack:** Symfony 8.1 / Doctrine (SQLite + MySQL), Angular 20 standalone + signals, Jest, Transloco.

**Spec:** `docs/superpowers/specs/2026-11-29-label-icon-colour-design.md`

## Global Constraints

- Colour: nullable, `length: 20`, validated `/^#[0-9a-fA-F]{6}$/` — exactly as `UpdateTagRequest::$color`.
- Icon: nullable, `length: 64`, validated `/^[a-z0-9_]+$/` — exactly as `UpdateTagRequest::$icon`.
- A label with neither set renders as today: the `label` glyph in today's tint. Never the tag glyph's colour dot.
- Creating a label stays name-only (`POST /api/labels` and the corner-menu field are unchanged).
- CLAUDE.md applies in full: naming verbs, no comments that restate code, `Response::HTTP_*`, PHPMD-clean touched files, translations in en, de, fr, es.
- Gate cadence (#2525): per task only the tests covering the change plus `composer cs`/`composer stan` on changed files, or the touched specs in the frontend container. Full gates once before the PR.

## Review Focus

1. A PATCH that sends only `name` (an old client): `color`/`icon` are absent → treated as `null`, clearing the style. Accepted: the only client sends all three. Pinned in Task 1 so it is a decision, not an accident.
2. Restoring a backup written before this change (label lines without `color`/`icon`) must still restore, with unstyled labels. Pinned in Task 2.
3. Saving the dialog with a taken name keeps it open and shows the server's message; the row keeps its old name and style. Pinned in Task 4.
4. Editing a label updates pills already on screen (row cache) without a reload — style as well as name. Pinned in Task 3.
5. The "Unlabeled" sidebar row keeps `label_off` and has no Edit item. Pinned in Task 4.

---

### Task 1: Backend — store, validate and emit label style

**Files:**
- Create: `backend/src/Entity/LabelStyle.php`, `backend/src/Dto/Label/LabelChangeRequest.php`, `backend/src/Service/Library/Label/Model/LabelChangeModel.php`, `backend/migrations/Version20261129180000.php`
- Modify: `backend/src/Entity/Label.php`, `backend/src/Service/Library/Label/LabelEditor.php`, `backend/src/Controller/Api/LabelController.php`, `backend/src/Http/LabelJson.php`, `backend/src/Repository/LabelRepository.php` (`tallyLabels`), `backend/src/Service/Library/Label/Model/LabelTallyModel.php`, `backend/src/Repository/EntryLabelRepository.php` (`findLabelsByEntryIds`), `backend/src/Http/EntryJson.php` (shape docblock)
- Test: `backend/tests/Controller/Api/LabelControllerTest.php`, the existing entry-list test that asserts a row's `labels` (find with `grep -rln "'labels'" tests/Controller`)

**Interfaces:**
- Produces: `App\Entity\LabelStyle` — `final readonly class`, `__construct(public ?string $color = null, public ?string $icon = null)`.
- Produces: `Label::getStyle(): LabelStyle`, `Label::restyle(LabelStyle $style): void` (two nullable columns `color` length 20, `icon` length 64 on `label`; not an embeddable, so the migration stays two plain columns).
- Produces: `LabelChangeModel(string $name, LabelStyle $style)` in `Service/Library/Label/Model/`.
- Produces: `LabelEditor::edit(Label $label, LabelChangeModel $change): void` — replaces `rename()`; same name lock and `LabelNameTakenException` path, then `restyle()`, one flush.
- Produces: `LabelChangeRequest` — `name` with `LabelNameRequest`'s constraints, `?string $color = null`, `?string $icon = null` with the Global Constraints' asserts; `toChange(): LabelChangeModel` (trims name).
- Produces JSON: every label object — `LabelJson::one`, each tally in `LabelJson::tallies`, each entry row's `labels[]` — is `{id, name, color, icon}` (tallies keep their counts).

- [ ] **Step 1: Write the failing tests** in `LabelControllerTest`:
  - `testUpdateStoresColourAndIcon`: PATCH `{name: 'Recipes', color: '#ff8800', icon: 'restaurant'}` → 200, `label` equals `{id, name: 'Recipes', color: '#ff8800', icon: 'restaurant'}`; a following GET lists the tally with the same `color`/`icon`.
  - `testUpdateWithoutStyleClearsIt`: style a label, then PATCH `{name: 'Recipes'}` → `color` and `icon` are `null`.
  - `testUpdateRejectsMalformedStyle` (data provider): `color: 'orange'`, `color: '#ff88'`, `icon: 'Restaurant'`, `icon: 'rest aurant'` → 422 problem with an `errors.color` / `errors.icon` entry.
  - `testNewLabelHasNoStyle`: POST `{name: 'X'}` → `color` and `icon` are `null`.
  - Extend `testRenameToOwnCaseVariantSucceeds` to send the full body.
  - In the entry-list test: a labelled entry's row carries `labels: [{id, name, color, icon}]` with the stored style.
- [ ] **Step 2: Run them, expect FAIL** — `php bin/phpunit --filter 'LabelControllerTest'` (missing keys / 422 not raised).
- [ ] **Step 3: Implement** the Interfaces above. The controller's `update` takes `#[MapRequestPayload] LabelChangeRequest` and calls `$this->editor->edit($label, $request->toChange())`. Migration: MySQL `ALTER TABLE label ADD color VARCHAR(20) DEFAULT NULL, ADD icon VARCHAR(64) DEFAULT NULL`; SQLite two `ALTER TABLE label ADD COLUMN …`; `down()` drops both; same platform guard and `isTransactional()` as `Version20261129120000`. No table rebuild, so `EntrySearchIndex` is untouched.
- [ ] **Step 4: Run, expect PASS** — the same filter plus the entry-list test; then verify the migration on both dialects the way CI does (migrate from empty, `doctrine:schema:validate`), MySQL via `docker compose exec php bin/console doctrine:migrations:migrate --no-interaction`.
- [ ] **Step 5: `composer cs` and `composer stan`** on the changed files; `composer md` on touched `src` files is clean.
- [ ] **Step 6: Commit** — `feat(#2646): a label stores and emits its own colour and icon`

### Task 2: Backend — backups carry the style

**Files:**
- Modify: `backend/src/Service/Operations/Backup/Dto/LabelLine.php`, `backend/src/Service/Operations/Backup/Pass/RestoreLoadPass.php` (`orderLabels`), the factory that builds `RestoreLoadPass` (`Factory/RestoreLoadPassFactory.php` or wherever `new RestoreLoadPass` sits), `backend/src/Service/Library/Label/LabelEditor.php`
- Test: `backend/tests/Service/Operations/Backup/Dto/LabelLineTest.php`, the restore round-trip test that covers labels (`grep -rln KIND_LABEL tests`)

**Interfaces:**
- Consumes: `LabelStyle`, `Label::restyle()` from Task 1.
- Produces: `LabelLine(string $name, int $position, LabelStyle $style)`; `toBackupLine()` adds `color` and `icon`; `fromLine()` reads both with `LineField::stringOrNull` (absent → `null`), as `TagLine` does.
- Produces: `LabelEditor::restyleNamed(User $user, string $name, LabelStyle $style): void` — finds the user's label by name (it exists after `orderRestored`) and restyles it; one flush for the batch is the builder's call.

- [ ] **Step 1: Failing tests:** `LabelLineTest::testRoundTripsStyle` (line → `fromLine` keeps `#ff8800`/`restaurant`), `LabelLineTest::testOldLineWithoutStyleReadsUnstyled` (no keys → `LabelStyle(null, null)`), and a restore test asserting a restored label has the backed-up colour and icon.
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement.** `orderLabels()` calls `restyleNamed()` for each held line after `orderRestored()`.
- [ ] **Step 4: Run, expect PASS**; `composer cs`/`composer stan` on changed files; PHPMD clean.
- [ ] **Step 5: Commit** — `feat(#2646): backups keep a label's colour and icon`

### Task 3: Frontend — the model carries style, every label draws it

**Files:**
- Modify: `frontend/src/app/reader/labels/labels.models.ts`, `labelled-row.ts` (`toLabelPill`), `labels.api.ts`, `labels.store.ts`, `frontend/src/app/reader/state/entry-row-cache.ts`, `frontend/src/app/reader/entry/entry-pills/entry-pills.component.html`, `frontend/src/app/reader/shell/sidebar/sidebar-collection.component.html`, `frontend/src/app/shared/menu-checkbox/menu-checkbox.component.{ts,html,scss}`, `frontend/src/app/reader/labels/label-menu-panel.component.html`, `frontend/src/app/shared/action-sheet/action-sheet.component.{ts,html}`, `frontend/src/app/reader/labels/label-menu.service.ts`, test fixtures that build `LabelPill`s (`frontend/src/testing/…`)
- Test: `labels.store.spec.ts`, `entry-pills` spec, `sidebar-collection.component.spec.ts`, `label-menu-panel.component.spec.ts`, `label-menu.service.spec.ts`

**Interfaces:**
- Produces: `LabelPill { id: number; name: string; color: string | null; icon: string | null }`; `toLabelPill` copies all four.
- Produces: `LabelChange { name: string; color: string | null; icon: string | null }` in `labels.models.ts`.
- Produces: `LabelsApi.update(id: number, change: LabelChange): Observable<LabelPill>` (PATCH, replaces `rename`).
- Produces: `LabelsStore.edit(id: number, change: LabelChange): Observable<void>` (replaces `rename`; same `thenReload`).
- Produces: `EntryRowCache.restyleLabelLocally(label: LabelPill): void` (replaces `renameLabelLocally`; writes name, colour and icon onto every row carrying `label.id`).
- Produces: `MenuCheckboxComponent` inputs `icon = input<string | null>(null)`, `color = input<string | null>(null)`; when `icon()` is set it draws `<app-tag-glyph [name]="icon()" [color]="color()" size="sm" />` before the text.
- Produces: `ActionSheetCheck.glyph?: { icon: string; color: string | null }`, drawn the same way.
- Rendering rule everywhere: `<app-tag-glyph [name]="label.icon ?? 'label'" [color]="label.color" …>` at the size the replaced `app-icon` used (`xs` in pills, `md` in sidebar rows). The Unlabeled sidebar row keeps `<app-icon name="label_off">`. Label menu rows pass `icon = label.icon ?? 'label'`.

- [ ] **Step 1: Failing specs:** store `edit` PATCHes `{name, color, icon}` and calls `restyleLabelLocally` with the response; a row-cache spec that a cached row's label takes the new name, colour and icon; entry pills render `app-tag-glyph` with `name` `restaurant` and colour `#ff8800` for a styled label and `name` `label`, colour `null` for an unstyled one; sidebar row likewise and the Unlabeled row still renders `label_off`; label menu panel rows and the coarse sheet's checks show the label's glyph.
- [ ] **Step 2: Run, expect FAIL** — `docker compose exec -T frontend npx jest <the specs>`.
- [ ] **Step 3: Implement.** Active sidebar row: follow what tag rows do with a highlighted glyph colour (Spec "left to the builder").
- [ ] **Step 4: Run, expect PASS.**
- [ ] **Step 5: Commit** — `feat(#2646): pills, sidebar rows and the label menu draw a label's own glyph`

### Task 4: Frontend — Edit label dialog replaces rename

**Files:**
- Create: `frontend/src/app/reader/labels/edit-label-dialog.component.{ts,html,scss,spec.ts}`
- Modify: `frontend/src/app/reader/shell/sidebar/sidebar-collection.component.{ts,html,scss,spec.ts}`, `frontend/public/i18n/{en,de,fr,es}.json`

**Interfaces:**
- Consumes: `LabelsStore.edit`, `LabelChange`, `LABEL_NAME_MAX` from Task 3.
- Produces: `EditLabelDialogComponent`, data `EditLabelDialogData { label: LabelPill }`, opened with `panelClass: 'app-dialog'`; closes on success. Layout copies `tag-form-dialog.component.html`: `app-overlay-panel` heading, name `app-field` (required, `\S`, `maxlength` `LABEL_NAME_MAX`), `app-color-field` with a "None" option, `app-icon-picker inline`, Cancel + primary Save in the footer. A failed save stays open and shows `problem.errors.name[0] ?? problem.detail ?? problem.title` in a `role="alert"` paragraph.
- Sidebar: `openEditDialog(label: LabelTally): void` closes the row menu and opens the dialog. Removed: `renamingId`, `startRename`, `cancelRename`, `saveRename`, the rename `<input>` branch and `.label-row .rename`. The row menu's first item and the organising sheet's `edit` action (`symbol: 'edit'`) both read `reader.labels.edit`.
- i18n: `reader.labels.edit` = "Edit label…" (de "Label bearbeiten…", fr "Modifier l'étiquette…", es "Editar etiqueta…", following each file's existing wording for "label"); dialog keys `reader.labels.editDialog.{title,name,colour,icon,none,save,saving}`; drop `reader.labels.rename` if no other user remains.

- [ ] **Step 1: Failing specs:** the dialog prefills name, colour and icon; Save calls `edit(id, {name: trimmed, color, icon})` and closes; clearing the colour sends `color: null`; a 409/422 keeps it open with the message; the sidebar row menu shows "Edit label…" and opens the dialog for that label; the Unlabeled row has no Edit item; the organising sheet's `edit` choice opens the dialog.
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, expect PASS.**
- [ ] **Step 5: Live check** at `http://localhost:4200`: style a label, see it on a pill, in the sidebar sublist and both label menus; desktop and phone width screenshots for sign-off.
- [ ] **Step 6: Commit** — `feat(#2646): an edit dialog sets a label's name, colour and icon`
