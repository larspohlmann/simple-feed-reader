# Your stream: fold posts that share an article (#2698)

## Why

Your stream shows one piece of news several times when an outlet's article and social posts that link to
it all match. On Strato on 2026-12-01 the heise "Yager" article (heise online News), the @heiseonline
Mastodon post and a Bluesky post from Home were three unread rows. Lars wants them to read as one item, the
way a Trending story shows an article with the posts that shared it.

## Goals

- In Your stream, an outlet article and every post whose first link card lands on that article fold into
  one row.
- The row leads with the outlet's article; the posts show under it as sharer pills (`app-story-sharers`,
  the Trending look), newest first. With no outlet article in the list, nothing folds: every post stays a
  row of its own, with no sharers (final review: a post-to-post fold left holes, see "The fold").
- Marking the row read (tap, scroll-mark, "mark all read") marks every folded post read too.
- Your stream's unread badge counts folded rows, so the example counts 1, not 3.
- The fold is a general list capability: another list opts in with one switch, no new query code.

## Non-goals

- No other list folds by article yet (All items, feeds, tags, saved searches stay as they are).
- No fuzzy grouping (headline similarity, Trending's story matching). Only the exact shared link.
- No backfill (Lars): entries ingested or carded before the deploy carry no key and never fold.
  A post arriving after the deploy that shares a pre-deploy article stays a row of its own.
- No change to how read state spreads at write time (`CopyReadStatePropagator`): reading the heise article
  in its feed does not mark the Bluesky post in Home read.

## Anti-goals

- A fold that leaves a hole or a short page, or shows a post again on a later page after its lead.
- A post's own text, likes and replies becoming unreachable: a sharer pill must still open the post.
- Two fold keys disagreeing on which entry survives, so both copies hide.

## Constraints

- Native iOS client stays viable: the server decides the fold and ships it in the entry JSON; the client
  only renders.
- Queries live in `src/Repository`; `DuplicateCollapseDql` keeps one semi-join per key (an `OR` loses the
  MySQL indexes).
- Datetimes, migrations on both SQLite and MySQL, FTS triggers untouched (no `entry` table rebuild on
  SQLite: add the column with `ALTER TABLE`, which keeps the triggers).

## Approaches

1. **Stored article key per entry (chosen).** An indexed column on `entry` holds the article an entry is
   about; the collapse folds on it like it folds on `url_hash`. Indexed, pages stay full, cursor and badge
   stay right, one opt-in flag. Costs a migration and three write paths that keep the key current.
2. **Key computed at query time** by joining `link_card → shared_link → shared_link_resolution` in the
   collapse's semi-join. No new column, but a three-table subquery per row on MySQL; does not scale to All
   items, which works against "general".
3. **Fold in PHP after the page loads.** Smallest, but short pages, a post can reappear on the next page,
   the badge still counts 3. Ruled out.

Lars picked 1, without a backfill.

## Design (decided)

### The article key

A nullable `article_hash` (64 chars) on `entry`, indexed with `id` like `idx_entry_url_hash`.

- **Outlet entry** (`Feed::isFromAnOutlet()`): its own `url_hash`, set wherever the entry's location is
  stored at ingest.
- **Post** (social feed): the landing hash of its first root link card,
  `COALESCE(shared_link_resolution.resolved_url_hash, shared_link.url_hash)` — the same value
  `LinkLandingSql::URL_HASH` reads for Trending. Null while the post has no card.

Write paths that keep it current:

1. Ingest of an outlet entry → `url_hash`.
2. `EntryLinks::attach()` (the app's writer of root cards, at ingest and from the link-card queue) → the
   first root card's link hash, when the entry had no root card before.
3. `SharedLinkResolutionRepository::settle()` → when a short link resolves, every post whose first root
   card is that link takes the resolved hash (one `UPDATE … WHERE` in the repository).
4. Backup restore (`EntryBatchInserter`) inserts `entry` and `link_card` rows directly and recomputes
   `url_hash` on the way in; it computes `article_hash` the same way, so the backup format does not change
   (*my call*: a restore is the same data, not a backfill).

`Feed::classifyAs()` turning an outlet into a social feed (or back) leaves existing keys as they are (*my
call*: rare, and the next entries get the right key).

### The fold

`CollapseScope` gains an opt-in for the article fold; only `YourStreamEntryRepository` turns it on.
`DuplicateCollapseDql` adds one semi-join on `article_hash` when it is on.

Survivor rule for the article key: a post hides when an in-scope outlet entry has the same
`article_hash`; an outlet never hides by the article key, and a post never hides under another post.
Outlet copies of one article share `url_hash` (an outlet's key is its `url_hash`), so the existing url
fold already keeps their lowest id, and the hiding outlet is one the url fold lets through or a copy of
it — unless a subscribed post shares the outlet entry's URL (a bridged feed re-publishing a post
permalink) and has the lower id: then the url fold hides the outlet and its folded posts are on no row.
Accepted as too rare to guard (final review, #2698). Posts carry their keys per entry, so copies of one post (cross-posts, item copies) can disagree:
a post-to-post fold hid a stranger's post behind a keyed copy that the cross-post or item fold hid in turn,
and the post was on no row (final review, #2698).

### What the row carries

The attacher gains a shares step that a list opts into with the same switch: for each outlet survivor with an
`article_hash`, the in-scope posts the article fold hid, newest first, as a `foldedShares` list on
`EntryListRow`. `EntryJson` emits `foldedShares` with the same row shape as `duplicates`. The field is not
called `shares`: Trending's `StoryArticleDto` already carries `shares` (its sharers, which reading an
article must not mark read), and one name for both made the client read Trending's sharers with the row.

Your stream does not call `EntryDuplicateAttacher` today, so its url/item/cross-post copies are hidden with
no "also in" footer. *My call:* this change wires in the shares step only; turning on `duplicates` for Your
stream is a separate decision and stays out. Copies still read alike through `CopyReadStatePropagator`.

### Frontend

- `EntryDto` gains optional `foldedShares: EntryDto[]`; `sharedArticle()` maps it to the
  `{ ...entry, shares }` that `app-story-sharers` takes.
- **Magazine** (the default layout): every block already ends in `app-more-sources`, which shows a story's
  sources or the duplicates footer. It gains a third branch: an entry with `foldedShares` renders
  `<app-story-sharers>`. `magazine-block-height.ts` already counts a story's sharer row; it counts an
  entry's shares the same way (*my call*).
- **List and pane**: `entry-row` renders `<app-story-sharers>` for an entry with folded shares, outside a
  story context too.
- Everything that treats `duplicates` as part of the row also takes `foldedShares` (never Trending's
  `shares`): marking the row read (`EntryStateActions`, once the row's own save lands), scroll-marking above the fold (`above-fold.ts`), the held item
  (`held-item.ts`).

### Read state and counts

- The fold judges survivors without the read filter, like every existing key. So when the lead is read
  elsewhere (the heise article in its own feed), its still-unread posts drop out of Your stream and its
  badge while staying unread in Home. Lars: accepted, "whatever leads to the simpler code"; the fold stays
  read-blind.
- "Mark all read" in Your stream (`findUnreadMemberIdsUpTo`) marks folded posts too, not only survivors.
- `countMembersAndUnread` already applies the collapse, so the badge counts folded rows once the fold is on.

## Left to the builder

- Where exactly the outlet key is set at ingest (constructor vs. ingestor), and the migration's index name.
- How `findUnreadMemberIdsUpTo` includes folded posts (drop the article fold there, or add the folded shares).
- Whether `foldedShares` reuses `EntryListRow::withDuplicates`'s copy helper or gets its own wither.
- Tests: a functional Your stream list test with an outlet article and two posts (one card resolved late),
  pinning lead, `foldedShares`, page size, cursor and the unread count; a MySQL-leg run of the same.
