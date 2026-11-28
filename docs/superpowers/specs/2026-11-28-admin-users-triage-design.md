# Admin users list: triage layout (#2627)

## Intent

Polish `/settings/admin/users`. The list exists to answer "does any account need a decision?" and
to lead into an account's detail page. Today it shouts a destructive action on every row and its
alignment drifts. Frontend only; no API change.

## Approaches (visual round, 2026-11-28)

- **A · Tidy**: same rows, aligned and quieter, every action kept inline (Suspend included).
- **B · Triage**: inline buttons only where a decision is waiting (pending accounts); everything
  else lives on the detail page, which already offers Approve, Reject and Suspend. **Picked.**
- **C · Table**: columns on desktop, rows on a phone. Densest, but no other settings page uses a
  table.

## Design (B)

- **Row = link.** The whole row opens `/settings/admin/users/:id`; a chevron ends every row at
  the same x. The inline buttons sit before the chevron and don't trigger the link.
- **Inline actions only on pending rows** (`pending_approval`, `pending_verification`): Approve
  and Reject, with Reject keeping its confirm step. No inline Suspend; re-approving a rejected or
  suspended account happens on the detail page.
- **Status badge only when the account isn't Active**: pending statuses in the warning tone,
  rejected and suspended in the danger tone. The trial-expired badge stays as it is.
- **"You"** badge (neutral) on the signed-in admin's row.
- **Leading avatar**: `app-avatar` at `md`, showing the account's Gravatar (hashed in the browser, as
  `app-user-avatar` does), with neutral initials (no tone seed) from the email when there is none.
- **Meta line**: pending rows read "Signed up <date> · <identity providers>"; all other rows read
  "<n> feeds · <n> tags · Last login <date|never>", pluralised through Transloco.
- **Filters** keep today's pill look and add a count to each pill. They stay on one line and
  scroll sideways on a phone. The page loads the list once and filters in the browser, so the
  counts cost nothing and switching filters no longer refetches.
- **Phone** (below `bp-sm`): a pending row's Approve and Reject drop to their own line under the
  text, still inside the row between the avatar column and the chevron (Lars, 2026-11-28); the
  email ellipsises, the status badge stays whole. Desktop keeps them on the row.
- **Email and badges share a line only when they fit**: when the whole email and its badges don't
  fit beside each other, the badges move under the email (Lars, 2026-11-28), so the email keeps the
  full width before it ellipsises.
- **No divider under the last row.**

## Calls I made (correct any)

- In "All", pending rows sort first, then the server's order.
- Approve stays available inline on unverified accounts (today's behaviour), since that is how an
  admin vouches for someone whose mail never arrived.
- Identity providers no longer show on non-pending rows; they remain on the detail page.

## Non-goals

- No change to the detail page (#2624 just reworked it).
- No search box, paging or bulk actions.

## Left to the builder

Token choices per the design language, the exact pill-count markup, the spec and e2e coverage.
