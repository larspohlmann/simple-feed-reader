# Admin User Page Redesign Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Rebuild `/settings/admin/users/:id` as direction A — profile header with a stat strip, a Limits group, an Account group and a Danger zone — and drop the per-user tag and feed lists from page and API.

**Architecture:** Backend: the detail response loses `tags` and `subscriptions`; everything else is unchanged. Frontend: two new presentational components in `admin/users/` (`AdminUserHeaderComponent`, `AdminUserLimitsComponent`); `AdminUserDetailComponent` keeps loading, API calls and confirms, and composes them with plain `app-settings-group`/`app-settings-row` groups.

**Tech Stack:** Symfony 8.1 / PHPUnit; Angular 20 standalone + signals, Transloco, Jest (in the Docker `frontend` container), Playwright smoke.

**Spec:** `docs/superpowers/specs/2026-11-28-admin-user-page-design.md` (mockup: `.superpowers/brainstorm/admin-user-detail/round-1.html` in the main checkout, option A).

## Global Constraints

- CLAUDE.md applies in full: Clean Code naming, no comments unless a reader would get the code wrong, `Response::HTTP_*` in tests, styles in sibling `.scss` only, no hex / px / media-query literals outside `theme/` (tokens and `bp.$bp-sm`).
- Every new or changed i18n key in all four files: `frontend/public/i18n/{en,de,fr,es}.json` (fr `vous`, es `tú`, loanwords over literal).
- No backend change beyond Task 1 — the feed-limit "custom" description names no default number, because the API carries only the effective limit.
- Gate cadence: per task, the touched specs/tests plus `composer cs`/`composer stan` on changed PHP; no full legs, no `npm run check` until the pre-PR run. Jest runs in the container: from the worktree it is `./node_modules/.bin/jest --testPathIgnorePatterns "/node_modules/" "/e2e/" <path>` (worktree path gotcha), after `npm ci` in `frontend/`.
- Foreground commands only; no background shells or sleep loops.

## Review Focus

1. **An admin viewing their own account** — no Suspend/Reject/Delete-row button reachable for self; Delete row hidden for self (Task 4 test).
2. **A pending account** — header shows Approve + Reject, not Suspend (Task 4 test).
3. **An expired trial that suspended the account** — Trial row shows the `Expired` pill, the "suspended by the trial" description, and `Restart` (Task 3 test).
4. **A long email on a phone** — email ellipsises, actions wrap below, stat strip is 2×2; verified on the real render (Task 5).
5. **A never-signed-in, never-refreshed account** — stat strip and Account group say "never", not a dash or "Invalid date" (Task 2 test).

---

### Task 1: Backend — the detail response drops the tag and feed lists

