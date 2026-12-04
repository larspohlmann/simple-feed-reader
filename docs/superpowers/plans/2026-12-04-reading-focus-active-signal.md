# Reading focus: one active signal and one shared binding — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Decide "reading focus is active" in one place, and build the applier through one shared binding that exists only while it is active and blanks the opacities in the tick it is torn down.

**Architecture:** A root `ReadingFocusGate` in `reader/article/reading/` holds the one `active` computed (enabled, not wide, no reduced motion). A function `bindReadingFocus()` owns one effect: while `active()` and the caller's config source yield a config, it builds a `ReadingFocusApplier` untracked and registers `applier.destroy()` as the effect's cleanup. `destroy()` now blanks synchronously, which replaces `clear()`, the `isActive` option and the inactive path in `recompute()`. `ListReadingFocus` and `ReadingScope` keep only their own config and their push.

**Tech Stack:** Angular 20 signals/effects, Jest (jsdom) in the Docker `frontend` container.

**Spec:** GitHub issue #2696 (follow-up to #2695 / PR #2697).

## Global Constraints

- The issue names `ReadingFocusService` as the home of `active`. Ruling: `ReadingFocusService` lives in `core/`, and eslint-plugin-boundaries forbids `core` importing `reader` (`LayoutService`). The stored setting stays in `ReadingFocusService`; `active` goes to `ReadingFocusGate` in `reader/article/reading/`, the only place it is defined.
- Reduced motion is read once, when the root gate is built (today each list/article read it once on construction). Not made live — out of scope.
- No hex, no inline styles; frontend conventions in CLAUDE.md. Jest runs only in the container: `docker compose exec -T frontend npx jest <path>`.
- Gate cadence (CLAUDE.md "Testing"): per task run only the specs below; no `npm run check`, no full suite.
- Foreground commands only; no background shells or polling loops.

## Review Focus

1. Switching the setting off while a list or article is open: every dimmed block (including article sentence spans) is blank after the same change detection, not a frame later — pinned by the existing integration specs in `entry-list.component.spec.ts` ("clears dimming from the open list when disabled") and `reader-view.component.spec.ts` ("clears dimming from the open article when disabled"); they must pass unchanged.
2. The host component is destroyed while active: the applier is destroyed (listeners and observers released) — Task 2 binding spec "destroys the applier with its injector".
3. A signal read inside `blocks()` during construction must not make the binding rebuild the applier — Task 2 binding spec "builds the applier untracked".
4. Crossing the wide breakpoint while open: narrow→wide tears down and blanks; wide→narrow builds — Task 2 binding spec via the gate's `active`.
5. A scroller/content swap while active (list↔magazine, reader↔original) destroys the old applier before building the new one, and `refresh()` reaches the new one — Task 2 binding spec "rebuilds when the config source changes".

---

### Task 1: `ReadingFocusGate` — the one active signal

