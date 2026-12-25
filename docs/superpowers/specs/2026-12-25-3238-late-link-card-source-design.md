# A post whose link card arrives late counts as a source — design (#3238)

## Problem

A story member's `article_site` and `shared_link_id` were written only when it joined. Lemmy and RSS-fed Mastodon posts
get their link card from the `share_enrichment` queue, often after they joined, so they never counted as sharing their
article. #2128 accepted this for short links that resolve late and named the fix, "an update in `save()`"; the queue
makes it the usual case for Lemmy, not a rare one.

## Decided

- **What is refreshed:** at the end of `TrendingStoryHistoryRepository::saveAll()`, every member the build groups whose
  links name a story takes that site and link, in the reader's stories that build saves. Both values are compared, so a
  short link that resolves late to a story is corrected too.
- **What is not:** a member whose links name no story now keeps what it has, so a card lost for a moment takes no
  source away; a short link that turns out to land on a front page keeps the shortener's site, as before. A member no build groups any more, such as one older than the week, stays as it is; there is no backfill.
- **When:** the full builds (Today hourly, Week every three hours) cover every grouped member. A day tick covers the
  stories it adds to; any other story waits for the next full build. A late card alone still starts no build or tick.
- **`joined_at` does not move**, nor do the story's join times: the post is not new again on the story's page.
- **Follow digest:** unchanged. It picks unread members by `joined_at` and never reads the site or link, so a post is
  mailed once, when it joined.
- **Rising:** unchanged. `settledSources()` dates a source by its entry's `effective_date`, not by when its card came.
  An old post counts as settled the moment it counts at all; a post of the last two hours may help a story rise, as it
  would have with its card in time.
- **Ranking:** follows from the counts. A late sharer adds a sharing account, the sort key after article
  sources, and its article's site can be the second site a story of posts needs to be shown (#2229, D11).

## Measured

A copy of the dev database (one reader, 6,050 entries in 24 h and 31,345 in 7 days), both windows built once with the
fix; "before" is the same build with the old site and link put back. MySQL and SQLite rank alike.

| | 24 h | 7 days |
|---|---|---|
| Reader's minimum | 6 → 6 | 11 → 11 |
| Stories at or above it | 7 → 8 (1 new) | 24 → 29 (5 new) |
| Stories shown (15 at most) | 6 → 7 | 14 → 14 |
| Shown stories with more sources | 4 (by 1 to 3) | 4 (by 1 to 2) |
| Order of the stories shown before | same | same |
| Rising stories | 0 → 0 | 0 → 0 |

The new 24 h story enters at place 6 of 7. The builds refreshed 782 members, 7 of them from a short link's site; no
join time moved later.

| Cost | MySQL | SQLite |
|---|---|---|
| Read, day build (1,076 stories, 4,883 members) | 12–16 ms | 3–4 ms |
| Read, week build (4,044 stories, 16,708 members) | 47–53 ms | 12–19 ms |
| All 782 updates, once after the deploy | 452–660 ms | 34 ms |

The read goes by the story id (primary key range on MySQL, story index on SQLite), 120 stories a statement. An update
is a primary key lookup, and a build over unchanged links writes nothing.

## Framework check

**Installed:** using Doctrine DBAL as the repository already does; no new mechanism is needed.
**Not installed:** nothing applies; one read and one update need no package.
