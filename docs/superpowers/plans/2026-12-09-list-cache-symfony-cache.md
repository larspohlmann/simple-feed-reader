# List cache on Symfony's cache component Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Run the list cache on a `FilesystemAdapter` or `RedisAdapter` pool picked from the instance setting, with a general `user_change` log keeping cached pages correct, so Strato caches list pages too.

**Architecture:** `CachedEntryListPages` stays the decorator around `EntryListPagesInterface`. Pages, opens and marks become items in one of two framework pools (`list_cache.filesystem`, `list_cache.redis`) that `ListCachePool` resolves per request from `InstanceSetting.listCacheStore`. Freshness moves from Redis `WATCH`/`INCR` to `user_change` (new `Service/Foundation/UserChanges` module): each page carries the reader's latest change id as its stamp, and on read the changes after the stamp are applied (read state) or force a miss (anything else). Rebuilds run on Docker's one-minute worker message and in a new last-running Strato tick sweep, both within a time budget.

**Tech Stack:** PHP 8.5, Symfony 8.1 (`symfony/cache` pools, `symfony/uid`, `symfony/clock`), Doctrine ORM/DBAL on MySQL 8.4 and SQLite, PHPUnit 12, Angular 20 + Transloco + Jest.

**Spec:** `docs/superpowers/specs/2026-12-09-list-cache-symfony-cache-design.md` (approved; every decision in it is final). Read it before any task.

## Global Constraints

