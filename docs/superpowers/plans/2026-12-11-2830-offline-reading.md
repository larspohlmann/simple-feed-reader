# Offline Reading for Kept Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Kept articles, with their full text and (when the user switches it on) their images, can be read with no connection; the app starts offline and shows an Offline state.

**Architecture:** `@angular/service-worker` caches only the built app shell. A new `frontend/src/app/offline/` area owns an IndexedDB library (`sfr-offline`), a sync service that fills it from existing endpoints, a connectivity service, and the read paths that the list, reader and image directives consult before the network. Frontend only; no backend change.

**Tech Stack:** Angular 20 (standalone, signals), `@angular/service-worker` (new), raw IndexedDB (house pattern of `ReaderCacheService`), Jest + `fake-indexeddb` in the Docker `frontend` container, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-11-2830-offline-reading-design.md`

## Global Constraints

- Scope is **Kept only** (`view=kept`). Favorites are never stored and are greyed out offline.
- Offline mode switches on only after failures last **60 000 ms** without one success; a probe or request success switches back at once. Probe: `GET /api/health` (public; `/api/version` needs a token and a 401 there would sign the user out).
- No automatic navigation, ever: going or starting offline leaves the route as it is. A loaded list is never replaced by a message.
- Image cap **300 MB** (`300 * 1024 * 1024` bytes). Eviction drops images only, never text.
- **Download images** switch: per device, `UserDeviceStorage` name `offlineImages`, values `'on'`/`'off'`, default **off**. Off never deletes.
- Pacing: reader extractions ≤ **30 per 5 minutes** (half of the backend `reader` limiter, 60/5 min); image-proxy fetches ≤ **150 per 5 minutes** (half of `image_proxy`, 300/5 min). Serial sync, one pass at a time.
- Wipe the library on **explicit** `AuthService.logout()` and when the signed-in user id differs from the stored owner. **Never** on a 401/expiry; never hook `onIdentityChange` for the wipe.
- `/api` is never answered by the service worker (no `dataGroups`).
- All new strings in `frontend/public/i18n/{en,de,fr,es}.json` (`i18n-dictionaries.spec.ts` enforces parity).
- Component styles in sibling `.scss`; no hex colours or ad-hoc `px` outside the theme (Stylelint); tokens from `docs/design-language.md`.
- Every Jest command runs in the container: `docker compose exec -T frontend npx jest <path>`. Commits: `feat(#2830): …` / `test(#2830): …`, no attribution lines.
- Gate cadence (CLAUDE.md): per task only the specs of touched code; `npm run check` and `npm run build` once before the PR. Foreground commands only, no background shells or polling loops.

## Review Focus

1. **Cold start in a tunnel:** the offline flag stays false for a minute, yet the Kept list and stored articles must render from the library on the first status-0 failure → pinned in Task 6 (`falls back to the library on a status-0 failure before offline mode`).
2. **Offline start before any API response:** `ReaderOutputVersion.current()` is `null`, so a version check would hide every stored article → pinned in Task 6 (`serves a stored article while the reader version is unknown`).
3. **Image shared by two Kept entries, one unkept:** the image must stay for the other → pinned in Task 4 (`keeps an image another kept entry still owns`).
4. **Unkeep online while a sync pass is in flight:** the pass must not write the entry back → pinned in Task 3 (`an unkeep during a pass is not undone by it`).
5. **Session expiry:** a 401 clears the token but must not touch the library; a different user's id must → pinned in Task 2 (`keeps the library when the token is cleared`) and Task 3 (`wipes when the owner differs`).

---

### Task 1: Connectivity

**Files:**
- Create: `frontend/src/app/offline/connectivity.service.ts`, `frontend/src/app/offline/connectivity.interceptor.ts`
- Modify: `frontend/src/app/app.config.ts` (add `connectivityInterceptor` first in `withInterceptors([...])`), `frontend/src/app/core/auth/auth.interceptor.ts` (skip the `ClientErrorReporter` report for `status === 0` while `connectivity.unreachable()`)
- Test: `frontend/src/app/offline/connectivity.service.spec.ts`, `frontend/src/app/offline/connectivity.interceptor.spec.ts`

**Interfaces:**
- Produces:
  - `ConnectivityService` (root): `readonly offline: Signal<boolean>`; `readonly unreachable: Signal<boolean>` (true from the first failure until a success, i.e. during the grace minute and while offline); `noteFailure(): void`; `noteSuccess(): void`.
  - `export const OFFLINE_AFTER_MS = 60_000; export const PROBE_EVERY_MS = 5_000; export const PROBE_WHILE_OFFLINE_MS = 10_000; export const PROBE_TIMEOUT_MS = 5_000;`
  - `export const connectivityInterceptor: HttpInterceptorFn` — `HttpErrorResponse` with `status === 0` → `noteFailure()`; any `HttpResponse` or an error with `status > 0` → `noteSuccess()`. Skips its own probe URL.

- [ ] **Step 1: Write the failing tests** (fake timers, `HttpTestingController`):
  - `a dropout under a minute changes nothing`: `noteFailure()`, advance 59 000 ms with probes failing, `noteSuccess()` → `offline()` stayed `false` throughout, `unreachable()` back to `false`.
  - `goes offline after a minute without a success`: `noteFailure()`, every probe to `/api/health` answered with a network error, advance 60 000 ms → `offline()` `true`.
  - `the first success switches back at once`: offline, one probe answers 200 → `offline()` `false` in the same tick.
  - `navigator offline starts the check, not the switch`: dispatch `window` `offline` → `unreachable()` `true`, `offline()` `false`.
  - `probes without a token`: the probe request carries no `Authorization` header (use `HttpBackend`, not `HttpClient`, so no interceptor runs).
  - Interceptor: a status-0 error calls `noteFailure`; a 500 and a 200 call `noteSuccess`.
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/offline/connectivity` — Expected: FAIL (modules missing).
- [ ] **Step 3: Implement.** Probe via `HttpBackend` with `timeout(PROBE_TIMEOUT_MS)`; a timeout counts as a failure. Probing starts on the first failure, every `PROBE_EVERY_MS` until offline, then every `PROBE_WHILE_OFFLINE_MS`; the browser `online` event triggers an immediate probe. Nothing else in the app reads `navigator.onLine`.
- [ ] **Step 4: Run** the same command — Expected: PASS; also `npx jest src/app/core/auth/auth.interceptor` PASS.
- [ ] **Step 5: Commit** `feat(#2830): detect a lasting loss of connection`

### Task 2: Offline library (IndexedDB)

**Files:**
- Create: `frontend/src/app/offline/library/offline-library.service.ts`, `frontend/src/app/offline/library/offline-records.ts`
- Modify: `frontend/src/app/core/auth/auth.service.ts` (`logout()` calls `offlineLibrary.wipe()` before `router.navigate`)
- Test: `frontend/src/app/offline/library/offline-library.service.spec.ts` (fake-indexeddb set up as in `reader-cache.service.spec.ts`, incl. the `structuredClone` polyfill)

**Interfaces:**
- Produces (`offline-records.ts`):
  - `interface OfflineItem { entryId: number; entry: EntryDto; enteredAt: number }` — `entry` carries its per-user state (`stateLoaded: true`, `labels`, `isKept: true`).
  - `interface OfflineBody { entryId: number; detail: BodyOfDetail }`
  - `interface OfflineArticle { entryId: number; content: ReaderArticle; readerVersion: string | null }`
  - `interface OfflineImage { url: string; bytes: ArrayBuffer; type: string; size: number; entryIds: number[] }` — bytes as `ArrayBuffer`, not `Blob` (fake-indexeddb's clone cannot hold a jsdom `Blob`).
  - `interface OfflineStats { items: number; itemsWithImages: number; imageBytes: number }`
- Produces (`OfflineLibrary`, root; DB `sfr-offline`, version 1, stores `meta`, `items`, `bodies`, `articles`, `images`):
  - `findOwner(): Promise<number | null>`; `claimFor(userId: number): Promise<void>` (wipes when the stored owner differs, then records `userId`)
  - `listItems(): Promise<OfflineItem[]>`; `findItem(id): Promise<OfflineItem | null>`; `putItem(item): Promise<void>`
  - `findBody(id): Promise<OfflineBody | null>`; `putBody(body): Promise<void>`
  - `findArticle(id): Promise<OfflineArticle | null>`; `putArticle(article): Promise<void>`
  - `findImage(url): Promise<OfflineImage | null>`; `putImage(image): Promise<void>`; `listImageUrls(): Promise<string[]>`
  - `removeEntry(id: number): Promise<void>` — deletes item, body, article; drops `id` from each image's `entryIds` and deletes images left with none
  - `removeImage(url): Promise<void>`
  - `wipe(): Promise<void>` — clears every store and the owner
  - `readonly stats: Signal<OfflineStats>`, `readonly imageUrls: Signal<ReadonlySet<string>>` (refreshed after every write; loaded on first `open()`)
- Every operation resolves (never rejects) like `ReaderCacheService`; `open()` copies its `onblocked`/`onversionchange` handling.

- [ ] **Step 1: Write the failing tests:** round-trip of each store; `removeEntry` deletes item/body/article; **`keeps an image another kept entry still owns`** (image with `entryIds [1, 2]`, `removeEntry(1)` → image present with `[2]`; `removeEntry(2)` → gone); `claimFor` with the same id keeps data, with another id wipes it; `stats` counts items, items whose entry owns ≥1 stored image, and summed `size`; `imageUrls` reflects puts and removals; **`keeps the library when the token is cleared`** (`TokenStore.clear()` → data still there); `AuthService.logout()` empties it (in `auth.service.spec.ts`).
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/offline/library src/app/core/auth/auth.service` — Expected: FAIL.
- [ ] **Step 3: Implement** with the raw-IndexedDB pattern of `ReaderCacheService`; `keyPath` `entryId` for items, bodies and articles, `url` for images, a constant key for meta.
- [ ] **Step 4: Run** the same command — Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2830): an offline library of kept articles`

### Task 3: Sync of membership and text

**Files:**
- Create: `frontend/src/app/offline/sync/offline-sync.service.ts`, `frontend/src/app/offline/sync/paced-queue.ts`
- Modify: `frontend/src/app/reader/state/entry-row-cache.ts` (in `saveState`'s success path, emit on a new `readonly keptChanges: Observable<KeptChange>` when `patch.isKept !== undefined`), `frontend/src/app/reader/shell/reader-boot-loads.service.ts` (`start()` calls `offlineSync.start()`)
- Test: `frontend/src/app/offline/sync/offline-sync.service.spec.ts`, `frontend/src/app/offline/sync/paced-queue.spec.ts`

**Interfaces:**
- Consumes: `OfflineLibrary` (Task 2), `ConnectivityService.unreachable` (Task 1), `AccountIdentity.userId`, `ReaderApi.entries/entryStates/entry/readerContent`, `ReaderOutputVersion.current`.
- Produces:
  - `export interface KeptChange { entryId: number; isKept: boolean }`
  - `OfflineSync` (root): `start(): void` (idempotent; runs a pass now, again on each `keptChanges` emission and when `unreachable()` turns false); `readonly running: Signal<boolean>`; `requestPass(): void`
  - `export class PacedQueue { constructor(maxPerWindow: number, windowMs: number, clock?: () => number); async next(): Promise<void> }` — resolves when a slot is free in the sliding window.
  - `export const READER_PER_WINDOW = 30; export const IMAGES_PER_WINDOW = 150; export const PACE_WINDOW_MS = 300_000;`

A pass, skipped while `unreachable()`:
1. `library.claimFor(userId)`; on first ever pass `navigator.storage?.persist()`.
2. Membership: page `ReaderApi.entries({ view: 'kept' }, cursor)` until `nextCursor === null`; fetch states with `ReaderApi.entryStates(ids)` (chunks as the list does); `putItem` with merged state and `stateLoaded: true` (keep an existing `enteredAt`, else `Date.now()`); `removeEntry` for stored ids not in the result.
3. Bodies: for items without a body, `ReaderApi.entry(id)` → `putBody({ entryId, detail: { contentHtml, chapters, transcript } })`.
4. Articles: only for entries with a `url` and `!isPost(entry)`; when no article, or `readerVersion !== current()` and `current() !== null`: `await readerQueue.next()`, `ReaderApi.readerContent(id)`; store only `status === 'ok'`.
5. Images: Task 4 hooks in here.
A `keptChanges` emission with `isKept: false` calls `removeEntry` at once; with `true` requests a pass.

- [ ] **Step 1: Write the failing tests** (`HttpTestingController`, fake timers): pages until the cursor ends and stores items with labels from the states call; removes an unkept stored entry; fetches a body for each item; extracts articles but not for a post (`titleDerived: true`) or a URL-less entry; re-extracts when the reader version changed and not when it is `null`; a failed extraction stores nothing and is retried next pass; no requests at all while `unreachable()`; **`an unkeep during a pass is not undone by it`** (emit `{ entryId: 7, isKept: false }` while the pass awaits the bodies call for 7 → after the pass `findItem(7)` is `null`; the pass re-checks a removal set before each write); **`wipes when the owner differs`** (owner 1 stored, `userId` 2 → library emptied before the pass writes); `PacedQueue` lets 30 through, the 31st waits until the first leaves the 300 000 ms window.
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/offline/sync src/app/reader/state/entry-row-cache` — Expected: FAIL.
- [ ] **Step 3: Implement** as above; one pass at a time (a request during a pass schedules one more).
- [ ] **Step 4: Run** the same command — Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2830): keep the offline library in step with Kept`

### Task 4: Image downloads, cap and the switch

**Files:**
- Create: `frontend/src/app/offline/images/offline-images-setting.service.ts`, `frontend/src/app/offline/images/entry-image-urls.ts`, `frontend/src/app/offline/images/image-download.service.ts`
- Modify: `frontend/src/app/offline/sync/offline-sync.service.ts` (step 5 of the pass calls `imageDownload.run(items)` when the switch is on)
- Test: specs beside each new file

**Interfaces:**
- Consumes: `OfflineLibrary`, `PacedQueue`/`IMAGES_PER_WINDOW`/`PACE_WINDOW_MS` (Task 3), `UserDeviceStorage`.
- Produces:
  - `OfflineImagesSetting` (root): `readonly enabled: Signal<boolean>` (`'on'` → true, anything else → false); `setEnabled(enabled: boolean): void`. Pattern: `core/preferences/list-autoplay.service.ts`.
  - `export function collectEntryImageUrls(item: OfflineItem, body: OfflineBody | null, article: OfflineArticle | null): string[]` — lead `imageUrl` (its narrowest rendition ≥ 640 px wide when renditions exist, else `imageUrl`), `media` image urls, every `<img src>` in body and article HTML (parse with `DOMParser`; `data-srcset` ignored — the browser loads `src`), deduplicated, `http(s)` only.
  - `export const IMAGE_CAP_BYTES = 300 * 1024 * 1024;`
  - `ImageDownload` (root): `run(items: OfflineItem[]): Promise<void>` — order items by `enteredAt` desc, then `entry.effectiveDate` desc; fetch missing urls via `GET ${base}/api/image-proxy?url=…` (`responseType: 'arraybuffer'`, `observe: 'response'` for the content type), each after `imageQueue.next()`; a url already stored gains the entry id; stop when the switch turns off or the cap would be passed; then `evictOverCap()`: while total > cap, remove images owned only by the last item in that order (repeat up the list).
- `run` returns early, touching nothing, when `enabled()` is false — **off never deletes**.

- [ ] **Step 1: Write the failing tests:** setting defaults to off and persists `'on'`; `collectEntryImageUrls` returns lead + media + body + article `src`, deduped, skipping `data:`; `run` does nothing when off; downloads newest-entered first; a second entry with a stored url adds its id without a fetch; stops when the switch is flipped off mid-run and keeps what it stored; over the cap the oldest item's images go and every item's text stays; a failed fetch is skipped and retried next run.
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/offline/images` — Expected: FAIL.
- [ ] **Step 3: Implement** as above.
- [ ] **Step 4: Run** the same command plus `src/app/offline/sync` — Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2830): download kept images on request, within a cap`

### Task 5: Settings → Offline reading

**Files:**
- Create: `frontend/src/app/settings/offline/offline-section.component.{ts,html,scss,spec.ts}`
- Modify: `frontend/src/app/settings/settings-sections.ts` (entry `{ path: 'offline', icon: 'cloud_off', labelKey: 'settings.offline.title', group: 'general' }` after `preferences`), `frontend/src/app/settings/settings.routes.ts` (lazy route), `frontend/public/i18n/{en,de,fr,es}.json`

**Interfaces:**
- Consumes: `OfflineImagesSetting`, `OfflineLibrary.stats`/`wipe`, `OfflineSync.running`/`requestPass`, `ConfirmService.confirmThen`.

Template from the shared settings pieces (`app-settings-stack`, `app-settings-group`, `app-settings-row`, `app-toggle`) as in `preferences-section.component.html`. Rows: **Download images** toggle; status line `{{items}} articles · {{withImages}} with images · {{used}} of 300 MB` (MB with one decimal under 10, else whole); a "Downloading…" line while `running()`; **Delete offline copies** button → `confirmThen({ title, message, confirmLabel, danger: true }, …)` → `wipe()` then `requestPass()`. Copy (en): title "Offline reading"; intro "Kept articles are saved on this device so you can read them without a connection."; toggle "Download images", hint "Turn on while on a cheap connection. Turning it off keeps the images already saved. Saved on this device."; delete "Delete offline copies", confirm message "This removes the saved text and images from this device. Text is saved again on the next sync." Translate to de, fr (vous), es (tú) per the languages memory.

- [ ] **Step 1: Write the failing spec:** renders the status line from a stubbed `stats`; the toggle calls `setEnabled(true)`; delete asks and on confirm calls `wipe` then `requestPass`; the section is listed in `SETTINGS_SECTIONS`.
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/settings/offline src/app/core/i18n/i18n-dictionaries src/app/settings/settings-sections` — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the same command — Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2830): an offline reading section in Settings`

### Task 6: Read Kept from the library

**Files:**
- Create: `frontend/src/app/offline/reading/offline-reading.service.ts`
- Modify: `frontend/src/app/reader/state/entries.store.ts` (`load`), `frontend/src/app/reader/state/entry-states-loader.ts` (no call while `connectivity.offline()`), `frontend/src/app/reader/article/content/reader-content.service.ts` (`load`), `frontend/src/app/reader/article/content/entry-body.service.ts` (fetch), `frontend/src/app/reader/shell/reader-route-state.service.ts` (`fetchUnlistedEntry` error path)
- Test: `offline-reading.service.spec.ts`, and new cases in `entries.store.spec.ts`, `reader-content.service.spec.ts`, `entry-body.service.spec.ts`, `reader-route-state.service.spec.ts`

**Interfaces:**
- Consumes: `OfflineLibrary`, `ConnectivityService`.
- Produces: `OfflineReading` (root):
  - `buildKeptPage(query: EntryQuery): Promise<ListPage | null>` — `null` when the library has no items; else all items filtered by `query.label` (`'unlabeled'` → no labels; an id → has that label), sorted by `effectiveDate` (desc, asc when `query.order === 'oldest'`), `nextCursor: null`.
  - `findArticle(entryId: number): Promise<ReaderArticle | null>` — the stored copy while the server is unreachable, or when its `readerVersion` is the current one or the current one is unknown; online and stale → null (spec §5).
  - `findBody(entryId: number): Promise<BodyOfDetail | null>`; `findEntry(entryId: number): Promise<EntryDto | null>`.

Rules:
- `EntriesStore.load`: for `query.view === 'kept'`, when `connectivity.offline()` serve `buildKeptPage` without a request; on an `HttpErrorResponse` with `status === 0` serve it too instead of dropping the rows. Served rows go through `rows.adoptStates(states, ids, …)` with the stored state, and `states.refresh` is not called. For any other view an offline/status-0 failure keeps today's behaviour, except that rows already listed are kept (never `keep([])` on `status === 0`).
- `ReaderContentService.load(id)`: the library first when its copy is servable (offline always, online only when current), then today's cache, then the network. **`serves a stored article while the reader version is unknown`**.
- `EntryBodyService`: the library first for stored ids.
- `fetchUnlistedEntry`: on failure, `findEntry` + `findBody` → `holdUnlisted` + `seed`.

- [ ] **Step 1: Write the failing tests:** `buildKeptPage` filters by label and unlabeled and orders both ways; **`falls back to the library on a status-0 failure before offline mode`** (`offline()` false, request fails status 0 → rows are the stored ones with `isKept: true` and labels); offline Kept makes no `/api/entries` request; a status-0 failure on `view=all` keeps the rows already shown; the states loader sends nothing offline; reader content comes from the library with `current()` `null`; a deep link to a stored entry opens with its body when `/api/entries/{id}` fails.
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/offline/reading src/app/reader/state/entries.store src/app/reader/state/entry-states-loader src/app/reader/article/content src/app/reader/shell/reader-route-state` — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the same command — Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2830): read kept articles from the offline library`

### Task 7: Show stored images, online and offline

**Files:**
- Create: `frontend/src/app/offline/images/stored-images.service.ts`, `frontend/src/app/offline/images/stored-image-source.ts`
- Modify: `frontend/src/app/reader/list/renditions.directive.ts`, `frontend/src/app/shared/proxied-image/proxied-image.directive.ts`, `frontend/src/app/reader/article/content/article-source.service.ts` (`displayHtml`), `frontend/src/app/reader/article/article-content/article-body.service.ts` (`render`), `frontend/src/app/reader/article/lightbox/article-lightbox.service.ts` (`proxiedBytes`)
- Test: specs beside the new files; new cases in both directive specs, `article-body.service.spec.ts`, `article-lightbox.service.spec.ts`

**Interfaces:**
- Consumes: `OfflineLibrary.imageUrls`, `findImage`.
- Produces:
  - `StoredImages` (root): `isStored(url: string): boolean` (sync, from `imageUrls`); `findObjectUrl(url: string): Promise<string | null>` (one object URL per url, cached; revoked when the url leaves `imageUrls`); `findBytes(url: string): Promise<Blob | null>`.
  - `export function storedImageSource(source: Signal<string | null>): Signal<string | null>` (injection context) — the stored object URL for a stored url, `null` while it resolves (so the browser requests nothing), else the url itself.
  - `export const DEFERRED_SRC_ATTRIBUTE = 'data-stored-src';` `export function deferStoredImages(html: string, isStored: (url: string) => boolean): string` — moves a stored `<img src>` to `data-stored-src`.

Rules: both directives declare `src = input.required<string>()` (Angular then binds the template's `[src]` to the input, not the DOM property) and set `[src]` from `storedImageSource`; for a stored url `RenditionsDirective` drops `srcset`/`sizes`. `displayHtml` passes through `deferStoredImages`; `ArticleBody.render` resolves each `[data-stored-src]` to its object URL. `proxiedBytes` returns `() => storedImages.findBytes(url)` for a stored image.

- [ ] **Step 1: Write the failing tests:** a stored url renders the object URL and **never** the remote one (assert the element's `src` was never the http url); an unstored url renders unchanged; `RenditionsDirective` drops `srcset` for a stored url; `deferStoredImages` rewrites only stored `src`; the body pass fills them in; the lightbox gets bytes for a stored body image.
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/offline/images src/app/reader/list/renditions src/app/shared/proxied-image src/app/reader/article` — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the same command — Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2830): show stored images in place of remote ones`

### Task 8: Offline UI

**Files:**
- Create: `frontend/src/app/offline/offline-pill/offline-pill.component.{ts,html,scss,spec.ts}` (`app-offline-pill`)
- Modify: `frontend/src/app/offline/connectivity.service.ts` (`goOffline`), `shared/error-banner/error-banner.component.{ts,html,spec.ts}`, `reader/list/list-frame/list-frame.component.{ts,html}`, `reader/shell/header/reader-header.component.{html,scss}` (pill after `.name` inside `.left` on wide; after `.search-btn` when `screen.isNarrow()`; tag chip row `inert` offline), `reader/shell/sidebar/sidebar.component.{ts,html,scss}` (`[class.offline]` on `nav.sidebar`; `[inert]` on every section except `app-sidebar-collection` with `collection="kept"`, and on the search card / `feedTools`), `shared/busy/busy.directive.ts` (`'[disabled]': 'appBusy() || connectivity.offline()'`), `reader/vote-pill/vote-pill.component.html`, `reader/article/share/share-button.component.html`, `reader/article/selection-share/selection-share.component.html`, `reader/article/social-counts/repost-button.component.html`, `reader/article/entry-comments/` action buttons, `reader/article/article-page/article-page.component.html` (both reload buttons), the play/listen buttons in `reader/entry/entry-actions/entry-actions.component.html`, `reader/article/player-bar/player-bar.component.html`, `reader/article/listen-row/listen-row.component.html` (all `[disabled]` with `connectivity.offline()`), `reader/list/entry-list/entry-list.component.{ts,html}` (hide `.load-more` and skip the sentinel while offline), `reader/list/list-empty-state/list-empty-state.component.{ts,html}` (offline variant), `frontend/public/i18n/*.json`
- Test: the pill spec; new cases in `reader-header.component.spec.ts`, `sidebar.component.spec.ts`, `busy.directive.spec.ts`, `entry-list.component.spec.ts`, `list-empty-state.component.spec.ts`

**Interfaces:**
- Consumes: `ConnectivityService.offline`.
- Produces: `ConnectivityService.goOffline(): void` (add to `frontend/src/app/offline/connectivity.service.ts`, test in its spec) — sets `offline()` true at once and probes every `PROBE_WHILE_OFFLINE_MS`; the first success switches back as usual. `ErrorBanner` (`shared/error-banner/error-banner.component.{ts,html}`) gains an optional second action: `secondaryActionLabel = input<string | null>(null)`, `secondaryAction = output<void>()`, rendered before the first.

**Switch by hand** (Lars, 2026-12-11): `reader/list/list-frame/list-frame.component.html`'s banner, when `problem.status === 0` and not yet offline, shows **Switch to offline mode** (`reader.switchToOffline`) as the secondary action → `goOffline()`. The article view does the same where it shows a load failure caused by a status-0 response (find the failure surface in `reader/article/content/` / `reader-load-error.ts`; a server-side extraction failure such as reason `fetch` is not a lost connection and gets no button). Tests: the button shows only for status 0, calls `goOffline()`, and disappears once offline.

Rules: pill text "Offline" (`reader.offline`), muted status style per `docs/design-language.md` (pick the existing pill/badge tokens; record the choice there if a new surface). Greyed: reduced opacity token used for disabled rows. Empty state: shown only when `offline()` and no rows are loaded and the view is not Kept; copy "This list isn't available offline." (`reader.offlineListUnavailable`). Loaded rows are never replaced.

- [ ] **Step 1: Write the failing tests:** pill hidden online, shown offline, placed after the search button on narrow and after the name on wide; sidebar sections `inert` offline except Kept; a busy button is disabled offline; load-more hidden offline; empty state shows the offline copy only with no rows on a non-Kept view, and loaded rows stay when `offline()` turns true.
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/offline/offline-pill src/app/reader/shell src/app/shared/busy src/app/reader/list src/app/core/i18n` — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the same command — Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2830): show the offline state and grey out what needs a connection`

### Task 9: App shell offline (service worker, manifest, updates)

**Files:**
- Create: `frontend/ngsw-config.json`, `frontend/public/manifest.webmanifest`, `frontend/public/icon-192.png`, `frontend/public/icon-512.png`, `frontend/public/apple-touch-icon.png` (180 px), `frontend/src/app/offline/app-updates.service.ts`
- Modify: `frontend/package.json` (`@angular/service-worker` `^20.3.0`, via `npm install` in the container), `frontend/angular.json` (`configurations.production.serviceWorker: "ngsw-config.json"`), `frontend/src/app/app.config.ts` (`provideServiceWorker('ngsw-worker.js', { enabled: !isDevMode(), registrationStrategy: 'registerWhenStable:30000' })`, `provideAppInitializer(() => inject(AppUpdates).start())`), `frontend/src/index.html` (`<link rel="manifest" href="manifest.webmanifest">`, `<link rel="apple-touch-icon" href="apple-touch-icon.png">`), `docker/web/http.conf` and `docker/web/tls.conf` (`location = /ngsw-worker.js` and `location = /ngsw.json` and `location = /manifest.webmanifest` with `Cache-Control "no-cache, must-revalidate"`), `deploy/strato/.htaccess` (`<FilesMatch "^(ngsw-worker\.js|ngsw\.json|manifest\.webmanifest)$">` no-cache; add `webmanifest` to the missing-file 404 extension list; `AddType application/manifest+json .webmanifest`)
- Test: `frontend/src/app/offline/app-updates.service.spec.ts`

**Interfaces:**
- Produces: `AppUpdates` (root): `start(): void` — no-op when `!swUpdate.isEnabled`; on `VERSION_READY` waits for a quiet moment (the tab returns from hidden, or a `NavigationEnd` whose URL has no `entry` param), then `activateUpdate()` and `inject(PAGE_RELOAD)()`; on `unrecoverable` reloads at once.

`ngsw-config.json`: `index: "/index.html"`; asset group `app` (`installMode: prefetch`, files `/favicon.*`, `/index.html`, `/manifest.webmanifest`, `/*.css`, `/*.js`); asset group `assets` (`installMode: lazy`, `updateMode: prefetch`, files `/fonts/**`, `/i18n/**`, `/icon-*.png`, `/apple-touch-icon.png`, `/share-targets/**`); `navigationUrls` excluding `/api/**`; **no `dataGroups`**. Manifest: `name` "Simple Feed Reader", `short_name` "Feed Reader", `start_url` "./", `scope` "./", `display` "standalone", icons 192/512, `theme_color`/`background_color` from the theme's canvas token values. Icons: render `public/favicon.svg` to PNG with any local tool (e.g. a Playwright screenshot of the SVG at that size) and commit the PNGs.

- [ ] **Step 1: Write the failing spec:** with a stubbed `SwUpdate`, `VERSION_READY` while an article is open does not reload; the next navigation without `entry` activates and reloads; `unrecoverable` reloads at once; disabled `SwUpdate` subscribes to nothing.
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/offline/app-updates` — Expected: FAIL.
- [ ] **Step 3: Implement** the files above.
- [ ] **Step 4: Run** the spec — Expected: PASS. Then `docker compose exec -T frontend npx ng build` — Expected: success, and `dist/frontend/browser/ngsw.json` and `ngsw-worker.js` exist. Then `npx ng build --configuration production,strato` — Expected: `ngsw.json` index is `/reader/index.html`.
- [ ] **Step 5: Verify the shell offline:** serve the production build on localhost (e.g. `npx --yes http-server dist/frontend/browser -p 4400 -s`, foreground in its own terminal tab) and run a scratchpad Playwright script that loads `http://localhost:4400/`, waits for `navigator.serviceWorker.ready`, sets `context.setOffline(true)`, reloads, and asserts `app-root` renders route content (the login page is enough). Expected: rendered, no `#boot-error`. Quote the output.
- [ ] **Step 6: Commit** `feat(#2830): start the app with no connection`

### Task 10: End-to-end offline reading

**Files:**
- Create: `frontend/e2e/offline-reading.spec.ts`

Uses `stubAuthToken`, `stubOneFeedReader`, `entryWire`, `entryDetailJson`, `stubEntryStates`, `stubFixtureImages` from `e2e/support/`. Owns its data: two kept entries (one with a label, one with a body `<img>` on a stubbed host), the Download images switch preset `'on'` via `presetLocalStorage` (`sfr.user.1.offlineImages`).

- [ ] **Step 1: Write the spec:**
  - `reads a kept article offline`: open `/?view=kept`, wait until the library holds both entries and the image (poll `indexedDB` via `page.evaluate`), `context.setOffline(true)`, `page.clock` fast-forward 60 s → the pill is visible, Favorites is greyed and not clickable, opening the labelled entry shows its text and the image `src` starts with `blob:`.
  - `keeps the list on screen when the connection drops`: on `/?view=all` with rows loaded, go offline and fast-forward → the same rows are visible, no offline empty state.
  - `starts offline on another view without moving`: offline from the start on `/?view=all` → URL unchanged, the offline empty state shows after a minute.
- [ ] **Step 2: Run** `cd frontend && npx playwright test e2e/offline-reading.spec.ts` (Docker stack up) — Expected: PASS (it exercises Tasks 1–8 already built).
- [ ] **Step 3: Commit** `test(#2830): read kept articles offline, end to end`

### Task 11: Homepage section and feature list

**Files:**
- Modify: `frontend/scripts/screenshots/shots.mjs` (a new group `offline`), `frontend/scripts/screenshots/README.md` (one line on running it), `docs/homepage/index.html` (a new `<section id="offline">` right after `<section id="mobile">`, same `split` layout and `shot phone digest-phone` markup as `#digest`), `docs/features.md` (a bullet under `## Reading`)
- Create: `docs/screenshots/mobile-offline-light.webp`

Requested by Lars on 2026-12-11. The homepage is public and deploys on its own when `develop` changes, so the copy describes only what Tasks 1–10 built.

Screenshot (per the screenshot recipe: demo account from `frontend/.env.screenshots`, phone 390×760 at 2x, `isMobile`, `hasTouch`, phone frame from `frame.mjs`, `cwebp -q 90`, light theme, mouse parked at 0,0): keep two or three demo articles if the demo has none kept (and unkeep exactly those afterwards, leaving the account as found), let the sync store them with images on (`sfr.user.<id>.offlineImages = 'on'`), then `context.setOffline(true)` and wait until the pill shows (`page.clock` may fast-forward the minute). Shot: the Kept list on the phone with the **Offline** pill after the search icon.

Section copy (en only, as the rest of the page):
- eyebrow `Offline`
- `<h2>Kept articles, without a connection.</h2>`
- `<p class="muted">Everything on the Kept list is saved on the device: the full text always, the images once you switch them on in the settings. So it stays readable on a flight or in a tunnel. With no connection the app still opens, an Offline badge appears next to its name, and the lists and buttons that need the internet are greyed out until the connection is back. A short dropout does not count. It works in any current browser; added to the home screen, on a phone or a computer, the saved articles are kept for good.</p>`
- image alt `The Kept list on a phone with no connection, showing the Offline badge`

`docs/features.md` bullet: `- Offline reading of the Kept list: full text, and images on request, saved on the device; the app starts and reads with no connection.`

- [ ] **Step 1: Add the `offline` group to `shots.mjs`** and run it: `cd frontend && node --env-file=.env.screenshots scripts/screenshots/shots.mjs offline` — Expected: `docs/screenshots/mobile-offline-light.webp` written; view it and check the pill and the list are visible.
- [ ] **Step 2: Add the section and the bullet**, then open `docs/homepage/index.html` from the checkout in the browser at 1440 and 390 wide — Expected: the section renders like `#digest`, with the screenshot.
- [ ] **Step 3: Commit** `docs(#2830): an offline reading section on the homepage`

---

Before the PR (once, per CLAUDE.md "Gate cadence"; frontend-only branch, so the backend gates are skipped): `/simplify`, then `docker compose exec -T frontend npm run check`, `npm run build`, the Playwright spec above, and a live check on the iPhone of the Strato deploy only after Lars asks for a tag.
