# List-Source Debug Line Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An admin setting (off / admins only / everyone) that, for the accounts it covers, opens every entry list with one line naming where the list came from (cache or database), when a cached page was built and last written, and the server and total response times.

**Architecture:** The list cache's decorator reports a `ListPageSource` with every page it hands back; the list controller passes it to an `src/Http` mapper that, only for covered accounts, adds `X-List-Source`, `X-List-Built-At`, `X-List-Written-At` and `Server-Timing`. The page store keeps a built-at companion key per page. The SPA reads those headers on a first-page list response, times the request itself, and renders the line above the first entry in list and magazine layouts.

**Tech Stack:** Symfony 8.1 / PHP 8.5, Doctrine migrations (MySQL + SQLite), phpredis against Valkey, Angular 20 signals, Transloco (en/de/fr/es), Jest, Playwright.

**Spec:** `docs/superpowers/specs/2026-12-08-2797-list-source-debug-line-design.md`

## Global Constraints

- Setting values: `off` (default), `admins` (accounts with `ROLE_ADMIN`), `everyone`. Wire field name: `debugInformation`.
- `X-List-Source` values exactly: `cache`, `database-cached`, `database-not-stored`, `database-uncached`, `database-cache-off`.
- `X-List-Built-At` / `X-List-Written-At`: ISO 8601 UTC (`Y-m-d\TH:i:s\Z`), on `cache` only; `X-List-Built-At` is omitted when the page has no built-at companion.
- `Server-Timing: app;dur=<whole ms>`, from `REQUEST_TIME_FLOAT` to the response leaving the controller.
- No `X-List-*` or `Server-Timing` header, and no extra Redis read, for an account the setting does not cover.
- The cached page value stays the list's own JSON; nothing debug-related is written into it.
- Line copy (en): `cache · built {{built}} · last written {{written}}`, `database · cached now`, `database · not cached this time`, `database · this list isn't cached`, `database · cache off`, each followed by ` · {{server}} ms server · {{total}} ms total`; a missing built time renders `built —`. de/fr/es translated.
- The line sits inside the scrolling content above the first entry (above the first magazine row), never in the header; it must not change scroll restoration or the header's reserved height (#419).
- Caches are decorators: the plain list builder never learns about the cache beyond reporting `database-cache-off`.
- Only `GET /api/entries` reports a source (For you and the muted listing included). Lists served by other endpoints (Trending, a story's own page) carry no headers and so show no line — a planning ruling, since the cache serves neither.
- House rules from CLAUDE.md: `final readonly`, role folders (`Model/` for models and module enums), verb-first names, no `of…` names, `Response::HTTP_*`, thin controllers, queries in repositories, styles in sibling `.scss`, no hex/px literals outside the theme.

## Review Focus

1. An uncovered account (setting `off`, or `admins` and a non-admin) gets none of the four headers, and its cache hit performs no TTL/built-at read — Task 4 pins both.
2. A page cached before this change has no built-at key: the hit reports `cache` with `X-List-Written-At` but no `X-List-Built-At`, and the line shows `built —` — Tasks 2 and 6.
3. A read-state patch keeps a page's built-at value and renews its expiry; eviction, view drops and flush delete it — Task 2.
4. Redis failing during the request (fill or save) reports `database-cache-off`, not `database-not-stored` — Task 3.
5. Returning to a list that shows the line restores the same scroll position, and a `loadMore` response never replaces the line — Task 6.

---

### Task 1: The debug-information setting

**Files:**
- Create: `backend/src/Enum/DebugAudience.php`, `backend/src/Service/Operations/Settings/DebugInformation.php`, `backend/migrations/Version20261208140000.php`
- Modify: `backend/src/Entity/InstanceSetting.php`, `backend/src/Entity/InstanceSettingsUpdate.php`, `backend/src/Dto/Admin/InstanceSettingsRequest.php`, `backend/src/Http/Admin/InstanceSettingsJson.php`, `backend/src/Service/Operations/Settings/InstanceSettings.php`, `backend/tests/Support/SettingsRequests.php`
- Test: `backend/tests/Service/Operations/Settings/DebugInformationTest.php`, `backend/tests/Controller/Admin/AdminSettingsControllerTest.php`

**Interfaces:**
- Produces: `enum App\Enum\DebugAudience: string { case Off = 'off'; case Admins = 'admins'; case Everyone = 'everyone'; }`; `InstanceSettings::debugAudience(): DebugAudience`; `DebugInformation::isShownTo(User $user): bool` (final readonly, depends on `InstanceSettings`); `InstanceSettingsUpdate::$debugAudience = DebugAudience::Off`; JSON/request field `debugInformation` (string, one of the three values).

- [ ] **Step 1: Write the failing tests**
  - `DebugInformationTest::testIsShownToFollowsTheAudience` — data provider over `[audience, isAdmin, expected]`: `off/admin → false`, `off/reader → false`, `admins/admin → true`, `admins/reader → false`, `everyone/admin → true`, `everyone/reader → true`.
  - `AdminSettingsControllerTest::testDebugInformationDefaultsToOffAndRoundTrips` — `GET` reads `'debugInformation' => 'off'`; a `PUT` with `'everyone'` then `GET` reads `'everyone'`.
  - `AdminSettingsControllerTest::testAnUnknownDebugInformationValueIsRejected` — `PUT` with `'sometimes'` → `Response::HTTP_UNPROCESSABLE_ENTITY`.
- [ ] **Step 2: Run them, expect FAIL** — `php bin/phpunit tests/Service/Operations/Settings/DebugInformationTest.php tests/Controller/Admin/AdminSettingsControllerTest.php` → errors on the missing class/field.
- [ ] **Step 3: Implement**
  - Column `#[ORM\Column(name: 'debug_audience', length: 16, enumType: DebugAudience::class, options: ['default' => 'off'])]`, getter `debugAudience()`, applied in `apply()`; the same "default in three places" docblock as `list_cache_enabled`.
  - Migration (same platform guard as `Version20261208090000`): `ALTER TABLE instance_setting ADD debug_audience VARCHAR(16) DEFAULT 'off' NOT NULL`; down drops it.
  - Request field `public string $debugInformation` with `#[Assert\Choice(callback: [DebugAudience::class, 'values'])]`-style validation (add `DebugAudience::values(): list<string>` if no helper exists); `toUpdate()` maps it with `DebugAudience::from()`.
  - `InstanceSettingsJson::current()` adds `'debugInformation' => $this->settings->debugAudience()->value`.
- [ ] **Step 4: Run the tests, expect PASS**; then `docker compose exec php bin/console doctrine:migrations:migrate --no-interaction` (the dev DB is always migrated).
- [ ] **Step 5: Commit** — `feat(#2797): an instance setting names who sees debug information`

### Task 2: Built-at companion and page times in the store

**Files:**
- Create: `backend/src/Service/Library/ListCache/Model/ListPageTimesModel.php`
- Modify: `backend/src/Service/Library/ListCache/ListPageStore.php`
- Test: `backend/tests/Service/Library/ListCache/ListPageStoreTest.php`

**Interfaces:**
- Produces: `final readonly class ListPageTimesModel { public function __construct(public ?\DateTimeImmutable $builtAt, public \DateTimeImmutable $writtenAt) }`; `ListPageStore::findPageTimes(int $userId, string $pageKey): ?ListPageTimesModel` (null when the page is absent). `ListPageStore` gains a `Psr\Clock\ClockInterface $clock` constructor parameter.
- Key: `formatReleaseKey('u:' . $userId . ':b:' . $pageKey)`, value the build's Unix timestamp in seconds, expiry `ListCacheConnection::TTL_SECONDS`.
- Written-at: `now − (TTL_SECONDS − TTL(pageKey))` seconds.

- [ ] **Step 1: Write the failing tests** (MockClock at `2026-12-08 08:41:00 UTC`)
  - `testASavedPageReportsItsBuildTimeAsBothTimes` — save, then `findPageTimes` → `builtAt` and `writtenAt` both `08:41:00`.
  - `testAPatchKeepsTheBuildTimeAndMovesTheWriteTime` — save at 08:41, clock to 08:43, `patchPages` rewriting the page → `builtAt` 08:41, `writtenAt` 08:43, and the built key's TTL equals `TTL_SECONDS` again.
  - `testAPageWithoutACompanionHasNoBuildTime` — `SET` a page key directly (as before this change) → `builtAt` null, `writtenAt` set.
  - `testAMissingPageHasNoTimes` → null.
  - `testEvictionViewDropsAndFlushRemoveTheCompanion` — after each of `evictUser`, `deleteViewPages`, `flushPages`, a raw `EXISTS` on the built key is 0; a patch that deletes a page (closure returns null) deletes its companion too.
  - `testAStaleGenerationSavesNoCompanion` — the existing stale-generation case also leaves no built key.
- [ ] **Step 2: Run, expect FAIL** — `php bin/phpunit tests/Service/Library/ListCache/ListPageStoreTest.php` (Docker leg or with `REDIS_URL`; the native leg skips Redis tests, so run it in `docker compose exec php`).
- [ ] **Step 3: Implement** — `savePageIfGeneration` queues the built key `SET … EX` in the same watched transaction; `patchPage` queues `EXPIRE` on the built key beside its `SET`, or `DEL` beside its `DEL`; `evictUser` and `flushPages` also delete the `:b:` pattern; `deleteViewPages` adds both orders' built keys. `findPageTimes` reads `TTL` of the page and `GET` of the built key in one `run()`.
- [ ] **Step 4: Run, expect PASS** (same command), plus the module's other store users: `php bin/phpunit tests/Service/Library/ListCache`.
- [ ] **Step 5: Commit** — `feat(#2797): the list cache records when each page was built`

### Task 3: The decorator reports where a page came from

**Files:**
- Create: `backend/src/Service/Library/ListCache/Model/ListPageSource.php`, `backend/src/Service/Library/ListCache/Model/ListPageModel.php`
- Modify: `EntryListPages/EntryListPagesInterface.php`, `EntryListPages/CachedEntryListPages.php`, `backend/src/Http/EntryListPageJson.php`, `ListPageRebuilder.php`, `backend/src/Controller/Api/EntryController.php` (call site only), `tests/Support/ListCache/CountingEntryListPages.php`, `tests/Support/ListCache/FakeEntryListPages.php`, and every test calling `buildPageJson`
- Test: `backend/tests/Service/Library/ListCache/EntryListPages/CachedEntryListPagesTest.php`, `backend/tests/Http/EntryListPageJsonTest.php`

**Interfaces:**
- Produces: `enum ListPageSource: string { Cache = 'cache'; DatabaseCached = 'database-cached'; DatabaseNotStored = 'database-not-stored'; DatabaseUncached = 'database-uncached'; DatabaseCacheOff = 'database-cache-off' }`; `final readonly class ListPageModel { public function __construct(public string $json, public ListPageSource $source, public ?string $pageKey = null) }` — `pageKey` set on `Cache` only; `EntryListPagesInterface::buildPage(EntryQuery $query): ListPageModel` (replaces `buildPageJson`).
- Consumes: Task 2's store (unchanged signatures besides the clock).

- [ ] **Step 1: Write the failing tests** in `CachedEntryListPagesTest`:
  - `testAHitReportsCacheWithItsPageKey`, `testAStoredMissReportsDatabaseCached`, `testAMissWhoseSaveLostTheRaceReportsDatabaseNotStored` (advance the generation between read and save via the inner fake), `testAnUncacheableQueryReportsDatabaseUncached` (cursor set), `testASwitchedOffCacheReportsDatabaseCacheOff`, `testRedisFailingDuringTheRequestReportsDatabaseCacheOff` (connection to an unreachable port: the fill falls back and the source is `database-cache-off`).
  - `EntryListPageJsonTest::testThePlainBuilderReportsTheCacheOff` — `source === ListPageSource::DatabaseCacheOff`.
- [ ] **Step 2: Run, expect FAIL** — `docker compose exec php bin/phpunit tests/Service/Library/ListCache/EntryListPages tests/Http/EntryListPageJsonTest.php`.
- [ ] **Step 3: Implement** — the decorator decides the source from: `fromQuery()` null → uncached; `!isAvailable()` → cache-off; hit → cache; after a fill, `savePageIfGeneration` true → cached, false and the store still available → not stored, false and no longer available → cache-off. The rebuilder and controller read `->json`. Rename every `buildPageJson` call.
- [ ] **Step 4: Run, expect PASS** — the command above plus `php bin/phpunit tests/Controller/Api/EntryListCacheTest.php tests/Service/Library/ListCache tests/Service/Operations/Worker/Handler/RebuildListPagesHandlerTest.php` in the php container.
- [ ] **Step 5: Commit** — `feat(#2797): every list page says whether it came from the cache`

### Task 4: Debug headers on the list response

**Files:**
- Create: `backend/src/Http/ListSourceHeaders.php`
- Modify: `backend/src/Controller/Api/EntryController.php` (`list()`: the For you, muted and cached returns)
- Test: `backend/tests/Controller/Api/EntryListSourceHeadersTest.php`

**Interfaces:**
- Consumes: `DebugInformation::isShownTo()` (Task 1), `ListPageStore::findPageTimes()` (Task 2), `ListPageModel` / `ListPageSource` (Task 3).
- Produces: `final readonly class ListSourceHeaders` with `withSource(JsonResponse $response, ListPageSource $source, ?string $pageKey): JsonResponse`; it reads the user from `Security` and the request from `RequestStack`, returns the response untouched for an uncovered user, otherwise sets `X-List-Source`, on `cache` the two time headers from `findPageTimes(userId, pageKey)`, and `Server-Timing: app;dur=<ms>`. For you and the muted listing call it with `ListPageSource::DatabaseUncached, null`.

- [ ] **Step 1: Write the failing tests** (Docker leg; list cache on; `SwitchesListCache` helpers):
  - `testAnUncoveredReaderGetsNoDebugHeaders` — setting `admins`, non-admin, two list calls → none of `X-List-Source`, `X-List-Built-At`, `X-List-Written-At`, `Server-Timing`; and a spy store/counter shows `findPageTimes` was not called.
  - `testTheFirstCallIsCachedNowAndTheSecondAHit` — setting `everyone`: first `GET /api/entries?limit=100&view=all` → `database-cached`, no time headers; second → `cache`, both times ISO UTC, `Server-Timing` matches `/^app;dur=\d+$/`.
  - `testALaterPageIsNotCached` — with `cursor` → `database-uncached`.
  - `testForYouAndTheMutedListAreNotCached` — `view=for-you` and the muted listing → `database-uncached`.
  - `testTheSwitchedOffCacheSaysSo` — `listCacheEnabled` false → `database-cache-off`.
- [ ] **Step 2: Run, expect FAIL** — `docker compose exec php bin/phpunit tests/Controller/Api/EntryListSourceHeadersTest.php`.
- [ ] **Step 3: Implement** — the controller wraps its three `JsonResponse`s with `withSource()`; nothing else moves into the controller (`ThinControllerRule`).
- [ ] **Step 4: Run, expect PASS**; `composer stan` on the changed files.
- [ ] **Step 5: Commit** — `feat(#2797): covered accounts get the list's source and timings as headers`

### Task 5: The setting in admin settings

**Files:**
- Modify: `frontend/src/app/settings/admin/admin-settings/admin-settings-api.ts`, `admin-settings.component.ts`, `admin-settings.component.html`, `frontend/public/i18n/{en,de,fr,es}.json`
- Test: `frontend/src/app/settings/admin/admin-settings/admin-settings.component.spec.ts`

**Interfaces:**
- Produces: `type DebugInformation = 'off' | 'admins' | 'everyone'`; `debugInformation` on both the settings read and the update payload; i18n keys `settings.instance.debugInformation`, `settings.instance.debugInformationHint`, `settings.instance.debugAudience.off|admins|everyone`.

- [ ] **Step 1: Write the failing spec** — `shows the debug-information choice with the stored value` (loaded `admins` → the `admins` segment is selected) and `picking a debug audience saves it with the rest of the settings` (pick `everyone` → the PUT body carries `debugInformation: 'everyone'` and the other fields unchanged).
- [ ] **Step 2: Run, expect FAIL** — `docker compose exec -T frontend npx jest src/app/settings/admin/admin-settings`.
- [ ] **Step 3: Implement** — an `app-settings-row` (stackable) after the list-cache row holding `app-segmented-choice` with options `['off','admins','everyone']`, `labelPrefix="settings.instance.debugAudience."`; it shows whether or not Redis is configured. en copy: title `Show debug information`, hint `Opens every list with a line saying whether it came from the cache or the database, with its timings.`, options `Off` / `Admins only` / `Everyone`.
- [ ] **Step 4: Run, expect PASS.**
- [ ] **Step 5: Commit** — `feat(#2797): admins choose who sees debug information`

### Task 6: The line above the first entry

**Files:**
- Create: `frontend/src/app/reader/list/list-source-line/list-source-line.component.{ts,html,scss,spec.ts}`, `frontend/src/app/reader/state/list-debug.ts`, `frontend/e2e/list-source-line.spec.ts`
- Modify: `frontend/src/app/reader/reader-api.ts`, `frontend/src/app/reader/state/list-page.ts`, `frontend/src/app/reader/state/entries.store.ts`, `frontend/src/app/reader/list/entry-list/entry-list.component.{ts,html,scss}`, `frontend/src/app/reader/shell/reader-shell.component.html`, `frontend/public/i18n/{en,de,fr,es}.json`
- Test: `reader-api.spec.ts`, `entries.store.spec.ts`, `list-source-line.component.spec.ts`, `entry-list.component.spec.ts`

**Interfaces:**
- Produces: `interface ListDebug { source: ListSource; builtAt: string | null; writtenAt: string | null; serverMs: number | null; totalMs: number }` with `type ListSource = 'cache' | 'database-cached' | 'database-not-stored' | 'database-uncached' | 'database-cache-off'`, and `parseListDebug(headers: HttpHeaders, totalMs: number): ListDebug | null` (null when `X-List-Source` is absent or unknown) in `state/list-debug.ts`; `ListPage.debug?: ListDebug | null`; `EntriesStore.listDebug: Signal<ListDebug | null>`; `EntryListComponent` input `listDebug = input<ListDebug | null>(null)`; `<app-list-source-line [debug]>`.

- [ ] **Step 1: Write the failing specs**
  - `reader-api.spec`: `reads the list's debug headers and times the request` — flush a response with `X-List-Source: cache`, both time headers and `Server-Timing: app;dur=6` → `page.debug` has `source 'cache'`, `serverMs 6`, `totalMs ≥ 0`; `has no debug without the headers` → `debug` null.
  - `entries.store.spec`: `a first page sets the list debug and a later page leaves it` — load → `listDebug()` equals the page's; `loadMore` with a different debug → unchanged; a failed load → null.
  - `list-source-line.component.spec`: one case per source rendering the exact en copy, times in the reader's locale (`HH:mm` today, date and time otherwise), `built —` when `builtAt` is null.
  - `entry-list.component.spec`: `renders the source line above the first row in list and magazine layouts` — with `listDebug` set the line is the first child of `.rows` before `.top-block`; null → absent.
- [ ] **Step 2: Run, expect FAIL** — `docker compose exec -T frontend npx jest src/app/reader/reader-api.spec.ts src/app/reader/state/entries.store.spec.ts src/app/reader/list/list-source-line src/app/reader/list/entry-list`.
- [ ] **Step 3: Implement** — `entries()` requests with `observe: 'response'`, takes `performance.now()` around the call, and attaches `parseListDebug(...)` to the mapped page (trending keeps its own endpoint and no debug). The store sets `listDebug` in `load()`'s `next`, clears it on error and on `dropList`, never in `loadMore`. The line: one small muted full-width line (`text-scaled` tokens, wraps on phones) rendered first inside `.rows` in both layout branches, before the `top-block`.
- [ ] **Step 4: Run, expect PASS.**
- [ ] **Step 5: Write the Playwright spec** `e2e/list-source-line.spec.ts` (owns its data: stubs `GET /api/entries*` with a fixture page and the debug headers): the line shows the copy in `list` and in `magazine`; after opening an entry, scrolling, going back, the same entry is at the same viewport offset as before (compare `boundingBox().y` within 1 px); run with the stub headers removed → no line. Run: `cd frontend && npx playwright test e2e/list-source-line.spec.ts` → PASS.
- [ ] **Step 6: Commit** — `feat(#2797): the list opens with where it came from and how long it took`
