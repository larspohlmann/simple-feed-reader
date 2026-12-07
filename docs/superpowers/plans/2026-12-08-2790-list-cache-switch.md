# Redis list-cache switch Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Admins can turn the Redis list cache off at runtime; Redis list caching is labelled experimental everywhere it is offered.

**Architecture:** A new `instance_setting.list_cache_enabled` column (default on) feeds `ListCacheSwitch::isOn()`, a runtime gate read once per request through the memoised `InstanceSettings`. With Redis configured the cache decorator stays wired and passes through to the database while the switch is off (Lars, 2026-12-08: "Runtime gate"); without `REDIS_URL` there is still no decorator. Changing the switch either way dispatches a `ListCacheSwitched` event whose listener flushes the cached pages: off satisfies the spec, and on drops any page a fill in flight saved after the off-flush, while own writes went unpatched.

**Tech Stack:** Symfony 8.1 / PHP 8.5, Doctrine migrations (MySQL + SQLite), Angular 20 signals, bash.

**Spec:** GitHub issue #2790 (`gh issue view 2790`); design context in `docs/list-cache.md` and plan `docs/superpowers/plans/2026-12-07-2780-per-user-list-page-cache.md`.

## Global Constraints

- Caches are decorators: no cache logic in callers; without `REDIS_URL` the selector keeps handing out the plain builder.
- The gate never sits in the DBAL content-write path: `ListContentWrites` and `ListCacheConnection` must not depend on `InstanceSettings` (the connection middleware would then depend on the EntityManager it builds).
- Default: on. Column `list_cache_enabled`, MySQL/SQLite DDL `TINYINT(1) DEFAULT 1 NOT NULL`, and `InstanceSettingsUpdate::$listCacheEnabled = true`.
- Admin setting title (en): "Cache list views in Redis (experimental)". Every user-facing Redis offer says "experimental".
- Shell warning, exact lines, printed by `configure_redis` after the memory line and before the prompt:
  `tell '  Experimental: list caching is new. You can turn it off later in the'`
  `tell '  admin settings, without reinstalling.'`
- In-app copy in en, fr, es and de (`frontend/public/i18n/*.json`); fr uses vous, es uses tú, loanwords over literal translation.
- Strato: no code; it never sets `REDIS_URL`, so the setting row hides and no offer appears.
- PHP follows CLAUDE.md (names, no comments unless needed, `Response::HTTP_*`, PHPMD-clean files).

## Review Focus

1. Switch off while a fill is in flight → the fill can save one page after the off-flush. While off it is never served (Task 2: `testAPageFilledWhileOffIsNeverServed`); turning on flushes again, so it is never served later either (Task 1: `testTurningItOnFlushesToo`).
2. Admin deletes a user while the cache is off → their opens must still be forgotten (Task 2: the delete arms of the listener stay ungated; `testDeletingAUserWhileOffStillForgetsTheirOpens`).
3. A PUT to `/api/admin/settings` from an older client without `listCacheEnabled` → 422 like every other missing field (Task 1: existing full-replace behaviour; `testUpdateWithoutListCacheEnabledIsRejected`).
4. Turning the switch on again → first request is served from the DB and stores the page; the second is a hit (Task 2: `testTurningItBackOnStartsCold`).
5. `REDIS_URL` empty → JSON reports `listCacheAvailable: false` and the frontend hides the row, whatever the stored flag (Task 1 and Task 3).

---

### Task 1: The setting, the switch and the flush

**Files:**
- Modify: `backend/src/Entity/InstanceSetting.php`, `backend/src/Entity/InstanceSettingsUpdate.php`, `backend/src/Service/Operations/Settings/InstanceSettings.php`, `backend/src/Dto/Admin/InstanceSettingsRequest.php`, `backend/src/Http/Admin/InstanceSettingsJson.php`
- Create: `backend/migrations/Version20261208090000.php` (copy the platform guard of `Version20260830090000.php`), `backend/src/Event/ListCacheSwitched.php`, `backend/src/Service/Library/ListCache/ListCacheSwitch.php`, `backend/src/EventListener/ListCacheSwitchedListener.php`
- Test: `backend/tests/Service/Library/ListCache/ListCacheSwitchTest.php`, `backend/tests/EventListener/ListCacheSwitchedListenerTest.php`, existing admin settings controller test (find with `grep -rl api/admin/settings backend/tests`)

**Interfaces:**
- Produces: `InstanceSettings::listCacheEnabled(): bool`; `ListCacheSwitch::isAvailable(): bool` (= `RedisConnectionFactory::isConfigured()`), `ListCacheSwitch::isOn(): bool` (= available && setting enabled); event `App\Event\ListCacheSwitched` (no fields); JSON fields `listCacheEnabled: bool`, `listCacheAvailable: bool` on GET/PUT `/api/admin/settings`; PUT body field `listCacheEnabled` (required bool).

