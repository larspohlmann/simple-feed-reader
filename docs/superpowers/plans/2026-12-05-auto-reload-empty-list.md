# Empty List Views Reload Themselves Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A list view that shows no entries reloads itself once when the heading count the sidebar poll keeps current goes up.

**Architecture:** `<app-list-empty-state>` is on screen exactly while the list shows nothing (`entry-list.component.html:71-81`; a reload of an empty list swaps it for the skeleton and builds a fresh one). It provides a new `EmptyListReload` that records `ListHeading.titleCount().value` when it is created and, while the tab is visible, runs `ListContext.entries.reload()` each time the count rises above the last value it acted on. No new requests: the trigger is the existing `SidebarCountsPoll`.

**Tech Stack:** Angular 20 (standalone, signals, zone.js), Jest (jsdom, in the Docker `frontend` container), Playwright.

**Spec:** GitHub issue #2739 (the agreed design is its body).

## Global Constraints

- Only while the view shows no entries; a list with entries is never reloaded by this.
- Views: every kind except `search`, `trending`, `trending-story`, `notifications` (notifications never render `app-list-empty-state`, but name it anyway).
- Trigger is a **rise** of `titleCount().value` over the last acted-on value — never "value > 0". Equal or falling counts do nothing.
- A rise while the tab is hidden reloads once the tab is visible again.
- The reload is the ordinary `EntriesStore.reload()` with its ordinary cue (an empty list shows the skeleton while it loads). No new cue, no banner.
- Reloading marks nothing read or viewed. Frontend only. No hex colours, styles in `.scss` only (no styles expected here).
- Jest runs only inside the Docker `frontend` container; in this worktree use `./node_modules/.bin/jest` per the worktree note below, never bare `npx jest`.

## Review Focus

1. **Count and list disagree** (count says 1, list query returns 0, e.g. a muted entry): must reload once per rise, never on every poll. Pinned in Task 1 (`does not reload again when the count stays where it rose to`).
2. **Rise while a reload is already in flight** (`entries.loading()` true): no second request on top; the effect re-runs when loading ends. Pinned in Task 1.
3. **Hidden tab, several polls rising** (5 min hidden cadence): exactly one reload on return, not one per rise. Pinned in Task 1.
4. **Selection switch while empty** (unread-only flip changes the count from unread to total): the new empty state starts a new baseline, so the jump in number is not read as new entries. Covered by construction (the switch reloads → skeleton → new component); pinned in Task 1 (`takes its baseline from the count when created`).
5. **Story layer** (Trending story has its own `ListHeading` and `ListContext`): the kind is excluded, so it never reloads. Pinned in Task 1.

---

### Task 1: `EmptyListReload` and the tab-visibility signal

**Files:**
- Modify: `frontend/src/app/core/tab-visibility.ts` — add `injectTabHidden()`
- Create: `frontend/src/app/reader/list/list-empty-state/empty-list-reload.ts`
- Create: `frontend/src/app/reader/list/list-empty-state/empty-list-reload.spec.ts`
- Modify: `frontend/src/app/reader/list/list-empty-state/list-empty-state.component.ts` — `providers: [EmptyListReload]`, inject it so its effect runs
- Modify: any spec that renders `app-list-empty-state` and now lacks a `ListHeading`/`ListContext` provider (at least `list/entry-list/entry-list.component.spec.ts`; find the rest with `grep -rl "app-list-empty-state\|ListEmptyStateComponent\|EntryListComponent" frontend/src --include=*.spec.ts`)

**Interfaces:**
- Produces: `injectTabHidden(): Signal<boolean>` in `core/tab-visibility.ts` — call in an injection context; starts at `isTabHidden()`, updated by `onTabVisibilityChange`, setting the signal inside the zone (`NgZone.run`) so the effect is scheduled.
- Produces: `@Injectable() export class EmptyListReload` — no public API; it works through one `effect` created in its constructor. Injects `ListHeading` (`../../shell/list-heading.service`), `ListContext` (`../../state/list-context`), `injectTabHidden()`.
- Behaviour of the effect: read `titleCount().value`, the tab-hidden signal, `entries.loading()` and `selection().kind`. Return if the kind is excluded, the tab is hidden, or a load is in flight. If the value exceeds `lastSeen`, set `lastSeen` to it and call `entries.reload()` inside `untracked`. `lastSeen` starts at `untracked(titleCount).value` at construction. A falling value lowers `lastSeen` too, so a later rise from the lower value counts.

