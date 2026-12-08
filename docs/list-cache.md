# The list cache

With Redis on (`REDIS_URL` set), the list cache (experimental) serves the first page of each main entry list a
reader opened in the last 14 days straight from Redis, byte for byte the page the database would build. The code
lives in `backend/src/Service/Library/ListCache/`.

## What is cached, and when it is not

Only the first page at the full limit: no cursor, `limit=100`, view `all` or `unread`, optionally scoped to one
subscription, tag, group or network. Every other request (a deeper page, a smaller limit, Favorites, Kept, a
label, search, the muted list, For you) is built from the database and never touches Redis. Without Redis, or
while it is unreachable, every list is built from the database; Redis never fails a request or a command.

## Key layout

Every key starts with `list-cache:` (`list-cache-test<TEST_TOKEN>:` in the test env). Page keys then carry the
release, a fingerprint of `src/`, `config/services.yaml` and the installed packages taken when the container
compiles (`ListCacheReleasePass`), so a new release never reads a page an older one stored, even when a deploy
skips the warm. The other keys carry no release, so the readers' opens survive a deploy.

| Key | Holds |
|---|---|
| `{release}:u:{user}:p:{view}\|{order}` | a page's JSON, for 15 days; `{view}` is e.g. `v=unread;s=;t=;g=;n=`, `{order}` is `desc` or `asc` |
| `u:{user}:gen` | the reader's generation counter; it has no TTL |
| `u:{user}:opens` | the views a reader opened, scored by when: the newest 40; older ones, and opens older than 14 days, drop with their pages |
| `users` | every reader with an open, scored by when |
| `dirty` | readers whose pages the worker rebuilds next |
| `content` | the "content changed" flag |

A reader's pages are found by `SCAN`ning `{release}:u:{user}:p:*`, not through an index set: Valkey runs
`allkeys-lru`, and an evicted index would leave a stale page unpatched. Under memory pressure LRU may still drop
the `content` flag or the `dirty` set; that only delays a rebuild until the next watched write.

## Freshness

1. **The reader's own writes.** After a request that changes the caller's state, a response listener
   (`ListCacheInvalidationListener`) patches the read state into their pages or evicts them, and marks the
   reader dirty. A manual refresh is the exception: its slices that leave feeds due only mark the reader dirty,
   and the slice that completes the run rebuilds every view they opened once its response is sent
   (`kernel.terminate`, with its own time limit), so the other lists are warm within seconds (#2801, #2803).
2. **Content writes.** A DBAL middleware raises the `content` flag after every committed write to a table a
   page reads (`ListContentWrites::WATCHED_TABLES`). A rolled-back write raises nothing.
3. **The worker.** Once a minute `RebuildListPages` takes the flag (marking every reader with opens dirty) and
   then rebuilds both orders of every opened view for up to 20 dirty readers; the rest wait for the next tick.

**The generation guard.** Every patch or eviction, and every view dropped from the opens, bumps the reader's
generation. A web fill reads it first and saves only if it is unchanged, so a build that started before a write
never overwrites the newer state. A worker rebuild reads the opens, then bumps the generation before any build and
saves under the new value, so a web fill already in flight cannot overwrite the rebuild.

**Deleted accounts.** Deleting an account, one's own or as an admin, drops that reader's pages and opens.

## Cost

While a reader is active, the worker rebuilds their opened views at most once a minute: one page build per
opened view and order, for at most 40 views. A content write anywhere marks every reader with opens dirty, and the
worker rebuilds at most 20 readers a tick, so with N active readers above 20 each is refreshed about every N/20
minutes. A reader's own write `SCAN`s the Redis keyspace in batches of 1000 to find their pages, one round trip per
batch, so its cost grows with every key the instance's Redis holds.
With Redis configured, each request that reads or writes the cache reads the instance-settings row once (memoised
for the request), so the switch takes effect without a restart.

## Clearing it

`bin/console cache:clear` drops every page of every release (`ListCacheClearer`); `bin/console app:list-cache:warm` drops them and
rebuilds every opened view at once. `prod-start.sh` runs the warm after the migrations, so a deploy that changes
a list row's JSON serves no old shape. Opens survive both, so the readers' views come back warm.

## Turning it off

An admin can switch the cache off under "Cache list views in Redis (experimental)" in the instance settings; the
row shows only when `REDIS_URL` is set. Off, every list is built from the database: the cache wrapper passes
through, a reader's own writes leave Redis alone, and the worker rebuild and `app:list-cache:warm` do nothing
(the content-write flag may still be raised, harmlessly). Every change of the setting flushes the cached pages.
After turning it on, lists start cold and the worker warms the views readers open.
