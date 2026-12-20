# Hide sidebar row counts — design

## Intent

Some readers want a calmer sidebar: the unread number beside every feed, tag, folder and view row
is noise to them. A setting lets them hide those row numbers while the sidebar keeps the signals
that something is new.

## Goals

- A switch in Settings → Preferences, "Show unread counts on rows", on by default.
- Off hides every **row** count in the reader sidebar: feeds, tags, folders, saved searches,
  followed stories, the Views children, Your stream, For you, Trending.
- Section totals in the headers (`.section-count`) and the notification bells stay.

## Non-goals

- No dot or other replacement marker on rows; the section totals already say "something is new".
- No sync across devices, no backend, no iOS-client support.
- Counts outside the sidebar (list header, story pages, magazine) are untouched.

## Approaches

- **Where it is stored.** Account setting on `ReadingSettings` beside Sidebar style (syncs, reaches
  iOS, needs a migration, `/me` shapes, backup) versus this device only. **Picked: this device**,
  the way `ListAutoplayService` stores `listAutoplay` through `UserDeviceStorage`
  (`sfr.user.<id>.<name>`), so it stays per account on the device and follows other tabs.
- **How rows hide them.** A class on the sidebar plus one CSS rule versus an `@if` in some ten row
  templates. **Picked: the class**, as `sidebar-airy` already does from the reader shell.

## Design

- `core/preferences/sidebar-row-counts.service.ts`: `visible` (computed from `UserDeviceStorage`,
  `'off'` hides, anything else shows) and `setVisible(boolean)`.
- Preferences section: an `app-settings-row` with the same toggle as List autoplay, placed right
  after Sidebar style; title and hint keys in every shipped language (fr/es first-class). The hint
  says the choice applies to this device only (e.g. "Applies to this device only."), so nobody
  expects it on their phone after setting it on the desktop.
- Reader shell: `[class.sidebar-no-row-counts]="!sidebarRowCounts.visible()"` next to
  `sidebar-airy`.
- `_sidebar-row.scss` (or the sidebar's stylesheet): under that class, hide `.count` that is not a
  `.section-count`. The Saved searches header carries both classes (`count section-count`), so the
  rule must leave it visible.

## Left to the builder

- `.count` carries `margin-left: auto`; where it was the element pushing trailing controls (menus,
  handles) right, hiding it must not pull them left — check each row kind and move the push to a
  rule that survives.
- Social rows whose count is `sr-only`: hide for screen readers too, consistent with the visual.

## Framework check

**Installed:** Angular signals and the project's `UserDeviceStorage` (localStorage per account,
cross-tab via `storage` events); using those.

**Not installed:** nothing applies — a device-local boolean needs no new package.
