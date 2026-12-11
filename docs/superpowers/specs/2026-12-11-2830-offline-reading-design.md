# Offline reading for Kept (#2830)

## Intent

Lars reads on flights and in the U-Bahn, where the connection is gone or drops without
warning. In those moments he wants to **read** his Kept articles, with their images, and
do nothing else. Favorites are not part of it (Lars, 2026-12-11). A U-Bahn tunnel gives no
warning, so the copies must already be on the device: no "prepare for offline" step before reading.

Success: open the app with no network (installed to the iPhone home screen, or a browser tab
that loaded it before) and read any Kept article in full, its images included
when he had image downloads on.

## Goals

- The app starts with no network.
- Every Kept article (all labels) has a local copy of its full text, synced in the background whenever the app runs online.
- Images of those articles are stored locally when the user has switched **Download images**
  on, up to a 300 MB cap.
- Stored images are shown **online too**, so an expensive connection costs nothing for those
  articles.
- Offline, the app says so and greys out what it cannot do.

## Non-goals

- Acting offline: no marking read, keeping, favouriting, labelling, liking or sharing, and
  no queue of actions to sync later. Offline is read-only.
- Audio and video offline. Players show "needs a connection"; the post's text and images still
  show.
- Offline copies of any other list (Favorites, All items, Unread, saved searches, For you, Trending,
  feeds, tags, networks).
- Background sync while the app is closed (Safari has no Background Sync API).

## Anti-goals

- **An offline copy that disappears on its own.** Nothing still Kept is
  evicted, except images beyond the cap (text stays).
- **A switch that destroys data.** Turning **Download images** off stops downloads; it never
  deletes. Deleting is a separate, explicit button.
- **Downloads behind the user's back over an expensive connection.** Image downloads run only
  while the switch is on, and it is off by default.
- **Offline mode flickering on for a short dropout.** A U-Bahn gap of a few seconds must not
  switch the app's UI into offline mode (Lars, 2026-12-11).
- **The app moving you somewhere on its own.** Starting or going offline never navigates
  (Lars, 2026-12-11).