- **Every cache is a decorator** around the uncached service behind its interface: `CachedEntryListPages` wraps `EntryListPagesInterface`; callers (`EntryController`, the rebuilder's builder) never know a cache exists. With the store off, the plain service runs.
- **No `flock` anywhere, and never `$pool->get($key, $callback)`** (its stampede protection locks through `LockRegistry`). Use `getItem()`/`save()`/`deleteItems()`/`clear($prefix)` only. No `symfony/lock`, no `TagAwareAdapter`, no `DoctrineDbalAdapter` (declined; the stores are Filesystem and Redis only).
- **A cache failure never fails a request or a command.** An unreachable Redis or an unwritable directory degrades to the database; each process pays at most one connect timeout, then the store is marked down until `reset()`.
- **Queries live in `src/Repository`** (`QueriesLiveInRepositoriesRule`); services orchestrate. `user_change` inserts go through DBAL in the repository, never a whole-EntityManager `flush()` from the response listener.
- **Domain code knows no HTTP** (`DomainKnowsNoHttpRule`): nothing under `Service/`, `Repository/`, `Entity/`, `Enum/`, `Doctrine/` imports `App\Http`, `App\Dto` or HttpFoundation.
- **HTTP status via `Response::HTTP_*`**, in `src` and tests, never a literal.
- **No PHPStan ignores, no baselines, no edits under `backend/tests/PhpStan`.** Fix the code.
- **Every touched `src` file is PHPMD-clean** (`vendor/bin/phpmd analyze <file>`), not merely free of new findings; no count-driven class splits.
- **phptramp:** no new chain of 4+ methods forwarding a value none of them reads across 2+ classes.
- **Migrations work on both MySQL and SQLite** (both are production engines); every migration branches per platform and aborts on any other.
- **Datetimes stored as naive UTC.**
- **The content token stays on every watched write, `entry_state` included** (`ListContentWrites` and `ListContentWritesTest` unchanged in substance). A mark-read therefore still stores that one token, through the DBAL middleware; the listener itself writes nothing to the cache for a read-state write (no dirty mark). Dropping `entry_state` would leave the copies `CopyReadStatePropagator` marks stale until some other rebuild.
- **fr/es/de/en texts are first-class**: every new UI string lands in all four `frontend/public/i18n/*.json` files in the same commit.
- **Naming:** CLAUDE.md's verb table; no `of…`/`…Of` names; role folders per `docs/architecture.md` §10 (`Model/`, `Support/`, a folder per interface).
- **No comments** unless a future reader would get the code wrong without one; one line, three at most.
- **Commits:** `type(#2808): lower-case summary`; no attribution lines (no `Co-Authored-By`, no "Generated with").
- **Before every commit** run `git status --short; git branch --show-current` and commit only if the branch is `feature/2808-list-cache-symfony-cache`; stage only the task's files (other sessions share this checkout).
- **Gate cadence for implementers** (CLAUDE.md #2525, quoted): *"During a task (an SDD implementer included): run the tests that cover the code you touched, plus `composer cs`/`composer stan` on the changed files; for frontend, the relevant spec in the container. No full test legs, no `infection:diff`, no `npm run check`."* Concretely, per task: `php bin/phpunit <the task's test files>` natively; the same files in Docker (`docker compose exec -T php php bin/phpunit <files>`) where a test needs Redis or MySQL; `vendor/bin/phpcs <changed files>`; `vendor/bin/phpstan analyse --memory-limit=1G <changed files>`; `vendor/bin/phpmd analyze <changed src files>`; frontend: `docker compose exec -T frontend npx jest <spec>`. **Foreground commands only: no background shells, no `sleep`/`until` loops.**

## Review Focus

- **Redis configured but down at request time** (container restarting on ganesh): the first list open pays one connect timeout, answers from the database (`database-cache-off`), and every later cache call in that process skips Redis without retrying. Pinned in Task 2 (`testAnUnreachableRedisIsTriedOnceAndThenSkipped`).
- **An unwritable or full filesystem pool** (Strato quota): a failed `save()` marks the store down for the process, the request still gets its page (`database-not-stored`), nothing throws. Pinned in Task 3 (`testAFailedSaveMarksTheStoreDownAndStillServesThePage`).
- **`redis` stored where Redis is not configured** (every Strato install right after the migration maps `true` to `redis`): lists run uncached, the warm command says so, the admin UI shows Off, and saving another setting does not silently rewrite the stored store. Pinned in Task 2 (`testAStoredRedisWithoutRedisCountsAsOff`, `testTheSettingsPayloadKeepsTheStoredStoreAndListsTheOffered`) and Task 7 (`shows a stored store that is not offered as Off and sends it back unchanged`).
- **A bookkeeping item in an unexpected shape** (a lost half-written file, a value from an older code shape; bookkeeping keys carry no release): it reads as empty and is overwritten, never a 500. Pinned in Task 3 (`testAMalformedOpensItemReadsAsEmpty`).
- **A stored page that does not decode or patch** (an old release's JSON shape is impossible thanks to the release key, but a truncated file is not): a miss and a rebuild, never a 500. Pinned in Task 4 (`testAPageThatDoesNotDecodeIsAMiss`).

---

## File Structure

**Created**
- `backend/src/Enum/UserChangeKind.php`, `backend/src/Enum/ListCacheStore.php`
- `backend/src/Entity/UserChange.php`, `backend/src/Repository/UserChangeRepository.php`
- `backend/src/Service/Foundation/UserChanges/UserChanges.php`
- `backend/src/Service/Foundation/UserChanges/Model/{RecordedEntryStateModel,UserChangeModel,UserChangeLogModel}.php`
- `backend/src/Service/Foundation/Process/EarlyResponse/{EarlyResponseInterface,FastCgiEarlyResponse}.php`
- `backend/src/Service/Library/ListCache/{ListCacheStores,ListCachePool,ListCacheKeys,ListPageFiller,ReaderWrites,ListCacheUpkeep}.php`
- `backend/src/Service/Library/ListCache/Model/{StoredListPageModel,ListPagesRebuildReportModel}.php`
- `backend/src/Service/Operations/Maintenance/MaintenanceSweep/ListPagesTickSweep.php`
- `backend/src/Service/Operations/Maintenance/Model/ListPagesSweepReportModel.php`
- `backend/src/Http/SweepReportJson/ListPagesSweepJson.php`
- `backend/migrations/Version20261209100000.php` (user_change), `backend/migrations/Version20261209110000.php` (list_cache_store)
- Tests listed per task.

**Deleted**
- `ListCacheConnection`, `ListCacheSelector`, `ListCacheSwitch`, `ListCacheClearer`, `ListPageInvalidator`, `Model/ReadStateModel` and their tests; `tests/Service/Library/ListCache/RedisListCacheTestCase.php`.

**Rewritten in place**: `ListPageStore`, `ListOpens`, `ListCacheMarks`, `ListPageRebuilder`, `CachedEntryListPages`, `ListContentWrites` (marks only), `Support/ListPagePatch`, `ListCacheInvalidationListener`, `ListCacheSwitchedListener`, `ListCacheWarmCommand`, `ListSourceHeaders`, `RebuildListPagesHandler`, the settings chain, `config/packages/cache.yaml`, `config/services.yaml`, `config/services_test.yaml`, `docs/list-cache.md`.

## Pinned values

| Name | Value |
|---|---|
| `ListPageStore::PAGE_TTL_SECONDS` | `1296000` (15 days) |
| `UserChanges::RETENTION_SECONDS` | `1382400` (16 days) |
| `ListOpens::MAX_OPENS_PER_USER` | `40` |
| `ListOpens::RETENTION_SECONDS` | `1209600` (14 days) |
| `ListOpens::REWRITE_AFTER_SECONDS` | `3600` (opens and users rewritten only when new or older than this) |
| `ListPageRebuilder::WORKER_BUDGET_SECONDS` | `50` |
| `ListCacheUpkeep::POOL_PRUNE_INTERVAL_SECONDS` | `86400` |
| `ListPagesTickSweep` tag | `#[AsTaggedItem(index: 'listPages', priority: 1)]` (lowest; `plannerStatistics` is 3) |
| `list_cache_prefix` | `'list-cache%env(default::TEST_TOKEN)%.'`; test env `'list-cache-test%env(default::TEST_TOKEN)%.'` |
| Item keys (`ListCacheKeys`) | page `{prefix}p.{release}.{userId}.{xxh128(pageKey)}`; opens `{prefix}u.{userId}.opens`; others `{prefix}{name}` with names `users`, `dirty`, `content`, `content-seen`, `pool-pruned` |
| `user_change.kind` values | `entry_state`, `unclassified` |
| `EntryState` payload | `{"hidden": bool\|null, "viewed": bool\|null}` |
| `list_cache_store` column | `VARCHAR(16) DEFAULT 'redis' NOT NULL`; values `off`, `filesystem`, `redis` |
| `X-List-Source` new value | `cache-patched` |

PSR-6 reserves `{}()/\@:` in keys, and view keys contain `:` (`n=bluesky:profile`); that is why page keys hash the page key and the prefix ends in `.`.

---

### Task 1: The `user_change` log (`Service/Foundation/UserChanges`)

**Files:**
- Create: `backend/src/Enum/UserChangeKind.php`, `backend/src/Entity/UserChange.php`, `backend/src/Repository/UserChangeRepository.php`, `backend/src/Service/Foundation/UserChanges/UserChanges.php`, `backend/src/Service/Foundation/UserChanges/Model/RecordedEntryStateModel.php`, `.../Model/UserChangeModel.php`, `.../Model/UserChangeLogModel.php`, `backend/migrations/Version20261209100000.php`
- Modify: `docs/architecture.md` (§9 table: add `UserChanges` to `Foundation`)
- Test: `backend/tests/Service/Foundation/UserChanges/UserChangesTest.php`, `backend/tests/Service/Foundation/UserChanges/Model/UserChangeLogModelTest.php`, `backend/tests/Performance/Scenario/UserChangeScenarioTest.php`

**Interfaces:**
- Consumes: nothing new.
- Produces:
  - `enum App\Enum\UserChangeKind: string { case EntryState = 'entry_state'; case Unclassified = 'unclassified'; }`
  - `App\Entity\UserChange` mapped to `user_change`: `id` (auto-increment int), `user` (ManyToOne `User`, `user_id` NOT NULL, `onDelete: 'CASCADE'`), `kind` (`enumType: UserChangeKind`, length 32), `subjectId` (`subject_id`, nullable int), `payload` (`Types::JSON`, nullable), `createdAt` (`created_at`, `datetime_immutable`); `#[ORM\Index(name: 'idx_user_change_user', columns: ['user_id', 'id'])]`, `#[ORM\Index(name: 'idx_user_change_user_kind', columns: ['user_id', 'kind', 'id'])]`. Getters only; production code never builds it.
  - `final readonly class RecordedEntryStateModel(int $entryId, ?bool $isHidden, ?bool $isViewed)` with `static fromPayload(int $entryId, array $payload): self` and `toPayload(): array{hidden: ?bool, viewed: ?bool}`.
  - `final readonly class UserChangeModel(int $id, UserChangeKind $kind, ?RecordedEntryStateModel $entryState)`.
  - `final readonly class UserChangeLogModel` (`@param list<UserChangeModel> $changes`, ascending id): `isEmpty(): bool`, `hasOnly(UserChangeKind $kind): bool`, `collectEntryStates(): array<int, RecordedEntryStateModel>` (by entry id).
  - `UserChangeRepository` (entity repository, DBAL for writes): `insertEntryStates(int $userId, list<RecordedEntryStateModel> $states, \DateTimeImmutable $createdAt): void` (one multi-row `INSERT`), `insertUnclassified(int $userId, \DateTimeImmutable $createdAt): void`, `findLatestId(int $userId): int` (0 when none), `findSince(int $userId, int $afterId): list<UserChangeModel>` (ordered by id), `deleteOlderThan(\DateTimeImmutable $cutoff): int`.
  - `final readonly class UserChanges(UserChangeRepository $changes, ClockInterface $clock)`: `const int RETENTION_SECONDS = 1382400`; `recordEntryStates(int $userId, list<RecordedEntryStateModel> $states): void` (no-op for `[]`), `recordUnclassified(int $userId): void`, `findLatestId(int $userId): int`, `findSince(int $userId, int $afterId): UserChangeLogModel`, `pruneOlderThan(\DateTimeImmutable $cutoff): int`.

- [ ] **Step 1: Write the failing tests**

`UserChangeLogModelTest` (plain `TestCase`):
- `testAnEmptyLogIsEmptyAndHoldsOnlyAnyKind`: `new UserChangeLogModel([])` → `isEmpty()` true, `hasOnly(UserChangeKind::EntryState)` true.
- `testOneUnclassifiedChangeMeansNotOnlyEntryStates`: log of `[EntryState(id 1), Unclassified(id 2)]` → `hasOnly(EntryState)` false.
- `testEntryStatesFoldInIdOrderFieldByField`: changes id 1 `(entry 5, hidden true, viewed null)`, id 2 `(entry 5, hidden null, viewed true)`, id 3 `(entry 5, hidden false, viewed null)`, id 4 `(entry 6, hidden true, viewed null)` → `collectEntryStates()` equals `[5 => (5, false, true), 6 => (6, true, null)]`.

`UserChangesTest` (`DbTestCase` with `SeedsUsers`, a `MockClock` at `2026-12-09T10:00:00Z` set into the container or passed in):
- `testAReaderWithNoChangesHasLatestIdZero`: `findLatestId($userId) === 0`.
- `testRecordedChangesComeBackInOrderAfterTheStamp`: record `EntryState [(10, true, null), (11, null, true)]`, read `$stamp = findLatestId()`, record `Unclassified`; `findSince($userId, 0)` has 3 changes, kinds `[EntryState, EntryState, Unclassified]`, entry states `10` and `11` with the recorded flags; `findSince($userId, $stamp)` has exactly the `Unclassified` one.
- `testAnotherReadersChangesAreNotSeen`: changes of user B never appear in `findSince(userA, 0)`.
- `testPruningDropsOnlyChangesOlderThanTheCutoff`: record one change at clock `T`, advance 1 day, record another; `pruneOlderThan(T + 12h) === 1`; `findSince(user, 0)` keeps the newer.
- `testRetentionOutlivesTheLongestCachedPage`: `self::assertGreaterThan(ListPageStore::PAGE_TTL_SECONDS, UserChanges::RETENTION_SECONDS)` — reference the literal `1296000` here until Task 3 adds the constant, then switch to the constant in Task 3.
- `testDeletingTheUserDeletesTheirChanges`: record, remove the user through the EntityManager, flush; `findSince(id, 0)->isEmpty()`.
- `testCreatedAtIsStoredAsNaiveUtc`: with the clock at `2026-12-09T10:00:00+02:00`, the row's `created_at` reads `2026-12-09 08:00:00` (via the entity getter).

- [ ] **Step 2: Run them to verify they fail**

Run: `php bin/phpunit tests/Service/Foundation/UserChanges`
Expected: FAIL, classes not found.

- [ ] **Step 3: Implement the enum, entity, models, repository and service**

`UserChangeLogModel::collectEntryStates()` folds in id order, a later non-null flag replacing an earlier one:

```php
$states = [];
foreach ($this->changes as $change) {
    $state = $change->entryState;
    if ($state === null) {
        continue;
    }
    $earlier = $states[$state->entryId] ?? null;
    $states[$state->entryId] = new RecordedEntryStateModel(
        $state->entryId,
        $state->isHidden ?? $earlier?->isHidden,
        $state->isViewed ?? $earlier?->isViewed,
    );
}
return $states;
```

`deleteOlderThan()` must not scan the table by `created_at` (no index on it, by design): find the first id whose `created_at >= :cutoff` walking the primary key (`SELECT id FROM user_change WHERE created_at >= :cutoff ORDER BY id LIMIT 1`), then `DELETE FROM user_change WHERE id < :firstKeptId`; when no row is that young, `DELETE FROM user_change WHERE created_at < :cutoff`. Ids grow with `created_at`, so the walk reads only the rows it deletes.

- [ ] **Step 4: Write the migration**

`Version20261209100000`: description `'The user_change log every cache reads its readers' writes from (#2808).'`; per-platform `up` like `Version20261129230000` (MySQL: `JSON` payload, InnoDB, utf8mb4; SQLite: `INTEGER PRIMARY KEY AUTOINCREMENT`, `CLOB` payload, `NOT DEFERRABLE INITIALLY IMMEDIATE`), `skipIf` the table exists, `isTransactional(): false`, `down` drops the table. Take the exact column, index and FK DDL from `bin/console doctrine:schema:update --dump-sql` on each engine (SQLite natively; MySQL via `docker compose exec -T php bin/console doctrine:schema:update --dump-sql`), so `schema:validate` agrees (Task 10 verifies).

- [ ] **Step 5: Add the perf scenario**

`UserChangeScenarioTest` (per `docs/performance-suite.md` §5): `ScenarioKind::Request` running `findLatestId` and `findSince` for `mainUser()` after recording a few changes, with `new PlanPin('UserChangeRepository::findSince', 'user_change', 'idx_user_change_user')` and the same for `findLatestId`; `ScenarioKind::Background` for `pruneOlderThan` (no hard-rule full scan: `user_change` is not on the large-table list, but check the plan walks `PRIMARY`). Do not run `composer perf` now; it runs once before the PR.

- [ ] **Step 6: Run the tests to verify they pass**

Run: `php bin/phpunit tests/Service/Foundation/UserChanges` and `docker compose exec -T php php bin/phpunit tests/Service/Foundation/UserChanges`
Expected: PASS on both.

- [ ] **Step 7: Lint and commit**

Run `vendor/bin/phpcs`, `vendor/bin/phpstan analyse --memory-limit=1G`, `vendor/bin/phpmd analyze` on the new files. Then:

```bash
git add backend/src/Enum/UserChangeKind.php backend/src/Entity/UserChange.php backend/src/Repository/UserChangeRepository.php backend/src/Service/Foundation/UserChanges backend/migrations/Version20261209100000.php backend/tests/Service/Foundation/UserChanges backend/tests/Performance/Scenario/UserChangeScenarioTest.php docs/architecture.md
git commit -m "feat(#2808): user_change log of reader writes"
```

---

### Task 2: The store setting, the pools and their selection

**Files:**
- Create: `backend/src/Enum/ListCacheStore.php`, `backend/src/Service/Library/ListCache/ListCacheStores.php`, `backend/src/Service/Library/ListCache/ListCachePool.php`, `backend/migrations/Version20261209110000.php`
- Modify: `backend/src/Entity/InstanceSetting.php`, `backend/src/Entity/InstanceSettingsUpdate.php`, `backend/src/Service/Operations/Settings/InstanceSettings.php`, `backend/src/Event/ListCacheSwitched.php`, `backend/src/Dto/Admin/InstanceSettingsRequest.php`, `backend/src/Http/Admin/InstanceSettingsJson.php`, `backend/src/Service/Library/ListCache/ListPageStore.php` (only `isAvailable()`), `backend/src/Command/ListCacheWarmCommand.php` (only the switch checks), `backend/config/packages/cache.yaml`, `backend/config/services.yaml`, `backend/bin/e2e.sh` (`settings_body`), `backend/tests/Support/SettingsRequests.php`, `backend/tests/Support/ListCache/SwitchesListCache.php`
- Delete: `backend/src/Service/Library/ListCache/ListCacheSwitch.php`, `backend/tests/Service/Library/ListCache/ListCacheSwitchTest.php`
- Test: `backend/tests/Service/Library/ListCache/ListCacheStoresTest.php`, `backend/tests/Service/Library/ListCache/ListCachePoolTest.php`, `backend/tests/Service/Operations/Settings/InstanceSettingsTest.php`, `backend/tests/Controller/Admin/AdminSettingsControllerTest.php`, and every test calling `storeListCacheEnabled()`

**Interfaces:**
- Consumes: none from Task 1.
- Produces:
  - `enum App\Enum\ListCacheStore: string { Off = 'off'; Filesystem = 'filesystem'; Redis = 'redis'; }` with `static values(): list<string>` (as `DebugAudience`).
  - `InstanceSetting`: column `list_cache_store` (`enumType: ListCacheStore`, length 16, `options: ['default' => 'redis']`) replacing `list_cache_enabled`; getter `listCacheStore(): ListCacheStore`. `InstanceSettingsUpdate::$listCacheStore = ListCacheStore::Redis` replaces `$listCacheEnabled`. `InstanceSettings::listCacheStore(): ListCacheStore` replaces `listCacheEnabled()`.
  - `final readonly class App\Event\ListCacheSwitched(ListCacheStore $previous)`, dispatched by `InstanceSettings::update()` when the stored store changes.
  - `final readonly class ListCacheStores(RedisConnectionFactory $redis, InstanceSettings $settings)`: `offeredStores(): list<ListCacheStore>` (`[Off, Filesystem]` plus `Redis` when `isConfigured()`), `activeStore(): ListCacheStore` (the stored store when offered, else `Off`).
  - `final class ListCachePool implements ResetInterface`, `#[WithMonologChannel('cache')]`, constructor `(ListCacheStores $stores, #[AutowireLocator(['filesystem' => 'list_cache.filesystem', 'redis' => 'list_cache.redis'])] ContainerInterface $pools, LoggerInterface $logger, string $listCachePrefix)`:
    - `findItem(string $key): ?CacheItemInterface` — the item (hit or miss) from the active pool; null when the active store is Off or the store is down.
    - `saveItem(CacheItemInterface $item): bool` — false marks the store down.
    - `deleteItems(list<string> $keys): void`
    - `isAvailable(): bool`
    - `findPruneablePool(): ?PruneableInterface` (the active pool when it implements it)
    - `clearStore(ListCacheStore $store): void` — `clear($listCachePrefix)` on that store's pool; Off does nothing; any connection failure is logged, never thrown.
    - `reset(): void` — forgets memoised pools and the down mark.
    - Pools are memoised per store value; fetching a pool from the locator is wrapped in `try/catch (\RedisException | CacheException | InvalidArgumentException)` (the classes `ListCacheConnection::run()` catches today); a failure marks the store down and logs once: `'The list cache is unreachable; lists are served from the database.'`.
  - Admin payload: `listCacheStore: string` (the **stored** value) and `listCacheStoresOffered: list<string>` replace `listCacheEnabled`/`listCacheAvailable`. Request: `#[Assert\NotNull] #[Assert\Choice(callback: [ListCacheStore::class, 'values'])] public string $listCacheStore`.
  - `SwitchesListCache::storeListCacheStore(ListCacheStore $store): void` replaces `storeListCacheEnabled(bool)`; `buildListCacheStores(string $redisUrl): ListCacheStores` replaces `buildListCacheSwitch()`.

- [ ] **Step 1: Write the failing tests**

`ListCacheStoresTest` (`KernelTestCase`, `SwitchesListCache`):
- `testWithoutRedisOnlyOffAndFilesystemAreOffered`: `buildListCacheStores('')->offeredStores() === [Off, Filesystem]`.
- `testWithRedisConfiguredRedisIsOfferedToo`: `buildListCacheStores('redis://127.0.0.1:1')->offeredStores() === [Off, Filesystem, Redis]`.
- `testAStoredRedisWithoutRedisCountsAsOff`: store `Redis`; `buildListCacheStores('')->activeStore() === Off`.
- `testTheActiveStoreFollowsTheSetting`: store `Filesystem` → `Filesystem`; store `Off` → `Off`.

`ListCachePoolTest` (`KernelTestCase`, pools from the container):
- `testOffFindsNoItem`: store Off → `findItem('x')` null, `isAvailable()` false.
- `testFilesystemSavesAndFindsAnItem`: store Filesystem, `clearStore(Filesystem)` first; save item `{prefix}probe` = `'v'`, a fresh `findItem` is a hit with `'v'`.
- `testAnUnreachableRedisIsTriedOnceAndThenSkipped`: build a `ListCachePool` with a `ServiceLocator` whose `redis` factory counts calls and throws `new InvalidArgumentException('Redis connection failed')`, stores reporting `Redis`; two `findItem()` calls → both null, factory called once, `isAvailable()` false; after `reset()` the factory is called again.
- `testAFailedSaveMarksTheStoreDown`: a locator whose `filesystem` pool is a `createStub(AdapterInterface::class)` with `save` → false and `getItem` → a `CacheItem`; `saveItem()` false, then `findItem()` null.
- `testClearingOneStoreLeavesForeignKeysAlone`: in the filesystem pool save `{prefix}a` and `other.b` (a key without the prefix); `clearStore(Filesystem)`; `{prefix}a` gone, `other.b` still a hit.

`InstanceSettingsTest`: rename `testAnUpdateLeavesTheListCacheOnUnlessToldOtherwise` → `testAnUpdateKeepsRedisUnlessToldOtherwise` (`->listCacheStore === ListCacheStore::Redis`); `testOnlyAChangedListCacheSettingIsAnnounced` now updates Redis → Redis → Filesystem → Filesystem → Off and asserts two events whose `previous` are `[Redis, Filesystem]`.

`AdminSettingsControllerTest`: replace `listCacheEnabled`/`listCacheAvailable` with `listCacheStore` and `listCacheStoresOffered`; `testTurningTheListCacheOffIsStored` → `testChoosingAListCacheStoreIsStored` (PUT `filesystem`, GET returns `'filesystem'`); add `testAnUnknownListCacheStoreIsRejected` (PUT `'memcached'` → `Response::HTTP_UNPROCESSABLE_ENTITY`) and `testTheSettingsPayloadKeepsTheStoredStoreAndListsTheOffered` (stored `redis` on a leg without Redis: GET `listCacheStore === 'redis'`, `listCacheStoresOffered === ['off', 'filesystem']`; on a leg with Redis the offered list ends in `'redis'` — branch on `self::isRedisConfigured()` as the test already does).

- [ ] **Step 2: Run them to verify they fail**

Run: `php bin/phpunit tests/Service/Library/ListCache/ListCacheStoresTest.php tests/Service/Library/ListCache/ListCachePoolTest.php tests/Service/Operations/Settings/InstanceSettingsTest.php tests/Controller/Admin/AdminSettingsControllerTest.php`
Expected: FAIL.

- [ ] **Step 3: Configure the pools**

`cache.yaml` gains, with a one-line comment each like its neighbours:

```yaml
list_cache.filesystem:
    adapter: cache.adapter.filesystem
    default_lifetime: 1296000
list_cache.redis:
    adapter: cache.adapter.redis
    provider: list_cache.redis_connection
    default_lifetime: 1296000
```

`services.yaml`: `list_cache.redis_connection` (class `\Redis`, factory `['@App\Service\Operations\Redis\Factory\RedisConnectionFactory', 'buildConnection']`; its 1.0 s connect and read timeout is the "short timeout"); `list_cache_prefix` and its test override per Pinned values. The pools are only built through `ListCachePool`'s locator, so an install without Redis never constructs the Redis one (pool clearers and `kernel.reset` hold them with `IGNORE_ON_UNINITIALIZED_REFERENCE`). Verify with `bin/console debug:container list_cache.redis --show-arguments`.

- [ ] **Step 4: Implement the enum, setting chain, stores and pool**

`InstanceSettings::update()` reads `$previous = $setting->listCacheStore()` before `apply()` and dispatches `new ListCacheSwitched($previous)` when it differs. `ListCacheSwitchedListener` keeps flushing through `ListPageStore::flushPages()` for now (Task 3 moves it to `clearStore($event->previous)`). The old Redis `ListPageStore::isAvailable()` becomes `$this->connection->isAvailable() && $this->stores->activeStore() === ListCacheStore::Redis` (inject `ListCacheStores` instead of `ListCacheSwitch`); `ListCacheWarmCommand` uses `ListCacheStores` the same way. `bin/e2e.sh` sends `"listCacheStore" => $s["listCacheStore"] ?? "redis"`.

- [ ] **Step 5: Write the migration**

`Version20261209110000`, description `'List cache store choice replaces the on/off switch (#2808).'`, same platform guard as `Version20261208090000`. `up`: `ALTER TABLE instance_setting ADD list_cache_store VARCHAR(16) DEFAULT 'redis' NOT NULL`; `UPDATE instance_setting SET list_cache_store = 'off' WHERE list_cache_enabled = 0`; `ALTER TABLE instance_setting DROP list_cache_enabled`. `down`: add `list_cache_enabled TINYINT(1) DEFAULT 1 NOT NULL` (SQLite: `BOOLEAN DEFAULT 1 NOT NULL`, matching `--dump-sql`), set it to 0 where the store is `off`, drop `list_cache_store`. SQLite's `DROP COLUMN` needs 3.35+, which CI's 3.45 and every supported install have.

- [ ] **Step 6: Run the tests to verify they pass**

Run the Step 2 command, plus every test file that used `storeListCacheEnabled` (`grep -rln storeListCacheEnabled tests`), natively and in Docker.
Expected: PASS (Redis-only tests skip natively).

- [ ] **Step 7: Lint and commit**

```bash
git commit -m "feat(#2808): list cache store setting and its two pools"
```

---

### Task 3: Store, opens and marks on the pools; the stamp; the listener records changes

**Files:**
- Create: `backend/src/Service/Library/ListCache/ListCacheKeys.php`, `backend/src/Service/Library/ListCache/ListPageFiller.php`, `backend/src/Service/Library/ListCache/ReaderWrites.php`, `backend/src/Service/Library/ListCache/Model/StoredListPageModel.php`
- Rewrite: `ListPageStore.php`, `ListOpens.php`, `ListCacheMarks.php`, `EntryListPages/CachedEntryListPages.php`, `ListPageRebuilder.php` (onto the filler; budget comes in Task 5), `backend/src/EventListener/ListCacheInvalidationListener.php`, `backend/src/EventListener/ListCacheSwitchedListener.php`
- Modify: `Model/ListPageModel.php`, `Model/ListPageTimesModel.php`, `backend/src/Http/ListSourceHeaders.php`, `backend/src/Http/EntryListPageJson.php`, `backend/src/Controller/Api/EntryController.php` (pass `$builtPage->times`), `ListCacheClearer.php` (calls `ListPageStore::clearPages()`), `ListCacheWarmCommand.php`, `config/services.yaml` (list cache section), `config/services_test.yaml`, `backend/tests/Support/ListCache/*` (`ListCacheTestPrefix` to the `.` prefix, `EmptyListCacheBeforeEach` per Step 5, `FakeEntryListPages::willBuild(string $json)`, `ReadsListCacheServices`)
- Delete: `ListPageInvalidator.php`, `ListCacheSelector.php` and their tests
- Test: `backend/tests/Service/Library/ListCache/Contract/ListCacheContractTestCase.php`, `.../Contract/FilesystemListCacheContractTest.php`, `.../Contract/RedisListCacheContractTest.php`, `backend/tests/Service/Library/ListCache/EntryListPages/CachedEntryListPagesTest.php`, `backend/tests/EventListener/ListCacheInvalidationListenerTest.php`, `backend/tests/EventListener/ListCacheSwitchedListenerTest.php`, `backend/tests/Http/ListSourceHeadersTest.php`, `backend/tests/Controller/Api/EntryListCacheTest.php`, `backend/tests/Controller/Api/EntryListSourceHeadersTest.php`; the old `ListPageStoreTest`, `ListOpensTest`, `ListCacheMarksTest`, `ListPageInvalidatorTest` are replaced by the contract

**Interfaces:**
- Consumes: Task 1 `UserChanges`, `RecordedEntryStateModel`; Task 2 `ListCachePool`, `ListCacheStore`, `ListCacheSwitched::$previous`.
- Produces:
  - `final readonly class ListCacheKeys(string $listCachePrefix, string $listCacheRelease)`: `formatPageKey(int $userId, string $pageKey): string`, `formatOpensKey(int $userId): string`, `formatKey(string $name): string`, `prefix(): string` (formats in Pinned values).
  - `final readonly class StoredListPageModel(string $json, int $stamp, \DateTimeImmutable $builtAt, \DateTimeImmutable $writtenAt)` with `toTimes(): ListPageTimesModel`. `ListPageTimesModel(\DateTimeImmutable $builtAt, \DateTimeImmutable $writtenAt)` (built time no longer nullable).
  - `ListPageModel(string $json, ListPageSource $source, ?ListPageTimesModel $times = null)` — `$times` replaces `$pageKey`.
  - `ListPageStore(ListCachePool $pool, ListCacheKeys $keys)`: `const int PAGE_TTL_SECONDS = 1296000`; `isAvailable(): bool`; `findPage(int $userId, string $pageKey): ?StoredListPageModel` (a non-model value reads as null); `savePage(int $userId, string $pageKey, StoredListPageModel $page): bool`; `deleteViewPages(int $userId, list<string> $viewKeys): void` (both orders); `clearPages(): void` (until Task 6).
  - `ListOpens(ListCachePool $pool, ListCacheKeys $keys, ListPageStore $pages, ClockInterface $clock)`: constants per Pinned values; `recordOpen(int $userId, string $viewKey): bool` (true when the view is new to the reader); `findOpenedViewKeys(int $userId): list<string>`; `findUsersWithOpens(): list<int>`; `forgetUser(int $userId): void`. Values: opens `array<string, int>` (view key → unix time), users `array<int, int>`; anything else reads as `[]`.
  - `ListCacheMarks(ListCachePool $pool, ListCacheKeys $keys)`: `markUserDirty(int)`, `markUsersDirty(list<int>)`, `takeDirtyUsers(): list<int>` (reads the whole set, saves it empty), `markContentChanged(): void` (saves `Uuid::v4()->toRfc4122()`), `findUnseenContentToken(): ?string` (the `content` token when it differs from `content-seen`), `recordContentSeen(string $token): void`.
  - `ListPageFiller(EntryListPagesInterface $pages, ListPageStore $store, UserChanges $userChanges, ClockInterface $clock)`: `fillPage(EntryQuery $query, string $pageKey): ListPageModel` — stamp **before** the build, build, save `StoredListPageModel($json, $stamp, $builtAt, $now)`; source `DatabaseCached` when saved, `DatabaseNotStored` when the save failed; `$times` set when saved.
  - `CachedEntryListPages(EntryListPagesInterface $inner, ListPageStore $pages, ListOpens $opens, ListCacheMarks $marks, UserChanges $userChanges, ListPageFiller $filler)`; on a stored page: `findSince($userId, $page->stamp)` empty → `Cache` with `$page->toTimes()`; anything else → fill (Task 4 adds patching).
  - `ListPageRebuilder(ListPageFiller $filler, ListOpens $opens, ListCacheMarks $marks, ListPageStore $store, EntityManagerInterface $entityManager)`: same public methods as today (`rebuildDirty(): void`, `rebuildEveryone(): int`, `rebuildUser(int $userId): void`) with the generation code gone; `rebuildEveryone()` no longer flushes (release keys make it unnecessary).
  - `ReaderWrites(UserChanges $userChanges, ListCacheMarks $marks, ListOpens $opens, ListPageRebuilder $rebuilder, ListPageStore $pages)`: `recordReadStates(int $userId, list<RecordedEntryStateModel> $states): void` (records only, **no cache write**), `recordOtherWrite(int $userId): void` (records `Unclassified`, marks dirty), `deferRebuild(int $userId): void`, `rebuildUser(int $userId): void` (no-op when the store is unavailable), `forgetUser(int $userId): void`.
  - `ListSourceHeaders::addSourceHeaders(JsonResponse $response, ListPageSource $source, ?ListPageTimesModel $times): JsonResponse`; it no longer reads the store.

- [ ] **Step 1: Write the store contract**

`ListCacheContractTestCase` (abstract, `DbTestCase` + `SeedsUsers` + `SwitchesListCache`) with `abstract protected static function store(): ListCacheStore;`; `setUp()` stores that store and calls `ListCachePool::clearStore()` on it; services come from the container, a `MockClock` at `2026-12-09T10:00:00Z` replaces `ClockInterface` where a test moves time. `FilesystemListCacheContractTest` returns `Filesystem`; `RedisListCacheContractTest` returns `Redis` and calls `self::requireRedisUrl()` in `setUp()` first. Tests:

Pages:
- `testASavedPageComesBackWithItsStampAndTimes`: save `StoredListPageModel('{"entries":[]}', 4, T, T+1s)`; `findPage` equals it.
- `testAReleaseReadsNoPageAnotherReleaseStored`: a `ListPageStore` built with `ListCacheKeys(prefix, 'other')` misses a page saved under the container's release.
- `testDeleteViewPagesDropsBothOrdersOfTheGivenViewsOnly`.
- `testAFailedSaveMarksTheStoreDownAndStillServesThePage` (lives in `CachedEntryListPagesTest`, see Step 2).

Opens:
- `testRecordOpenIsNewOnlyOnce`.
- `testAnOpenIsRewrittenOnlyAfterAnHour`: open at T; delete the raw users item; open again at T+59 min → `findUsersWithOpens()` is `[]`; open at T+61 min → `[$userId]`.
- `testOldOpensAndTheirPagesAreDropped`: open at T, save its pages, at T+14 days+1 s `findOpenedViewKeys()` is `[]` and both pages are gone.
- `testOnlyTheNewestFortyOpensAreKeptAndTheOldestViewsLoseTheirPages`.
- `testForgetUserDropsTheirOpensAndPagesOnly`.
- `testAMalformedOpensItemReadsAsEmpty`: save the string `'garbage'` under `formatOpensKey($userId)`; `findOpenedViewKeys()` is `[]` and `recordOpen()` is true.

Marks:
- `testDirtyUsersAreTakenOnce`; `testMarkingDirtyAddsToTheSet` (mark 1, mark [2, 3] → take `[1, 2, 3]` in any order).
- `testAContentChangeIsUnseenUntilRecorded`: none → null; `markContentChanged()` → token `t`; `recordContentSeen(t)` → null; `markContentChanged()` again → a token ≠ `t`.

Rebuild:
- `testRebuildsBothOrdersOfOpenedViews` (stamps equal `findLatestId()` at the time).
- `testContentChangeRebuildsEveryUserWithOpens`; `testWithoutAContentChangeOnlyDirtyUsersAreRebuilt`; `testMalformedOpenIsSkipped`.

- [ ] **Step 2: Rewrite the decorator, listener and headers tests**

`CachedEntryListPagesTest` (`DbTestCase`, store Filesystem, `FakeEntryListPages`, a seeded user):
- `testSecondCallIsServedFromTheCache`, `testAHitReportsCacheWithItsTimes`, `testAStoredMissReportsDatabaseCached`, `testAnUncacheableQueryReportsDatabaseUncached`, `testASwitchedOffCacheReportsDatabaseCacheOff`, `testUncacheableQueriesNeverTouchThePool`, `testFirstOpenMarksUserDirty` (ported).
- `testAFailedSaveMarksTheStoreDownAndStillServesThePage`: the pool's filesystem adapter replaced by a stub whose `save` returns false; result `DatabaseNotStored` with the built JSON; a second call is `DatabaseCacheOff` and builds again.
- `testAPageIsStampedWithTheLatestChangeReadBeforeTheBuild`: record one change (id `n`); `FakeEntryListPages::writeDuringBuild` records another; the stored page's stamp is `n`.
- `testAFillThatStartedBeforeAnUnclassifiedWriteIsNotServed`: the write during the build is `recordUnclassified`; the second call builds again (`DatabaseCached`), the third is `Cache`.

`ListCacheInvalidationListenerTest`: assertions move from pages to `user_change` rows and marks:
- `testAReadStateWriteRecordsOneEntryStateChangePerEntryAndMarksNoReaderDirty`: batch mark-read of 2 ids → two `EntryState` rows with `hidden: true, viewed: null`; `takeDirtyUsers()` is `[]`.
- `testAnyOtherWriteRecordsOneUnclassifiedChangeAndMarksTheReaderDirty` (star an entry).
- `testASuccessfulWriteWithAnUnparseableBodyRecordsUnclassified`.
- `testDeletingTheirAccountForgetsTheReadersOpens`; `testAnAdminDeletingAReaderForgetsTheirOpensAndRecordsTheAdminsWrite`.
- `testOffStillRecordsChanges` (replaces `testOffLeavesPagesAlone`: the log is not the cache's).
- The neutral-route, GET, anonymous, sub-request and refresh tests keep their names and intent (refresh: Task 5 changes the after-response rule).

`ListCacheSwitchedListenerTest`: `testSwitchingClearsThePoolThatWasInUse` (Filesystem page saved, switch to Off → the filesystem page is gone), `testSavingWithoutAChangeClearsNothing`.

`ListSourceHeadersTest`: `testACoveredAccountGetsThePageTimes` (times passed in, headers `X-List-Built-At`/`X-List-Written-At` in `Y-m-d\TH:i:s\Z`), `testNoTimesMeansNoTimeHeaders`; the uncovered and server-timing tests stay.

`EntryListCacheTest` and `EntryListSourceHeadersTest`: store and clear the Filesystem store in `setUp()` (so they run on both legs), drop `requireRedisUrl()` except in `testListFallsBackToDbWhenRedisIsUnreachable` (store Redis, port closed), and replace `findUserKeys()` with `ListPageStore::findPage()`. `testMarkReadPatchesInPlace`, `testOpenMarksViewed`, `testBatchMarkReadPatches` expect `expectBuildsOnEveryList(1)` in this task (a recorded read state is a miss until Task 4), which Task 4 changes back to `0`.

- [ ] **Step 3: Run them to verify they fail**

Run: `php bin/phpunit tests/Service/Library/ListCache tests/EventListener tests/Http/ListSourceHeadersTest.php tests/Controller/Api/EntryListCacheTest.php tests/Controller/Api/EntryListSourceHeadersTest.php`
Expected: FAIL.

- [ ] **Step 4: Implement**

Rewrite the classes to the Interfaces above. Every read-modify-write of a bookkeeping item is `findItem` → read the array (non-array → `[]`) → modify → `saveItem` with `expiresAfter(ListPageStore::PAGE_TTL_SECONDS)`; never a lock. `ListOpens::recordOpen()` saves the opens item only when the view is new or its last open is older than `REWRITE_AFTER_SECONDS`, and the `users` item under the same rule; trimming to 40 and the 14-day drop delete the dropped views' pages through `ListPageStore::deleteViewPages()`. The listener calls `ReaderWrites` (`recordReadStates` with `RecordedEntryStateModel(entryId, isHidden, isViewed)` built from the same parsing as today; `recordOtherWrite` where it evicted; `forgetUser`/`deferRebuild`/`rebuildUser` as before; admin delete: `forgetUser($deletedId)` + `recordOtherWrite($adminId)`). `ListCacheSwitchedListener` calls `ListCachePool::clearStore($event->previous)`. Wiring in `services.yaml`: `EntryListPagesInterface` aliases `CachedEntryListPages` (no factory), `CachedEntryListPages $inner` and `ListPageFiller $pages` get `@App\Http\EntryListPageJson`; `services_test.yaml` points both at `CountingEntryListPages`. Delete `ListPageInvalidator`, `ListCacheSelector` and their tests. `ListContentWrites` keeps its table list, `entry_state` included, and calls `markContentChanged()` (see the content-token constraint). Switch `UserChangesTest::testRetentionOutlivesTheLongestCachedPage` from the literal to `ListPageStore::PAGE_TTL_SECONDS`.

- [ ] **Step 5: Keep the suite's Redis clean**

`EmptyListCacheBeforeEach` no longer uses `ListCacheConnection`: with `REDIS_URL` set it builds a connection with `RedisConnectionFactory` and `SCAN`/`DEL`s the pattern `'*:' . ListCacheTestPrefix::build() . '*'` (the RedisAdapter stores `{namespace}:{key}`). Filesystem tests clear their own store in `setUp()` (Step 1), because the suite's database restarts ids that a page left on disk would otherwise match.

- [ ] **Step 6: Run the tests to verify they pass**

Run the Step 3 command natively, then `docker compose exec -T php php bin/phpunit tests/Service/Library/ListCache tests/EventListener tests/Controller/Api/EntryListCacheTest.php` (the Redis contract runs there).
Expected: PASS; natively `RedisListCacheContractTest` skips.

- [ ] **Step 7: Lint and commit**

Also `vendor/bin/phpmd analyze` on every rewritten `src` file.

```bash
git commit -m "feat(#2808): list pages, opens and marks on cache pools with change stamps"
```

---

### Task 4: Read-time patching and `cache-patched`

**Files:**
- Modify: `Support/ListPagePatch.php`, `EntryListPages/CachedEntryListPages.php`, `Model/ListPageSource.php`, `frontend/src/app/reader/state/list-debug.ts`, `frontend/public/i18n/{en,de,fr,es}.json` (`reader.listSource.cachePatched`)
- Delete: `Model/ReadStateModel.php`
- Test: `backend/tests/Service/Library/ListCache/Support/ListPagePatchTest.php`, `.../EntryListPages/CachedEntryListPagesTest.php`, `backend/tests/Controller/Api/EntryListCacheTest.php`, `frontend/src/app/reader/state/list-debug.spec.ts`

**Interfaces:**
- Consumes: Task 1 `UserChangeLogModel::hasOnly()`, `collectEntryStates()`; Task 3 `CachedEntryListPages`.
- Produces: `ListPageSource::CachePatched = 'cache-patched'`; `ListPagePatch::withReadStates(string $pageJson, array<int, RecordedEntryStateModel> $states, bool $isUnreadView): ?string` — null means "miss".

- [ ] **Step 1: Write the failing tests**

`ListPagePatchTest` (port the existing cases to `RecordedEntryStateModel`, then):
- `testMarkingUnreadInAnUnreadViewIsAMissOnlyWhenTheRowIsNotOnThePage`: entry 5 absent from an Unread page, state `(5, false, null)` → null; entry 6 present with `isHidden: false`, state `(6, false, null)` → the page unchanged (not null).
- `testARowFoundOnlyAmongDuplicatesCountsAsOnThePage`: entry 9 nested in a row's `duplicates`, state `(9, false, null)` in an Unread view → not null.
- `testAPageThatDoesNotDecodeIsAMiss`: `'{"entries":['` → null (the `JsonException` is caught inside, not thrown).

`CachedEntryListPagesTest` (the spec's freshness cases; each fails if the read ignores `user_change`):
- `testAFillThatStartedBeforeAReadStateWriteServesTheWrite`: fake page with rows 5 and 6 unhidden in the All view; `writeDuringBuild` records `(5, true, null)`; second call is `CachePatched` with row 5 `"isHidden":true`, no extra build.
- `testTwoOverlappingReadStateWritesAreBothServed`: after the fill, record `(5, true, null)` and `(6, null, true)`; the hit is `CachePatched` with both.
- `testMarkingUnreadInTheUnreadViewIsAMiss`: Unread page without row 7; record `(7, false, null)`; next call builds (`DatabaseCached`).
- `testAnOldFillOverwritingANewerPageStillServesTheWrite`: fill A reads stamp `s1` (pause it via `writeDuringBuild`, which inside records `(5, true, null)` and runs fill B to completion); A then saves its older page over B's; the next call is `CachePatched` with row 5 hidden.
- `testAPatchedPageIsNotSavedBack`: after a `CachePatched` hit, `findPage()` still returns the unpatched JSON with the old stamp.
- `testAnUnclassifiedChangeAmongReadStatesIsAMiss`.

`EntryListCacheTest`: `testMarkReadPatchesInPlace`, `testOpenMarksViewed`, `testBatchMarkReadPatches` back to `expectBuildsOnEveryList(0)`; `testMarkUnreadEvictsUnreadPages` keeps its per-list expectations.

`list-debug.spec.ts`: `parseListDebug` accepts `cache-patched`; `LIST_SOURCE_KEYS['cache-patched'] === 'reader.listSource.cachePatched'`.

- [ ] **Step 2: Run them to verify they fail**

Run: `php bin/phpunit tests/Service/Library/ListCache/Support tests/Service/Library/ListCache/EntryListPages tests/Controller/Api/EntryListCacheTest.php` and `docker compose exec -T frontend npx jest src/app/reader/state/list-debug.spec.ts`
Expected: FAIL.

- [ ] **Step 3: Implement**

`CachedEntryListPages` read path:

```php
$log = $this->userChanges->findSince($query->userId, $page->stamp);
if ($log->isEmpty()) {
    return new ListPageModel($page->json, ListPageSource::Cache, $page->toTimes());
}
if ($log->hasOnly(UserChangeKind::EntryState)) {
    $patched = ListPagePatch::withReadStates($page->json, $log->collectEntryStates(), $view->isUnreadView());
    if ($patched !== null) {
        return new ListPageModel($patched, ListPageSource::CachePatched, $page->toTimes());
    }
}
return $this->filler->fillPage($query, $pageKey);
```

`ListPagePatch`: drop the up-front `marksAnyUnread` eviction; in an Unread view, after patching, return null when any state with `isHidden === false` names an entry id found nowhere on the page (top-level rows, `duplicates`, `foldedShares`); catch `\JsonException` and return null. Delete `ReadStateModel`.

i18n `reader.listSource.cachePatched`: en `"cache · patched · built {{built}} · last written {{written}}"`, de `"Cache · nachgetragen · erstellt {{built}} · zuletzt geschrieben {{written}}"`, fr `"cache · mise à jour · construite {{built}} · dernière écriture {{written}}"`, es `"caché · actualizada · creada {{built}} · última escritura {{written}}"`.

- [ ] **Step 4: Run the tests to verify they pass**

Run the Step 2 commands. Expected: PASS.

- [ ] **Step 5: Lint and commit**

```bash
git commit -m "feat(#2808): apply recorded read states to cached pages on read"
```

---

### Task 5: Budgeted rebuilds, the Strato sweep, pruning, and the after-response rule

**Files:**
- Create: `backend/src/Service/Library/ListCache/ListCacheUpkeep.php`, `backend/src/Service/Library/ListCache/Model/ListPagesRebuildReportModel.php`, `backend/src/Service/Operations/Maintenance/MaintenanceSweep/ListPagesTickSweep.php`, `backend/src/Service/Operations/Maintenance/Model/ListPagesSweepReportModel.php`, `backend/src/Http/SweepReportJson/ListPagesSweepJson.php`, `backend/src/Service/Foundation/Process/EarlyResponse/EarlyResponseInterface.php`, `.../EarlyResponse/FastCgiEarlyResponse.php`
- Modify: `ListPageRebuilder.php`, `backend/src/Service/Operations/Worker/Handler/RebuildListPagesHandler.php`, `backend/src/EventListener/ListCacheInvalidationListener.php`
- Test: `backend/tests/Service/Library/ListCache/Contract/ListCacheContractTestCase.php` (rebuild budget), `backend/tests/Service/Library/ListCache/ListCacheUpkeepTest.php`, `backend/tests/Service/Operations/Maintenance/MaintenanceSweep/ListPagesTickSweepTest.php`, `backend/tests/Http/SweepReportJson/ListPagesSweepJsonTest.php`, `backend/tests/Service/Operations/Worker/Handler/RebuildListPagesHandlerTest.php`, `backend/tests/EventListener/ListCacheInvalidationListenerTest.php`, `backend/tests/Service/Operations/Maintenance/MaintenanceTickTest.php` (if it pins the sweep list or order)

**Interfaces:**
- Consumes: Task 1 `UserChanges::pruneOlderThan()`, `RETENTION_SECONDS`; Task 3 rebuilder, marks, pool.
- Produces:
  - `final readonly class ListPagesRebuildReportModel(int $rebuiltUsers, int $deferredUsers)`.
  - `ListPageRebuilder::rebuildDirty(\DateTimeImmutable $deadline): ListPagesRebuildReportModel`; `const int WORKER_BUDGET_SECONDS = 50`; the class gains `ClockInterface $clock`.
  - `final readonly class ListCacheUpkeep(UserChanges $userChanges, ListCachePool $pool, ListCacheKeys $keys, ClockInterface $clock)`: `const int POOL_PRUNE_INTERVAL_SECONDS = 86400`; `prune(): int` — prunes `user_change` older than `now - UserChanges::RETENTION_SECONDS` on every call (cheap by Task 1's design) and returns that count; calls `prune()` on `findPruneablePool()` when the `pool-pruned` marker is absent, then saves the marker for a day.
  - `ListPagesTickSweep(ListPageRebuilder $rebuilder, ListCacheUpkeep $upkeep)` implements `MaintenanceSweepInterface`, `#[AsTaggedItem(index: 'listPages', priority: 1)]`: `run(\DateTimeImmutable $deadline): ListPagesSweepReportModel` (upkeep, then `rebuildDirty($deadline)`), `idleReport(): ListPagesSweepReportModel` (all zero).
  - `final readonly class ListPagesSweepReportModel(int $rebuiltUsers, int $deferredUsers, int $prunedChanges)` with `static none(): self`.
  - `ListPagesSweepJson implements SweepReportJsonInterface`: `figures()` → `['rebuiltUsers' => int, 'deferredUsers' => int, 'prunedChanges' => int]` for that model, else null.
  - `interface EarlyResponseInterface { public function allowsWorkAfterResponse(): bool; }`; `FastCgiEarlyResponse` answers `\function_exists('fastcgi_finish_request')` at call time (the container compiles in the CLI, so never at compile time).

- [ ] **Step 1: Write the failing tests**

Contract additions:
- `testABudgetStopsBetweenReadersAndKeepsTheRestDirty`: three dirty readers; a `FakeEntryListPages` whose `writeDuringBuild` advances the `MockClock` 30 s; `rebuildDirty(now + 45 s)` → `rebuiltUsers 2, deferredUsers 1`; `takeDirtyUsers()` returns the third.
- `testAContentChangeIsSeenOnlyAfterEveryReaderIsDone`: content changed, budget cut after one of two readers → `findUnseenContentToken()` still non-null; a second full run → null.
- `testAWriteDuringARebuildKeepsTheReaderDirty`: during the rebuild of reader 1, `markUserDirty(1)`; after the run `takeDirtyUsers()` contains 1.

`ListCacheUpkeepTest` (Filesystem store, `MockClock`):
- `testChangesOlderThanTheRetentionArePrunedOnEveryCall`: a change at T, upkeep at T + 16 days + 1 s → returns 1; a change at T + 15 days survives.
- `testPruningNeverDropsAChangeALivePageStillNeeds`: page saved at T with stamp `s`; a change recorded at T + 1 s; at T + 15 days − 1 s (page still alive) `prune()` keeps the change and the page read is `CachePatched`.
- `testThePoolIsPrunedOncePerDay`: with a pool stub implementing `AdapterInterface&PruneableInterface` behind the locator, `prune()` twice the same day → the stub's `prune()` once; after advancing a day → twice.
- `testRedisIsNeverPruned`: a non-pruneable pool → nothing called, no error.

`ListPagesTickSweepTest`: `testTheSweepRunsLast` (the tagged iterator from the container lists `listPages` last), `testTheSweepRebuildsWithinTheTickDeadline` (delegation with the given deadline), `testIdleReportIsAllZero`. `ListPagesSweepJsonTest`: figures for the model, null for another object.

`RebuildListPagesHandlerTest`: keep `testNewEntryShowsAfterOneTick`/`testDeletedEntryLeavesAfterOneTick` (on the Filesystem store, no Redis requirement); add `testTheWorkerPrunesTheLog`.

`ListCacheInvalidationListenerTest`, with `EarlyResponseInterface` replaced in the test container by a stub:
- `testTheSliceThatCompletesARefreshRebuildsThePagesAfterItsResponse` (stub answers true; unchanged intent).
- `testWithoutAnEarlyResponseACompletedRefreshOnlyMarksTheReaderDirty` (stub false: `onTerminate` builds nothing, `takeDirtyUsers()` contains the reader).

- [ ] **Step 2: Run them to verify they fail**

Run: `php bin/phpunit tests/Service/Library/ListCache tests/Service/Operations/Maintenance tests/Http/SweepReportJson/ListPagesSweepJsonTest.php tests/Service/Operations/Worker/Handler/RebuildListPagesHandlerTest.php tests/EventListener/ListCacheInvalidationListenerTest.php`
Expected: FAIL.

- [ ] **Step 3: Implement**

`rebuildDirty()` order (it decides correctness of the content token):

```php
$token = $this->marks->findUnseenContentToken();
$userIds = $this->marks->takeDirtyUsers();
if ($token !== null) {
    $userIds = array_values(array_unique([...$userIds, ...$this->opens->findUsersWithOpens()]));
}
foreach ($userIds as $index => $userId) {
    if ($this->clock->now() >= $deadline) {
        $deferred = array_slice($userIds, $index);
        $this->marks->markUsersDirty($deferred);
        return new ListPagesRebuildReportModel($index, count($deferred));
    }
    $this->rebuildUser($userId);
}
if ($token !== null) {
    $this->marks->recordContentSeen($token);
}
return new ListPagesRebuildReportModel(count($userIds), 0);
```

The handler calls `$this->upkeep->prune()` then `rebuildDirty($now->modify('+50 seconds'))` (via the constant). The listener's `settleRefreshSlice()` sets `REBUILD_AFTER_RESPONSE` only when `allowsWorkAfterResponse()`; otherwise `deferRebuild()`. A `MaintenanceTick` test that lists the sweeps gains `listPages` at the end.

- [ ] **Step 4: Run the tests to verify they pass**

Run the Step 2 command natively and the contract in Docker. Expected: PASS.

- [ ] **Step 5: Lint and commit**

```bash
git commit -m "feat(#2808): budgeted list rebuilds in the worker and the strato tick"
```

---

### Task 6: `cache:clear` leaves the list cache alone; the warm command

**Files:**
- Delete: `backend/src/Service/Library/ListCache/ListCacheClearer.php`, `backend/tests/Service/Library/ListCache/ListCacheClearerTest.php`, `.../ListCacheClearerWiringTest.php`
- Modify: `ListPageStore.php` (remove `clearPages()` if nothing else calls it), `backend/src/Command/ListCacheWarmCommand.php`, `scripts/prod-start.sh`, `deploy/strato/activate-release.sh`
- Test: `backend/tests/Command/ListCacheWarmCommandTest.php`, `backend/tests/Service/Library/ListCache/ListCacheClearingTest.php`

**Interfaces:**
- Consumes: `ListCacheStores::activeStore()`, `ListCachePool::isAvailable()`, `ListPageRebuilder::rebuildEveryone()`.
- Produces: `ListCacheWarmCommand(ListCacheStores $stores, ListCachePool $pool, ListPageRebuilder $rebuilder)`, description `'Rebuild the views each reader opened'`.

- [ ] **Step 1: Write the failing tests**

`ListCacheClearingTest::testCacheClearKeepsTheListCache` (`KernelTestCase`, Filesystem store): save a page, run `cache:clear` through the container's `cache_clearer` service (`->clear($cacheDir)`, as `ListCacheClearerWiringTest` does), the page is still found.

`ListCacheWarmCommandTest` (container services, Filesystem store unless named):
- `testOffSucceedsAndSaysSo`: store Off → output `The list cache is off in the admin settings.`, `Command::SUCCESS`.
- `testAStoredRedisWithoutRedisSaysRedisIsNotConfigured`: store Redis, `REDIS_URL` empty (skip on the Docker leg) → `Redis is not configured, so the list cache is off.`
- `testAnUnavailableStoreSucceedsWithWarning`: store Redis pointed at a closed port → warning `The list cache was not warmed; lists are served from the database.`, `SUCCESS`.
- `testWarmsEveryUserWithOpens` and `testOneWarmedUserIsNamedInTheSingular` (ported; messages unchanged).

- [ ] **Step 2: Run them to verify they fail**

Run: `php bin/phpunit tests/Command/ListCacheWarmCommandTest.php tests/Service/Library/ListCache/ListCacheClearingTest.php`
Expected: FAIL.

- [ ] **Step 3: Implement**

Delete the clearer and its tests; drop `RedisProbe` from the warm command (availability is `ListCachePool::isAvailable()`). `prod-start.sh`: remove the `if prod_uses_redis; then … fi` around the warm step (the command reports Off or an unavailable store itself; keep the `|| warn` and its comment, reworded to "when the store is unreachable"). `deploy/strato/activate-release.sh`: its `cache:clear` now touches no list cache. After the `current` flip, it runs `app:list-cache:warm` through `/opt/RZphp85/bin/php-cli`. That CLI has no time limit, and the warm is how a deploy re-keys every opened view under the new release. The step is non-fatal: a failure prints a warning and the deploy stays green, as in `prod-start.sh`.

- [ ] **Step 4: Run the tests to verify they pass**

Run the Step 2 command plus `shellcheck scripts/prod-start.sh deploy/strato/activate-release.sh`. Expected: PASS, no shellcheck findings.

- [ ] **Step 5: Lint and commit**

```bash
git commit -m "feat(#2808): cache:clear leaves the list cache alone; warm on any store"
```

---

### Task 7: Admin store choice and its texts

**Files:**
- Modify: `frontend/src/app/settings/admin/admin-settings/admin-settings-api.ts`, `admin-settings.component.ts`, `admin-settings.component.html`, `frontend/public/i18n/{en,de,fr,es}.json`
- Test: `frontend/src/app/settings/admin/admin-settings/admin-settings.component.spec.ts`

**Interfaces:**
- Consumes: Task 2's payload (`listCacheStore`, `listCacheStoresOffered`) and request field (`listCacheStore`).
- Produces: `export type ListCacheStore = 'off' | 'filesystem' | 'redis';` `InstanceSettings.listCacheStore: ListCacheStore`, `InstanceSettings.listCacheStoresOffered: ListCacheStore[]`, `InstanceSettingsUpdate.listCacheStore: ListCacheStore`; component signals `listCacheStore`, `listCacheStoresOffered`, computed `shownListCacheStore` (the stored store when offered, else `'off'`), method `pickListCacheStore(store: ListCacheStore): void`.

- [ ] **Step 1: Write the failing specs**

Replace the three list-cache specs:
- `shows the offered stores as a choice`: offered `['off','filesystem','redis']` → the segmented choice renders three options, `filesystem` selected when stored.
- `shows a stored store that is not offered as Off and sends it back unchanged`: stored `'redis'`, offered `['off','filesystem']` → `off` selected; toggling approval sends a body with `listCacheStore: 'redis'`.
- `picking a store saves the whole update with that store`: pick `filesystem` → PUT body `{ ...BASE_UPDATE, listCacheStore: 'filesystem' }`, the signal follows the response.

- [ ] **Step 2: Run them to verify they fail**

Run: `docker compose exec -T frontend npx jest src/app/settings/admin/admin-settings/admin-settings.component.spec.ts`
Expected: FAIL.

- [ ] **Step 3: Implement**

Use `app-segmented-choice` like the debug-information row (`[stackable]="true"`, `ariaLabelKey="settings.instance.listCacheStore"`, `labelPrefix="settings.instance.listCacheStores."`). The row always shows (Filesystem is always offered). `currentUpdate()` sends `this.listCacheStore()` (the stored value). Replace `listCacheEnabled`/`listCacheEnabledHint` in all four languages with:

| key | en | de | fr | es |
|---|---|---|---|---|
| `listCacheStore` | Cache list views (experimental) | Listenansichten zwischenspeichern (experimentell) | Mettre les listes en cache (expérimental) | Guardar las listas en caché (experimental) |
| `listCacheStoreHint` | Keeps each reader's first list pages ready so lists open faster. Experimental: turn it off if lists look out of date. Changing it clears the cache. | Hält die ersten Listenseiten jedes Lesers bereit, damit Listen schneller öffnen. Experimentell: schalte es aus, wenn Listen veraltet wirken. Eine Änderung leert den Cache. | Garde prêtes les premières pages de liste de chaque lecteur pour que les listes s'ouvrent plus vite. Expérimental : désactivez-le si les listes semblent périmées. Le modifier vide le cache. | Mantiene listas las primeras páginas de lista de cada lector para que las listas se abran más rápido. Experimental: desactívalo si las listas parecen desactualizadas. Cambiarlo vacía el caché. |
| `listCacheStores.off` | Off | Aus | Désactivé | Desactivado |
| `listCacheStores.filesystem` | Files | Dateien | Fichiers | Archivos |
| `listCacheStores.redis` | Redis | Redis | Redis | Redis |

- [ ] **Step 4: Run the spec to verify it passes**

Run the Step 2 command. Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git commit -m "feat(#2808): admin choice of the list cache store"
```

---

### Task 8: `docs/list-cache.md` and the Docker note

**Files:**
- Modify: `docs/list-cache.md` (rewrite), `docs/local-docker.md:294-295`

- [ ] **Step 1: Rewrite `docs/list-cache.md`**

Sections, in this order, each stating what the code now does: *What is cached, and when it is not* (unchanged scope; any store); *Stores* (Off, Files, Redis; Redis offered only with `REDIS_URL`; a stored store not offered counts as Off; a change clears the store that was in use; failures degrade to the database, one timeout per process); *Item layout* (the Pinned-values key table, release in page keys only, why keys are hashed); *Freshness* (`user_change`: what it records, the stamp read before the build, read-time application in id order, `cache-patched`, misses; why every save is safe in any order; content token; pruning at 16 days against the 15-day page lifetime); *Rebuilding* (worker every minute with a 50 s budget; Strato's `listPages` sweep last in the tick; after a completed refresh only where `fastcgi_finish_request()` exists); *Cost* (one indexed `user_change` read per hit, one per fill; opens/users rewritten at most hourly per view); *Clearing and warming* (`cache:clear` leaves it alone; `app:list-cache:warm`; `prod-start.sh` warms on any store); *Turning it off*. Keep it under ~100 lines; no history narration.

- [ ] **Step 2: Fix the Docker note**

`local-docker.md`: drop "(or `cache:clear`)".

- [ ] **Step 3: Commit**

```bash
git add docs/list-cache.md docs/local-docker.md
git commit -m "docs(#2808): list cache on symfony cache pools"
```

---

### Task 9: Delete the remaining `\Redis` list-cache code

**Files:**
- Delete: `backend/src/Service/Library/ListCache/ListCacheConnection.php`, `backend/tests/Service/Library/ListCache/ListCacheConnectionTest.php`, `backend/tests/Service/Library/ListCache/RedisListCacheTestCase.php`, and any test helper left referencing them (`SwitchesListCache::buildListPageStore`, `tests/Http/ListSourceHeadersTest::buildUnreachableConnection`)
- Modify: `config/services.yaml` (drop binds nothing uses any more; `$listCachePrefix` and `$listCacheRelease` stay for `ListCacheKeys`/`ListCachePool`)

- [ ] **Step 1: Verify nothing uses them**

Run: `grep -rn 'ListCacheConnection\|\\\\Redis\b' backend/src/Service/Library/ListCache backend/src/EventListener backend/src/Command/ListCacheWarmCommand.php backend/src/Http backend/tests/Service/Library/ListCache backend/tests/Support/ListCache`
Expected: only `EmptyListCacheBeforeEach`'s raw cleanup (tests) references `\Redis`.

- [ ] **Step 2: Delete and run what covered them**

Run: `php bin/phpunit tests/Service/Library/ListCache tests/Http tests/EventListener tests/Command/ListCacheWarmCommandTest.php` and `bin/console lint:container`
Expected: PASS; container lints.

- [ ] **Step 3: Lint and commit**

```bash
git commit -m "refactor(#2808): drop the redis-only list cache connection"
```

---

### Task 10: Verify both migrations from empty on SQLite and MySQL

Tests build the schema from ORM metadata and never run a migration, so a dialect-wrong migration passes the suite.

- [ ] **Step 1: SQLite from empty**

From `backend/`, against a throwaway file database (never the dev database):
`DATABASE_URL="sqlite:///$PWD/var/migrate-check.db" bin/console doctrine:migrations:migrate --no-interaction --env=test` then `DATABASE_URL=… bin/console doctrine:schema:validate --env=test`, then delete the file.
Expected: both migrations apply; `[OK] The mapping files are correct.` and `[OK] The database schema is in sync with the mapping files.`

- [ ] **Step 2: MySQL from empty**

`docker compose exec -T php sh -c 'bin/console doctrine:database:create --env=test --if-not-exists && bin/console doctrine:migrations:migrate --no-interaction --env=test && bin/console doctrine:schema:validate --env=test'` against a dedicated test database (the `_test` suffix from `doctrine.yaml`), dropped afterwards with `doctrine:database:drop --env=test --force`.
Expected: the same two `[OK]` lines.

- [ ] **Step 3: Down and up again on both**

`doctrine:migrations:migrate prev --no-interaction` twice, then `migrate` again, on both engines.
Expected: no error; the `list_cache_store` value `off` survives the round trip as `list_cache_enabled = 0` and back.

- [ ] **Step 4: Migrate the dev database**

`docker compose exec php bin/console doctrine:migrations:migrate --no-interaction` (the dev database is always migrated, never cleared). No commit unless a migration had to change; then `fix(#2808): …`.

---

## Self-review notes

- Spec coverage: store selection (T2), `user_change` (T1), listener records (T3), stamp/read/patch (T3–T4), bookkeeping items (T3), page value and headers (T3), rebuild/budget/sweep/onTerminate (T5), pruning (T1, T5), what goes away (T3, T6, T9), UI and texts (T4, T7), docs (T8), tests incl. both pools and the five freshness cases (T3–T5), migrations verified (T10).
- Decisions the spec left or the code forced are recorded in the hand-off report, not here.
