# #2836 Offline settings Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Settings › Offline gains an Automatic/On/Off mode, an image cache size, an "Offline after" threshold, Sync now, last-sync time, quota and explanation texts; the Offline pill opens a connection-check dialog.

**Architecture:** A new `OfflineSettings` service holds the per-device settings on `UserDeviceStorage`. `ConnectivityService` stays free of settings dependencies (it sits in the HTTP interceptor chain) and is fed by an app initializer through `applySettings(mode, offlineAfterMs)`. `OfflineSync` runs passes only in Automatic, reloads the library at every pass start, and owns the lock-guarded eviction the settings page triggers.

**Tech Stack:** Angular 20 standalone + signals, CDK Dialog, Transloco, Jest (Docker only), Playwright.

**Spec:** `docs/superpowers/specs/2026-12-11-2836-offline-settings-design.md`

## Global Constraints

- Mode values `'automatic' | 'on' | 'off'`, default `'automatic'`, storage name `offlineMode`.
- Image cache size options 100 MB / 300 MB / 1 GB (`100`, `300`, `1000` MB, bytes = MB × 1024 × 1024), default 300, storage name `offlineImageCap`.
- Offline after options 15 s / 1 min / 5 min (`15`, `60`, `300` s), default 60, storage name `offlineAfter`.
- An unknown or missing stored value reads as the default.
- All settings per device via `UserDeviceStorage` (`sfr.user.<id>.<name>`).
- Off never deletes stored data; On never probes or syncs on its own.
- Tailscale link: `https://tailscale.com/kb/1153/enabling-https`.
- Texts in en, de, fr, es (`frontend/public/i18n/*.json`); loanwords over literal, `vous`/`tú`.
- No hex colours, no ad-hoc px in `.scss`; styles in sibling `.scss`; standalone components, OnPush.
- Jest only in Docker: `docker compose exec -T frontend npx jest <path>` from the repo root.
- Commits `feat(#2836): …` / `test(#2836): …`, no attribution lines.

## Review Focus

1. Identity resolves after boot (token without `userId` claim): the stored mode must apply once `userId` is known, not stay Automatic. → Task 2 test "applies the stored mode once the account is known".
2. On, then any API response succeeds: the app stays offline. → Task 2 test "on ignores successes and failures".
3. Off chosen while the pill shows: the pill goes at once. → Task 2 test "off clears offline at once".
4. Cap lowered while another tab syncs: eviction waits for `SYNC_LOCK`, reloads, then evicts. → Task 3 test "shrinks under the sync lock after a reload".
5. Garbage in localStorage (`offlineImageCap = 'lots'`): defaults apply. → Task 1 test "reads defaults for unknown values".

---

### Task 1: OfflineSettings and live device storage across tabs

**Files:**
- Create: `frontend/src/app/offline/offline-settings.service.ts`, `…/offline-settings.service.spec.ts`
- Modify: `frontend/src/app/core/preferences/user-device-storage.ts` (+ its spec)

**Interfaces:**
- Produces:
  ```ts
  export type OfflineMode = 'automatic' | 'on' | 'off';
  export const OFFLINE_MODES: readonly OfflineMode[];
  export const IMAGE_CAP_CHOICES = ['100', '300', '1000'] as const; export type ImageCapChoice;
  export const OFFLINE_AFTER_CHOICES = ['15', '60', '300'] as const; export type OfflineAfterChoice;
  class OfflineSettings {
    readonly mode: Signal<OfflineMode>;
    readonly imageCap: Signal<ImageCapChoice>;      readonly imageCapBytes: Signal<number>;
    readonly offlineAfter: Signal<OfflineAfterChoice>; readonly offlineAfterMs: Signal<number>;
    setMode(mode: OfflineMode): void; setImageCap(c: ImageCapChoice): void; setOfflineAfter(c: OfflineAfterChoice): void;
  }
  ```
- `UserDeviceStorage` bumps its revision on a `window` `storage` event (listener removed on destroy).

