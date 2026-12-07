# #2768 — Turn off the mark-read confirmation

## Intent

A reader who marks lists read many times a day finds the "Mark all read?" dialog an
extra click every time (#2768). One account setting turns the confirmation off for
both **Mark all read** and **Mark above as read**; the dialog itself offers
**Don't ask again**, so the reader can opt out at the moment it annoys them.

## Approaches

- **Account preference (picked).** A column on `user_reading_settings`, like
  `trendingEnabled`: follows the account across devices, rides in backups, and a
  native iOS client can honour it. It is a habit, not a device trait.
- **Device preference** (like list autoplay). Cheaper, frontend only, but a reader
  would have to turn it off on every device; rejected.

## Design

- **Backend.** `ReadingSettings::$confirmMarkRead` (bool, default `true`) with a
  migration for MySQL and SQLite; carried through `ReadingSettingsChange`,
  `UpdatePreferencesRequest`, `MeJson` and the backup's reading-settings line,
  exactly as `trendingEnabled` is.
- **Preference.** `PreferencesService.confirmMarkRead` / `setConfirmMarkRead()`:
  applies locally first, PATCHes `{ confirmMarkRead }`, and shows a save-failed
  banner on failure. Adopted from `/me`; reset to `true` on sign-out.
- **Settings → Preferences.** A toggle row after Trending: "Confirm before marking
  read" — "Asks before 'Mark all read' and 'Mark above as read'." en/de/fr/es.
- **Dialog.** `ConfirmData` gains an opt-in `offerDontAskAgain`; the confirm dialog
  then shows a native checkbox "Don't ask again" above the buttons. The dialog
  closes with the box's state; `ConfirmService` gains a method that hands it back.
  The tick counts only when the reader confirms — Cancel leaves the setting alone.
- **Actions.** `MarkReadActions` skips the dialog when `confirmMarkRead()` is
  false; on a confirm with the box ticked it calls `setConfirmMarkRead(false)`
  and marks read.

## Non-goals

- No per-action setting: one switch covers both actions.
- No "don't ask again" on any other confirm dialog.

## Left to the builder

Exact wording of the de/fr/es strings (loanwords over literal, vous/tú per the glossary).