- [ ] **Step 1: Write the failing spec** `empty-list-reload.spec.ts`. TestBed with `EmptyListReload`, a `ListHeading` stub `{ titleCount: signal<TitleCount>({ value: 3, counts: 'unread' }) }`, `provideRouteListForTest(entriesStub, selection)` from `src/testing/list-context-testing.ts` where `entriesStub = { loading: signal(false), reload: jest.fn() }`, and a controllable `document.visibilityState` (`Object.defineProperty` + dispatch `visibilitychange`). Flush effects with `TestBed.tick()`. Tests:
  - `reloads once when the count rises` — 3 → 4: `reload` called 1 time.
  - `takes its baseline from the count when created` — created at 7, no change: 0 calls.
  - `does not reload when the count stays or falls` — 3 → 3 → 2: 0 calls.
  - `does not reload again when the count stays where it rose to` — 3 → 4, then three more ticks at 4: 1 call.
  - `reloads on each further rise` — 3 → 4 → 5: 2 calls; 3 → 2 → 3: 1 call.
  - `waits for the tab to be visible` — hide, 3 → 4 → 6: 0 calls; show: 1 call.
  - `does not reload while a load is in flight` — `loading` true, 3 → 4: 0 calls; `loading` false: 1 call.
  - `never reloads search, trending, trending-story or notifications` — `it.each` over the four kinds with a valid `Selection` for each, 3 → 4: 0 calls.
- [ ] **Step 2: Run it, expect FAIL** (module not found): `docker compose exec -T frontend npx jest src/app/reader/list/list-empty-state/empty-list-reload.spec.ts` from the main checkout only if the branch is checked out there; from this worktree: `cd frontend && ./node_modules/.bin/jest --testPathIgnorePatterns "/node_modules/" "/e2e/" src/app/reader/list/list-empty-state/empty-list-reload.spec.ts` (run `npm ci` in the worktree's `frontend/` first if `node_modules` is missing).
- [ ] **Step 3: Implement** `injectTabHidden()` and `EmptyListReload` as specified in Interfaces; keep the excluded kinds in one `ReadonlySet<SelectionKind>` (or whatever union type `query.ts` exports for `selection.kind`) in `empty-list-reload.ts`. Provide and inject it in `ListEmptyStateComponent`.
- [ ] **Step 4: Run the new spec, expect PASS**, then the specs that render the empty state (`entry-list.component.spec.ts`, `story-layer.component.spec.ts`, `reader-shell.component.spec.ts`, plus any the grep found); add the missing `ListHeading` stub provider where one now fails with `NullInjectorError: No provider for ListHeading`.
- [ ] **Step 5: Commit**

```bash
git add frontend/src/app/core/tab-visibility.ts frontend/src/app/reader/list/list-empty-state frontend/src/app/reader/list/entry-list/entry-list.component.spec.ts
git commit -m "feat(#2739): reload an empty list when its count rises"
```

### Task 2: Playwright smoke

**Files:**
- Create: `frontend/e2e/empty-list-auto-reload.spec.ts`

**Interfaces:**
- Consumes: Task 1's behaviour only. Helpers: `signInAsAdmin` (`e2e/support/auth`), `entryWire` (`e2e/support/reader`); stubbing pattern from `e2e/magazine-kicker-one-line.spec.ts` (match `/api/entries` by pathname, GET only, `{ entries, nextCursor: null }`).

- [ ] **Step 1: Write the spec** `an empty unread list fills itself when the unread count rises`:
  - `page.clock.install()` before navigation, so the 30 s poll can be fast-forwarded.
  - Stub `GET /api/entries` to return `[]` until a flag flips, then two fixture entries.
  - Stub `/state/change-marker.json` to return a new value on every fetch (else a visible tick skips the counts request; `sidebar-counts-poll.service.ts:152-158`).
  - Stub `GET /api/subscriptions/counts` to return the real response with `allItems` overridden: 0 until the flag flips, then 2 (read the real shape from `frontend/src/app/reader/sidebar-totals.ts` and fetch-and-patch with `route.fetch()`).
  - Turn on "Only unread" on All items; `expect` the "All caught up" text (`reader.allCaughtUp`, English copy from `frontend/src/assets/i18n/en.json`).
  - Flip the flag, `await page.clock.runFor(31_000)`; `expect` both fixture titles visible.
  - Restore the unread-only preference the test changed (it is per-device localStorage, so a fresh context already leaves no trace — say so in the test if no cleanup is needed).
- [ ] **Step 2: Run it against the stack**: `cd frontend && npx playwright test e2e/empty-list-auto-reload.spec.ts`. The Docker stack serves the main checkout, not this worktree (CLAUDE.md "e2e is black-box…"): run it once the branch is checked out in the main checkout, or against a worktree `ng serve --port 4201` with Playwright's `baseURL` overridden. Expected: PASS. Then break it on purpose (comment out the `entries.reload()` call), expect FAIL on the fixture-title assertion, restore.
- [ ] **Step 3: Commit**

```bash
git add frontend/e2e/empty-list-auto-reload.spec.ts
git commit -m "test(#2739): smoke the empty list filling itself"
```

### Task 3: Live check (controller, not a subagent)

- [ ] In the real app, All items with "Only unread", plain list and magazine: open "All caught up", get a new entry in (a refresh of one feed with a fresh item, or mark one entry unread in a second tab), and confirm within ~30 s the list fills itself with the skeleton cue and no click. Repeat once on a saved search and Your stream if they have a candidate entry. Then hide the tab across a count rise and confirm the reload happens on return.
