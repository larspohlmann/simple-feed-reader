# Followed stories in the digest mail — design (#3200)

## Intent

The digest mail covers saved searches only. A reader who follows stories wants what is new in them in the
same mail, and wants saved searches and followed stories to work alike in the sidebar.

## Goals

- An included followed story gets its own section in the digest mail.
- Saved searches and followed stories have the same ⋯ menu: one digest switch, one item that removes the row.
- A row in the digest shows it without a click.

## Non-goals

- No list of followed stories in Settings: stories come and go too often.
- No separate cadence or format for stories.
- No change to what a bell or a count means.

## Approaches

- **Where the choice is stored.** A flag on the follow, as saved searches have on theirs, versus one account
  switch "stories in the digest". **Picked: the flag on the follow**; a switch per row was asked for.
- **The marker.** A small envelope before the count, versus the bell or a badge on the row's icon. **Picked: the
  envelope**; the bell already means "followed story" and already carries the new-items bubble.

## Decided

**Sidebar**

- Every saved search and every followed story has the ⋯ menu, in the column all other ⋯ use, with the chevron
  column to its right left empty. Saved searches lose their envelope button.
- The menu holds a checkbox "Include in digest", a rule, then "Remove saved search" or "Unfollow story".
- An included row shows an envelope just before its count. It is not clickable and has a tooltip and a
  screen-reader label. A row that is not included shows nothing there.
- A followed story is not in the digest until its reader switches it on. This holds for new and existing follows.

**Mail**

- Story sections come after the saved searches, in the sidebar's server order (newest joined first).
- A section lists the story's unread articles that joined it since the last mail, at most 10, newest first, with
  the story's title as heading and a link to the story for the rest. A story with nothing new gets no section.

## My calls

- The checkbox flips at once and the menu stays open, as other sidebar menu checkboxes do; today's confirmation
  dialog for the digest goes. Removing a saved search still asks first, unfollowing still does not.
- With mail or the account's digest off, the checkbox, its rule and the marker are hidden; removal stays.
- "New" means the time an article joined the story, not its publication date, so an older article that joins late
  is not missed.
- An article that matches a search and a story appears in both sections, as it does today for two searches.
- The HTML mail shows at most 30 articles and fills them from the top, so three busy searches would leave the
  stories with bare headings. The 30 are dealt out one per section in turn instead.
- With Trending switched off the reader sees no followed stories, so the mail leaves them out too.
- When two followed stories merge, the remaining follow is in the digest if either was.
- The mail's intro line, the "nothing is included" notice and the test mail in Settings → Email count stories too.
- "Open in the reader" leads to the reader's start page when a mail holds no saved search.
- Backups stay as they are: they leave story follows out already.

## Shape

- **Data:** `trending_story_follow.include_in_digest`, false by default; one migration for MySQL and SQLite.
- **API:** `PATCH /api/trending/stories/{id}/follow` with `{"includeInDigest": true}` answers `204`, or `404` for a
  story the reader does not follow. `GET /api/trending/followed` carries `includeInDigest` per story. Bearer auth
  and plain JSON, so a native iOS client can use both.
- **Mail:** the digest module owns an interface for followed stories, as it does for saved searches, and the
  follow repository implements it. The story's unread members come from the query the sidebar already uses.
- **Frontend:** both rows use `<app-sidebar-row-menu>` and `<app-menu-checkbox>`; the marker is one small shared
  sidebar component. All new strings in English, German, French and Spanish.

## Left to the builder

- Names, file split and test layout.
- How the marker keeps its place when a row has no count, or when the counts are hidden (#3108).

## Framework check

**Installed:** using Doctrine migrations and DBAL for the flag, `#[MapRequestPayload]` for the PATCH body,
Twig and the Translation component for the mail, and Angular signals with the existing menu components. No new
mechanism is needed; schedule, mailer and rate limit of the digest stay as they are.

**Not installed:** nothing applies. The change adds a flag, a mail section and a menu, none of which a package
would simplify.