- [ ] **Step 1: Write failing tests**
  - `ListCacheSwitchTest`: `testOffWithoutRedis` (empty URL, flag true → `isAvailable()` false, `isOn()` false); `testFollowsTheSettingWithRedis` (URL set: flag true → on, flag false → off).
  - Admin settings controller test: `testListCacheDefaultsOnAndReportsAvailability` (GET has `listCacheEnabled: true`, `listCacheAvailable` equals whether `REDIS_URL` is set in the test env); `testTurningTheListCacheOffIsStored` (PUT with `listCacheEnabled: false` → GET false); `testUpdateWithoutListCacheEnabledIsRejected` (422).
  - `ListCacheSwitchedListenerTest` (Redis leg, `RequiresListCacheRedis`): `testTurningItOffFlushes` (store a page, PUT `listCacheEnabled: false` → `findPage` null); `testTurningItOnFlushesToo` (switch off, store a page, PUT true → null); `testSavingWithoutAChangeFlushesNothing` (PUT the same value → page still present).
- [ ] **Step 2: Run them, expect FAIL** — `php bin/phpunit tests/Service/Library/ListCache/ListCacheSwitchTest.php tests/EventListener/ListCacheSwitchedListenerTest.php` plus the controller test.
- [ ] **Step 3: Implement**
  - Column + migration (`ALTER TABLE instance_setting ADD list_cache_enabled TINYINT(1) DEFAULT 1 NOT NULL`; down drops it), entity getter `listCacheEnabled()`, `apply()`, `InstanceSettingsUpdate::$listCacheEnabled = true`, DTO field with `#[Assert\NotNull] #[Assert\Type('bool')]`, `toUpdate()`.
  - `InstanceSettings::update()` dispatches `ListCacheSwitched` after the flush when the stored value changed (inject `EventDispatcherInterface $events`).
  - `ListCacheSwitchedListener` (`#[AsEventListener]`) calls `ListPageStore::flushPages()`.
  - `InstanceSettingsJson` adds both fields; it takes `ListCacheSwitch` for `listCacheAvailable`.
- [ ] **Step 4: Run the tests, expect PASS**; also every test that PUTs `/api/admin/settings` (grep tests and `tests/E2e` for the route and add `listCacheEnabled: true` to their bodies).
- [ ] **Step 5: Verify the migration** — `bin/console doctrine:migrations:migrate --no-interaction` on the dev DB and `docker compose exec php bin/console doctrine:migrations:migrate --no-interaction`, then `doctrine:schema:validate` on both.
- [ ] **Step 6: Commit** — `feat(#2790): an instance setting switches the list cache, and each switch flushes it`

### Task 2: The runtime gates

**Files:**
- Modify: `backend/src/Service/Library/ListCache/EntryListPages/CachedEntryListPages.php`, `backend/src/EventListener/ListCacheInvalidationListener.php`, `backend/src/Service/Library/ListCache/ListPageRebuilder.php`, `backend/src/Command/ListCacheWarmCommand.php`
- Test: `backend/tests/Controller/Api/EntryListCacheTest.php`, `backend/tests/EventListener/ListCacheInvalidationListenerTest.php`, `backend/tests/Service/Library/ListCache/ListPageRebuilderTest.php`, `backend/tests/Command/ListCacheWarmCommandTest.php`

**Interfaces:**
- Consumes: `ListCacheSwitch::isOn()` from Task 1.

- [ ] **Step 1: Write failing tests** (Redis leg)
  - `EntryListCacheTest::testOffServesTheDatabasePageWithoutTouchingRedis`: switch off, GET the unread first page twice → both bodies equal `EntryListPageJson::buildPageJson`, and no `u:{id}:*` key and no opens entry exists afterwards.
  - `EntryListCacheTest::testAPageFilledWhileOffIsNeverServed`: store a doctored page, switch off, GET → the DB page, not the doctored one.
  - `EntryListCacheTest::testTurningItBackOnStartsCold`: off → on, first GET stores the page, second GET is served from it (counting decorator in `services_test.yaml` shows one build).
  - `ListCacheInvalidationListenerTest::testOffLeavesPagesAlone`: switch off, PATCH a state → no generation bump (`readGeneration` unchanged), no dirty mark. `testDeletingAUserWhileOffStillForgetsTheirOpens`: switch off, admin deletes a user with recorded opens → `findOpenedViewKeys` empty.
  - `ListPageRebuilderTest::testOffRebuildsNothing`: dirty user + content flag, switch off → `rebuildDirty()` stores no page and leaves the dirty set and the flag in place.
  - `ListCacheWarmCommandTest::testOffWarmsNothing`: SUCCESS, output contains `List cache is turned off in the admin settings.`, no page stored.