- [ ] **Step 1: Failing tests** in `offline-settings.service.spec.ts`: "defaults to automatic, 300 MB, one minute" (`imageCapBytes() === 300 * 1024 * 1024`, `offlineAfterMs() === 60_000`); "reads defaults for unknown values" (preset `sfr.user.1.offlineImageCap = 'lots'`, `offlineMode = 'sometimes'` → defaults); "writes and reads back each setting"; in the storage spec: "follows a write from another tab" (set the key directly, dispatch `new StorageEvent('storage')`, a `computed` over `read()` changes).
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/offline/offline-settings.service.spec.ts src/app/core/preferences/user-device-storage.spec.ts` → FAIL.
- [ ] **Step 3: Implement** both.
- [ ] **Step 4: Run** the same → PASS.
- [ ] **Step 5: Commit** `feat(#2836): per-device offline settings that follow other tabs`.

### Task 2: ConnectivityService modes, threshold, checkNow and the settings bridge

**Files:**
- Modify: `frontend/src/app/offline/connectivity.service.ts` (+ spec), `frontend/src/app/app.config.ts`
- Create: `frontend/src/app/offline/connectivity-settings.ts` (+ spec)

**Interfaces:**
- Consumes: `OfflineSettings.mode`, `.offlineAfterMs` (Task 1).
- Produces on `ConnectivityService`:
  - `readonly mode: Signal<OfflineMode>` (what was last applied; default `'automatic'`);
  - `applySettings(mode: OfflineMode, offlineAfterMs: number): void`;
  - `checkNow(): Promise<boolean>`: one probe outside the state machine, `true` when the server answers (same reachable rule as `finishProbe`), never changes `offline`/`unreachable`;
  - `goOnline(): void`: leaves offline (as `noteSuccess`).
- `startConnectivitySettings(): void` in `connectivity-settings.ts`: an `effect` calling `applySettings(settings.mode(), settings.offlineAfterMs())`; registered with `provideAppInitializer(() => startConnectivitySettings())`.
- `OFFLINE_AFTER_MS` stays as the default the service starts with.

Behaviour (spec "Behaviour details"):
- `on`: clear timers; `failing` and `offline` true; `noteSuccess`/`noteFailure`/`goOffline` do nothing; no probes.
- `off`: `offline` false at once and never set; `noteFailure` sets `failing` and schedules probes (so `unreachable` recovers) but starts no offline timer; `goOffline` does nothing.
- to `automatic`: clear the forced state (`failing`/`offline` false, timers cleared) and probe once at once.
- Same mode applied again with a new threshold: only the threshold changes; a running offline timer is not restarted.

- [ ] **Step 1: Failing tests** in `connectivity.service.spec.ts` (fake timers, existing helpers): "on goes offline at once and never probes"; "on ignores successes and failures"; "off clears offline at once" (go offline, apply `off` → `offline()` false); "off never goes offline but still tracks unreachable"; "back to automatic probes at once and waits a fresh threshold"; "uses the applied threshold" (apply `automatic, 15_000`, fail → offline after 15 s, not before); "checkNow answers without changing state" (in `on`, healthy probe → `true`, `offline()` still true). In `connectivity-settings.spec.ts`: "applies the stored mode once the account is known" (identity `userId` signal null → `mode()` automatic; set to 1 with stored `on` → after `TestBed.flushEffects()` `offline()` true).
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/offline/connectivity` → FAIL.
- [ ] **Step 3: Implement.** Keep `ConnectivityService` free of `OfflineSettings`/`UserDeviceStorage` injections (it is injected by the HTTP interceptor; `AccountIdentity` reaches `AuthService`).
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(#2836): offline mode and threshold drive the connectivity service`.

### Task 3: Sync gating, reload at pass start, last sync, cap from settings, lock-guarded shrink

**Files:**
- Modify: `frontend/src/app/offline/sync/offline-sync.service.ts` (+ spec), `frontend/src/app/offline/images/image-download.service.ts` (+ spec), `frontend/src/app/settings/offline/offline-section.component.ts` (only its `IMAGE_CAP_BYTES` use, until Task 5)

**Interfaces:**
- Consumes: `OfflineSettings.imageCapBytes`, `ConnectivityService.mode` (Tasks 1–2).
- Produces on `OfflineSync`:
  - `readonly lastSyncAt: Signal<number | null>` (epoch ms, per device, storage name `offlineLastSync`);
  - `shrinkImagesTo(capBytes: number): Promise<void>`: waits for `SYNC_LOCK` (no `ifAvailable`; without `navigator.locks` runs directly), `library.reload()`, then `imageDownload.evictOverCap(capBytes, { isInterrupted: () => false })`.
- `IMAGE_CAP` token and `IMAGE_CAP_BYTES` are removed; `ImageDownload.run` reads `settings.imageCapBytes()` once at its start and uses it for the run and the closing eviction.

Behaviour:
- `runPass` returns before anything when `connectivity.mode() !== 'automatic'`; `isInterrupted()` is also true when the mode leaves Automatic.
- `runPass` calls `library.reload()` after `claimFor`.
- `lastSyncAt` is written only when the pass reached the end of `syncImages` without `isInterrupted()`.

- [ ] **Step 1: Failing tests**: "runs no pass in on or off"; "stops a running pass when the mode leaves automatic"; "reloads the library at the start of every pass"; "records the last sync only for a finished pass"; "shrinks under the sync lock after a reload" (fake `navigator.locks` as in the existing spec: request held → nothing evicted; released → `reload` before `evictOverCap(100 MB, …)`); in the image spec, replace the `IMAGE_CAP` provider with an `OfflineSettings` stub and add "uses the cap set when the run starts".
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/offline/sync src/app/offline/images` → FAIL.
- [ ] **Step 3: Implement.** Keep `offline-sync.service.ts` under ESLint `max-lines` (300); if it would pass, move `lastSyncAt` storage into a small `offline/sync/last-sync.ts`.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(#2836): sync only in automatic mode, reload each pass, shrink images on demand`.

### Task 4: Offline pill dialog and hidden switch links in Off

**Files:**
- Modify: `frontend/src/app/offline/offline-pill/offline-pill.component.{ts,html,scss,spec.ts}`
- Create: `frontend/src/app/offline/offline-pill/offline-check-dialog.component.{ts,html,scss,spec.ts}`
- Modify: `frontend/src/app/reader/list/list-frame/list-frame.component.html`, `frontend/src/app/reader/article/article-page/article-page.component.html` (+ their specs)
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` (`reader.offlineCheck.*`)

**Interfaces:**
- Consumes: `ConnectivityService.checkNow()`, `.goOnline()`, `.mode`; `OfflineSettings.setMode`.
- The pill renders `<button type="button" class="pill">` (class kept: e2e uses `app-offline-pill .pill`) inside the `role="status"` host; click opens the dialog with CDK `Dialog`, `panelClass: 'app-dialog'`, like `ConfirmService`.
- Dialog states: `checking` → `reachable` (text + **Go online**, **Close**) or `unreachable` (text + **Check again**, **Close**). Go online: when `mode() === 'on'` call `settings.setMode('automatic')` first, then `goOnline()`, then close.
- Switch links: shown only when `connectivity.mode() === 'automatic'` in addition to their current conditions.

English copy: `reader.offlineCheck.title` "Offline mode", `.checking` "Checking the connection…", `.reachable` "The server answers again.", `.unreachable` "The server still can't be reached.", `.goOnline` "Go online", `.checkAgain` "Check again", `.close` "Close".

- [ ] **Step 1: Failing tests**: pill "opens the check dialog"; dialog "shows go online when the server answers", "offers check again when it does not", "go online in on mode switches the mode to automatic", "close keeps offline mode"; list-frame and article-page "hide the switch link in off mode".
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/offline/offline-pill src/app/reader/list/list-frame src/app/reader/article/article-page` → FAIL.
- [ ] **Step 3: Implement**, with the four translations.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(#2836): leave offline mode from the pill`.

### Task 5: Settings › Offline section

**Files:**
- Modify: `frontend/src/app/settings/offline/offline-section.component.{ts,html,scss,spec.ts}`
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` (`settings.offline.*`)

**Interfaces:**
- Consumes: `OfflineSettings` (Task 1), `ConnectivityService.mode`/`.unreachable` (Task 2), `OfflineSync.lastSyncAt`, `.shrinkImagesTo`, `.requestPass`, `.running` (Task 3).
- Layout, top to bottom, in the existing `app-settings-group`:
  1. Mode row: `app-segmented-choice` over `OFFLINE_MODES`, `labelPrefix 'settings.offline.mode.'`.
  2. Explanation block (`.explain`): intro, Automatic with threshold, On, Off, HTTPS + Tailscale link (`target="_blank" rel="noopener"`), iOS home-screen hint shown only when `/iPad|iPhone|iPod/` matches `navigator.userAgent` (or `navigator.maxTouchPoints > 1` with `Macintosh`) and `matchMedia('(display-mode: standalone)')` does not match and `navigator.standalone !== true`.
  3. `app-warning-box` when `!window.isSecureContext`, with the Tailscale link.
  4. Download images (toggle), Image cache size (segmented, `IMAGE_CAP_CHOICES`), Offline after (segmented, `OFFLINE_AFTER_CHOICES`) — disabled per the spec's table via `disabledOptions` set to all options, with a `describedBy` hint saying why.
  5. Status: existing line (cap from `imageCapBytes()`), last sync (`settings.offline.lastSync` with a localised date-time, or `settings.offline.neverSynced`), quota from `navigator.storage.estimate()` when it resolves with a `quota`, Sync now button (disabled unless mode is automatic, not `running()`, not `unreachable()`), downloading line.
  6. Delete offline copies (always enabled).
- Picking a smaller cap: `setImageCap(choice)` then `void sync.shrinkImagesTo(newBytes)`.

English copy (translate for de/fr/es):
- `mode.automatic` "Automatic", `mode.on` "On", `mode.off` "Off"; `modeLabel` "Offline mode".
- `explainIntro` "Your Kept articles are saved on this device so you can read them without a connection. Images are saved too when Download images is on."
- `explainAutomatic` "Automatic: when the server stops answering for the time set under Offline after, the app switches to offline mode and shows your saved articles. It keeps checking the server every few seconds and switches back on its own once it answers. A shorter time switches sooner on a dead connection but may also kick in during a brief dropout; a longer one rides out dropouts but keeps you waiting. Switch to offline mode skips the wait."
- `explainOn` "On: the app stays in offline mode and does not sync until you tap the Offline label to go online or pick another mode."
- `explainOff` "Off: the app never switches to offline mode and saves nothing new. What is already saved stays until you delete it."
- `explainSecure` "Offline reading needs a secure connection (HTTPS). Over plain http — as with many Tailscale setups — this device can't open the app without a connection."
- `explainTailscale` "Tailscale can give your tailnet HTTPS:" + link text "Enabling HTTPS in Tailscale".
- `explainHomeScreen` "On iPhone and iPad, add the app to your home screen: otherwise Safari may delete the saved articles after a few weeks."
- `insecureWarning` "This connection isn't secure, so offline reading won't work on this device."
- `imageCap` "Image cache size", `imageCapHint` "Lowering it removes the oldest articles' images at once. Text is never removed.", `imageCap.100` "100 MB", `.300` "300 MB", `.1000` "1 GB".
- `offlineAfter` "Offline after", `offlineAfterHint` "Only for Automatic: how long the server may not answer before the app switches to offline mode.", `offlineAfter.15` "15 s", `.60` "1 min", `.300` "5 min".
- `disabledInMode` "Not used in this mode."
- `lastSync` "Last sync: {{when}}", `neverSynced` "Not synced yet", `quota` "The browser allows this site up to {{quota}}.", `syncNow` "Sync now".
- `intro` becomes "Read your Kept articles without a connection."

- [ ] **Step 1: Failing tests**: "switches the mode"; "disables images, cache size and threshold in off" / "disables only the threshold and sync now in on"; "shrinks images when a smaller cap is picked"; "sync now requests a pass and is disabled while one runs"; "shows the insecure warning only without a secure context"; "shows the home-screen hint only on iOS outside the home screen"; "shows the quota when the browser reports one"; "shows the last sync time".
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/settings/offline` → FAIL.
- [ ] **Step 3: Implement**, styles with tokens only; read `docs/design-language.md` for the settings-row and hint conventions.
- [ ] **Step 4: Run** → PASS; `docker compose exec -T frontend npx ng build` → exit 0 (templates).
- [ ] **Step 5: Commit** `feat(#2836): offline mode, cache size, threshold and explanations in Settings`.

### Task 6: Playwright smokes

**Files:**
- Modify: `frontend/e2e/offline-reading.spec.ts`

- [ ] **Step 1: Write tests** reusing `stubReader`:
  - "switching to on in settings, then back, shows the kept list offline": sync first in Automatic, open `/settings/offline`, pick On, click the bar's back link → Kept list items visible, `pill(page)` visible, no `/api/health` request after picking On (count with `page.on('request')`).
  - "the pill leaves on mode when the server answers": preset `sfr.user.1.offlineMode = 'on'`, load, click `pill(page)`, Go online → pill hidden, `localStorage['sfr.user.1.offlineMode'] === 'automatic'`.
  - "a shorter threshold switches sooner": preset `offlineAfter = '15'`, fail requests, fast-forward 16 s → pill visible.
- [ ] **Step 2: Run** `cd frontend && npx playwright test e2e/offline-reading.spec.ts --trace off` (Docker stack up) → PASS, then `--repeat-each 3` → all pass.
- [ ] **Step 3: Commit** `test(#2836): offline mode smokes`.
