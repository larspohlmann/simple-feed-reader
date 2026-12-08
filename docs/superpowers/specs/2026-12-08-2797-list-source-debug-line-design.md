# Debug line: where a list came from (#2797)

## Intent

The Redis list cache (#2776) is experimental. Lars wants to see, on the list itself, whether what he is
looking at came from the cache or the database, and how old a cached page is — so he can tell a stale
list from a slow one, and a slow server from a slow connection, without reading logs. It is a diagnostic, switched on deliberately and off by
default.

## Goals

- An admin setting **Show debug information** with three values: **off** (default), **admins only**,
  **everyone**. Instance-wide, stored with the other instance settings, its own control in admin
  settings next to the list-cache switch.
- While the setting covers an account (admins only → accounts with `ROLE_ADMIN`; everyone → every
  account), every entry list opens with one line above its first entry naming the source:

  | Source | Line |
  |---|---|
  | Cache hit | `cache · built 08:41 · last written 08:43` |
  | Miss, built from the database and stored | `database · cached now` |
  | Miss, built from the database, but a write landed during the build so it was not stored | `database · not cached this time` |
  | A list the cache never serves (any page after the first, muted-only, label lists, For you) | `database · this list isn't cached` |
  | Cache switched off, Redis not configured, or Redis unreachable (also when it fails mid-request) | `database · cache off` |

- **Built** — when the page's content was last taken from the database: a worker rebuild or a request
  that filled an empty slot. Patching a page in place does not move it.
- **Last written** — the last write of the page of any kind, patches included.
- Every line ends with two response times: **server** (PHP's time for this request) and **total**
  (the app's stopwatch from sending the request to having the response), e.g.
  `cache · built 08:41 · last written 08:43 · 6 ms server · 84 ms total`. The gap tells a slow server
  from a slow connection.

## Non-goals

- No timing beyond the two response times (no per-query breakdown).
- No debug information anywhere but entry lists (no article, settings or story pages).
- No per-user opt-in; the admin setting alone decides.
- The line carries no controls (no "rebuild now", no toggle).

## Anti-goals

- Nothing changes for an account the setting does not cover: no line, no headers, no extra Redis reads.
- The cached page body is never altered for debugging; the bytes the cache stores and serves stay the
  list's own JSON.
- The line must not move scroll restoration, the reserved header height (#419), or what a tile shows.

## Constraints

- Keep a native Swift iOS client viable (architecture §6): the information is plain HTTP, no
  browser-only input.
- Caches are decorators: the plain database path stays ignorant of the cache; the source is reported
  by whichever implementation answered.
- Same-origin API; no CORS layer to expose headers through.
- "List view" includes magazine: list, boxed and airy magazine, desktop and phone.
- Copy goes through i18n (en, de, fr, es); the times are shown in the reader's locale and time zone.

## Approaches

1. **Response headers on `GET /api/entries` — chosen.** When the setting covers the account the
   response carries `X-List-Source` (`cache`, `database-cached`, `database-uncached`,
   `database-cache-off`) and, on a cache hit, `X-List-Built-At` and `X-List-Written-At` (ISO 8601 UTC).
   The app shows the line whenever `X-List-Source` is present, so it needs no separate flag. The server
   time travels in the standard `Server-Timing` header (`app;dur=<ms>`), sent to covered accounts only. Cached
   bytes untouched; extra Redis reads only for covered accounts; an iOS client reads headers the same way.
2. A `debug` field in the list JSON — rejected: every hit would be decoded and re-encoded on the very
   path being measured, and the list's shape would carry debug data every consumer reads.
3. A separate "cache info" request after each list — rejected: an extra round trip, and a rebuild
   landing between the two requests would make the line describe a page the user was not served.

## Decided

- Three-valued setting, default off, admins only means `ROLE_ADMIN`.
- Header names and values as above; no headers for an uncovered account.
- **Built at** is stored by the cache when it saves a page from a database build (worker rebuild or
  web fill), beside the page, with the page's expiry, in the same Redis transaction. Patches leave it.
- **Last written** is derived from the page's remaining expiry (`now − (TTL_SECONDS − remaining TTL)`),
  as every page write sets the full expiry.
- The line: a full-width, small, muted single line inside the list's scrolling content, above the first
  entry (above the first magazine row in magazine layouts), not part of the header. It scrolls away with
  the rows. On a phone it may wrap.
- On a cache-miss the line reads `database · cached now` with no built/written times.
- Server time: from the kernel receiving the request to the response leaving the controller, in
  `Server-Timing: app;dur=<ms>`. Total time: measured by the app around the list request. Both whole
  milliseconds.
- Values of `X-List-Source`: `cache`, `database-cached`, `database-not-stored`, `database-uncached`,
  `database-cache-off`.

### Calls made after the builder check (correct any)

- The store reports whether a fill was saved; a skipped save (a write landed during the build) is
  `database-not-stored`, so the line never claims a page was cached when it was not.
- A Redis failure during the request (the connection's fallback path) reports `database-cache-off`.
- Built-at is a sibling key per page, never a field inside the page value (the cached bytes stay the
  list's own JSON). Every path that writes a page keeps it in step: a fill or rebuild sets it, a patch
  leaves its value but renews its expiry with the page's, every eviction, flush and clear deletes it. A
  page without one (saved before this change, or out of step) shows `built —`.
- The setting is read through the instance-settings service the list-cache switch already uses; it is
  not sent to the frontend, which goes by the headers alone.
- The line is replaced by every first-page response of the list on screen (opening, reload,
  pull-to-refresh); later-page responses and superseded requests leave it alone. The list endpoint has
  no conditional-response layer, so a response always carries its headers.
- The line follows the list's first page; loading later pages does not change it.

## Left to the builder

- How the source travels from the cache decorator to the controller (a small result value instead of a
  bare JSON string is the obvious shape), and how the plain implementation reports `database-cache-off`
  versus the decorator's `database-uncached`.
- How the built-at companion is keyed and read, and the handling of a page saved before this change
  (no built-at: show `built —` rather than guess).
- Which existing admin-settings control pattern the three-way choice uses.
- Where the frontend reads the headers (the list loader) and how the line is placed so scroll
  restoration anchors on the first entry, not on the line.
- The exact time format (time only today, date and time otherwise is a sensible default).
