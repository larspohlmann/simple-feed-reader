# List cache on Symfony's cache component (#2808)

## Intent

Cache list pages on Strato too, where a tag list takes 1.5–2.3 s.
- About 1.0–1.2 s of that is spent on every request, even `/api/health`.
- The other 0.5–1.0 s is building the list. That is what the cache saves.

Today the list cache is ~830 lines written against `\Redis`, so it runs only where Redis is configured (the Docker stack). Move it onto `symfony/cache`, with the store chosen in the instance settings:
- **Filesystem**, for Strato;
- **Redis**, for ganesh and the Docker stack.

## Goals

- One list cache that runs on a `FilesystemAdapter` pool or a `RedisAdapter` pool, picked at runtime from the instance setting.
- On Strato, with Filesystem selected, a repeated list open answers from the cache.
- A mark-read writes nothing to the cache.
- `user_change` is general: it records what changed, and later caches can read it too.
- Strato rebuilds the cached lists in its cron tick, after that tick's ingestion.
- The `\Redis`-specific code in `Service/Library/ListCache` is gone.

## Non-goals

- Which writes invalidate which views, targeted per-view rebuilds, and rebuilding straight after ingestion on Docker. All of that is #2807, which builds on this.
- The ~1 s fixed cost of every request on Strato.

## Anti-goals: a failure even if it works

- **Serving a page that misses a write the reader made.** Today's `WATCH`/`INCR` guard prevents this, and the new design must keep that guarantee.
- **A cache failure that fails a request or a command.** An unreachable Redis or an unwritable directory degrades to the database.
- **Any `flock`.** On Strato a lock takes about 30 s (measured 2026-10-29). This rules out `$pool->get($key, $callback)`, whose stampede protection locks through `LockRegistry`.

## Constraints

- **The cache stays a decorator** around `EntryListPagesInterface` (`CachedEntryListPages`). With the cache off, the plain service runs.
- **Strato serves requests from more than one host** (`swh-live-web56` and `web60` this week, plus three shell hosts), all sharing network storage.
  - A file renamed into place on one host may show up late on another, and appends from several hosts corrupt each other.
  - Nothing whose correctness depends on read-after-write may live in files.
- **Strato has no worker.** Background work runs as `MaintenanceSweepInterface` sweeps inside `POST /maintenance/tick`, after its refresh.
- **Strato's web PHP is cgi-fcgi, with no `fastcgi_finish_request()`.** `kernel.terminate` work there runs while the client still waits.
- **Pages keep the release fingerprint in their key** (`ListCacheReleasePass`).
- **The debug headers keep working:** `X-List-Source`, `X-List-Built-At` and `X-List-Written-At`.

## Approaches considered

1. **Keep the Redis code and add a hand-written file store behind our own interface.** That means two stores to maintain. Rejected.
2. **Everything in Symfony cache pools, with per-user version tokens in the page key.** Rejected after the builder check:
   - The cache API has no compare-and-set, so two overlapping read-state writes by one reader can drop one of the changes.
   - On Strato a token file can be read late from another host.
   - Every mark-read would also have to rewrite all of the reader's pages.
3. **Symfony cache pools for pages and bookkeeping, plus a general database log of reader changes, `user_change` (chosen).** Its auto-increment id is an atomic, ordered version shared by every host, and read-state changes are applied when a page is read. The log records what changed, not what a cache should do, so later caches can use it too.

## Framework check

**Installed:**
- `symfony/cache` 8.1 is the core of this design: `FilesystemAdapter` and `RedisAdapter` pools, and `prune()` (`PruneableInterface`) for the daily filesystem cleanup, so no cleanup of our own.
- `DoctrineDbalAdapter` (in `symfony/cache`, on the installed `doctrine/dbal`) is **open for Lars**. It is a third store for `listCacheStore`, or a replacement for Filesystem on Strato. It keeps pool items in a database table that every Strato host reads consistently, which removes the late-file and append hazards of the network storage. Its table joins the schema through `DoctrineDbalCacheAdapterSchemaListener`, so a migration creates it on MySQL and SQLite. The cost is a blob read per cache hit and a write per rebuild on Strato's database. `user_change` stays either way: it is the compare-and-set the cache API lacks, and it makes patching on read possible.
- `TagAwareAdapter` (`invalidateTags()`) does not fit. It evicts, a mark-read has to patch, and its tag versions are the per-user tokens rejected in approach 2.
- `get($key, $callback)` and probabilistic early expiration are ruled out: its stampede lock goes through `LockRegistry`'s `flock` (anti-goals).
- `symfony/lock` is not needed: every save is safe in any order, so nothing takes a lock.
- `symfony/messenger` and `symfony/scheduler` already run `RebuildListPages` through `WorkerSchedule`; that stays.
- `symfony/uid` supplies the random `content` token. `symfony/clock` supplies the times.
- HTTP validation (`Response::setEtag()` and `isNotModified()` in `http-foundation`) is complementary and not this issue. An ETag built from the stamp, the content token and the release would let a client that already has the page get a 304 without a build. The iOS client's `URLCache` honours it too.

