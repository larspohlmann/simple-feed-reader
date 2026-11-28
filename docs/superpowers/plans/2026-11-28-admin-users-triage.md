# Admin users triage layout Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Rework `/settings/admin/users` into the approved triage layout: row-wide links, inline actions only on pending accounts, counted filter pills, quieter rows.

**Architecture:** One component (`AdminUsersComponent`) changes. The list loads once without a status param; filtering, counts and pending-first ordering become `computed` signals. The row is a "stretched link": the email `<a>` covers the row with an `::after`, the action buttons sit above it, and the chevron is a decorative end slot, so no button nests inside a link.

**Tech Stack:** Angular 20 standalone + signals, Transloco, Jest (jsdom), Playwright.

**Spec:** `docs/superpowers/specs/2026-11-28-admin-users-triage-design.md`

## Global Constraints

- Frontend only; `AdminApi` and the backend stay unchanged.
- Every user-visible string in all four of `frontend/public/i18n/{en,de,fr,es}.json`; fr uses vous, es uses tú, loanwords over literal translations.
- No hex colours, `px` spacing or media-query literals in `.scss`; tokens and `theme/breakpoints` only. Styles stay in the sibling `.scss`.
- Plurals use the tree's `…One`/`…Other` key pair picked by a template ternary (`admin.feedCountOne` already exists).
- Tests run in a container against the worktree (the Docker stack serves the main checkout), from `frontend/`:
  `docker run --rm -v "$PWD":/app -v simple-feed-reader_frontend-node-modules:/app/node_modules -w /app node:22-slim node_modules/.bin/jest src/app/admin/users`
- Gate cadence: per task only the spec above plus `prettier --check`/`eslint`/`stylelint` on changed files through the same `docker run` prefix. No `npm run check` per task.
- Commits: `type(#2627): lower-case summary`, no attribution lines.

## Review Focus

1. Keyboard: Tab reaches the row link, then Approve, then Reject, in that order; the stretched `::after` must not swallow clicks on the buttons. (Task 2 test: clicking Approve calls the approve endpoint and does not navigate.)
2. An approve/reject reloads the list but keeps the selected filter (filter is client-side now, so a reload must not reset it). (Task 1 test.)
3. A filter whose count is 0 still renders and selects to the empty-state text. (Task 1 test.)
4. The signed-in admin's own pending row (edge case: self is pending) shows Approve but no Reject. (Task 1 test, kept from today's spec.)
5. A long email on a 375 px phone ellipsises and never pushes the buttons or chevron off-row. (Task 3 e2e.)

---

### Task 1: Client-side filtering, counts and ordering

**Files:**
- Modify: `frontend/src/app/admin/users/admin-users.component.ts`
- Test: `frontend/src/app/admin/users/admin-users.component.spec.ts`

