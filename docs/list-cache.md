# The list cache

The list cache keeps the first page of each main entry list a reader opened in the last 14 days, so it opens
without a database build. A hit is the page the database would build, with the reader's newest read states
applied. The code lives in `backend/src/Service/Library/ListCache/` and `Service/Foundation/UserChanges/`.

## What is cached, and when it is not

Only the first page at the full limit: no cursor, `limit=100`, view `all` or `unread`, optionally scoped to one
subscription, tag, group or network. Every other request (a deeper page, a smaller limit, Favorites, Kept, a
label, search, the muted list, For you) is built from the database and never touches the cache. With the store
off or unreachable, every list is built from the database; the cache never fails a request or a command.

## Stores

An admin picks the store in the instance settings: **Off**, **Files** (a Symfony filesystem pool,
`list_cache.filesystem`) or **Redis** (`list_cache.redis`, over a connection with a one-second timeout). Redis is
offered only when `REDIS_URL` is set; a stored store that is not offered counts as Off. Changing the store clears
the one that was in use (`ListCacheSwitched`), so the new store starts cold and warms as readers open views.

A store that fails is marked down until the pool is reset, and lists come from the database. A dead Redis so
costs one timeout per request on PHP-FPM, and one per message in the worker, which resets the pool
(`ResetInterface`) after every message.

## Item layout

Every item name starts with `list-cache.` (`list-cache-test<TEST_TOKEN>.` in the test env).

| Item | Holds |
|---|---|
| `p.{release}.{user}.{hash}` | a page: its JSON, the `user_change` stamp it was built at, and when it was built and stored; 15 days |
| `u.{user}.opens` | the views a reader opened, with when: the newest 40, none older than 14 days |
| `users` | every reader with an open, with when |
| `dirty` | readers the worker rebuilds next |
| `content`, `content-seen` | the token of the last content write, and the last one a rebuild finished |
| `pool-pruned` | when the filesystem pool was last pruned |

Only page items carry the release, a fingerprint of `src/`, the wiring files and the installed packages taken when
the container compiles (`ListCacheReleasePass`): a new release never reads a page an older one stored, even when a
deploy skips the warm. The opens survive a deploy. The page's view and order (`v=unread;s=;t=;g=;n=|desc`) are
hashed with xxh128, because cache item names reject several characters and the filesystem pool needs short ones.
A view's pages are found by recomputing their names from the opens, so nothing scans the store.

## Freshness

The `user_change` table is a per-reader log. Every state-changing `/api/` action declares what its write does to
the caller's pages with `#[ListCacheEffect]`; a router test fails until a new route carries one.
`ListCacheInvalidationListener` reads the declaration, and `ReaderWrites` records:

