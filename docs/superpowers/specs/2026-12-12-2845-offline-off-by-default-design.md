# #2845 Offline mode defaults to Off; Sync now works in Off

## Intent

Lars wants a new device to start with offline mode **Off** and still be able to save his Kept articles for a trip by tapping **Sync now**. Automatic remains the mode that syncs and switches to offline mode on its own.

## Decided by Lars

- The default mode is **Off** (it was Automatic).
- In Off, **Sync now** runs a sync by hand.

## Goals

- **Default:** `OfflineSettings.mode` falls back to `'off'`. `ConnectivityService`'s initial mode is `'off'` as well, so the app never starts in Automatic before the settings apply. A device with a stored choice keeps it.
- **Two kinds of pass:**
  - *Automatic triggers* request a pass only in Automatic: app start, a Kept change, becoming ready again after reaching the server, turning images on, and changing the cap.
  - *Sync now* (`OfflineSync.syncNow()`) runs a pass in Off and in Automatic.
  - A pass runs only while the server is reachable and an account is signed in. Mode On is already unreachable.
- **Interruptions:** a pass stops when the server becomes unreachable, the account changes, or the mode switches to On. Switching between Off and Automatic does not stop a running pass.
- **Unkeeping** removes the stored copy in every mode, as it does today.
- **Settings › Offline:**
  - Sync now is enabled in Off and in Automatic. It is disabled while a pass runs, while the server is unreachable, and in On.
  - The storing controls (Download images, Compress images, Image cache size) are usable in Off, because a manual sync stores. They stay greyed out in On.
  - The "offline after" control stays greyed out outside Automatic.
- **Copy:** `explainOff` in en, de, fr and es: "The app never switches to offline mode and syncs only when you tap Sync now. What is already saved stays until you delete it."

## Non-goals

- No migration of stored choices.
- No change to On mode.

## Anti-goals

- Off must never switch the app to offline mode.
- Off must never start a sync on its own.

## Approaches

1. **Split the triggers (picked).** Automatic triggers call a gated `requestPass()`; the button calls `syncNow()`. Both share the pass loop; the readiness check drops its Automatic requirement.
2. **A "manual" flag on the pass.** One entry point with a boolean. This breaks the no-boolean-flag rule.

## Framework check

**Installed:** Angular signals and effects already drive the sync; nothing in Angular or the CDK schedules work like this. **Not installed:** nothing applies, since this is a change to the app's own logic.