**Files:**
- Modify: `backend/src/Dto/Admin/AdminUserDetail.php` (remove `$tags`, `$subscriptions` and their docblock)
- Modify: `backend/src/Http/AdminUserJson.php` (delete `positionOrdered()`, `tags()`, `subscriptions()` and now-unused imports; trim the class docblock's test reference to the renamed test)
- Modify: `backend/src/Controller/Admin/AdminUserController.php` (`detail()`: no `positionOrdered`, no `tags:`/`subscriptions:` args; keep `findForUserWithTags` and `tags->findForUser`, which `UserStatistics::forUser()` still needs)
- Delete: `backend/src/Dto/Admin/AdminUserTag.php`, `AdminUserSubscription.php`, `AdminSubscriptionTag.php` (grep first: no other user)
- Test: `backend/tests/Controller/Admin/AdminUserControllerTest.php`

**Interfaces:**
- Produces: `GET /api/admin/users/{id}` → `{ user, footprint, limits }`, field shapes unchanged.

- [ ] **Step 1: Update tests**
  - Rename `testTheDetailEndpointReturnsTheAccountItsFootprintAndItsLists` → `testTheDetailEndpointReturnsTheAccountItsFootprintAndItsLimits`; replace the two `$body['tags']`/`$body['subscriptions']` asserts with `self::assertSame(['user', 'footprint', 'limits'], array_keys($body));`.
  - `testTheFootprintAndSubscriptionRowCarryARealFetchTimestamp` → `testTheFootprintCarriesARealFetchTimestamp`; delete the subscription-row block.
  - Delete `testTheDetailListsCarryTheFullTagAndSubscriptionRows`.
  - Rename `testTheDetailListsCostTheSameNumberOfQueriesHoweverManySubscriptionsAndTagsExist` → `testTheDetailCostsTheSameNumberOfQueriesHoweverManySubscriptionsAndTagsExist` (body unchanged; it still guards the footprint's reads).
- [ ] **Step 2: Run** `php bin/phpunit --filter AdminUserControllerTest` — expect FAIL on the top-level keys assertion.
- [ ] **Step 3: Implement** the removals listed under Files.
- [ ] **Step 4: Run** the same filter — PASS; `composer cs` and `composer stan` clean; `vendor/bin/phpmd` codesize clean on the three touched `src` files.
- [ ] **Step 5: Commit** `refactor(#2624): drop the tag and feed lists from the admin user detail`

### Task 2: `AdminUserHeaderComponent` — identity, state actions slot, stat strip

**Files:**
- Create: `frontend/src/app/admin/users/admin-user-header.component.{ts,html,scss,spec.ts}`
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` (`admin.detail.*` keys below)

**Interfaces:**
- Consumes: `AdminUserDetailDto` minus `tags`/`subscriptions` (Task 4 trims the model; this task reads only `user`, `footprint`).
- Produces: `<app-admin-user-header [detail]="d"><… headerActions>buttons</…></app-admin-user-header>`; selector `app-admin-user-header`; `detail = input.required<AdminUserDetailDto>()`; projects `<ng-content select="[headerActions]" />`.

Layout (mockup A, map every value to a token): card surface like `app-settings-group`'s `.panel` (`--surface-1`, `1px --border`, `--radius-lg`, `--panel-shadow`, `--panel-inset-y/x`). Top row: `<app-avatar size="md" [name]="email" [toneSeed]="email" />`, then identity column (email, `--fs-lg`-ish heading weight, single-line ellipsis; sub-line: status pill (reuse today's `.badge[data-s]` colours), `Dormant` neutral pill when `footprint.dormant`, then `role · language · joined`), then the projected actions at the trailing edge. Stat strip below: 4 equal cells divided by `--border` hairlines; 2×2 at `bp.$bp-sm`; actions wrap to their own full-width line at `bp.$bp-sm`. Cell = uppercase `--fs-xs` muted key + `--fs-base`+ value. Feeds cell: `used / limit` with a meter (decorative `aria-hidden` bar, `--accent` fill on `--surface-0`, width = `min(used/limit,1)`), and `n stale` muted line under it only when `staleFeedsCount > 0`.

i18n (en; translate for de/fr/es): `roleAdmin` "Admin", `roleUser` "User", `joined` "joined {{age}}", `statFeeds` "Feeds", `statTags` "Tags", `staleShort` "{{count}} stale". Reuse `admin.lastLogin`, `admin.neverLoggedIn`, `admin.detail.lastRefresh`, `admin.detail.neverRefreshed`, `admin.detail.dormant`, `admin.status.*`.

- [ ] **Step 1: Write failing spec** `admin-user-header.component.spec.ts`:
  - `it('shows the email, status and "Admin · Deutsch · joined …" for an admin with locale de')` — expects text `Admin`, `Deutsch` (UI lang en → `Intl.DisplayNames(['en']).of('de')` = `German`; assert `German`), and `joined` + `relativeTime(createdAt,'en')`.
  - `it('reads "User" when roles hold only ROLE_USER')`.
  - `it('shows used of limit and sizes the meter to the share')` — `196`, `500`, meter style width `39.2%`.
  - `it('caps the meter at full when an account is over its limit')` — 600/500 → `100%`.
  - `it('shows the stale line only when some feeds are stale')`.
  - `it('says never for a never-signed-in, never-refreshed account')` — both cells read `never`.
  - `it('shows the Dormant pill only when the footprint is dormant')`.
  - `it('projects the headerActions content')`.
- [ ] **Step 2: Run** jest on the spec — FAIL (component missing).
- [ ] **Step 3: Implement** the component: `computed`s `roleLabel`, `languageName` (via `Intl.DisplayNames([lang], { type: 'language' })`, falling back to the raw locale), `joinedLabel`, `meterShare` (0–100), `lastLoginLabel`, `lastRefreshLabel` (relative via `relativeTime`, else the "never" key), language from `LanguageService.lang()`.
- [ ] **Step 4: Run** the spec — PASS.
- [ ] **Step 5: Commit** `feat(#2624): admin user header with stat strip`

### Task 3: `AdminUserLimitsComponent` — trial and feed-limit rows

**Files:**
- Create: `frontend/src/app/admin/users/admin-user-limits.component.{ts,html,scss,spec.ts}`
- Modify: `frontend/public/i18n/{en,de,fr,es}.json`

**Interfaces:**
- Produces: selector `app-admin-user-limits`; `detail = input.required<AdminUserDetailDto>()`; outputs `trialStarted = output<number>()` (days), `trialCleared = output<void>()`, `limitSaved = output<number | null>()`. Renders the rows only — the page wraps them in the Limits group.

Moves from `AdminUserDetailComponent` into this component: `trialState`, `trialDaysLeft`, `suspendedByTrial`, `trialDays` (default 14), `maxFeeds` (seeded from `limits.maxSubscriptions`, re-seeded when `detail` changes — `linkedSignal`).

Rows (`app-settings-row`, `stackable`):
- **Trial** — title `trialTitle`; `rowTitleTip` pill: active → warning pill `trialDaysLeft`, expired → danger pill `trialExpiredPill`; description by state: none `trialNoneDesc`, active `trialActiveDesc`, expired `trialExpiredDesc` or (suspended by trial) `trialSuspendedDesc`. Control: number input (min 1, max 3650, `aria-label` `trialDays`) + muted `trialDaysUnit` + button `startTrial` / `extendTrial` / `restartTrial` by state; link-style `makePermanent` when state ≠ none.
- **Feed limit** — title `feedLimitTitle`; `rowTitleTip` neutral pill `customPill` when `maxSubscriptions !== null`; description `feedLimitDefaultDesc` {limit} or `feedLimitCustomDesc`. Control: number input (min 1, placeholder = `footprint.feedsLimit` as a bare number, `aria-label` `feedLimitTitle`; empty → null) + `saveLimit`; link-style `resetLimit` when overridden, emitting `limitSaved(null)`.

i18n (en): `trialTitle` "Trial", `trialNoneDesc` "No trial — the account is permanent.", `trialActiveDesc` "Ends {{date}} — then the account is suspended.", `trialExpiredDesc` "Ended {{date}}.", `trialSuspendedDesc` "Ended {{date}} — suspended by the trial.", `trialDaysLeft` "{{days}} days left", `trialExpiredPill` "Expired", `trialDaysUnit` "days", `trialDays` "Trial length in days", `extendTrial` "Extend", `restartTrial` "Restart", `feedLimitTitle` "Feed limit", `feedLimitDefaultDesc` "Uses the instance default ({{limit}}).", `feedLimitCustomDesc` "Overrides the instance default.", `customPill` "custom", `resetLimit` "Reset to default". Keep `startTrial`, `makePermanent`, `saveLimit`.

- [ ] **Step 1: Write failing spec** with:
  - `it('offers Start trial and no Make permanent when there is no trial')`.
  - `it('shows the days-left pill, the end date and Extend for an active trial')`.
  - `it('shows Expired, "suspended by the trial" and Restart for a trial that suspended the account')` (status `suspended`, end in the past).
  - `it('emits trialStarted with the typed days')` — type 30, click → `[30]`.
  - `it('emits trialCleared from Make permanent')`.
  - `it('shows the default description and a bare-number placeholder when no override is set')` — placeholder `500`.
  - `it('shows the custom pill and Reset to default when an override is set, and reset emits null')`.
  - `it('emits limitSaved with null when the field is emptied')`.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(#2624): admin user limits rows`

### Task 4: Recompose the detail page; drop tags and feeds

**Files:**
- Modify: `frontend/src/app/admin/users/admin-user-detail.component.{ts,html,scss,spec.ts}`
- Modify: `frontend/src/app/admin/admin.models.ts` (delete `AdminUserTagDto`, `AdminUserSubscriptionDto`, and `tags`/`subscriptions` on `AdminUserDetailDto`)
- Modify: `frontend/public/i18n/{en,de,fr,es}.json`
- Modify: `frontend/e2e/settings-admin-smoke.spec.ts:58-59`

**Interfaces:**
- Consumes: Task 2 header (with `headerActions`), Task 3 limits (`trialStarted`/`trialCleared`/`limitSaved` → existing `startTrial`/`clearTrial`/`saveMaxFeeds` reworked to take the value as a parameter).

Template order: back link → load skeleton / load error (unchanged) → action error banner → `<app-admin-user-header>` with Approve (primary) / Reject / Suspend (danger-outline) in `headerActions`, same visibility rules → `app-settings-group` icon `tune` title `admin.detail.limits` holding `<app-admin-user-limits>` → `app-settings-group` icon `person` title `admin.detail.account`, rows (title + value text as the projected control): `created`, `approved`, `admin.lastLogin`, `lastRefresh` (full dates), `identities` (only when non-empty, joined ` · `) → `app-settings-group` icon `warning` title `dangerZone`, one row `deleteTitle`/`deleteDesc` with danger-outline `admin.delete` + "…", hidden when `isSelf()`. The group heading for loading/error is `admin.detail.title`.

Delete navigates to `['/settings/admin/users']` (boy-scout: it went through the `/admin/users` redirect).

i18n (en): add `dangerZone` "Danger zone", `deleteTitle` "Delete account", `deleteDesc` "Removes the account and everything it owns. This cannot be undone." Remove now-unused `admin.detail` keys (`activity`, `footprint`, `tagsTitle`, `feedsTitle`, `status`, `roles`, `locale`, `staleFeeds`, `feedsOfLimit`, `trialNone`, `trialActive`, `trialExpired`, `trialSuspended`, `maxFeeds`, `maxFeedsDefault`, `noTags`, `noFeeds`, `originalTitle`, `subscribedOn`) — grep each across `src/` first; leave any still referenced.

- [ ] **Step 1: Rewrite the spec** — delete every tag/feed/subscription test and those moved to Tasks 2/3 (trial display, start trial, max feeds); keep load/error/retry/dismiss/actions/confirm/delete/skeleton/locale tests, adjusted. Add:
  - `it('renders the header, Limits, Account and Danger zone groups and no tag or feed list')` — group titles `Limits`, `Account`, `Danger zone`; no `Tags` / `Feeds` heading.
  - `it('hides the Danger zone delete row on the admin's own account')`.
  - `it('lists sign-in methods only when the account has some')`.
  - `it('starts a trial, clears it and saves a limit through the API when the limits rows emit')` — POST/DELETE/PUT to the existing endpoints, then reload.
  - Update the delete test to expect `navigate` with `['/settings/admin/users']`.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement** template, component (remove `TagGlyphComponent`, `FieldComponent` if unused, trial/limit state now in Task 3), scss (delete rules for `.cards`, `.card`, `dl`, `.rows`, `.feed`, `.chip`, `.tags`, `.url`… everything unused), models, i18n, e2e smoke (`Tags`/`Feeds` headings → `Limits` and `Danger zone`).
- [ ] **Step 4: Run** the three admin specs — PASS; `./node_modules/.bin/tsc -p tsconfig.app.json --noEmit` and `tsc -p tsconfig.spec.json --noEmit` clean.
- [ ] **Step 5: Commit** `feat(#2624): recompose the admin user page as header, limits, account and danger zone`

### Task 5: Real-render sign-off

**Files:** none unless a fix is needed.

- [ ] **Step 1:** Serve the worktree: `./node_modules/.bin/ng serve --port 4201 --proxy-config <scratch proxy.json>` (proxy `/api` → `https://localhost:8443`, `secure: false`, `changeOrigin: true`). Lars signs in on :4201.
- [ ] **Step 2:** Screenshot `/settings/admin/users/88` at desktop and 375px, and a pending account and one with a trial, light and dark. Compare against mockup A region by region (spacing, pills, meter, dividers, button fills); list every deviation to Lars rather than silently keeping it.
- [ ] **Step 3:** Commit any fixes as `fix(#2624): …`.
