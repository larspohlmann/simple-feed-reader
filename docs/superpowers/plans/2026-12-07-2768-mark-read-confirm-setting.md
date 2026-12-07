# Mark-read confirmation setting Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An account setting, plus a "Don't ask again" box in the dialog, that turns off the confirmation before Mark all read and Mark above as read (#2768).

**Architecture:** A `confirmMarkRead` bool on `ReadingSettings` (default `true`) travels like `trendingEnabled`: PATCH `/api/me/preferences`, `/api/me` preferences, backup account line. The SPA mirrors it in `PreferencesService`, shows it as a toggle in Settings → Preferences, and `MarkReadActions` skips the dialog when it is off. The shared confirm dialog gains an opt-in checkbox whose tick, on confirm, turns the setting off.

**Tech Stack:** Symfony 8.1 / Doctrine (MySQL + SQLite), Angular 20 signals, Transloco, Jest.

**Spec:** `docs/superpowers/specs/2026-12-07-2768-mark-read-confirm-setting-design.md`

## Global Constraints

- Wire and field name everywhere: `confirmMarkRead` (column `confirm_mark_read`), default `true`.
- Copy (en): settings title "Confirm before marking read"; hint "Asks before “Mark all read” and “Mark above as read”."; save failure "The confirmation setting changed on this device, but could not be saved to your account."; checkbox "Don't ask again". de/fr/es written natively (loanwords over literal, vous/tú per `frontend/public/i18n` glossary conventions).
- The tick counts only on confirm; Cancel or a dismissed dialog never changes the setting.
- CLAUDE.md applies: PHPMD-clean touched `src` files, `Response::HTTP_*` constants, no new comments unless one clears the bar, component styles in the sibling `.scss`, no hex/ad-hoc px.
- Gate cadence: per task only the tests covering the change plus `composer cs`/`composer stan` on changed files (backend) or the touched specs in the container (frontend). Foreground commands only, no background shells or sleep loops.
- Worktree: Jest runs inside the Docker `frontend` container, which mounts the MAIN checkout — so run frontend specs natively from `frontend/` with `./node_modules/.bin/jest --testPathIgnorePatterns "/node_modules/" "/e2e/" <spec>` after `npm ci` (the worktree path has no `+`). Backend: give the worktree a real `vendor` (`cp -R` the main checkout's `backend/vendor`), never a symlink.

## Review Focus

1. A dismissed dialog (Escape, backdrop) with the box ticked — setting must stay on. Pinned in Task 3 (`ask…` maps `undefined` to `'cancelled'`) and Task 4.
2. An `/api/me` from an older server without `confirmMarkRead` — the SPA must keep confirming. Pinned in Task 2 (`adopt` with the field deleted → `true`).
3. A backup file without `confirmMarkRead` — restore must leave confirmation on. Pinned in Task 1 (`AccountLineTest`).
4. Other confirm dialogs (delete feed, etc.) must not show the checkbox. Pinned in Task 3 (box absent without `offerDontAskAgain`).
5. Sign-out then sign-in as another account — the second account must not inherit "off". Pinned in Task 2 (`reset()` → `true`).

---

### Task 1: Backend — store, expose, patch and back up `confirmMarkRead`

**Files:**
- Create: `backend/migrations/Version20261207120000.php` (model on `Version20261128120000.php`: skip if the column exists, MySQL/SQLite guard, not transactional; DDL `ALTER TABLE user_reading_settings ADD COLUMN confirm_mark_read <TINYINT on MySQL | BOOLEAN on SQLite> DEFAULT 1 NOT NULL`, down drops it; description "Let an account skip the mark-read confirmation (#2768).")
- Modify: `backend/src/Entity/ReadingSettings.php`, `backend/src/Entity/ReadingSettingsChange.php`, `backend/src/Dto/Me/UpdatePreferencesRequest.php`, `backend/src/Http/MeJson.php`, `backend/src/Service/Operations/Backup/Model/ReadingSettingsLineModel.php`, `backend/src/Service/Operations/Backup/Dto/AccountLine.php`, `backend/src/Service/Operations/Backup/Pass/RestoreLoadPass.php`, `docs/backup.md` (the `account` row: "whether marking read asks first (`confirmMarkRead`; a file without it asks)")
- Test: `backend/tests/Entity/ReadingSettingsTest.php`, `backend/tests/Controller/Api/ReaderPreferencesControllerTest.php`, `backend/tests/Controller/Api/MeControllerTest.php`, `backend/tests/Service/Operations/Backup/Dto/AccountLineTest.php`, `backend/tests/Service/Operations/Backup/AccountLineSourceTest.php`, `backend/tests/Support/FullyPopulatedAccount.php`, `backend/tests/Support/BackupFieldDeclarations.php`

**Interfaces:**
- Produces: `ReadingSettings::isConfirmingMarkRead(): bool`, `ReadingSettings::setConfirmingMarkRead(bool $confirming): void`; `ReadingSettingsChange::$confirmMarkRead` and `UpdatePreferencesRequest::$confirmMarkRead` (`?bool = null`, last parameter); `ReadingSettingsLineModel::$confirmMarkRead` (bool); JSON `preferences.confirmMarkRead` on `GET /api/me`; PATCH body key `confirmMarkRead`; backup key `confirmMarkRead` after `trendingEnabled`.

- [ ] **Step 1: Write the failing tests**
  - `ReadingSettingsTest`: a new row `isConfirmingMarkRead()` is `true`; `setConfirmingMarkRead(false)` reads back `false`; `apply(new ReadingSettingsChange(confirmMarkRead: false))` turns it off and an empty change leaves it as it is (extend the existing defaults/apply cases).
  - `ReaderPreferencesControllerTest`: add `'confirmMarkRead' => true` to `READING_DEFAULTS` and to the provider that patches one field at a time: `yield 'mark-read confirmation' => ['confirmMarkRead', false];`; add `yield 'a string for mark-read confirmation' => ['{"confirmMarkRead":"false"}'];` to the rejected-bodies provider.
  - `MeControllerTest`: `'confirmMarkRead' => true` in the expected preferences.
  - `AccountLineTest`: a line without the key restores `confirmMarkRead === true`; `['confirmMarkRead' => false]` restores `false`.
  - `AccountLineSourceTest`: set `setConfirmingMarkRead(false)` and expect `"confirmMarkRead":false` right after `"trendingEnabled":false,` in the encoded line.
  - `FullyPopulatedAccount`: `$reading->setConfirmingMarkRead(false);`. `BackupFieldDeclarations`: `'confirmMarkRead' => 'confirmMarkRead'` under `ReadingSettings::class`.

- [ ] **Step 2: Run them and see them fail**

Run (from `backend/`): `php bin/phpunit tests/Entity/ReadingSettingsTest.php tests/Controller/Api/ReaderPreferencesControllerTest.php tests/Controller/Api/MeControllerTest.php tests/Service/Operations/Backup`
Expected: FAIL — undefined method `isConfirmingMarkRead` / missing `confirmMarkRead` key.

- [ ] **Step 3: Implement** — the column `#[ORM\Column(options: ['default' => true])] private bool $confirmMarkRead = true;`, the getter/setter, `apply()` and `isEmpty()` lines, the DTO field and `toChange()` argument, the `MeJson` key after `trendingEnabled`, `LineFieldWithDefault::bool($line, 'confirmMarkRead', true)` in `fromLine`, `fromSettings`, `toBackupLine`, and `setConfirmingMarkRead()` in `RestoreLoadPass::loadAccount()`, plus the migration and the `docs/backup.md` sentence.

- [ ] **Step 4: Run the tests and the migration check**

Run: the Step 2 command, then `php bin/phpunit tests/Service/Operations/Backup tests/Support` — PASS.
Migration, SQLite: `DATABASE_URL="sqlite:///%kernel.project_dir%/var/migrate2768.db" bin/console doctrine:migrations:migrate -n && DATABASE_URL="sqlite:///%kernel.project_dir%/var/migrate2768.db" bin/console doctrine:schema:validate` — "[OK] The database schema is in sync". MySQL: the same two commands with `DATABASE_URL="mysql://feedreader:<pw from the php container's DATABASE_URL>@127.0.0.1:33306/feedreader_test_wt2768?serverVersion=8.4&charset=utf8mb4"` after `doctrine:database:create`; drop that database and delete `var/migrate2768.db` afterwards.
Then `composer cs` and `composer stan` (after `bin/console cache:warmup`), and `vendor/bin/phpmd` on the touched `src` files via `composer md` — clean.

- [ ] **Step 5: Commit** — `feat(#2768): an account can turn off the mark-read confirmation`

### Task 2: Frontend preference and Settings toggle

**Files:**
- Modify: `frontend/src/app/core/auth/auth.service.ts` (`confirmMarkRead: boolean` in the preferences type), `frontend/src/app/core/preferences/preferences-writer.ts` (`confirmMarkRead: boolean` in `ReadingPreferences`), `frontend/src/app/core/preferences/preferences.service.ts`, `frontend/src/app/settings/preferences/preferences-section.component.html`, `frontend/public/i18n/{en,de,fr,es}.json` (`settings.confirmMarkRead`, `settings.confirmMarkReadHint`, `settings.confirmMarkReadSaveFailed`, beside the `trending*` keys)
- Modify fixtures that build a `CurrentUser` (tsc names them: `auth.service.spec.ts`, `admin.guard.spec.ts`, `digest.service.spec.ts`, `preferences.service.spec.ts`, `sidebar*.spec.ts`, `reader-shell.component.spec.ts`, `account-section`/`email-section` specs): add `confirmMarkRead: true`.
- Test: `frontend/src/app/core/preferences/preferences.service.spec.ts`, `frontend/src/app/settings/preferences/preferences-section.component.spec.ts`

**Interfaces:**
- Produces: `PreferencesService.confirmMarkRead: WritableSignal<boolean>` (exposed read-only), `PreferencesService.confirmMarkReadSaveFailed: WritableSignal<boolean>`, `PreferencesService.setConfirmMarkRead(confirm: boolean): void`. Plain signal like `scrapeFallbackEnabled` (default `true` is the safe pre-`loadMe` value, so no device cache).

- [ ] **Step 1: Write the failing tests**
  - `preferences.service.spec.ts`: starts `true`; `setConfirmMarkRead(false)` → signal `false` and `writer.written` equals `[{ confirmMarkRead: false }]`; a failing write sets `confirmMarkReadSaveFailed()` to `true` and keeps the signal `false`; `adopt(account({ confirmMarkRead: false }))` → `false`; `adopt` of a user whose preferences lack the key → `true`; after `setConfirmMarkRead(false)`, `reset()` → `true` and `confirmMarkReadSaveFailed()` `false`.
  - `preferences-section.component.spec.ts`: toggling `#confirm-mark-read-toggle` sets `preferences.confirmMarkRead()` to `false` and calls the writer with `{ confirmMarkRead: false }` (mirror the trending case at line ~240).

- [ ] **Step 2: Run them and see them fail** — `./node_modules/.bin/jest --testPathIgnorePatterns "/node_modules/" "/e2e/" src/app/core/preferences/preferences.service.spec.ts src/app/settings/preferences/preferences-section.component.spec.ts` → FAIL, `setConfirmMarkRead is not a function`.

- [ ] **Step 3: Implement** — the signals and `setConfirmMarkRead` via `writeTracked(this.writer, { confirmMarkRead: confirm }, this.confirmMarkReadSaveFailed)`; `adopt` takes `user.preferences.confirmMarkRead ?? true`; `reset` restores `true` and clears the failure. Settings row after Trending, `labelFor="confirm-mark-read-toggle"`, with its `app-error-banner` on `confirmMarkReadSaveFailed()`, same shape as the trending row. Translations in all four files.

- [ ] **Step 4: Run the Step 2 command → PASS**, then `npx tsc -p tsconfig.spec.json --noEmit` (fixtures) and `npx tsc -p tsconfig.app.json --noEmit` → no errors.

- [ ] **Step 5: Commit** — `feat(#2768): settings toggle for the mark-read confirmation`

### Task 3: "Don't ask again" in the confirm dialog

**Files:**
- Modify: `frontend/src/app/shared/confirm-dialog/confirm-dialog.component.{ts,html,scss}`, `frontend/src/app/shared/confirm-dialog/confirm.service.ts`, `frontend/public/i18n/{en,de,fr,es}.json` (`dialog.dontAskAgain`)
- Test: `frontend/src/app/shared/confirm-dialog/confirm-dialog.component.spec.ts`, `frontend/src/app/shared/confirm-dialog/confirm.service.spec.ts`

**Interfaces:**
- Produces, in `confirm-dialog.component.ts`: `export type ConfirmOutcome = 'cancelled' | 'confirmed' | 'confirmedForGood';` and `ConfirmData.offerDontAskAgain?: boolean`. The dialog's ref becomes `DialogRef<ConfirmOutcome>`; Cancel closes `'cancelled'`, confirm closes `'confirmedForGood'` when the box is ticked, else `'confirmed'`.
- Produces, in `ConfirmService`: `askOrStopAsking(data: ConfirmData): Observable<ConfirmOutcome>` — opens with `offerDontAskAgain: true`, maps a dismissed dialog (`undefined`) to `'cancelled'`. `ask()` keeps its `Observable<boolean>` contract (`outcome === 'confirmed' || outcome === 'confirmedForGood'`), so existing callers are untouched.

- [ ] **Step 1: Write the failing tests**
  - Dialog spec: without `offerDontAskAgain` there is no `input[type=checkbox]`; with it there is one labelled "Don't ask again" (testing transloco key); confirm unticked closes `'confirmed'`; tick then confirm closes `'confirmedForGood'`; tick then Cancel closes `'cancelled'`. Update the existing "closes true on confirm and false on cancel" case to the outcomes.
  - Service spec: `askOrStopAsking` opens with `data.offerDontAskAgain === true`; a closed stream of `undefined` emits `'cancelled'`; `ask()` still emits `true` for `'confirmedForGood'` and `false` for `undefined`.

- [ ] **Step 2: Run** `./node_modules/.bin/jest --testPathIgnorePatterns "/node_modules/" "/e2e/" src/app/shared/confirm-dialog` → FAIL.

- [ ] **Step 3: Implement** — a `dontAskAgain` signal; a native `<label class="dont-ask"><input type="checkbox" …> {{ 'dialog.dontAskAgain' | transloco }}</label>` after the message, only when `data.offerDontAskAgain`; spacing from existing tokens in the sibling `.scss` (see `docs/design-language.md` for the dialog body spacing). Translations in all four files.

- [ ] **Step 4: Run the Step 2 command → PASS.**

- [ ] **Step 5: Commit** — `feat(#2768): the confirm dialog can offer "don't ask again"`

### Task 4: Mark-read actions honour the setting

**Files:**
- Modify: `frontend/src/app/reader/shell/mark-read-actions.service.ts`
- Test: `frontend/src/app/reader/shell/mark-read-actions.service.spec.ts`

**Interfaces:**
- Consumes: `PreferencesService.confirmMarkRead()` / `setConfirmMarkRead(false)` (Task 2), `ConfirmService.askOrStopAsking()` and `ConfirmOutcome` (Task 3).
- `confirmMarkAllRead()` and `confirmMarkAboveRead()` keep their names and signatures; both go through one private `confirmThenRun(question: ConfirmData, run: () => void): void`.

- [ ] **Step 1: Write the failing tests** (new `describe('MarkReadActions confirmation (#2768)')`, with a `ConfirmService` stub whose `askOrStopAsking` is a `jest.fn` returning `of(outcome)`; the existing suite's stub gains `askOrStopAsking: () => of('confirmed')`):
  - setting on, outcome `'confirmed'` → `markRead` request sent, `setConfirmMarkRead` not called;
  - setting on, outcome `'confirmedForGood'` → request sent and `preferences.confirmMarkRead()` is `false`;
  - setting on, outcome `'cancelled'` → no request, setting still `true`;
  - setting off → `askOrStopAsking` not called, request sent — for both mark all read and mark above read.

- [ ] **Step 2: Run** `./node_modules/.bin/jest --testPathIgnorePatterns "/node_modules/" "/e2e/" src/app/reader/shell/mark-read-actions.service.spec.ts` → FAIL.

- [ ] **Step 3: Implement** `confirmThenRun`: run at once when `!this.preferences.confirmMarkRead()`; otherwise subscribe to `askOrStopAsking(question)`, ignore `'cancelled'`, call `setConfirmMarkRead(false)` on `'confirmedForGood'`, then run.

- [ ] **Step 4: Run the Step 2 command and `src/app/reader/shell/reader-shell.component.spec.ts src/app/reader/shell/story-layer` → PASS.**

- [ ] **Step 5: Commit** — `feat(#2768): mark-read skips the confirmation when the account turned it off`
