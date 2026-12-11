# #2838 Derive the offline mode — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** `ConnectivityService` tracks the real connection in one link state and applies the offline mode only where `offline` and `unreachable` are derived.

**Architecture:** One private `link` signal (`'up' | 'failing' | 'down'`) with one writer; `offline`/`unreachable` are `computed` over `mode` and `link`. Every probe answer goes through one handler that ignores a failure older than the latest success. A single predicate keeps On from probing.

**Tech Stack:** Angular 20 signals, RxJS, Jest (Docker `frontend` container only).

**Spec:** `docs/superpowers/specs/2026-12-11-2838-derive-offline-mode-design.md`

## Global Constraints

- Public API unchanged: `offline`, `unreachable`, `mode` (all `Signal`), `applySettings(mode, offlineAfterMs)`, `checkNow()`, `goOnline()`, `noteFailure()`, `noteSuccess()`, `goOffline()`, exported constants and `injectOffline()`.
- `ConnectivityService` injects no settings or storage (it is in the HTTP interceptor's graph).
- On runs no health probes (spec #2836).
- Switching to Automatic probes at once; a probe already in flight is that check (no second request).
- Jest runs only via `docker compose exec -T frontend …` from the repo root.
- Frontend conventions: Prettier 100 columns, no comment unless a reader would get the code wrong without it.
- Commits: `refactor(#2838): …` / `test(#2838): …`, no attribution lines.

## Review Focus

1. A failed probe sent before a success (stale) must not mark the server unreachable again — Task 2, test "a failed probe sent before a success is ignored".
2. In Off after the threshold has passed, probes keep the 5 s interval — Task 2, test "off keeps probing at the regular interval past the threshold".
3. Switching Automatic → Off with a probe in flight sends no second request — Task 2, test "switching to off with a probe in flight sends no second request".
4. `applySettings` with an unchanged mode (only the threshold changed) must not probe — covered by the existing "a new threshold does not restart a running offline timer".
5. Off right after On probes at once and follows the answer — Task 2, rewritten "off after on checks the server at once".

---

### Task 1: Shared setup for the connectivity specs

**Files:**
- Create: `frontend/src/testing/connectivity-service-testing.ts`
- Modify: `frontend/src/app/offline/connectivity.service.spec.ts`, `frontend/src/app/offline/connectivity-modes.spec.ts`

**Interfaces:**
- Produces: `export function setUpConnectivityService(): ConnectivityHarness` where
  `interface ConnectivityHarness { service: ConnectivityService; http: HttpTestingController; failOpenProbes(): void; advance(milliseconds: number): void }`.
  It calls `jest.useFakeTimers()`, configures TestBed with `provideHttpClient()`, `provideHttpClientTesting()`, `{ provide: API_BASE_URL, useValue: '' }`, and returns the harness; `advance` steps 1000 ms at a time and fails open `/api/health` probes after each step, exactly like the current local helpers.

- [ ] **Step 1:** Write the helper; in both specs replace the local `failOpenProbes`, `advance` and TestBed setup with `({ service, http, advance } = setUpConnectivityService())` in `beforeEach` (keep `afterEach(() => jest.useRealTimers())` in each spec). No test body changes.
- [ ] **Step 2:** Run `docker compose exec -T frontend npx jest src/app/offline/connectivity` — expected: both suites PASS with the same test count as before (11 + 15).
- [ ] **Step 3:** Commit `test(#2838): the connectivity specs share one setup`.

### Task 2: Derive offline and unreachable from one link state

**Files:**
- Modify: `frontend/src/app/offline/connectivity.service.ts`
- Test: `frontend/src/app/offline/connectivity-modes.spec.ts`, `frontend/src/app/offline/connectivity.service.spec.ts`

**Interfaces:**
- Consumes: `setUpConnectivityService()` from Task 1.
- Produces: no new public API.

- [ ] **Step 1: Write the new and changed tests** (in `connectivity-modes.spec.ts` unless noted)

```ts
// connectivity.service.spec.ts
it('a failed probe sent before a success is ignored', () => {
  service.noteFailure();
  jest.advanceTimersByTime(PROBE_EVERY_MS);
  const stale = http.expectOne('/api/health');
  service.noteSuccess();
  stale.error(new ProgressEvent('error'));
  expect(service.unreachable()).toBe(false);
  jest.advanceTimersByTime(PROBE_WHILE_OFFLINE_MS);
  expect(http.match('/api/health')).toHaveLength(0);
});

it('off keeps probing at the regular interval past the threshold', () => {
  service.applySettings('off', OFFLINE_AFTER_MS);
  http.expectOne('/api/health').error(new ProgressEvent('error'));
  advance(OFFLINE_AFTER_MS);
  jest.advanceTimersByTime(PROBE_EVERY_MS);
  expect(http.match('/api/health')).toHaveLength(1);
});

it('switching to off with a probe in flight sends no second request', () => {
  service.noteFailure();
  jest.advanceTimersByTime(PROBE_EVERY_MS);
  const inFlight = http.expectOne('/api/health');
  service.applySettings('off', OFFLINE_AFTER_MS);
  expect(http.match('/api/health')).toHaveLength(0);
  inFlight.flush({ status: 'ok' });
  expect(service.unreachable()).toBe(false);
});

// replaces 'off after on keeps probing until the server answers'
it('off after on checks the server at once', () => {
  service.applySettings('on', OFFLINE_AFTER_MS);
  service.applySettings('off', OFFLINE_AFTER_MS);
  http.expectOne('/api/health').error(new ProgressEvent('error'));
  expect(service.offline()).toBe(false);
  expect(service.unreachable()).toBe(true);
  jest.advanceTimersByTime(PROBE_EVERY_MS);
  http.expectOne('/api/health').flush({ status: 'ok' });
  expect(service.unreachable()).toBe(false);
});

// replaces 'a late failed probe in on leaves no timer behind'
it('a late failed probe in on issues no probe afterwards', () => {
  service.noteFailure();
  jest.advanceTimersByTime(PROBE_EVERY_MS);
  const pending = http.expectOne('/api/health');
  service.applySettings('on', OFFLINE_AFTER_MS);
  pending.error(new ProgressEvent('error'));
  jest.advanceTimersByTime(OFFLINE_AFTER_MS * 2);
  expect(http.match('/api/health')).toHaveLength(0);
});
```

Every other existing test stays as it is. The 'off never goes offline but still tracks unreachable' test now meets an extra immediate probe from the switch to Off; its `advance` fails it, so the test needs no change — if it does, adjust only the probe bookkeeping, not the assertions.

- [ ] **Step 2:** Run `docker compose exec -T frontend npx jest src/app/offline/connectivity` — expected: FAIL on "off after on checks the server at once" and "off keeps probing at the regular interval past the threshold" (today a switch to Off sends no probe). The stale-probe, in-flight and late-probe tests may already pass: they pin behaviour the rewrite must keep. Record which fail.
- [ ] **Step 3: Rewrite `connectivity.service.ts`**
  - `type Link = 'up' | 'failing' | 'down'`; `private readonly link = signal<Link>('up')`; `private moveTo(link: Link): void` is the only writer of `link` and owns the offline timer: entering `failing` from `up` starts it (`offlineAfterMs`, firing `moveTo('down')`), entering `up` or `down` clears it.
  - `offline` and `unreachable` are `computed` exactly as the spec's Goals state.
  - `private successes = 0`, incremented by `noteSuccess()` and `goOnline()` (not by a mode switch). A probe captures it when sent; its answer: reachable → `noteSuccess()`; unreachable and no success since send → `noteFailure()`; then, while the link is not `up`, make sure a probe is scheduled.
  - `noteFailure()`: from `up` → `moveTo('failing')`; then ensure a probe is scheduled (none in flight and no timer → schedule). A repeated failure while one is pending does not reschedule.
  - `goOffline()`: `moveTo('down')`, ensure a probe is scheduled. `goOnline()`/`noteSuccess()`: `moveTo('up')`, clear the probe timer.
  - `private mayProbe(): boolean` (`mode() !== 'on'`) is checked where a probe is scheduled and where one starts — the only mode check outside `applySettings` and the computeds.
  - Probe delay: `this.offline() ? PROBE_WHILE_OFFLINE_MS : PROBE_EVERY_MS`.
  - `applySettings(mode, offlineAfterMs)`: store the threshold; unchanged mode → return. Set the mode; `'on'` → clear the probe timer; `'automatic'` → `moveTo('up')` without counting a success, then start a probe unless one is in flight; `'off'` → start a probe unless one is in flight.
  - Delete `failing`, `offlineState`, `forceOffline`, `leaveOfflineForGood`, `recheck`, `finishProbe`, and the swappable `probeAnswer` callback (an in-flight marker may stay).
- [ ] **Step 4:** Run `docker compose exec -T frontend npx jest src/app/offline src/app/reader/list src/app/reader/article/article-page src/app/offline/offline-pill` — expected: all PASS.
- [ ] **Step 5:** Commit `refactor(#2838): connectivity derives offline and unreachable from one link state and the mode`.
