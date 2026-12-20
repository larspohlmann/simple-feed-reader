# Hide Sidebar Row Counts Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A device-local Preferences switch that hides the unread number on every sidebar row while section totals and bells stay.

**Architecture:** A `SidebarRowCountsService` stores the choice through `UserDeviceStorage` (like `ListAutoplayService`). The reader shell sets `sidebar-no-row-counts` on `aside.sidebar` when it is off; the shared `row-parts` mixin hides `.count:not(.section-count)` under that class.

**Tech Stack:** Angular 22 signals, Transloco, SCSS with emulated encapsulation, Jest in the Docker `frontend` container.

**Spec:** `docs/superpowers/specs/2026-12-20-hide-sidebar-row-counts-design.md`

## Global Constraints

- Default: counts shown. Stored value `'off'` hides; anything else (absent included) shows.
- Storage name `sidebarRowCounts` → key `sfr.user.<id>.sidebarRowCounts`, values `'on'` / `'off'`.
- Section totals (`.section-count`, including Saved searches' `count section-count`) and the notification/followed bells stay visible.
- The setting's hint says it applies to this device only, in en, de, fr, es (fr/es first-class, house wording "Saved on this device." as in `listAutoplayHint`).
- Frontend only; Jest only inside `docker compose exec -T frontend`.

## Review Focus

- Saved searches header (`count section-count`) must stay visible when rows are hidden — pinned by the CSS selector, verified live in Task 2.
- A row's trailing controls (row menu, dots, chevron) must not shift when the count disappears — counts sit last inside the `.nav` link, so nothing should move; verified live in Task 2.
- Switching accounts on the same device: the other account keeps its own choice — Task 1 test.
- A change in another tab follows without reload — comes from `UserDeviceStorage`; Task 1 test.
- Social section header's `sr-only` count is a section total and stays — no change there.

---

### Task 1: The setting (service + Preferences row + copy)

**Files:**
- Create: `frontend/src/app/core/preferences/sidebar-row-counts.service.ts`
- Test: `frontend/src/app/core/preferences/sidebar-row-counts.service.spec.ts`
- Modify: `frontend/src/app/settings/preferences/preferences-section.component.ts`, `.html` (new row right after the Sidebar style row and its error banner)
- Modify: `frontend/src/app/settings/preferences/preferences-section.component.spec.ts`
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` (`settings.sidebarRowCounts`, `settings.sidebarRowCountsHint`, next to `sidebarStyleHint`)

**Interfaces:**
- Produces: `@Injectable({ providedIn: 'root' }) class SidebarRowCountsService { readonly visible: Signal<boolean>; setVisible(visible: boolean): void }`

- [ ] **Step 1: Write the failing service spec** (mount like `list-autoplay.service.spec.ts`, `provideAccountIdentity(userId)` with `userId = signal(7)`):
  - `shows row counts by default` → `visible()` is `true`.
  - `stores a switched-off choice for this account on this device` → `setVisible(false)`; `visible()` false; `localStorage['sfr.user.7.sidebarRowCounts'] === 'off'`.
  - `shows them again once switched back on` → `setVisible(false); setVisible(true)`; true; stored `'on'`.
  - `keeps each account's choice apart` → `setVisible(false)`, `userId.set(8)` → `visible()` true.
- [ ] **Step 2:** `docker compose exec -T frontend npx jest src/app/core/preferences/sidebar-row-counts.service.spec.ts` → FAIL (module not found).
- [ ] **Step 3:** Implement the service with `UserDeviceStorage.read/write('sidebarRowCounts', …)`; one-line class doc: chosen per device.
- [ ] **Step 4:** Same command → PASS.
- [ ] **Step 5: Preferences spec**, mirroring the list-autoplay pair:
  - `offers row counts, shown by default` → text contains `en.settings.sidebarRowCounts`; `#sidebar-row-counts-toggle` checked.
  - `hides row counts through its toggle` → click → `TestBed.inject(SidebarRowCountsService).visible()` false.
- [ ] **Step 6:** Run it → FAIL; add the `app-settings-row` + `app-toggle` (`inputId="sidebar-row-counts-toggle"`, `labelFor` same) exactly as the List autoplay row; add the copy:
  - en: `"sidebarRowCounts": "Unread counts on rows"`, `"sidebarRowCountsHint": "Numbers beside feeds, tags and views. Section totals stay. Saved on this device."`
  - de / fr / es: same meaning, ending with each file's existing "saved on this device" phrase from `listAutoplayHint`.
- [ ] **Step 7:** Run the preferences spec → PASS.
- [ ] **Step 8: Commit** `feat(#3108): a device setting for the sidebar's row counts`

### Task 2: Hide the counts

**Files:**
- Modify: `frontend/src/app/reader/shell/reader-shell.component.ts` (inject `SidebarRowCountsService` as `sidebarRowCounts`), `.html:82-87` (`[class.sidebar-no-row-counts]="!sidebarRowCounts.visible()"` next to `sidebar-airy`)
- Modify: `frontend/src/app/reader/shell/reader-shell.component.spec.ts`
- Modify: `frontend/src/app/reader/shell/sidebar/_sidebar-row.scss` (`row-parts` mixin, beside the `.count` rule at ~214)

**Interfaces:**
- Consumes: `SidebarRowCountsService.visible`, `setVisible` from Task 1.

- [ ] **Step 1: Shell spec**, using the spec's existing mount: `marks the sidebar when row counts are switched off` → `aside.sidebar` lacks `sidebar-no-row-counts`; `setVisible(false)`; `detectChanges()`; has it.
- [ ] **Step 2:** Run → FAIL; add the injection and class binding; run → PASS.
- [ ] **Step 3: CSS** in `row-parts`: `:host-context(.sidebar-no-row-counts) .count:not(.section-count) { display: none; }`. Confirm every component that renders a row `class="count"` (`grep -l 'class="count"' sidebar/*.html`) includes `row.row-parts`; add the include where one is missing.
- [ ] **Step 4: Live check** on localhost:4200 (`.superpowers` live-check recipe): switch off in Preferences → in the reader, row numbers gone in Views, tags, feeds, folders, saved searches, followed stories; header totals, Saved searches header number and bells still shown; row menus/dots/chevrons not shifted, boxed and airy styles both. Switch on → numbers back. Screenshot both.
- [ ] **Step 5: Commit** `feat(#3108): the sidebar hides its row counts when the setting is off`