**Not installed:**
- `FOSHttpCacheBundle` was checked. It invalidates reverse proxies, and neither Strato nor ganesh has one.
- APCu (`ApcuAdapter`) does not fit. Its memory is per host and per process pool, and Strato serves from several hosts.
- No other bundle covers a per-reader page cache with patching on read.

## Design

### Store selection

- **The setting.** `InstanceSetting.listCacheEnabled` (bool, default `true`, #2790) becomes `listCacheStore`, an enum `off | filesystem | redis`.
  - The default is `redis`, which keeps today's "on".
  - The migration maps `true` to `redis` and `false` to `off`, on MySQL and SQLite.
- **What is offered.**
  - `redis` is offered only when Redis is configured (`RedisConnectionFactory::isConfigured()`). Stored but not offered, it counts as off.
  - The admin UI lists the offered stores, and shows such a setting as Off.
  - Lars switches Strato to Filesystem in the UI.
- **The pools.** `cache.yaml` gains:
  - `list_cache.filesystem` (`cache.adapter.filesystem`). It lives in the existing `CACHE_DIRECTORY`, which Strato and Docker prod already keep across deploys and which already carries `TEST_TOKEN`.
  - `list_cache.redis` (`cache.adapter.redis`), on the existing Redis DSN with a short connect and read timeout.
- **Choosing at runtime.** One service resolves the active pool from the setting, memoised per request. Every list-cache service depends on it, never on a concrete pool.
- **Switching.** A change clears the pool that was in use (`ListCacheSwitched`, as today).
- **`cache:clear` no longer touches the list cache.** `ListCacheClearer` loses its `kernel.cache_clearer` role: release-keyed pages make it unnecessary, and reading the setting there would break a deploy whose migration hasn't run yet.
- **Errors.** The adapters swallow backend failures and log them; a read becomes a miss and a save returns `false`. A failed save, or a Redis that won't connect, marks the store down for the rest of the process (`ResetInterface`). After that the process builds from the database without trying again. Each process pays at most one short timeout.

### Freshness: the user change log

A new general table, `user_change` (entity `UserChange`), has one row per write by a reader that any cache might have to reflect. It records **what changed**, never what a cache should do about it; each cache decides that for itself. This cache is its first consumer.

| Column | Holds |
|---|---|
| `id` | auto-increment, the version every cache stamps with |
| `user_id` | the reader; deleted with the user |
| `kind` | enum `UserChangeKind`: what changed |
| `subject_id` | the object it's about, e.g. the entry id; null when the change has no single subject |
| `payload` | JSON with the kind's details, e.g. `{"hidden": true, "viewed": null}` for `EntryState` |
| `created_at` | for pruning |

It has indexes on `(user_id, id)` and `(user_id, kind, id)`.

**Kinds for now:**
- `EntryState`: the hidden and viewed state of one entry.
- `Unclassified`: any other write by the reader.

#2807 splits `Unclassified` into real kinds (`Subscriptions`, `Tags`, `MutedTerms`, `Preferences`, …), and a write route declares which kind it records.

**The module** is `Service/Foundation/UserChanges`, so any module can depend on it without a cycle. Its service:
- records changes: `recordEntryStates()`, `recordUnclassified()`;
- reads them: `findLatestId(userId)` and `findSince(userId, afterId)`, which return typed models, never raw JSON;
- prunes: `pruneOlderThan()`.

The queries go in `UserChangeRepository`. The retention is one named constant, and it must cover the longest-lived cached object of any consumer.

**Writing.** `ListCacheInvalidationListener` keeps its classification, but now records changes instead of touching the cache:
- a read-state write records one `EntryState` change per entry;
- every other handled write records one `Unclassified` change.

The reader's own change is already committed when the listener runs, so a change row always comes after the database change it describes.

**The stamp.** A page carries `findLatestId()` for its reader, read **before** the page is built. A reader with no rows has stamp 0.

**Reading a cached page:**
1. Load `findSince()` for the reader and the page's stamp. That's an indexed read, usually empty.
2. **No changes:** serve the page as stored (`X-List-Source: cache`).
3. **Any change other than `EntryState`:** miss.
4. **Only `EntryState` changes:** apply them in id order with `ListPagePatch::withReadStates`, and serve the result (`X-List-Source: cache-patched`, a new value).
   - If the patch can't apply (an entry becomes unread in an Unread view, and its row isn't on the page), it's a miss, as today.
   - The patched page isn't saved back. The next rebuild stamps a fresh one.

