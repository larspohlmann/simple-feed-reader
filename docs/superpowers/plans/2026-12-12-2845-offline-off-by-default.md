# #2845 Offline Off by default, Sync now in Off — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** New devices start with offline mode Off, and Sync now runs a pass in Off as well as in Automatic.

**Architecture:** `OfflineSync` splits its entry points. The automatic triggers go through a gated `requestPass()`, which runs only in Automatic. The button calls `syncNow()`, which runs in Off and in Automatic. The pass readiness check drops its Automatic requirement. The settings section unlocks the storing controls in Off.

**Tech Stack:** Angular 20 signals, Jest in the Docker `frontend` container, Transloco.

**Spec:** `docs/superpowers/specs/2026-12-12-2845-offline-off-by-default-design.md`

## Global Constraints

- The default mode is `'off'`, in both `OfflineSettings.mode` (the `pickChoice` fallback) and the initial `modeState` of `ConnectivityService`.
- A pass runs only while `!connectivity.unreachable()` and an account is signed in. Mode On counts as unreachable.
- Automatic triggers (start, Kept change, becoming ready, turning images on, deleting copies) request a pass only when `mode() === 'automatic'`.
- `syncNow()` runs a pass in Off and in Automatic. A running pass is not stopped by switching between Off and Automatic.
- New `explainOff` copy in en, de, fr and es (exact text in Task 2). Jest runs only inside the container. ESLint max-lines is 300.

## Review Focus

1. **Off, keep an article.** No pass starts. Test in Task 1.
2. **Off, reconnect after a network drop.** No pass starts, because `requestPassWhenReady` is gated on Automatic. Test in Task 1.
3. **A manual pass in Off while the server becomes unreachable.** The pass stops. Test in Task 1.
4. **Switch Automatic → Off mid-pass.** The pass keeps running. Test in Task 1.
5. **Settings in On.** Sync now and the storing controls are disabled, and the unused note is linked. Test in Task 2.

---

### Task 1: The sync runs by hand in Off; automatic triggers stay Automatic-only

**Files:**
- Modify: `frontend/src/app/offline/offline-settings.service.ts` (default `'off'`), `frontend/src/app/offline/connectivity.service.ts` (initial `modeState` `'off'`), `frontend/src/app/offline/sync/offline-sync.service.ts`
- Test: the matching `*.spec.ts` files

**Interfaces:**
- Produces:
  - `OfflineSync.syncNow(): void` runs or queues a pass unless the mode is On or the server is unreachable.
  - `OfflineSync.requestPass(): void` is unchanged in name and runs only in Automatic. The settings section keeps calling it for "images turned on" and "copies deleted".

- [ ] **Step 1: Failing tests:**
  - settings: `defaults to off`, and `keeps a stored automatic`.
  - connectivity: `starts in off before settings apply`. Check that the spec does not already assert `'automatic'` as the start, and adapt it if it does.
  - sync:
    - `syncs by hand in off`.
    - `syncs by hand in automatic`.
    - `does not sync by hand in on`.
    - `starts no pass on its own in off`, covering start, a Kept change and becoming reachable.
    - `still syncs on its own in automatic`.
    - `stops a manual pass in off when the server becomes unreachable`.
    - `keeps a running pass when automatic switches to off`.
    - `removes an unkept copy in off`.
  - Existing specs that relied on the Automatic default must set the mode explicitly.
- [ ] **Step 2: Run, expect FAIL:** `docker compose exec -T frontend npx jest src/app/offline`
- [ ] **Step 3: Implement.**
  - `isReady()` becomes "reachable and signed in".
  - Add `syncsOnItsOwn()`, which is `mode() === 'automatic'`. It gates `requestPass()` and the readiness effect.
  - `syncNow()` shares the queue and run logic with `requestPass()`, without the Automatic gate, and does nothing when `isReady()` is false.
  - The abort check (`passSignal`) uses `isReady()` plus the owner check.
- [ ] **Step 4: Run, expect PASS.**
- [ ] **Step 5: Commit:** `feat(#2845): offline mode defaults to off and syncs by hand in off`

---

### Task 2: Settings › Offline in Off

**Files:**
- Modify: `frontend/src/app/settings/offline/offline-section.component.{ts,html}` and `frontend/public/i18n/{en,de,fr,es}.json`
- Test: `frontend/src/app/settings/offline/offline-section.component.spec.ts`

**Interfaces:**
- Consumes: `OfflineSync.syncNow()` from Task 1.

Changes:
- `storingUnused` is `mode() === 'on'`.
- `switchingUnused` (offline-after) stays `mode() !== 'automatic'`.
- `syncBlocked` is `mode() === 'on' || sync.running() || connectivity.unreachable()`.
- Sync now's `ariaDescribedBy` points to the unused note only in On.
- The button calls `sync.syncNow()`.
- The unused note shows whenever any control is greyed out, which is the case in both Off and On.

`explainOff` copy:

| | |
|---|---|
| en | The app never switches to offline mode and syncs only when you tap Sync now. What is already saved stays until you delete it. |
| de | Die App wechselt nie in den Offline-Modus und synchronisiert nur, wenn du auf „Jetzt synchronisieren" tippst. Bereits Gespeichertes bleibt, bis du es löschst. |
| fr | L'application ne passe jamais en mode hors ligne et ne synchronise que lorsque vous touchez « Synchroniser ». Ce qui est déjà enregistré reste jusqu'à ce que vous le supprimiez. |
| es | La app nunca pasa al modo sin conexión y solo sincroniza cuando tocas «Sincronizar ahora». Lo ya guardado se queda hasta que lo borres. |

Before writing the de, fr and es copy, read the existing `syncNow` label in each language and quote that exact label in place of the bracketed name.

- [ ] **Step 1: Failing tests:**
  - `enables Sync now in off`, and `clicking it syncs by hand` (calls `syncNow`).
  - `disables Sync now in on`, with the note linked.
  - `enables the storing controls in off`.
  - `greys the storing controls out in on`.
  - `greys offline-after out in off`.
  - `shows the new off explanation`.
- [ ] **Step 2: Run, expect FAIL:** `docker compose exec -T frontend npx jest src/app/settings/offline`
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, expect PASS.**
- [ ] **Step 5: Commit:** `feat(#2845): sync now and the storing controls work in off`