**Interfaces:**
- Produces (public on the component, used by Task 2's template):
  - `readonly filters: readonly (AdminUserStatus | null)[]` — same six entries, same order as today, now plain values.
  - `readonly visibleUsers: Signal<AdminUserDto[]>` — `users()` narrowed by `filter()`; under `null` (All), pending statuses first, otherwise server order (stable).
  - `readonly counts: Signal<Record<AdminUserStatus | 'all', number>>`
  - `setFilter(status: AdminUserStatus | null): void` — sets the signal only, no request.
  - `isPending(user: AdminUserDto): boolean` — `pending_approval` or `pending_verification`.
  - `isSelf(user: AdminUserDto): boolean` — becomes public.
  - `canReject(user: AdminUserDto): boolean` — `isPending(user) && !isSelf(user)`.
  - `confirmThenReject(user: AdminUserDto): void` — replaces `confirmThenAct`; Suspend is no longer offered here.
  - `signedUpLabel(user: AdminUserDto): string` — `createdAt` through `formatDateOr` in the active language.
  - `avatarName(user: AdminUserDto): string` — the email's local part with `.`, `_`, `-`, `+` turned into spaces (`jamie.park@x` → `jamie park`, so `initialsOf` gives `JP`).
  - Removed: `canApprove`, `canSuspend`, `confirmThenAct`. `lastLoginLabel`, `emailLinkLabel`, `trialExpired`, `act`, `load` stay.

- [ ] **Step 1: Rewrite the affected specs, failing**

Replace the `canApprove`/`canSuspend`/suspend-confirm and "changing the filter refetches" tests. New tests (names and assertions):

```ts
it('loads once without a status param and filters in the browser', () => {
  const fixture = mount();
  ctrl.expectOne('https://api.test/api/admin/users').flush({
    users: [user(1, { status: 'active' }), user(2, { status: 'suspended' })],
  });
  fixture.componentInstance.setFilter('suspended');
  ctrl.expectNone(() => true);
  expect(fixture.componentInstance.visibleUsers().map((u) => u.id)).toEqual([2]);
});

it('counts every status and the total', () => {
  // users: active, active, pending_approval, suspended
  expect(component.counts()).toEqual({
    all: 4, active: 2, pending_approval: 1, pending_verification: 0, rejected: 0, suspended: 1,
  });
});

it('lists pending accounts first under All, in server order otherwise', () => {
  // server order: 1 active, 2 pending_verification, 3 active, 4 pending_approval
  expect(component.visibleUsers().map((u) => u.id)).toEqual([2, 4, 1, 3]);
  component.setFilter('active');
  expect(component.visibleUsers().map((u) => u.id)).toEqual([1, 3]);
});

it('keeps the selected filter across the reload an action triggers', () => {
  // setFilter('pending_approval'); act(user(1), 'approve'); flush approve, then the reload
  expect(component.filter()).toBe('pending_approval');
});

it('offers Reject only on a pending account that is not the admin', () => {
  // mount(1): canReject(user(1)) false; canReject(user(2)) true;
  // canReject(user(2, { status: 'active' })) false; isPending(user(2, { status: 'pending_verification' })) true
});

it('rejects only after the confirm dialog is confirmed', () => { /* today's suspend test, for reject */ });

it('derives two-word initials from the email local part', () => {
  expect(component.avatarName(user(1, { email: 'jamie.park@example.com' }))).toBe('jamie park');
  expect(component.avatarName(user(1, { email: 'probe-17@example.com' }))).toBe('probe 17');
});
```

Keep the load-error, action-error, last-login locale and accessible-name tests; update calls to removed methods.

- [ ] **Step 2: Run the spec, expect FAIL** (missing `visibleUsers`, `counts`, `avatarName`, …) with the container command from Global Constraints.

- [ ] **Step 3: Implement the Interfaces above in `admin-users.component.ts`.** `load()` calls `this.api.listUsers()` with no argument. The existing template will not compile against removed methods until Task 2; keep the old template compiling by touching only the method references it uses (`canApprove` → `isPending`, `confirmThenAct(u, 'reject')` → `confirmThenReject(u)`, drop the Suspend block, `users()` → `visibleUsers()`).

- [ ] **Step 4: Run the spec, expect PASS.**

- [ ] **Step 5: Commit** `refactor(#2627): filter the admin users list in the browser`

---

### Task 2: Triage row, counted pills and copy

**Files:**
- Modify: `frontend/src/app/admin/users/admin-users.component.html`, `admin-users.component.scss`, `admin-users.component.ts` (imports only: `AvatarComponent`)
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` (`admin.*`)
- Test: `frontend/src/app/admin/users/admin-users.component.spec.ts`

**Interfaces:**
- Consumes: everything Task 1 produces.
- Produces (DOM hooks Task 3's e2e uses): `ul.users > li.row`; inside each row `a.email` (the stretched link), `.acts` (buttons), `app-icon.chev` (last child of the row); filter buttons in `.filters button` each holding `span.count`.

New i18n keys under `admin` (en values; translate the other three):
- `tagCountOne` `"{{count}} tag"`, `tagCountOther` `"{{count}} tags"`
- `lastLoginOn` `"Last login {{date}}"`
- `signedUp` `"Signed up {{date}}"`
- `you` `"You"`

`avatarName` (Task 1) collapses runs of separators: split on `/[._+-]+/` and drop empty parts.

Remove `admin.feedsLabel`, `admin.tagsLabel`, `admin.lastLogin` from all four files if `grep -rn` finds no other user after this task.

Row anatomy, in order: `app-avatar` (size `sm`, `[name]="avatarName(u)"`, no tone seed) · `.who` (line 1: `a.email` with the email, then badges; line 2: `.meta`) · `.acts` (pending only: Approve `size="sm"`, Reject `size="sm" variant="danger-outline"` when `canReject`) · `app-icon.chev` `chevron_right` `size="sm"`.

- Design-language rules (from the #2612 session, account menu `.menu .who` precedent): the avatar centres on the whole two-line block — a plain flex row with `align-items: center`, **no `icon-lead` mixin**, and `app-avatar { flex-shrink: 0 }`. The chevron is a trailing icon, not a lead: no icon-lead mixin, centred, spaced by the row's gap token. Never use `--icon-lead-space` in this row. The email truncates with `overflow-x: clip; text-overflow: ellipsis; white-space: nowrap`, never `overflow: hidden`.
- Badges, after the email, all through `@use 'pill'` (`./_pill.scss`, the #2624 admin recipe): `@include pill.shape` + `@include pill.tone(…)`. Status badge only when `u.status !== 'active'` (pending statuses `warning`, rejected/suspended `danger`); `admin.trialExpiredBadge` as today but `danger` through the recipe; `admin.you` `neutral` when `isSelf(u)`. Delete the hand-rolled `.badge`/`.trial-expired` colour rules.
- `.meta`: pending → `signedUp` with `signedUpLabel(u)`, then ` · ` and `u.identities.join(', ')` when non-empty. Otherwise `feedCountOne|Other` · `tagCountOne|Other` · `lastLoginOn` with `lastLoginLabel(u)`.
- Filters: each button is `@include pill-toggle.pill-toggle` (`theme/_pill-toggle.scss`; its label is bare text, `$text: null`), selected state via its `.on` class plus `[attr.aria-pressed]`; replace today's hand-rolled border/radius/colour rules. Content `{{ label }}<span class="count">{{ counts()[f ?? 'all'] }}</span>`, the count in `--text-muted` `--fs-xs` (accent-inherited while `.on`). `.filters` gets `flex-wrap: nowrap; overflow-x: auto`; a hidden scrollbar is not required.
- Stretched link: `li.row { position: relative }`, `a.email::after { content: ''; position: absolute; inset: 0 }`, `.acts { position: relative; z-index: 1 }`. Hover underlines the email; `:focus-visible` outline goes on the row via `li.row:has(a.email:focus-visible)`.
- `li.row:last-child { border-bottom: none }`. Delete the `bp-sm` column-stacking media query: rows never stack.

- [ ] **Step 1: Write failing render tests**

```ts
it('renders Approve and Reject only on pending rows, and no Suspend anywhere', () => {
  // users: pending_approval(1), active(2); expect row 1 to hold buttons 'Approve','Reject',
  // row 2 to hold no button; no button text 'Suspend' in the page
});
it('shows a status badge only for accounts that are not active', () => { /* .badge count == 1 for the pending row */ });
it('marks the signed-in admin’s row with You', () => { /* mount(1): row 1 contains 'You', row 2 does not */ });
it('pluralises feed and tag counts', () => {
  // feedsCount 1, tagsCount 1 → text contains '1 feed' and '1 tag' and not '1 tags'
});
it('shows the sign-up date and providers on a pending row instead of the footprint', () => {
  // createdAt '2026-11-27T10:00:00+00:00', identities ['google'] → 'Signed up November 27, 2026', 'google'; not 'feeds'
});
it('prints each filter count in its pill', () => { /* 'All' pill textContent contains '2' for two users */ });
it('approving from a row calls the API and does not navigate', () => {
  // click the Approve button; expectOne(.../1/approve); router.navigate spy / location unchanged
});
```

Update 'shows the footprint counts…' to expect `12 feeds`, `3 tags`, and `Last login July 29, 2026`.

- [ ] **Step 2: Run the spec, expect FAIL.**
- [ ] **Step 3: Implement template, SCSS and the four i18n files** as specified above.
- [ ] **Step 4: Run the spec, expect PASS;** run `prettier --check`, `eslint` and `stylelint` on the changed files through the container prefix.
- [ ] **Step 5: Commit** `feat(#2627): triage layout for the admin users list`

---

### Task 3: e2e guard on the real render

**Files:**
- Create: `frontend/e2e/admin-users-triage.spec.ts`

**Interfaces:**
- Consumes: Task 2's DOM hooks; `signInAsAdmin` from `e2e/support/auth`; stub pattern from `e2e/magazine-kicker-one-line.spec.ts` (`page.route('**/api/admin/users*', …)`), so the spec owns its data.

Fixture: five users — one `pending_approval` with a 60-character email, one self-like active, three active; one active with `feedsCount: 1, tagsCount: 1`.

- [ ] **Step 1: Write the spec** with these tests, each at desktop (1280×900) and phone (375×812) via `test.use({ viewport })` in two `describe` blocks:
  - every `li.row app-icon.chev` has the same `boundingBox().x` (±1);
  - `getByRole('button', { name: 'Suspend' })` has count 0; the pending row has `Approve` and `Reject`;
  - `.filters` buttons share one `boundingBox().y` (one line), and `.filters` has no vertical overflow;
  - phone: each row's chevron right edge ≤ the row's right edge, and the long email's `a.email` has `scrollWidth > clientWidth` (it ellipsises);
  - clicking a row's meta text navigates to `/settings/admin/users/<id>`.
- [ ] **Step 2: Typecheck:** container prefix + `npx tsc -p tsconfig.e2e.json --noEmit`, expect no output.
- [ ] **Step 3: Commit** `test(#2627): guard the admin users triage layout`

The e2e run itself happens in the controller's real-render verification, since `:4200` serves the main checkout.