**Filling and rebuilding.** Read the stamp, build the page, and save it with the stamp. Every save is safe in any order and from any host:
- a stored page always reflects the database at its stamp or later;
- on read, everything recorded after the stamp is applied again in order;
- applying a read state that is already in the page gives the same page.

An old fill that overwrites a newer page only means more rows to apply. A late file on another Strato host only means a longer delta.

**Pruning.** A page lives at most 15 days. Every change with an id above a live page's stamp was recorded after that page was built, so it is younger than the page. The tick therefore deletes changes older than 16 days, and no live page can lose a row it needs. Rebuilds re-stamp the pages that are in use, which keeps deltas short.

**Left out for now:** changes not tied to a reader, such as ingestion. The list cache handles those with its content marker. A cache of shared objects can add a nullable `user_id` when it exists.

### Bookkeeping in the cache

| Item | Holds | What a lost update costs |
|---|---|---|
| `u:{user}:opens` | view key → last open; the newest 40, opens older than 14 days dropped | that view isn't pre-built; it fills on its next open |
| `users` | user id → last open | content rebuilds skip that reader until their next open re-registers them, within the hour |
| `dirty` | user ids to rebuild, set by the listener after each write | warmth only; `user_change` keeps reads correct |
| `content` | a random token, stored by every watched content write (`ListContentWrites`) | none: the last write wins, and it always differs from `content-seen` |
| `content-seen` | the content token the last content rebuild handled | none |

Each item is read, modified and saved whole. To keep writes down on Strato's storage, `opens` and `users` are rewritten only when the entry is new or more than an hour old.

### The page value

A page item stores the page JSON, its stamp, its build time and its write time, with a 15-day TTL. The header times come from that value.

### Rebuilding

- **The rebuilder** rebuilds every opened view of a reader, in place, with fresh stamps. A run rebuilds the dirty readers, plus every reader in `users` when `content` ≠ `content-seen`. It records `content-seen` only after all of them are done.
- **A time budget** limits each run. It stops between readers when the budget runs out, and the rest stay dirty for the next run.
- **Docker:** the one-minute `RebuildListPages` worker message stays.
- **Strato:** a new `ListPagesTickSweep` runs **last** among the sweeps, because other sweeps also write watched tables. It works within the tick's deadline. The tick also prunes `user_change`, and the filesystem pool once a day.
- **After a completed manual refresh** (`onTerminate`, #2803): it rebuilds after the response only where the response can be finished first (`fastcgi_finish_request()` exists). Elsewhere it just marks the reader dirty.

### What goes away

- `ListCacheConnection`'s `\Redis` handling;
- every `\Redis` call in `ListPageStore`, `ListOpens` and `ListCacheMarks`;
- the generation counter, `WATCH`/`MULTI`, the key scanning and the patching of stored pages;
- `ListCacheSelector`'s Redis check.

`RedisConnectionFactory` stays for the "is Redis configured" check and the DSN.

### Settings UI and texts

The admin switch becomes a choice of the offered stores: Off, Filesystem, and Redis where available. The texts in en/de/fr/es keep the "experimental" note. `docs/list-cache.md` is rewritten.

### Tests

- The store-level behaviour (pages, opens, marks, rebuild) runs as one contract against both pools: Filesystem everywhere, Redis where the test Redis is reachable, as today.
- Freshness gets a test for each of these, each failing without `user_change`:
  - a fill that started before a read-state write;
  - a fill that started before an evicting write;
  - two overlapping read-state writes;
  - mark-unread in an Unread view;
  - an old fill overwriting a newer page.
- Pruning is tested against the page lifetime.
- `ListContentWritesTest`'s table contract stays.

## Left to the builder

- Class and service names, and how the pool selection service is shaped, within the role-folder and naming rules in CLAUDE.md.
- Whether `opens`, `users` and `dirty` keep their own classes.
- The rebuild's time budget, read from the sweep deadline.
- The Redis timeout values.
- How "marks the store down" is detected from the adapters' return values.
