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

The `user_change` table is a per-reader log. A request that writes the caller's state appends to it
(`ListCacheInvalidationListener` through `ReaderWrites`): a single or batch read-state change records the entries'
`isHidden`/`isViewed`; any other successful write records one unclassified change and marks the reader dirty.
The first open of a view marks the reader dirty too.

A fill reads the reader's latest change id, the stamp, before it builds, and stores it with the page. A read
fetches the changes after the stamp, in id order:

- none: the page is served as stored (`cache`);
- only read-state changes: the page is patched with the latest flags per entry and served (`cache-patched`),
  hiding rows that became read in an unread view;
- anything else, a read-state change that carries no flag, a page that fails to parse or is no JSON object, or an
  unread view that gains an entry not on the page: a miss, and the request fills the page from the database.

Every save is safe in any order, because a page is correct as of its stamp and a read applies all that came after.
A fill that started before a write, or a rebuild that finishes late, can only store an older stamp. A rebuild
reads the stamp once per reader, before that reader's first build, and stores it with every page it fills.

Content written to a table a page reads (`ListContentWrites::WATCHED_TABLES`, observed by a DBAL middleware) sets
a new `content` token. The next rebuild rebuilds every reader with opens in that same run, and records the token
as seen only after the run completes, so a write landing during the run is picked up by the next one.

`user_change` rows are pruned at 16 days (`UserChanges::RETENTION_SECONDS`), a day beyond the 15-day item
lifetime (`ListCachePool::LIFETIME_SECONDS`), so every stored page's stamp still has its changes. The filesystem
pool is pruned once a day, after the rebuild and only when its deadline has not passed; otherwise the next run
prunes it.

## Rebuilding

- **Worker:** `RebuildListPages` runs every minute (`ListCacheUpkeep::runTick()`): it prunes `user_change`, then
  rebuilds the dirty readers within a 50 s budget, then prunes the pool. The budget is checked before every view, so a reader it cut short, and every reader it did not
  reach, stays dirty for the next run.
- **Strato:** the `listPages` sweep runs the same tick last in the maintenance tick, because the sweeps before it
  write what the pages show, against the tick's own deadline.
- **After a refresh:** a manual refresh whose last slice completes rebuilds that reader's opened views after the
  response is sent, where `fastcgi_finish_request()` exists (time limit 300 s). Elsewhere, and for slices that
  leave feeds due, it only marks the reader dirty.

A rebuild fills both orders of every opened view; a reader whose account is gone is forgotten instead. One
query per run finds which of its readers still have an account.
Deleting an account drops the reader's opens and pages.

## Cost

A hit costs one indexed `user_change` read (`idx_user_change_user`); a fill costs one for the stamp. Recording an
open rewrites the reader's opens at most hourly per view, and the `users` item at most hourly per reader, since a
repeat inside the hour changes nothing. A rebuild of N dirty readers costs two builds per opened view and stops at
its deadline: 50 s in the worker, the tick's own deadline on Strato.

## Clearing and warming

`cache:clear` leaves the cache alone. `bin/console app:list-cache:warm` rebuilds every opened view of every reader
on the active store, and reports when the store is off or unreachable. `prod-start.sh` runs it after the
migrations and `deploy/strato/activate-release.sh` after the release flips, so a release that changes a list
row's JSON serves no old shape. A failed warm only warns.

## Turning it off

Set the store to Off. Every list is built from the database, and the rebuild and the warm do nothing. Writes still
record `user_change` rows, and the worker and the tick still prune them. Switching stores clears the old one.