- A service worker that strands users on an old build or breaks the boot and navigation
  watchdogs (#280/#282/#285).

## Constraints

- Strato data (2026-12-11): one account with marks; **124 Kept** (276 Favorites, not in
  scope). Across Kept and Favorites together: oldest from March 2023, ~84% with a lead image,
  ~1 `<img>` per article in feed HTML (more in extracted text), ~5.5 KB of text each.
  Estimated image volume for Kept: 35–85 MB. The 300 MB cap leaves room for the list to grow
  and protects a small device.
- Article images are cross-origin. Page script cannot read their bytes, so stored copies come
  through the app's own `/api/image-proxy`, which is rate-limited per user
  (`image_proxy`: 300 per 5 minutes, sliding window) and shared with the proxy's existing
  role as fallback for images that fail to load (#475).
- Safari on iOS exposes no connection type (no Network Information API), so the app cannot
  tell Wi-Fi from mobile data. The user decides with the switch.
- Safari may clear a site's storage after a period of disuse; a home-screen web app is
  exempt. The app asks for persistent storage (`navigator.storage.persist()`).
- Service workers need a secure context: HTTPS or localhost. Plain-http tailnet access gets
  no offline support.
- Multi-user: the offline store belongs to one user. It is wiped on an **explicit sign-out** or
  when a **different user** signs in on the same browser, and **kept when the session expires**
  (a 401 clearing the token; JWTs live 7 days). Lars decided this on 2026-12-11: an expiry
  must not cost a re-download of the whole library. Hooking the wipe into `onIdentityChange`, which
  treats expiry like logout, would break this.
- Strato serves the app under the `/reader/` subpath; Docker at the root. Scope and paths
  must follow `<base href>`.
- iOS-client constraint (CLAUDE.md): no backend change is browser-coupled. This design adds no
  endpoint; a native client would build its own offline store.

## Approaches

**A. Angular's service worker for the app shell; the app keeps its own offline library
(chosen).** `@angular/service-worker` caches only the built app. A sync service in the app
keeps an IndexedDB store of list items, extracted articles and image blobs, with exact rules:
every Kept article, byte-measured cap, deletion on unmark, read-only UI, stored images used
online. Most code of the three, but the only one that meets "ready before I need it".

**B. Service worker caches `/api` responses and images as they pass.** Little code, but it
holds only what was opened, caps by entry count not bytes, cannot react to unmarking, and
stores opaque cross-origin images. Fails the main goal.

**C. Hand-written service worker that syncs on its own.** Background sync is not in Safari,
so on the iPhone it runs only while the app is open, like A, and it replaces the framework's
service worker with hand-rolled code.

Lars picked A on 2026-12-11.

## Design

### 1. App shell offline

- Add `@angular/service-worker` (same version line as Angular) and `ngsw-config.json`.
  `assetGroups`: the app bundle prefetched; fonts and icons lazily cached. **No
  `dataGroups`**: `/api` is never answered by the service worker.
- Register with `provideServiceWorker('ngsw-worker.js', { enabled: !isDevMode(),
  registrationStrategy: 'registerWhenStable:30000' })`.
- Updates: on `SwUpdate.versionUpdates` `VERSION_READY`, activate and reload at the next
  quiet moment (a navigation between lists, or the tab becoming visible), never mid-article.
  `unrecoverable` → reload. This must coexist with `VersionService` and the three watchdogs
  (memory: blank-page family); an app served from cache boots without `/api/version`, which
  must stay non-fatal (it already sets `unavailable`).
- A minimal web manifest (name, icons from the existing favicon set, `display: standalone`,
  `start_url` and `scope` relative to `<base href>`) so the app can be added to the home
  screen as an app.
- Server config: `ngsw-worker.js` and `ngsw.json` served with `Cache-Control: no-cache` in
  both the Docker nginx and Strato's `.htaccess`.

### 2. Connectivity

- One `ConnectivityService` with a signal `offline`.
- **A short dropout does not count** (Lars). A request that fails at the network level
  (status 0) or times out only starts a check: light probes (`GET /api/health`, the one public endpoint: `/api/version` needs a token, and a 401 there would sign the user out) every few
  seconds. The app switches to **offline** only when the failures last **1 minute** without a
  single success (Lars, 2026-12-11). Any success before that cancels the check, and
  the UI never changes.
- During that minute nothing is greyed out; a request that fails behaves as it does today.
  Reading is unaffected anyway, because stored Kept articles and images are read from the
  store first (§5), online or not.
- **Switching by hand** (Lars, 2026-12-11). Wherever the app shows that a request failed
  for lack of a connection (the list's "no connection" banner, and an article that could not
  load for the same reason), the message offers **Switch to offline mode**, next to Retry. It
  switches at once, without waiting out the minute. Leaving it is automatic, as below.
- Back **online** at once on the first successful request or probe (probes every 10 s
  while offline), or on the browser's `online` event followed by a successful probe.
- `navigator.onLine === false` starts the same one-minute check; it does not switch at once
  either (`true` proves nothing: U-Bahn). At app start with no network, the first failed
  boot requests start the check like any other.
- A functional HTTP interceptor feeds it; nothing else reads `navigator.onLine`.

### 3. The offline store

A new IndexedDB database `sfr-offline`, separate from `sfr-reader` (the reader cache keeps its
100-entry LRU job). Stores:

| Store | Key | Holds |
|---|---|---|
| `meta` | constant | owner user id, last full sync time, image switch state |
| `items` | entry id | the list item DTO exactly as the Kept list endpoint returns it, and the time it first entered the store |
| `bodies` | entry id | the entry detail from `GET /api/entries/{id}` (`contentHtml`, chapters, transcript): what `ArticleSource` shows for posts, URL-less entries and failed extractions |
| `articles` | entry id | the extracted `ReaderContent` and the reader-output version it was made with |
| `images` | source URL | image `Blob`, byte size, owning entry ids, last used |

- The owner (user id) is recorded in `meta` at first sync. When a user signs in, a different
  owner wipes the store before anything is read; the same owner keeps it. Explicit sign-out
  wipes it; a session expiry does not. Offline, with the token still present, the store is
  read without an owner check against `/api/me` (which cannot load); with no token the app shows
  the login screen as today and the store stays unread.
- On first open the app calls `navigator.storage.persist()`.

### 4. Sync

Runs while online, from app start and after each keep or unkeep, serially, in the
background:

1. **Membership:** page fully through the existing list endpoint for `view=kept` (keyset
   cursors; ~125 items is two pages). Upsert `items`; delete items, bodies, articles and image
   references for entries no longer kept. No new backend endpoint.
2. **Text:** for each item without a body, fetch `GET /api/entries/{id}` *(builder-check call:
   the list DTO holds only the summary, so the feed body must be stored for "read in full")*.
   Then, only for entries the app would extract today (not posts, which `isPost` marks, and
   not URL-less entries; the same rule `ArticleSource` applies), for each item without an article, or whose article was made under an older
   reader-output version, fetch `/api/entries/{id}/reader`, a few at a time with a pause, so a
   first sync of ~125 extractions does not flood Strato. A failed extraction is retried on a
   later sync; the item still shows its feed text.
3. **Images (only while the switch is on):** collect the image URLs of each item (lead image,
   the media set's images, `<img>`/`srcset` in the stored body and article HTML, choosing one phone-sized
   candidate per `srcset`), newest first by the time the item entered the store, then by
   `effectiveDate` *(my call: there is no kept timestamp on the server, and adding
   one is out of scope; the first fill orders by entry date, later additions by arrival)*. Fetch the missing ones through
   `/api/image-proxy`, paced to use at most half of the proxy's per-user budget, until the cap.
   Over the cap: drop images of the oldest articles first, in the same order (never text). Images shared between
   entries are stored once.

A keep done online updates the store directly (no wait for the next full pass); an unkeep
removes it. Favouriting has no effect on the store.

### 5. Reading from the store

- **Lists:** while offline, the Kept view (with label narrowing and order) renders from
  `items`, filtered and sorted locally. Online they behave as today.
- **Articles:** the reader looks in `articles` and `bodies` before the network, offline always and online
  too when the stored copy is current.
- **Images, online and offline:** when an image's URL is in `images`, it is shown from the
  stored blob (object URL), wherever it appears in a Kept article, its list row included,
  and in any other list that shows that same article. A missing image offline shows the existing broken-image treatment.
- Audio and video players in a stored item show a "needs a connection" state offline.

### 6. Offline UI

- **Pill "Offline"** in the header: right after the "simple feed reader" title on tablet and
  desktop; on the phone, where the title is hidden, after the search icon. Muted status style
  from the design language. Shown while `offline` is true.
- **Sidebar:** Kept, with its label subfolders, stays as it is. Every other view (Favorites
  included), tag, feed, network, saved search, search and refresh are greyed out and not
  clickable.
- **No automatic navigation** (Lars). Going offline or starting offline leaves you on the
  route you are on.
  - Going offline with a list on screen: it stays as it is, rows and scroll position, never
    replaced by a message (Lars, 2026-12-11). Opening an article in it works only if the
    article is stored. Loading more rows at its end and its refresh are greyed out.
  - The "not available offline" empty state is only for a list area that has nothing loaded,
    which happens only when the app starts offline.
  - Starting offline on any view but Kept: the list area shows an empty state, "This list
    isn't available offline", with the sidebar's Kept as the way on *(my call on the wording)*.
  - Starting offline on an article route: it opens if stored, else the same empty state.
- **Actions:** favourite, keep, read, label, like, share, vote and comment controls are
  disabled while offline, in rows, toolbar and article.

### 7. Settings: "Offline reading"

A new section under Settings:

```
Offline reading
  Download images        [ off ]
  124 articles · 112 with images · 58 MB of 300 MB
  ⟳ Downloading 23 images…            (only while it runs)
  [Delete offline copies]
```

- **Download images**, default **off**, stored per device (localStorage); it is a choice
  about this device's connection. On: image step runs. Off: no image downloads; stored
  images stay and are used.
- The status line counts what is stored.
- **Delete offline copies** asks for confirmation and empties the store; text resyncs on the
  next pass, images only while the switch is on.
- All strings in en, de, fr, es.

### 8. Tests

- Unit (Jest): connectivity transitions, a dropout under a minute changing nothing; store owner wipe; sync diff (add, remove, reader
  version bump); image cap eviction order and dedup; switch-off keeps images; offline list
  filter and sort with labels.
- Playwright: offline start stays on its route (Kept shows stored items, another view the
  empty state), pill visible, sidebar greyed, an article opens
  from the store with a stored image (route the proxy, `context.setOffline(true)`). The
  Playwright suite runs on the dev server, where the service worker is off, so the app shell
  offline is verified once against a local production build (plan Task 9).

## Left to the builder

- Module layout in `frontend/src/app` (an `offline/` area is the obvious home).
- Exact concurrency and pause values for text and image sync, within the rules above.
- How the list store and reader content service switch to the offline source (a source
  interface they depend on is preferred over `if (offline)` scattered through them).
- Which candidate of a `srcset` counts as phone-sized.

## Framework check

**Installed:** Angular 20's `HttpClient` interceptors (connectivity), signals, and the CDK
were checked; using interceptors and signals. The existing `ReaderCacheService` IndexedDB
code is the house pattern for IndexedDB access and is followed. `@angular/service-worker`
is not installed.

**Not installed:** `@angular/service-worker` — offered to and accepted by Lars on 2026-12-11;
using it for the app shell only, since its `dataGroups` cannot meet the prefetch-all,
byte-cap and unmark rules. Workbox was considered and does not fit: it would replace the
framework's service worker with a second, hand-configured one for no gain on Safari. `idb`
and Dexie were considered for IndexedDB and do not fit: the store is five object stores with
key lookups, which the existing raw-IndexedDB pattern already covers.
