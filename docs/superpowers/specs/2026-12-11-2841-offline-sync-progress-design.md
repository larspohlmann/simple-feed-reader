# #2841 Offline sync: progress, ETA, foreground notice, own budgets, smaller image caches

## Intent

On Lars's iPhone (home-screen app, Automatic) the Offline settings showed no sign of a sync and
**Sync now** stayed greyed out. The sync was running. It paced itself to 30 reader extractions per
5 minutes, so 124 kept articles took about 20 minutes, and iOS suspends the app (and the sync) in
the background. Lars wants the settings to show that a sync runs, how far it is and when it ends,
to say that it needs the app in the foreground, the sync to be fast, and smaller image caches
because the phone has little space.

## Goals

- **Progress tile (mockup B).** While a pass runs, a full-width tile sits first in the `.tiles`
  grid of the "On this device" section, styled like the image-space tile:
  - value: `30 of 122` with the small unit `articles`, or `140 of 380` with `images`;
  - a `meter` bar at done/total;
  - a line below: `About 2 min left · keep the app open, syncing pauses in the background`. While
    the sync waits on a `429`, the time part reads `waiting, continues in 2 min`. With no estimate yet
    (fewer than two finished requests in the phase) the time part is left out;
  - the row description reads `Syncing now…` during a pass (otherwise "Last sync …" / "Not synced
    yet" as today); **Sync now** stays disabled during a pass, as today.
  - The tile disappears when the pass ends. The existing "Downloading N images…" hint goes: the tile
    replaces it.
- **Phases** *(my call, after the builder check)*. The pass keeps its order: membership, bodies,
  reader articles, images. Bodies first stays, since it makes every kept entry readable offline
  early. Each of the three fetch phases has its own count and its own rate:
  - **texts:** entries whose body is not stored yet;
  - **articles:** entries that will ask the reader endpoint (URL, not a post, not current, not known
    unextractable);
  - **images:** missing image URLs (what `countMissing` counts today).

  The tile's unit reads `texts`, `articles` or `images`. A phase with nothing to do is skipped
  without showing. During membership the tile is hidden and only the row reads `Syncing now…`, so no
  empty bar shows.
- **ETA** *(my call)*. Remaining requests in this phase × the average duration of the requests
  finished in it, plus the phases still to come at their size × the last measured rate of that kind
  (none measured: left out), plus any `Retry-After` wait still to run. Shown in whole minutes,
  `under 1 min` below one. In the images phase the remaining count is capped by what still fits:
  `min(missing, free room ÷ average stored image size)`. The cap usually stops downloads before
  every missing image is fetched; the tile then vanishes with the pass, and the space tile shows
  the cache full.
- **Own budgets.** The sync's reader and image-proxy requests carry `?for=offline`. The server
  spends new per-user limiters on them: `offline_reader` 300 per 5 min and `offline_image_proxy`
  1500 per 5 min, sliding window like the others. Requests without the parameter spend `reader` and
  `image_proxy` as today. Any other value of `for` is a `400`.
- **Client pacing.** `READER_PER_WINDOW` = 300 and `IMAGES_PER_WINDOW` = 1500, matching the new
  budgets. A `429` on a sync request makes the pass wait `Retry-After` seconds and retry that
  request, as often as it takes, unless the pass is interrupted (out of Automatic, unreachable,
  other account) *(my call)*. The progress shows the wait.
- `for` that is not `offline` answers `400` (`MapQueryParameter` with a 400 validation status, not
  its default 404).
- **Image cache sizes:** None, 10 MB, 25 MB, 50 MB, 100 MB (default), 300 MB. "None" (stored as
  `0`) syncs no images and, like any lowered cap, evicts the stored ones at once. The "Download
  images" switch stays: it pauses downloads and keeps what is stored. With None the space tile
  shows `0 MB` and an empty meter (no division by zero).
- All new text in en, de, fr, es.

## Non-goals

- No background sync (iOS gives a home-screen app none); the notice is the answer.
- No server-side extraction cache.
- No change to the interactive reader's or image proxy's own budgets.

## Anti-goals

- The user's own reading must never be slowed or refused because a sync ran.
- No progress that lies: no ETA before there is a measured rate, no bar that jumps backwards
  within a phase.

## Constraints

- iOS client stays viable: `for=offline` is a plain query parameter; `429` answers stay
  `application/problem+json` with `Retry-After`.
- The limiter key is the verified user id (`RateLimitGuard::enforceForUser`).
- Ownership is checked before any limiter, as today.
- Lars's mockup B is the spec for the tile; sign-off on a real render, phone and desktop.

## Approaches

1. Copy articles from the phone's reader cache (`sfr-reader`) instead of fetching. Free, but only
   helps for opened articles.
2. Let the sync use more of the shared 60/300 budgets, with interactive reading first. Up to twice
   as fast; needs the sync to yield to reading.
3. **Picked by Lars:** the sync gets its own, larger per-user budgets. Fastest; the cost is more
   outbound fetches from the server while a sync runs, one at a time. Lars picked 300 and 1500 per
   5 minutes, above what a serial sync (about one request per second on Strato) reaches, so it is
   never paced in practice and still has a ceiling against abuse.

Progress layout: A (progress in the row description plus a bar and note) or **B (a progress tile,
picked by Lars)**. "None" overlapping the switch: Lars chose to keep both.

## Framework check

**Installed:** `symfony/rate_limiter` named limiters with `RateLimitGuard` and the existing
`RateLimitProblems` mapping (`429` + `Retry-After`) carry the new budgets; `#[MapQueryParameter]`
reads `for`. On the client, RxJS `firstValueFrom` and the existing `PacedQueue` stay; Angular's
`HttpClient` has no `Retry-After` handling, so the sync reads the header itself.
**Not installed:** nothing applies; the ETA is a few lines of arithmetic.

## Left to the builder

- Where the progress state lives (a signal on `OfflineSync` fed by `ImageDownload` for the image
  phase is the obvious home) and its exact shape.
- How `for=offline` reaches the two controllers (an enum query parameter is the expected form) and
  which limiter `ImageProxyController` and `EntryReaderController` pick.
- i18n key names and plural handling, following `pluralKey`.