| Effect | Recorded by | Records |
|---|---|---|
| `ReadState` | the listener, from the request (batch mark-read) | the entries' `isHidden`/`isViewed`; a body it cannot read records `ReaderWide` |
| `RecordedByService` | the service that writes (`EntryStateUpdater`, `EntryReadMarker`, `MuteExemptionWrites`, likes, votes, shares, labels, `AccountPreferencesWriter`) | read states, or `ReaderWide` where a write can lift a mute or show a hidden Short, and for a changed `hideShorts` |
| `ReaderWide` | the listener | one change stored as `unclassified`, and the reader is marked dirty |
| `Refresh` | the listener | `ReaderWide` without a rebuild when the slice fetched or pruned anything, so the list the app reloads at once misses instead of serving the old page (#3028); a slice that completes then warms the reader's views, any other slice only marks the reader dirty |
| `None` | nobody | nothing |

A write with no declaration (`Undeclared`) records `ReaderWide`; so does a GET network sync of likes or votes that changed a
muted item. A read-state change that unhides an entry marks the reader dirty. The first open of a view marks the
reader dirty too.

- **Copies:** a read state also lands on the entry's other copies of the same item. They are recorded with it
  (`CopyReadStatePropagator::spreadChange()`, one copy-id select per spread). A narrow race between that select and a
  concurrent upsert can leave a copy unrecorded; the cache accepts this gap.
- **Large batches:** a call that changes more than 500 entry states (`ReaderWrites::MAX_PATCHED_STATES`) records
  `ReaderWide`, and a page with more than 500 state changes since its stamp is a miss, which bounds the patch cost.
- **Mute exemptions:** a favourite, keep, like, vote, share or a label set by hand lifts a mute and shows a hidden
  YouTube Short, so it records `ReaderWide` only when the entry, or a copy of its item, is muted, or the entry is a
  Short and the reader hides Shorts (`MuteExemptionWrites`: one muted-entry lookup per write, and for a Short first
  the reader's settings, which spares that lookup when they hide Shorts).
  Deleting a label does so when a muted entry, or such a Short, carries it by hand, and discarding an unprotected saved post records
  `ReaderWide`.
- **Failed writes:** in a request that records for its caller (`ReadState`, `RecordedByService`, `ReaderWide`), a
  non-2xx response after a write to a reader table records `ReaderWide`, since the service may have committed rows
  it never recorded. A failed request that touched no reader table records nothing.

A fill reads the reader's latest change id, the stamp, before it builds, and stores it with the page. A read
fetches the changes after the stamp, in id order (`CurrentListPages`):

- none: the page is served as stored (`cache`);
- only read-state changes, at most 500: the page is patched with the latest flags per entry and served
  (`cache-patched`), hiding rows that became read in an unread view;
- anything else, a read-state change that carries no flag, a page that fails to parse or is no JSON object, or an
  unread view that gains an entry not on the page: a miss, and the request fills the page from the database.

Every save is safe in any order, because a page is correct as of its stamp and a read applies all that came after.
A fill that started before a write, or a rebuild that finishes late, can only store an older stamp. A rebuild
reads the stamp once per reader, before that reader's first build, and stores it with every page it fills.

Content written to a table a page reads (`ListContentWrites`, observed by a DBAL middleware) sets a new `content` token.
`SHARED_TABLES` (rows every reader's pages can show) always set it. `READER_TABLES` (rows one reader owns) set it only
outside a request that records for its caller (`ReadState`, `RecordedByService`, `ReaderWide`), because that request
leaves the log entry that makes only that reader's pages stale; `None` and `Refresh` requests, and writes outside a
declared request, still set it (every watched table). `canonical_item` is exempt in a `RecordedByService` request, as a
like or vote changes only counts a page does not hold. The next rebuild rebuilds every reader with opens in that same
run, and records the token as seen only after the run completes, so a write landing during the run is picked up by the
next one.

The response records the declared effect and only then marks it decided (`DeclaredWrites::markDecided()`), so a
write after the response (the rebuild that follows it) counts as `Undeclared` and sets the token. A request killed
before its response, by a PHP fatal or `max_execution_time`, or whose recording itself fails, records nothing for the
reader rows it committed: a shutdown hook, which the listener registers once per request that records for its caller
while the cache is on, sets the token instead (`ReaderWrites::settleUndecidedWrites()`, no database work), so the next
tick rebuilds every reader with opens.

`user_change` rows are pruned at 16 days (`UserChanges::RETENTION_SECONDS`), a day beyond the 15-day item
lifetime (`ListCachePool::LIFETIME_SECONDS`), so every stored page's stamp still has its changes. The filesystem
pool is pruned once a day, after the rebuild and only when its deadline has not passed; otherwise the next run
prunes it.

## Rebuilding

- **Worker:** `RebuildListPages` runs every minute (`ListCacheUpkeep::runTick()`): it prunes `user_change`, then
  rebuilds within a 50 s budget, then prunes the pool. A dirty reader gets only the pages that would miss
  (`rebuildStaleViews`); a new content token rebuilds every opened view of every reader with opens. The budget is
  checked before every view, so a reader it cut short, and every reader it did not reach, stays dirty for the
  next run.
- **After a write:** a declared write that left pages stale rebuilds only those pages for the caller after the
  response is sent, where `fastcgi_finish_request()` exists (time limit 300 s). A read-state change that only hides
  entries leaves no page stale and schedules nothing. A failed write that records for its caller marks the reader
  dirty and waits for the tick.
- **Strato:** the `listPages` sweep runs the same tick in the maintenance tick, after every sweep that writes what
  the pages show, against the tick's own deadline.
- **After a refresh:** a manual refresh whose last slice completes rebuilds all of that reader's opened views
  (`rebuildUser`) after the response is sent, where `fastcgi_finish_request()` exists (time limit 300 s). Elsewhere,
  and for slices that leave feeds due, it only marks the reader dirty. Until that rebuild lands, a slice that fetched
  or pruned has already made the reader's pages miss, so a list read in between is filled from the database.

A rebuild fills both orders of each view it rebuilds; a reader whose account is gone is forgotten instead. One
query per run finds which of its readers still have an account.
Deleting an account drops the reader's opens and pages.

## Cost

A hit costs one indexed `user_change` read (`idx_user_change_user`); a fill costs one for the stamp. Recording an
open rewrites the reader's opens at most hourly per view, and the `users` item at most hourly per reader, since a
repeat inside the hour changes nothing. A rebuild of N dirty readers costs one read per opened page and two builds
per view that missed, all views after a content write, and stops at its deadline: 50 s in the worker, the tick's
own deadline on Strato. A mute-exemption write adds one muted-entry lookup (for a Short, the reader's settings
too), and a read-state spread one copy-id select.

## Clearing and warming

`cache:clear` leaves the cache alone. `bin/console app:list-cache:warm` rebuilds every opened view of every reader
on the active store, and reports when the store is off or unreachable. `prod-start.sh` runs it after the
migrations and `deploy/strato/activate-release.sh` after the release flips, so a release that changes a list
row's JSON serves no old shape. A failed warm only warns.

## Turning it off

Set the store to Off. Every list is built from the database, and the rebuild and the warm do nothing. Writes still
record `user_change` rows, and the worker and the tick still prune them. Switching stores clears the old one.
