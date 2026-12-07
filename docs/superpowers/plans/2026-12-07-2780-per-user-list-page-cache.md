# Per-User Cached List Pages Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The first page of each main entry list a user opened in the last 14 days comes straight from Redis. One read, no DB call, and the bytes are the same as the DB-built page.

**Architecture:**
- **Decorator.** `GET /api/entries` renders through `EntryListPagesInterface`. The plain implementation (`src/Http/EntryListPageJson`) builds the JSON from the DB. `CachedEntryListPages` wraps it, and a selector returns the cached one only when `REDIS_URL` is set.
- **Freshness has three sources:**
  - A kernel-response listener patches or evicts the caller's pages after their own writes.
  - A DBAL middleware raises a "content changed" flag after any committed write to a table a page reads.
  - A worker job, once a minute, rebuilds the opened views of dirty users.
- **No overwrite race.** A per-user generation counter stops a build that began before a write from overwriting the newer state.

**Tech Stack:** Symfony 8.1 and PHP 8.5 with ext-redis (`\Redis` from `RedisConnectionFactory`, #2777), Doctrine DBAL middleware, Symfony Scheduler, Valkey 8.

**Spec:** GitHub issue #2780 (sections "What is cached", "Building", "Freshness", "Tests"). Parent epic #2776; #2779 (lazy per-user state) has shipped.

## Global Constraints

- **Caches are decorators.**
  - `EntryListPageJson` is the real implementation. `CachedEntryListPages` wraps it behind the same `EntryListPagesInterface`.
  - With `REDIS_URL` empty, `ListCacheSelector` hands out the plain implementation.
  - No cache code goes in a controller, or in any service or repository that writes.
- **Redis never breaks a request or a command.**
  - Every Redis call catches `\RedisException`, logs one warning, and acts as a miss or a no-op.
  - After the first failure, a process skips Redis for the rest of the request or message.
- **A page is cacheable only when** `cursor === null`, `limit === EntryQuery::MAX_LIMIT` (100), the view is `all` or `unread`, there is no label scope, and the list is not the muted listing. Scope by subscription, tag, group or network is part of the key.
  - Every other request never touches Redis.
  - Label views are out: a label scope requires `favorites` or `kept`.
- **Keys** start with `list-cache%env(default::TEST_TOKEN)%:`.
  - Pages expire after 1 296 000 s (15 days).
  - Opens older than 14 days (1 209 600 s) are dropped along with their pages.
- **Layering.**
  - Domain knows no HTTP: the route listener lives in `src/EventListener`, and the JSON builder in `src/Http`.
  - `App\Doctrine` imports no Service. It owns `ContentWriteObserverInterface`, which the ListCache module implements.
- **Redis in tests.**
  - Tests that need a live Redis skip as `RedisProbeTest` does, when `getenv('REDIS_URL') === ''`. The native SQLite leg runs without Redis, while the Docker MySQL leg and CI's MySQL leg run them.
  - Every Redis test deletes its own prefix in `setUp`.
- **Worker schedule.** The new `WorkerSchedule` entry goes **last**: the scheduler checkpoint stores a position.
- **Commits** use `feat(#2780): lower-case summary` with no attribution. Gates follow CLAUDE.md's cadence; the full set runs once before the PR.

## Review Focus

1. **Redis unreachable or black-holed** (`REDIS_URL=redis://127.0.0.1:1`, or a host that drops packets).
   - Lists, `/api/health` and `app:list-cache:warm` still answer, from the DB.
   - One request makes at most one connection attempt. Task 2 pins this.
2. **A page holding an empty JSON object (`{}`)** comes out of a read-state patch still `{}`, not `[]`. Task 1 pins this.
3. **A rebuild that started before a write** must not overwrite the patched or evicted page when it finishes. Task 2 pins this through the generation guard.
4. **A write inside a transaction that rolls back** raises no flag. A committed write raises it only after commit, so a worker never rebuilds from data that is not yet committed. Task 5 pins this.
5. **A deeper page, a limit below 100, a muted list, Favorites, search or For you** returns exactly what it does today and makes no Redis call. Task 3 pins this.

---

### Task 1: View key and read-state patch (pure logic)

**Files:**
- Create: `backend/src/Service/Library/ListCache/Model/ListViewModel.php`, `backend/src/Service/Library/ListCache/Model/ReadStateModel.php`, `backend/src/Service/Library/ListCache/Support/ListPagePatch.php`
- Test: `backend/tests/Service/Library/ListCache/Model/ListViewModelTest.php`, `backend/tests/Service/Library/ListCache/Support/ListPagePatchTest.php`

**Interfaces:**
- Produces: `ListViewModel` (view, subscriptionId, tagId, `?NetworkScope`, `?FeedGroup`; no order and no user):
  - `static fromQuery(EntryQuery $query): ?self`: null when the query is not cacheable, per Global Constraints.
  - `toKey(): string` and `static fromKey(string $key): self`.
  - `toQuery(int $userId, ListOrder $order): EntryQuery`.
  - `pageKey(ListOrder $order): string`: `toKey() . '|' . $order->value`.
  - `isUnreadView(): bool`.
- Produces: `ReadStateModel(?bool $isHidden, ?bool $isViewed)`, where null means unchanged.
- Produces: `ListPagePatch::withReadStates(string $pageJson, array $states, bool $isUnreadView): ?string`.
  - `$states` is `array<int, ReadStateModel>`, keyed by entry id.
  - Null means the page must be evicted.

- [ ] **Step 1: Write the failing tests.**
  - `ListViewModelTest`:
    - `testRoundTripsEveryScope`: unread, all, subscription 7, tag 3, group `tags`, network `bluesky`+`profiles`. `fromKey(toKey())` equals the original, and `toQuery(5, OldestFirst)` keeps the view, scope and order, has limit 100 and no cursor.
    - `testRefusesUncacheableQueries`: a cursor, limit 50, view favorites, a label scope, and `requireMutedListing()` each give null.
    - `testKeysDifferPerScope`: subscription 7 and tag 7 give different keys.
  - `ListPagePatchTest`:
    - `testSetsFlagsOnRowsAndNestedCopies`: entry 2 is a top-level row and entry 9 sits in row 1's `duplicates`. Both get `isHidden: true`, and `isViewed` stays as it was.
    - `testUnreadViewDropsRowsThatBecameHidden`: in the unread view, row 2 is removed and `nextCursor` is unchanged.
    - `testUnreadViewEvictsOnMarkUnread`: `isHidden: false` for any id on an unread page returns null.
    - `testLeavesEmptyObjectsAsObjects`: a row field holding `{}` is still `{}` in the output (Review Focus 2).
    - `testUntouchedPageComesBackUnchanged`: ids that are not on the page return the input string as is.
- [ ] **Step 2: Run** `php bin/phpunit tests/Service/Library/ListCache`. Expected: FAIL, the classes are missing.
- [ ] **Step 3: Implement.**
  - The key is a canonical, order-independent string such as `v=unread;s=7;t=;g=;n=bluesky:profiles`. `fromKey` throws `\InvalidArgumentException` on a malformed key.
  - `ListPagePatch` decodes **without** the assoc flag (objects stay `stdClass`) and walks `entries[*]`, `duplicates[*]` and `foldedShares[*]`.
  - It re-encodes with `JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT`, which are `JsonResponse`'s default flags. The literal is used because Service may not name `JsonResponse`.
- [ ] **Step 4: Run** the same command. Expected: PASS. Also run `composer cs` and `composer stan` on the new files.
- [ ] **Step 5: Commit** `feat(#2780): a list view key and the read-state patch of a stored page`

### Task 2: The Redis page store

**Files:**
- Create: `backend/src/Service/Library/ListCache/ListPageStore.php`
- Modify: `backend/config/services.yaml` (bind `string $listCachePrefix: 'list-cache%env(default::TEST_TOKEN)%:'`)
- Test: `backend/tests/Service/Library/ListCache/ListPageStoreTest.php`

**Interfaces:**
- Consumes: `RedisConnectionFactory` (`isConfigured()`, `buildConnection(): \Redis`), `LoggerInterface`, and `ClockInterface` (Symfony clock, as elsewhere in src).
- Produces `ListPageStore`. It is stateful: it memoises the connection and a "down" mark, and implements `ResetInterface`.

| Method | What it does |
|---|---|
| `isAvailable(): bool` | Configured and not marked down |
| `findPage(int $userId, string $pageKey): ?string` | The stored page, or null |
| `readGeneration(int $userId): int` | The user's generation counter |
| `savePageIfGeneration(int $userId, string $pageKey, string $pageJson, int $generation): bool` | WATCH the generation key, then MULTI: SET with EX 1296000, SADD into the user's page-key set, EXEC. False when the generation moved |
| `patchPages(int $userId, \Closure $patch): void` | INCR the generation, then for each of the user's page keys: WATCH, GET, `$patch(string $pageKey, string $json): ?string`, then MULTI SET or DEL, EXEC. A failed EXEC deletes that key |
| `evictUser(int $userId): void` | INCR the generation, then delete every page key of the user |
| `recordOpen(int $userId, string $viewKey): bool` | ZADD into the user's opens and into the users-with-opens zset, both scored now. True when the view is new |
| `findOpenedViewKeys(int $userId): list<string>` | Drops opens older than 14 days first, and deletes their pages |
| `findUsersWithOpens(): list<int>` | Also trimmed to 14 days |
| `markUserDirty(int $userId): void`, `takeDirtyUsers(int $limit): list<int>` | SADD and SPOP count |
| `markContentChanged(): void`, `takeContentChanged(): bool` | SET a flag, and GETDEL it |
| `flushPages(): void` | SCAN for `{prefix}u:*:p:*` and DEL in batches; opens are kept |

- [ ] **Step 1: Write the failing tests.** All of them skip when `REDIS_URL` is empty, except the two marked "always".
  - `testSavesAndFindsAPage`.
  - `testStaleGenerationIsNotSaved`: read the generation, `evictUser`, then save with the old generation. The result is false and `findPage` is null (Review Focus 3).
  - `testPatchBumpsGenerationAndRewritesPages`.
  - `testEvictUserLeavesOtherUsers`.
  - `testRecordOpenIsNewOnlyOnce`.
  - `testOldOpensAndTheirPagesAreDropped`, with a mock clock 15 days on.
  - `testDirtyUsersAreTakenOnce`.
  - `testContentFlagIsTakenOnce`.
  - `testFlushPagesKeepsOpens`.
  - Always: `testUnconfiguredStoreIsUnavailableAndMisses`, with `new RedisConnectionFactory('')`.
  - Always: `testUnreachableRedisMissesAndTriesOnce`, with `redis://127.0.0.1:1`. Call `findPage` 3 times and `readGeneration` once. Every call misses, and a counting `RedisConnectionFactory` double, or the logger, records exactly one connection attempt (Review Focus 1).
- [ ] **Step 2: Run** `docker compose exec php php bin/phpunit tests/Service/Library/ListCache/ListPageStoreTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement.**
  - Key layout under the prefix:
    - `u:{id}:gen`
    - `u:{id}:pages` (a set)
    - `u:{id}:p:{pageKey}`
    - `u:{id}:opens` (a zset)
    - `users` (a zset)
    - `dirty` (a set)
    - `content` (a string)
  - The opens zsets also get EX 1296000.
- [ ] **Step 4: Run** the tests in Docker (all pass) and natively with `php bin/phpunit tests/Service/Library/ListCache` (the Redis tests skip, the two "always" tests pass).
- [ ] **Step 5: Commit** `feat(#2780): a per-user page store in redis that never fails a caller`

### Task 3: The page interface, its plain and cached implementations

**Files:**
- Create: `backend/src/Service/Library/ListCache/EntryListPages/EntryListPagesInterface.php`, `backend/src/Service/Library/ListCache/EntryListPages/CachedEntryListPages.php`, `backend/src/Service/Library/ListCache/ListCacheSelector.php`, `backend/src/Http/EntryListPageJson.php`
- Modify: `backend/src/Controller/Api/EntryController.php`: the non-muted branch returns `JsonResponse::fromJsonString($this->pages->buildPageJson($query))`, and `EntryListRepository` and `EntryPage` drop from its constructor if unused.
- Modify: `backend/config/services.yaml`:
  - Alias `EntryListPagesInterface` to a service built by `ListCacheSelector::selectEntryListPages`.
  - `CachedEntryListPages` gets `$inner: '@App\Http\EntryListPageJson'`.
- Test: `backend/tests/Http/EntryListPageJsonTest.php`, `backend/tests/Service/Library/ListCache/EntryListPages/CachedEntryListPagesTest.php`, `backend/tests/Controller/Api/EntryListCacheTest.php`, and `backend/tests/Controller/HealthControllerTest.php` (one new case).

**Interfaces:**
- Consumes: `ListViewModel` (Task 1) and `ListPageStore` (Task 2).
- Produces: `EntryListPagesInterface::buildPageJson(EntryQuery $query): string`.
  - The plain implementation is `listForUser` + `enrichContent` + `EntryPage::from`, encoded with `JsonResponse::DEFAULT_ENCODING_OPTIONS`.
- Produces: `CachedEntryListPages`. For a cacheable query, in order:
  1. `recordOpen`; when the view is new, `markUserDirty`, so the worker builds the other order.
  2. Read the generation.
  3. `findPage`, which returns the page on a hit.
  4. On a miss, call the inner implementation and `savePageIfGeneration`.
  - For anything else it delegates straight to the inner implementation.
- Produces: `ListCacheSelector::selectEntryListPages(EntryListPagesInterface $plain, CachedEntryListPages $cached): EntryListPagesInterface`.

- [ ] **Step 1: Write the failing tests.**
  - `EntryListPageJsonTest::testEqualsTheControllerPage`: decoded, the output equals what `GET /api/entries?limit=100` answered before this task, using the same fixture.
  - `CachedEntryListPagesTest`, with an inner double counting calls (Redis-skipped):
    - `testSecondCallIsServedFromRedis`: inner is called once.
    - `testUncacheableQueriesNeverTouchRedis`: cursor, limit 50, favorites, muted. Inner runs each time and the store holds no key (Review Focus 5).
    - `testFirstOpenMarksUserDirty`.
  - `EntryListCacheTest` (WebTestCase, Redis-skipped): `testCachedPageEqualsDbPage`.
    - Fetch `?view=unread&limit=100` twice; the second answer is byte-equal to the first.
    - Then compare it with `EntryListPageJson` built directly.
    - Repeat for all, subscription, tag, group, network, and both orders.
  - `testListFallsBackToDbWhenRedisIsUnreachable` (always runs): boot with `REDIS_URL=redis://127.0.0.1:1`. The list returns 200 with the DB page.
  - `HealthControllerTest::testHealthStaysOkWithUnreachableRedis` (always runs).
- [ ] **Step 2: Run** the four test files, natively and in Docker. Expected: FAIL.
- [ ] **Step 3: Implement** as in the Interfaces block. Keep the controller action free of cache knowledge: it only swaps one collaborator.
- [ ] **Step 4: Run** the files plus `tests/Controller/Api/EntryControllerTest.php` (no regressions), natively and in Docker. Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2780): the first page of a main list comes from redis when it holds one`

### Task 4: The caller's own writes patch or evict their pages

**Files:**
- Create: `backend/src/Service/Library/ListCache/ListPageInvalidator.php`, `backend/src/EventListener/ListCacheInvalidationListener.php`
- Test: `backend/tests/Service/Library/ListCache/ListPageInvalidatorTest.php`, `backend/tests/EventListener/ListCacheInvalidationListenerTest.php`, and `backend/tests/Controller/Api/EntryListCacheTest.php` (extend)

**Interfaces:**
- Consumes: `ListPageStore`, `ListViewModel::fromKey(...)->isUnreadView()` and `ListPagePatch::withReadStates`.
- Produces: `ListPageInvalidator`. Each method is a no-op when `!isAvailable()`.
  - `patchReadStates(int $userId, array $states): void`, with `array<int, ReadStateModel>`: `patchPages` with `ListPagePatch`, then `markUserDirty`, because copies of the entry change by bulk SQL.
  - `evictUser(int $userId): void`: evict, then mark dirty.
- Produces: `ListCacheInvalidationListener` on `KernelEvents::RESPONSE`. It fires for a main request only, with a 2xx status, a method that is not GET, HEAD or OPTIONS, a path under `/api/`, and an authenticated `User`.
  - **`api_entries_state` (PATCH):**
    - Read `state.isHidden` and `state.isViewed` from the response body and patch that entry.
    - When the request body sets any field besides `isHidden`/`isViewed` (favorite, kept, share: these can lift a mute), `evictUser` instead.
  - **`api_entries_mark_read_batch`:** the `ids` in the request body are patched with `ReadStateModel(true, null)`.
  - **`NEUTRAL_ROUTES`** do nothing. This is a `const array` of route names that write nothing a list page shows and that a reading session calls often.
    - It starts with `api_entries_states` (the lazy-state POST).
    - Add each route the reader's scroll/open/complete flow POSTs to that writes nothing a page shows, such as `/complete` and the client error report. Find them in `frontend/src/app/reader` and `frontend/src/app/core` API calls, and add each with a one-line reason.
  - **Every other route:** `evictUser`. Over-evicting only costs a miss; under-evicting shows a wrong list.

- [ ] **Step 1: Write the failing tests.**
  - `ListCacheInvalidationListenerTest::testEveryNeutralRouteExists`: each `NEUTRAL_ROUTES` name exists in the router.
  - `testGetAndFailedRequestsDoNothing`, with a spy invalidator.
  - `EntryListCacheTest`: each case warms `unread` and `all` (both orders), performs the write over HTTP, then asserts that every warmed page fetched again equals the DB-built page:
    - `testMarkReadPatchesInPlace`: PATCH `isHidden: true`. The unread page lacks the row, the all page shows it as read, and **no** DB list query ran (assert the inner builder was not called, through a counting decorator in the test container).
    - `testMarkUnreadEvictsUnreadPages`.
    - `testOpenMarksViewed`: PATCH `isViewed: true`.
    - `testBatchMarkReadPatches`.
    - `testStarEvicts`: PATCH `isFavorite: true`.
    - `testMarkAllReadEvicts`: POST `/api/entries/mark-read`.
    - `testMuteTermEvicts`: POST a muted term that matches a cached row.
    - `testUnsubscribeEvicts`.
    - `testSubscriptionRenameEvicts`.
- [ ] **Step 2: Run** them in Docker. Expected: FAIL.
- [ ] **Step 3: Implement** the listener and the invalidator. Read request and response JSON with `JSON_THROW_ON_ERROR`. A body that does not decode means `evictUser`.
- [ ] **Step 4: Run** them in Docker (PASS), and natively (Redis cases skip; the route test passes).
- [ ] **Step 5: Commit** `feat(#2780): a reader's own writes patch or evict their cached pages`

### Task 5: Committed content writes raise the content flag

**Files:**
- Create: `backend/src/Doctrine/ContentWrite/ContentWriteObserverInterface.php`, `backend/src/Doctrine/ContentWrite/ContentWriteMiddleware.php`, `backend/src/Doctrine/ContentWrite/ContentWriteDriver.php`, `backend/src/Doctrine/ContentWrite/ContentWriteConnection.php`, `backend/src/Doctrine/ContentWrite/WrittenTables.php`, `backend/src/Service/Library/ListCache/ListContentWrites.php`
- Test: `backend/tests/Doctrine/ContentWrite/WrittenTablesTest.php`, `backend/tests/Doctrine/ContentWrite/ContentWriteConnectionTest.php`, `backend/tests/Service/Library/ListCache/ListContentWritesTest.php`

**Interfaces:**
- Produces: `ContentWriteObserverInterface::recordWrites(list<string> $tables): void`.
- Produces: `WrittenTables::fromSql(string $sql): list<string>`. Table names written by `INSERT [OR IGNORE|IGNORE] INTO`, `REPLACE INTO`, `UPDATE` and `DELETE FROM`, unquoted (backticks or double quotes); an empty list for anything else.
- Produces: `ContentWriteMiddleware`, registered with DoctrineBundle's `#[AsMiddleware]`. Its connection wrapper:
  - Collects written tables on `exec` and on a prepared statement's `execute`.
  - Holds them while a transaction is open: `beginTransaction` starts collecting, `commit` reports, and `rollBack` drops them.
  - Outside a transaction it reports straight after the statement.
- Produces: `ListContentWrites implements ContentWriteObserverInterface`. It calls `markContentChanged()` when any table is in `WATCHED_TABLES` and the store is available.

- [ ] **Step 1: Write the failing tests.**
  - `WrittenTablesTest`: one case per statement shape on both dialects, including the DQL-generated `UPDATE entry_state …` and `INSERT INTO entry (…) SELECT …`. A SELECT gives `[]`.
  - `ContentWriteConnectionTest` (SQLite in-memory connection with the middleware, plus a spy observer):
    - `testAutocommitWriteReportsAtOnce`.
    - `testTransactionReportsOnlyAtCommit`: nothing is seen before `commit` (Review Focus 4).
    - `testRollbackReportsNothing`.
    - `testReadsReportNothing`.
  - `ListContentWritesTest::testWatchedTablesCoverEveryTableAPageReads`:
    - Seed one entry with every enrichment a list row carries: link card, shared link, category, thread child, folded share, duplicate copy, share enrichment, Lemmy community. Reuse the fixtures `EntryControllerTest` builds them with.
    - Build its page through `EntryListPageJson` with DBAL's logging middleware collecting SQL.
    - Extract every table after `FROM`/`JOIN`, and assert each is in `ListContentWrites::WATCHED_TABLES`.
    - This test pins the list. A page that starts reading a new table fails it until the table is watched.
  - `testUnwatchedWriteRaisesNothing` (Redis-skipped), e.g. `messenger_messages`.
- [ ] **Step 2: Run** them natively. Expected: FAIL.
- [ ] **Step 3: Implement.** Build on DBAL's `AbstractDriverMiddleware`, `AbstractConnectionMiddleware` and `AbstractStatementMiddleware`; check the DBAL 4 signatures in Context7 first.
- [ ] **Step 4: Run** them natively and in Docker, plus `composer test:parallel` on a sample that writes a lot (`tests/Service/Ingestion`), to check the middleware costs nothing visible. Expected: PASS.
- [ ] **Step 5: Commit** `feat(#2780): committed writes to tables a list page reads mark the cached pages stale`

### Task 6: The worker rebuild, the warm command, start-up and docs

**Files:**
- Create: `backend/src/Service/Library/ListCache/ListPageRebuilder.php`, `backend/src/Service/Operations/Worker/Message/RebuildListPages.php`, `backend/src/Service/Operations/Worker/Handler/RebuildListPagesHandler.php`, `backend/src/Command/ListCacheWarmCommand.php`, `backend/src/Service/Library/ListCache/ListCacheClearer.php` (a `CacheClearerInterface` that calls `flushPages()`), `docs/list-cache.md`
- Modify: `backend/src/Service/Operations/Worker/WorkerSchedule.php` (append `RecurringMessage::every('1 minute', new RebuildListPages())` **last**), `backend/config/services.yaml` (`ListPageRebuilder` gets `$pages: '@App\Http\EntryListPageJson'`), `scripts/prod-start.sh` (after the migrations up-to-date check: when `prod_uses_redis`, `run_step 'Warming the list cache' prod_compose exec -T -u www-data php bin/console app:list-cache:warm`), `docs/local-docker.md` (one line: after changing a list row's JSON, run `bin/console app:list-cache:warm` or `cache:clear`)
- Test: `backend/tests/Service/Library/ListCache/ListPageRebuilderTest.php`, `backend/tests/Service/Operations/Worker/Handler/RebuildListPagesHandlerTest.php`, `backend/tests/Command/ListCacheWarmCommandTest.php`, and the `scripts/test/` case for prod-start if one covers its step list

**Interfaces:**
- Consumes: `ListPageStore`, `ListViewModel` and the plain `EntryListPagesInterface`.
- Produces: `ListPageRebuilder`, with `USERS_PER_TICK = 20`.
  - `rebuildUser(int $userId): void`: for each of `findOpenedViewKeys` × both `ListOrder` cases, read the generation, build, and `savePageIfGeneration`. Then `EntityManagerInterface::clear()`.
  - `rebuildDirty(): void`:
    1. When `takeContentChanged()` is true, mark every user from `findUsersWithOpens()` dirty. This happens before any build, so a write during the build raises the flag again.
    2. `takeDirtyUsers(USERS_PER_TICK)`, then `rebuildUser` for each.
  - `rebuildEveryone(): void`: `flushPages()`, then `rebuildUser` for each user with opens.
  - Each method returns at once when `!isAvailable()`.
- Produces: `app:list-cache:warm`.
  - No Redis: it prints `Redis is not configured.` and returns SUCCESS.
  - Redis unreachable: it prints a warning and returns SUCCESS. It never fails a start.
  - Otherwise it runs `rebuildEveryone()` and prints the user count.

- [ ] **Step 1: Write the failing tests** (Redis-skipped unless noted).
  - `ListPageRebuilderTest::testRebuildsBothOrdersOfOpenedViews`.
  - `testContentFlagRebuildsEveryUserWithOpens`.
  - `testCapsUsersPerTickAndKeepsTheRest`: 25 dirty users leave 5 dirty.
  - `testBuildStartedBeforeAnEvictionIsNotSaved`.
  - `RebuildListPagesHandlerTest::testNewEntryShowsAfterOneTick`:
    1. Warm unread.
    2. Ingest an entry through `EntryIngestor` and flush (the real middleware raises the flag).
    3. Invoke the handler. The cached page equals the DB page and holds the entry.
  - `testDeletedEntryLeavesAfterOneTick`: an entry pruned via `RetentionRepository::deleteUnprotectedEntries`, which is bulk SQL.
  - `ListCacheWarmCommandTest`:
    - `testUnconfiguredSucceeds` (always).
    - `testUnreachableSucceedsWithWarning` (always).
    - `testWarmsEveryUserWithOpens`.
  - `WorkerScheduleTest`, if it exists: the new message is last.
- [ ] **Step 2: Run** them natively and in Docker. Expected: FAIL.
- [ ] **Step 3: Implement.** `docs/list-cache.md`, at most one screen, covers:
  - what is cached, and when it is not;
  - the key layout;
  - the three freshness sources and the generation guard;
  - the cost: while a reader is active, the worker rebuilds their opened views at most once a minute;
  - how to clear it.
- [ ] **Step 4: Run** the tests natively and in Docker, plus `bash -n scripts/prod-start.sh` and `shellcheck scripts/prod-start.sh`. Expected: PASS and clean.
- [ ] **Step 5: Commit** `feat(#2780): the worker keeps opened list pages warm and a start warms them`
