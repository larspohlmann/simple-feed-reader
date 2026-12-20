# Hide Sidebar Unread Counts Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A device-local Preferences switch that hides every unread count in the sidebar, row counts and section totals alike, while the bells stay.

**Architecture:** A `SidebarCountsService` stores the choice through `UserDeviceStorage` (like `ListAutoplayService`). `SidebarComponent` sets `sidebar-no-counts` on its `app-sidebar` host when it is off; the sidebar styles hide `.count` and `.section-count` under that class.

**Tech Stack:** Angular 22 signals, Transloco, SCSS with emulated encapsulation, Jest in the Docker `frontend` container.

**Spec:** `docs/superpowers/specs/2026-12-20-hide-sidebar-counts-design.md`

## Global Constraints

- Default: counts shown. Stored value `'off'` hides; anything else (absent included) shows.
- Storage name `sidebarCounts` → key `sfr.user.<id>.sidebarCounts`, values `'on'` / `'off'`.
- Off hides row counts (`.count`) and section totals (`.section-count`); the notification bells and the followed-stories bell keep their numbers.
- The setting's hint says it applies to this device only, in en, de, fr, es (fr/es first-class, house wording "Saved on this device." as in `listAutoplayHint`).
- Frontend only; Jest only inside `docker compose exec -T frontend`.

## Review Focus

- Every section header total disappears, not only the ones styled by `row-parts` (Views, tag groups, Saved searches, Social, Followed stories, collection folders) — verified live in Task 2.
- A row's or header's trailing controls (row menu, dots, chevron, header links) must not shift when the count disappears — verified live in Task 2.
- Bells keep their numbers — verified live in Task 2.
- Switching accounts on the same device: the other account keeps its own choice — Task 1 test.
- A change in another tab follows without reload — comes from `UserDeviceStorage`; Task 1 test.
- The Social section's `sr-only` unread total goes too, so screen readers match the screen — Task 2 Step 3.

---

### Task 1: The setting (service + Preferences row + copy)

**Files:**
- Create: `frontend/src/app/core/preferences/sidebar-counts.service.ts`
- Test: `frontend/src/app/core/preferences/sidebar-counts.service.spec.ts`
- Modify: `frontend/src/app/settings/preferences/preferences-section.component.ts`, `.html` (new row right after the Sidebar style row and its error banner)
- Modify: `frontend/src/app/settings/preferences/preferences-section.component.spec.ts`
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` (`settings.sidebarCounts`, `settings.sidebarCountsHint`, next to `sidebarStyleHint`)

**Interfaces:**
- Produces: `@Injectable({ providedIn: 'root' }) class SidebarCountsService { readonly visible: Signal<boolean>; setVisible(visible: boolean): void }`

- [ ] **Step 1: Write the failing service spec** (mount like `list-autoplay.service.spec.ts`, `provideAccountIdentity(userId)` with `userId = signal(7)`):
  - `shows the counts by default` → `visible()` is `true`.
  - `stores a switched-off choice for this account on this device` → `setVisible(false)`; `visible()` false; `localStorage['sfr.user.7.sidebarCounts'] === 'off'`.
  - `shows them again once switched back on` → `setVisible(false); setVisible(true)`; true; stored `'on'`.
  - `keeps each account's choice apart` → `setVisible(false)`, `userId.set(8)` → `visible()` true.
- [ ] **Step 2:** `docker compose exec -T frontend npx jest src/app/core/preferences/sidebar-counts.service.spec.ts` → FAIL (module not found).
- [ ] **Step 3:** Implement the service with `UserDeviceStorage.read/write('sidebarCounts', …)`; one-line class doc: chosen per device.
- [ ] **Step 4:** Same command → PASS.
- [ ] **Step 5: Preferences spec**, mirroring the list-autoplay pair:
  - `offers sidebar counts, shown by default` → text contains `en.settings.sidebarCounts`; `#sidebar-counts-toggle` checked.
  - `hides sidebar counts through its toggle` → click → `TestBed.inject(SidebarCountsService).visible()` false.
- [ ] **Step 6:** Run it → FAIL; add the `app-settings-row` + `app-toggle` (`inputId="sidebar-counts-toggle"`, `labelFor` same) exactly as the List autoplay row; add the copy:
  - en: `"sidebarCounts": "Unread counts in the sidebar"`, `"sidebarCountsHint": "Numbers beside rows and section headers. Bells keep theirs. Saved on this device."`
  - de / fr / es: same meaning, ending with each file's existing "saved on this device" phrase from `listAutoplayHint`.
- [ ] **Step 7:** Run the preferences spec → PASS.
- [ ] **Step 8: Commit** `feat(#3108): a device setting for the sidebar's unread counts`

### Task 2: Hide the counts

**Files:**
- Modify: `frontend/src/app/reader/shell/sidebar/sidebar.component.ts` (inject `SidebarCountsService` as `counts`; host binding `[class.sidebar-no-counts]="!counts.visible()"` on `app-sidebar`)
- Modify: `frontend/src/app/reader/shell/sidebar/sidebar.component.spec.ts`
- Modify: `frontend/src/app/reader/shell/sidebar/_sidebar-row.scss` (`row-parts` mixin, beside the `.count` rule at ~214), plus any sidebar component stylesheet whose `.section-count` is not covered by `row-parts`
- Modify: `frontend/src/app/reader/shell/sidebar/sidebar-social-section.component.html:31-33` (give the `sr-only` total a class the rule can reach, e.g. `sr-only section-count`)

**Interfaces:**
- Consumes: `SidebarCountsService.visible`, `setVisible` from Task 1.

- [ ] **Step 1: Sidebar spec**, using the spec's existing `mount`: `marks the sidebar when its counts are switched off` → the `app-sidebar` host lacks `sidebar-no-counts`; `setVisible(false)`; `detectChanges()`; has it.
- [ ] **Step 2:** Run → FAIL; add the injection and class binding; run → PASS.
- [ ] **Step 3: CSS**: `:host-context(.sidebar-no-counts) :is(.count, .section-count) { display: none; }` in `row-parts`. Then `grep -l 'class="[^"]*\(count\|section-count\)' sidebar/*.html` and make sure each of those components gets the rule (through `row-parts` or a one-line include of a new `row.hidden-counts` mixin — one source for the selector, not copies). Bell components (`sidebar-notifications-bell`, `sidebar-followed-bell`, `sidebar-subtag-badge`) are not touched.
- [ ] **Step 4: Live check** on localhost:4200 (`.superpowers` live-check recipe): switch off in Preferences → in the reader, every number gone in Views, tags, feeds, folders, saved searches, followed stories, Social, including every section header total; bells still show theirs; row menus, dots, chevrons and header links not shifted, boxed and airy styles both. Switch on → numbers back. Screenshot both.
- [ ] **Step 5: Commit** `feat(#3108): the sidebar hides its unread counts when the setting is off`
