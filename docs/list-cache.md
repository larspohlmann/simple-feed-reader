# The list cache

With Redis on (`REDIS_URL` set), the first page of each main entry list a reader opened in the last 14 days
comes straight from Redis, byte for byte the page the database would build. The code lives in
`backend/src/Service/Library/ListCache/`.

## What is cached, and when it is not

Only the first page at the full limit: no cursor, `limit=100`, view `all` or `unread`, optionally scoped to one
subscription, tag, group or network. Every other request (a deeper page, a smaller limit, Favorites, Kept, a
label, search, the muted list, For you) is built from the database and never touches Redis. Without Redis, or
while it is unreachable, every list is built from the database; Redis never fails a request or a command.

## Key layout

Every key starts with `list-cache:` (`list-cache-test<TEST_TOKEN>:` in the test env).

| Key | Holds |
|---|---|
| `u:{user}:p:{view}\|{order}` | a page's JSON, for 15 days; `{view}` is e.g. `v=unread;s=;t=;g=;n=`, `{order}` is `desc` or `asc` |
| `u:{user}:pages` | the page keys a reader has stored |
| `u:{user}:gen` | the reader's generation counter |
| `u:{user}:opens` | the views a reader opened, scored by when; opens older than 14 days drop with their pages |
| `users` | every reader with an open, scored by when |
| `dirty` | readers whose pages the worker rebuilds next |
| `content` | the "content changed" flag |

## Freshness

1. **The reader's own writes.** After a request that changes the caller's state, a response listener
   (`ListCacheInvalidationListener`) patches the read state into their pages or evicts them, and marks the
   reader dirty.
2. **Content writes.** A DBAL middleware raises the `content` flag after every committed write to a table a
   page reads (`ListContentWrites::WATCHED_TABLES`). A rolled-back write raises nothing.
3. **The worker.** Once a minute `RebuildListPages` takes the flag (marking every reader with opens dirty) and
   then rebuilds both orders of every opened view for up to 20 dirty readers; the rest wait for the next tick.

**The generation guard.** Every patch or eviction bumps the reader's generation. A build reads it first and saves
only if it is unchanged, so a build that started before a write never overwrites the newer state.

## Cost

While a reader is active, the worker rebuilds their opened views at most once a minute: one page build per
opened view and order. A content write anywhere marks every reader with opens dirty, so on a busy install each
active reader costs one rebuild a minute.

## Clearing it

`bin/console cache:clear` drops every page (`ListCacheClearer`); `bin/console app:list-cache:warm` drops them and
rebuilds every opened view at once. `prod-start.sh` runs the warm after the migrations, so a deploy that changes
a list row's JSON serves no old shape. Opens survive both, so the readers' views come back warm.
