# #2836 Offline settings: mode, image cache size and explanations

## Intent

Offline reading (#2830) runs on its own today: the Kept list is always stored, the app switches to
offline after a minute of failures, and the only settings are "Download images" and "Delete offline
copies". Lars wants the Settings › Offline section to be where offline reading is controlled and
explained: a mode that can override the automatic switching, the image cache size, the threshold,
a sync action, and a text that says how it works and what it needs.

## Goals

- **Offline mode: Automatic / On / Off**, a `segmented-choice` at the top of the section, per device
  (`UserDeviceStorage`, like `offlineImages`), default Automatic.
  - **Automatic:** today's behaviour, unchanged.
  - **On:** the app goes offline at once and stays there: no automatic health probes, no sync, the
    Offline pill and the greyed-out UI stay until you leave offline mode through the pill (below) or
    change the setting. Switching to On from the settings page leaves you there; the settings bar's
    back link is a plain router link (not `appNeedsServer`) and the reader route's `authGuard` does
    not wait for the server, so it takes you to the reader's offline view as it does today when the
    connection drops while in Settings. A Playwright smoke pins this path: set On in Settings ›
    Offline, go back, the Kept list shows from stored copies with the pill up.
  - **Off:** the app never switches to offline. A dropped connection shows the normal error states;
    the "Switch to offline mode" links (list frame, article page) are hidden; no sync runs. Stored
    copies are kept and "Delete offline copies" stays.
- **The Offline pill is a button** (all modes in which it shows). Tapping it opens a dialog that
  checks the connection at once (one health probe, with a "Checking…" state):
  - server answers: says so and offers **Go online**, which leaves offline mode; in On it also sets
    the mode back to Automatic, so the app does not drop straight back into offline;
  - no answer: says the server is still unreachable and offers **Check again**;
  - **Close** in both cases keeps offline mode.
  The check is user-initiated, so it is allowed in On. The pill keeps its `role="status"` live
  region for the announcement; the button sits inside it.
- **Image cache size:** 50 MB / 100 MB (default) / 300 MB, per device, replacing the constant
  `IMAGE_CAP_BYTES` as the source of `IMAGE_CAP`. Lowering it evicts at once:
  take `SYNC_LOCK`, `OfflineLibrary.reload()`, then `ImageDownload.evictOverCap(newCap, pass)`.
  Oldest items' images go first; text is never evicted.
- **Offline after:** 15 s / 1 min (default) / 5 min, per device, replacing `OFFLINE_AFTER_MS` in
  `ConnectivityService`. Applies to Automatic only.
- **Sync now:** a button by the status line that calls `OfflineSync.requestPass()`.
- **Status:** the status line gains the time of the last completed sync (per device).
- **Browser quota:** a line with what the browser grants the site, from
  `navigator.storage.estimate()`, shown when the API answers.
- **Explanation block** under the mode selector:
  - what offline reading does: the Kept list's text is stored on this device, images too when
    switched on;
  - one sentence each for On and Off;
  - how Automatic works, with the threshold: when requests to the server keep failing for the
    "Offline after" time, the app switches to offline mode and shows the stored articles; it keeps
    checking the server every few seconds and switches back on its own once it answers. A shorter
    threshold switches sooner on a dead connection but may also switch during a brief dropout; a
    longer one rides out dropouts but leaves you waiting longer. "Switch to offline mode" skips the
    wait. The "Offline after" row carries a short hint pointing to this explanation;
  - it needs a secure connection (HTTPS): the app opens without a connection only through its
    service worker, which browsers register only on HTTPS or localhost. Over plain http, as many
    Tailscale setups run, the device cannot open the app offline;
  - Tailscale can give the tailnet HTTPS with a certificate for the device's `*.ts.net` name, linked
    to https://tailscale.com/kb/1153/enabling-https;
  - on iPhone/iPad, when not running from the home screen: Safari may delete the stored data after
    some weeks unless the app is added to the home screen.
- **Insecure-context warning:** when `window.isSecureContext` is false the section shows a
  `warning-box` saying offline reading cannot work on this connection, with the same link. The mode
  selector stays usable.
- **Stale library fix (from #2836's comment):** every pass starts with `OfflineLibrary.reload()`, so
  a tab that takes `SYNC_LOCK` uncontended right after another tab's pass works on current
  summaries.
- **Experimental:** the section's group title carries the shared "Experimental" badge
  (`settings.experimental`, as Muted terms does with `groupTitleTip`).
- All texts in en, de, fr, es.

## Non-goals

- Wi-Fi-only downloads (`navigator.connection` is missing on iOS).
- Storing lists other than Kept.
- Per-account settings: everything stays per device.
- A visible `navigator.storage.persist()` request: it stays silent, as now.

## Anti-goals

- Off must not delete anything; deleting stays the explicit button.
- On must not touch the network for offline purposes (probes, sync); it is not "offline, but checking".

## Disabled states

| Control | Automatic | On | Off |
|---|---|---|---|
| Download images | enabled | enabled | disabled |
| Image cache size | enabled | enabled | disabled |
| Offline after | enabled | disabled | disabled |
| Sync now | enabled unless a pass runs or the server is unreachable | disabled | disabled |
| Delete offline copies | enabled | enabled | enabled |

## Behaviour details (builder-check answers, Claude's calls)

- **On and real traffic:** requests are not blocked. In On, `noteSuccess()`/`noteFailure()` change
  nothing and no probe runs, so the app stays offline whatever a stray request returns;
  `appNeedsServer` already greys most server actions.
- **Mode changes:**
  - to On: clear the timers, set offline at once;
  - to Off: clear `offline` at once; `unreachable` keeps following real failures and successes;
  - to Automatic: clear the forced state and probe once at once; offline only after a fresh
    threshold of failures.
- **Threshold change in Automatic:** applies from the next failure; a running timer is not restarted.
- **Other tabs:** `UserDeviceStorage` listens to the `storage` event and bumps its revision, so a
  change in one tab (mode, cap, threshold, images) takes effect live in the others.
- **Image cap:** `ImageDownload` reads the cap from the setting at the start of each pass;
  `IMAGE_CAP` stops being a numeric injection token (only its own spec provides it).
- **Switching to On or Off mid-pass:** the pass is interrupted at its next check, like a
  connectivity loss; nothing half-written is left (writes are per transaction).
- **Lowering the cap:** the settings action runs the eviction itself, queued on `SYNC_LOCK` behind
  any running pass. It needs no network, so it works in On too; in Off the control is disabled.
- **Last sync:** set only when a pass runs to its end without being interrupted; a per-item error
  inside a pass still counts as completed (the pass already skips failed items).

## Approaches

- **Mode lives in `ConnectivityService` (chosen).** The service reads the mode and threshold
  settings: On forces `offline`/`unreachable` and stops probing; Off never sets `offline` (failures
  still count for `unreachable`, which the sync and interceptor use). `OfflineSync` gates passes on
  the mode. One owner for "are we offline", every consumer (pill, `appNeedsServer`, reading) follows
  for free.
- **Mode in each consumer.** Pill, directive, reading service and links each check the setting.
  Rejected: sixteen consumers outside `offline/` read connectivity; scattering the rule invites drift.
- **A wrapper service over `ConnectivityService`.** Rejected: two sources of "offline" for consumers
  to pick between.

## Framework check

**Installed:** Angular `@angular/service-worker` is what makes offline opening possible and is why
HTTPS is required; no Angular API exposes a settings or mode store, so the per-device settings use
the existing `UserDeviceStorage`. UI uses the shared `segmented-choice`, `settings-row`, `toggle`,
`warning-box` and `button`. Web Locks (`navigator.locks`) already serialises sync and eviction.
**Not installed:** nothing applies; `navigator.storage.estimate()` and `isSecureContext` are platform
APIs.

## Left to the builder

- Copy wording in the four languages (loanwords over literal, see the languages memory).
- Exact placement of the quota line and last-sync time within the status block.
- Whether the last-sync time is stored in `UserDeviceStorage` or the offline database meta.