**Files:**
- Create: `frontend/src/app/reader/article/reading/reading-focus-gate.service.ts`
- Create: `frontend/src/app/reader/article/reading/reading-focus-gate.service.spec.ts`
- Modify: `frontend/src/app/reader/list/entry-list/list-reading-focus.ts` (drop its `active` computed, `ReadingFocusService`/`LayoutService` injections and the `reduceMotion` option; use `inject(ReadingFocusGate).active`)
- Modify: `frontend/src/app/reader/list/entry-list/entry-list.component.ts:264-270` (stop passing `reduceMotion` to `ListReadingFocus`; keep the field, `pull` still uses it)
- Modify: `frontend/src/app/reader/article/reading/reading-scope.service.ts` (drop `focusActive`, `reduceMotion`, the `readingFocus`/`screen` injections; use the gate's `active`)
- Modify: `frontend/src/app/reader/list/entry-list/list-reading-focus.spec.ts`, `frontend/src/app/reader/article/reading/reading-scope.service.spec.ts` (provide `{ provide: ReadingFocusGate, useValue: { active } }` instead of `ReadingFocusService` + `LayoutService` mocks; drop the wide-screen and reduced-motion cases, which move to the gate spec; `bind()` loses its `reduceMotion` argument)

**Interfaces:**
- Produces: `@Injectable({ providedIn: 'root' }) export class ReadingFocusGate { readonly active: Signal<boolean> }` — `active = computed(() => readingFocus.enabled() && !layout.isWide() && !reduceMotion)` with `reduceMotion = prefersReducedMotion()` read at construction.

- [ ] **Step 1: Write the failing gate spec.** Provide `ReadingFocusService` as `{ enabled: signal(true) }` and `LayoutService` as `{ isWide: signal(false) }`; mock reduced motion with `jest.spyOn` on `prefersReducedMotion` (`jest.mock('../../../core/reduced-motion')`). Tests:
  - `is active while reading focus is on, on a narrow screen, without reduced motion` → `active()` is `true`
  - `is inactive while reading focus is off` → `false`
  - `is inactive on a wide screen` → `false`
  - `is inactive when the reader prefers reduced motion` → `false`
  - `follows the setting live` → set `enabled` false then true; `active()` follows.
- [ ] **Step 2: Run it** — `docker compose exec -T frontend npx jest src/app/reader/article/reading/reading-focus-gate.service.spec.ts` → FAIL (module not found).
- [ ] **Step 3: Implement `ReadingFocusGate`**, then switch `ListReadingFocus` and `ReadingScope` to it and update their specs as listed under Files.
- [ ] **Step 4: Run** the gate spec, `list-reading-focus.spec.ts`, `reading-scope.service.spec.ts`, `entry-list.component.spec.ts`, `reader-view.component.spec.ts` in one `npx jest` call → all PASS.
- [ ] **Step 5: Commit** — `refactor(#2696): decide reading-focus activity in one gate`

### Task 2: One shared binding; the applier loses `isActive` and `clear()`

**Files:**
- Create: `frontend/src/app/reader/article/reading/reading-focus-binding.ts`
- Create: `frontend/src/app/reader/article/reading/reading-focus-binding.spec.ts`
- Modify: `frontend/src/app/reader/article/reading/reading-focus-applier.ts` — delete `ReadingFocusConfig.isActive`, `clear()`, and the `isActive` branch in `recompute()`; `destroy()` calls `cancel()` then `blankAll()` before disconnecting. Update the class docblock only if it now lies.
- Modify: `frontend/src/app/reader/article/reading/reading-focus-applier.spec.ts` — drop every `isActive` line; delete `clears every block when inactive`; rename `clear() blanks synchronously` → `destroy() blanks synchronously` and `clear() blanks the sentence spans too` → `destroy() blanks the sentence spans too`, calling `destroy()`; add `destroy() drops a pending pass` (destroy before the first frame, `await frames()`, opacities stay `''`).
- Modify: `frontend/src/app/reader/list/entry-list/list-reading-focus.ts` — `_bindReadingFocus` and the `DestroyRef` hook are replaced by `private readonly focus = bindReadingFocus(() => …config or undefined…, inject(Injector))`; `_pushReadingFocus` calls `this.focus.refresh()`. `runOutsideZone` stays in the list's config.
- Modify: `frontend/src/app/reader/article/reading/reading-scope.service.ts` — `connect()` assigns `this.focus = bindReadingFocus(…, this.injector)`; `refresh()` calls `this.focus?.refresh()`; the gate injection from Task 1 goes (the binding owns it), as does the applier's `DestroyRef` destroy.
- Modify: `list-reading-focus.spec.ts`, `reading-scope.service.spec.ts` — the mocked applier has no `clear`; "clears and drops the applier when reading focus is switched off" becomes "drops the applier when reading focus is switched off" asserting `destroy` called and one construction.

**Interfaces:**
- Consumes: `ReadingFocusGate.active` (Task 1); `ReadingFocusApplier`, `ReadingFocusConfig` (minus `isActive`).
- Produces:
  ```ts
  export interface ReadingFocusBinding { refresh(): void }
  export function bindReadingFocus(
    config: () => ReadingFocusConfig | undefined,
    injector: Injector,
  ): ReadingFocusBinding
  ```
  One `effect((onCleanup) => …, { injector })`: return when `!gate.active()` or `config()` is undefined; otherwise `untracked(() => new ReadingFocusApplier(config))` and `onCleanup(() => applier.destroy())`. Angular runs effect cleanups untracked, before the next run and when the effect is destroyed, so teardown blanks in the same flush and on host destroy. `refresh()` forwards to the live applier, a no-op when none.

- [ ] **Step 1: Write the failing binding spec.** Mock `ReadingFocusApplier` (`refresh`, `destroy` jest.fn) as the existing specs do; provide `ReadingFocusGate` as `{ active }`; run `bindReadingFocus` in `TestBed.runInInjectionContext` with `TestBed.inject(Injector)`; `TestBed.tick()` after each change. Tests:
  - `builds the applier with the config while active` → constructed once with the source's config object.
  - `builds nothing while inactive` → not constructed.
  - `builds nothing while the source has no config` → not constructed.
  - `destroys the applier when it turns inactive` → `destroy` called, no second construction.
  - `rebuilds when the config source changes` → source signal swaps scroller; old `destroy` called before the second construction (`invocationCallOrder`); `refresh()` hits the second applier only.
  - `builds the applier untracked` → a config whose `blocks` reads a signal, and a mocked constructor that calls `config.blocks()`; setting that signal and ticking constructs no second applier.
  - `destroys the applier with its injector` → bind under a child `EnvironmentInjector` (`createEnvironmentInjector([], parent)`), `destroy()` it → `destroy` called.
  - `refresh() is a no-op while inactive` → does not throw, no applier.
- [ ] **Step 2: Run it** → FAIL (module not found).
- [ ] **Step 3: Implement `bindReadingFocus`**, change the applier and its spec, migrate `ListReadingFocus` and `ReadingScope` and their specs.
- [ ] **Step 4: Run** `reading-focus-binding.spec.ts`, `reading-focus-applier.spec.ts`, `list-reading-focus.spec.ts`, `reading-scope.service.spec.ts`, `entry-list.component.spec.ts`, `reader-view.component.spec.ts` in one `npx jest` call → all PASS. `grep -rn "isActive\|\.clear()" frontend/src/app/reader/article/reading frontend/src/app/reader/list/entry-list/list-reading-focus*` → no applier hits.
- [ ] **Step 5: Commit** — `refactor(#2696): build reading focus through one shared binding`