- [ ] **Step 2: Run them, expect FAIL.**
- [ ] **Step 3: Implement** — `CachedEntryListPages` returns `inner` when `!isOn()` (next to the existing `$view === null` guard); the listener returns early from the own-write arm only (delete arms stay); `rebuildDirty()` and `rebuildEveryone()` return early (`0`) when off; the warm command prints the line above and returns SUCCESS. `ListContentWrites` stays ungated (Global Constraints).
- [ ] **Step 4: Run the tests on Docker: `docker compose exec php php bin/phpunit tests/Controller/Api/EntryListCacheTest.php tests/EventListener tests/Service/Library/ListCache tests/Command/ListCacheWarmCommandTest.php`, expect PASS.**
- [ ] **Step 5: Commit** — `feat(#2790): with the switch off, lists, writes, the worker and the warm command leave redis alone`

### Task 3: The admin toggle

**Files:**
- Modify: `frontend/src/app/settings/admin/admin-settings/admin-settings-api.ts`, `admin-settings.component.{ts,html}`, `admin-settings.component.spec.ts`, `frontend/public/i18n/{en,fr,es,de}.json`

**Interfaces:**
- Consumes: JSON `listCacheEnabled`, `listCacheAvailable`; PUT field `listCacheEnabled`.

- [ ] **Step 1: Failing Jest specs** — `shows the list cache toggle when Redis is available` (row with `labelFor="list-cache-enabled-toggle"` rendered, checked from the response); `hides the list cache toggle without Redis`; `toggling the list cache saves the whole update with listCacheEnabled flipped`.
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/settings/admin/admin-settings` — expect FAIL.
- [ ] **Step 3: Implement** following the `passkeySignInEnabled` pattern (signal, `toggleListCache()`, `currentUpdate()`, load handler), plus a `listCacheAvailable` signal guarding the row with `@if`. i18n keys `settings.instance.listCacheEnabled` / `...Hint`:
  - en: "Cache list views in Redis (experimental)" / "Keeps each reader's first list pages in Redis so lists open faster. Experimental: turn it off if lists look out of date. Turning it off clears the cache."
  - fr, es, de: translate the same meaning; "Redis" and "cache" stay as loanwords.
- [ ] **Step 4: Run the specs, expect PASS.**
- [ ] **Step 5: Commit** — `feat(#2790): admins switch the redis list cache in the instance settings`

### Task 4: Experimental in the in-app Redis offer

**Files:**
- Modify: `frontend/src/app/settings/admin/about/self-update.component.{ts,html}`, `self-update.component.spec.ts`, `frontend/public/i18n/{en,fr,es,de}.json`

- [ ] **Step 1: Failing Jest specs** in the `Redis` describe block — `the offer warns that Redis list caching is experimental` (`[data-testid="redis-offer"]` contains the `settings.about.redis.experimental` text); `the update dialog's Redis checkbox comes with the experimental warning` (the `askWithCheckbox` call's `message` ends with the experimental text when Redis is undecided, and the plain dialog's message has no such text).
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement** — new key `settings.about.redis.experimental`, en: "Experimental: Redis list caching is new. You can turn it off any time in the instance settings."; render it in the offer section under the body; in `askToUpdate` append it (blank line between) to the message only on the checkbox path. Heading en becomes "Faster lists with Redis (experimental)"; `settings.about.update.addRedis` en becomes "Also add Redis (experimental; faster lists, 64–256 MB RAM)". Same in fr, es, de.
- [ ] **Step 4: Run, expect PASS.**
- [ ] **Step 5: Commit** — `feat(#2790): the in-app redis offer says experimental`

### Task 5: The shell warning and the docs

**Files:**
- Modify: `scripts/lib.sh` (`configure_redis`), `scripts/test/configure-redis.test.sh`, `scripts/test/updater.test.sh`, `docs/list-cache.md`

- [ ] **Step 1: Failing shell tests**
  - `configure-redis.test.sh`: a variant of `ask_redis_with` that keeps the output; assert it contains both warning lines from Global Constraints, and that the warning's line number is below `Run Redis?` and above `Enable Redis?`. Assert the headless path (no prompt) prints no warning.
  - `updater.test.sh`: the `update.sh` → `prod-start.sh` hand-off is stubbed there, so pin only that `offer_redis_if_undecided` reaches `configure_redis` (already covered) — add no assertion if the prompt never runs in that harness; note it in the task report.
- [ ] **Step 2: Run** `bash scripts/test/configure-redis.test.sh` — expect FAIL.
- [ ] **Step 3: Implement** the two `tell` lines in `configure_redis`; in `docs/list-cache.md` add "(experimental)" to the opening paragraph and a `## Turning it off` section: the admin setting, what off does (DB for every list, no Redis writes, worker idle), the flush on each switch, and the cold start after turning it on.
- [ ] **Step 4: Run** both shell tests and `shellcheck scripts/*.sh scripts/test/*.sh` — expect PASS / clean.
- [ ] **Step 5: Commit** — `feat(#2790): install and update prompts warn that redis list caching is experimental`
