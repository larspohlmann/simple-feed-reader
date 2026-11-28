# Admin user page redesign (#2624)

## Intent

`/settings/admin/users/:id` is where an admin decides what to do about one account: approve it, limit it,
suspend it, delete it. Today it crams facts, stats and limit controls into one card and appends two long
lists (tags, subscribed feeds) that never inform those decisions. The page should answer "who is this,
what state, how big" at a glance, and put each decision one row away.

## Goals / non-goals / anti-goals

- Goals: remove the Tags and Subscribed feeds groups; a scannable header; limits as inline-control rows;
  Delete separated from the everyday actions; works at phone width.
- Non-goals: the users list page; new admin capabilities beyond "reset feed limit to default" (the API
  already accepts `null`).
- Anti-goals: a bespoke look that breaks from the settings design system; Delete reachable by a stray click.

## Approaches (visual round 1)

- **A · Profile header + settings groups — picked.** Header block plus `app-settings-group` /
  `app-settings-row` groups, same grammar as every other settings page.
- B · Two-column cards — denser on desktop, but a one-off layout unlike the other settings pages.
- C · Plain rows only — most uniform, loses the at-a-glance summary.

## Design (A)

1. **Back link** to Users, unchanged.
2. **Profile header** (a card in the settings-group chrome):
   - `app-avatar` initial of the email; email (ellipsis on overflow); status pill;
     sub-line `Role · Language · member for <age>`. Role reads "Admin" when roles include `ROLE_ADMIN`,
     else "User". Language is the locale's name in the UI language (`Intl.DisplayNames`).
   - State actions on the right: Approve (primary) / Reject / Suspend, same visibility rules as today.
     On phones they wrap under the identity.
   - **Stat strip**, four cells (2×2 on phones): Feeds `196 / 500` with a meter; Tags; Last login
     (relative); Last refresh (relative).
3. **Limits** group:
   - Trial row. Label "Trial" + state pill (`n days left` warning, `Expired` danger; none when no trial);
     description: no trial → "No trial — the account is permanent."; active → "Ends <date> — then the
     account is suspended."; expired → "Ended <date>" (+ "— suspended by the trial" when it was).
     Control: days input + `Start trial` / `Extend` / `Restart` by state, plus a link-style
     `Make permanent` when a trial exists.
   - Feed limit row. Label "Feed limit" (+ `custom` pill when overridden); description "Uses the instance
     default (500)." or "Overrides the instance default." (the API carries only the effective limit); control: number input (empty = default) + Save, plus
     link-style `Reset to default` when overridden.
4. **Account** group, read-only rows: Registered, Approved, Last login, Last refresh (full dates),
   Sign-in methods (only when the account has linked identities).
5. **Danger zone** group: "Delete account" row with the irreversibility description and a danger-outline
   `Delete account…` button (the existing typed-email confirm).
6. Load/error/action-error states keep today's skeleton and error banners.

## Calls I made (not in the mockup — check these)

- **Dormant** shows as a neutral `Dormant` pill after the status pill in the header sub-line.
- **Stale feeds** show as a muted "`n` stale" line under the Feeds stat, only when > 0.
- The Account group keeps Last login / Last refresh as full dates even though the stat strip shows them
  relatively — as the mockup has it.
- **Backend:** the detail response drops `tags` and `subscriptions` (and their DTOs, JSON builders and the
  queries that load them). Nothing else reads them; `footprint.tagsCount` stays.
- Existing `admin.detail.*` keys that become unused are deleted; new keys get en/de/fr/es.

## Left to the builder

Exact token mapping per the mockup (`docs/design-language.md`), component split inside
`admin/users/`, spec updates.
