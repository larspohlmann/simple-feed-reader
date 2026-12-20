# Hide sidebar unread counts — design

## Intent

Some readers want a calmer sidebar: the unread numbers beside every row and section header are
noise to them. A setting lets them hide those numbers; the notification bells stay.

## Goals

- A switch in Settings → Preferences, "Unread counts in the sidebar", on by default.
- Off hides every unread count in the reader sidebar: the row counts (feeds, tags, folders, saved
  searches, followed stories, the Views children, Your stream, For you, Trending) and the section
  totals in the headers (`.section-count`).
- The notification bells and the followed-stories bell keep their numbers.

## Non-goals

- No dot or other replacement marker.
- No sync across devices, no backend, no iOS-client support.
- Counts outside the sidebar (list header, story pages, magazine) are untouched.

## Approaches

- **Where it is stored.** Account setting on `ReadingSettings` beside Sidebar style (syncs, reaches
  iOS, needs a migration, `/me` shapes, backup) versus this device only. **Picked: this device**,
  the way `ListAutoplayService` stores `listAutoplay` through `UserDeviceStorage`
  (`sfr.user.<id>.<name>`), so it stays per account on the device and follows other tabs.
- **How the sidebar hides them.** A class on the sidebar plus CSS versus an `@if` in a dozen
  templates. **Picked: the class**, as `sidebar-airy` already does from the reader shell.

## Design

- `core/preferences/sidebar-counts.service.ts`: `visible` (computed from `UserDeviceStorage`,
  `'off'` hides, anything else shows) and `setVisible(boolean)`.
- Preferences section: an `app-settings-row` with the same toggle as List autoplay, placed right
  after Sidebar style; title and hint keys in every shipped language (fr/es first-class). The hint
  says the choice applies to this device only (e.g. "Applies to this device only."), so nobody
  expects it on their phone after setting it on the desktop.
- Sidebar: `sidebar.component.ts` binds `[class.sidebar-no-counts]="!counts.visible()"` on the `app-sidebar` host.
- Sidebar styles: under that class, hide `.count` and `.section-count` in every sidebar component, from one global rule (`src/styles/_sidebar-counts.scss`; a copy per component broke the style budget).
  Bell badges are their own components and are left alone.

## Left to the builder

- `.count` carries `margin-left: auto`; where it was the element pushing trailing controls (menus,
  handles) right, hiding it must not pull them left — check each row kind and move the push to a
  rule that survives.
- The social section's `sr-only` unread total: hide it too, consistent with the visual.

## Framework check

**Installed:** Angular signals and the project's `UserDeviceStorage` (localStorage per account,
cross-tab via `storage` events); using those.

**Not installed:** nothing applies — a device-local boolean needs no new package.
