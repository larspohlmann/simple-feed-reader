# Redis Container and Install Option Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ship an optional Valkey container ("Redis") that every install package turns on, that `prod-configure.sh` can toggle, and that an in-app updated install is offered from Settings → About — with no behaviour change in the app yet.

**Architecture:** Redis follows the existing optional-service pattern: a tri-state `REDIS_ENABLED` key in `.env.prod` (`1` on, `0` declined, absent undecided) turns on the `redis` compose profile, and `REDIS_URL` reaches php and the worker. The in-app path extends `request.json` with an optional `kind` (`update` | `configure`) and `redis` (`add` | `decline`); the updater's `run.sh` turns them into `SFR_REDIS_DECISION` and runs `update.sh` or `prod-start.sh`. The backend gains a small `Operations/Redis` module (choice, connection factory, probe) that #2778 builds on.

**Tech Stack:** Bash (scripts/lib.sh), Docker Compose, `valkey/valkey:8`, phpredis via `install-php-extensions`, Symfony 8.1 (PHP 8.5), Angular 20.

**Spec:** Epic #2776 and sub-issue #2777 (GitHub, larspohlmann/simple-feed-reader). Rulings made while planning, recorded on #2777:
- The running app serves the update dialog, so the update *into* this release cannot offer Redis. Existing in-app-updated installs are offered it **after** the update, on Settings → About, through a configure-only request (decided by Lars, 2026-12-07). Later update dialogs carry the checkbox while still undecided.
- `request.json` carries flat `kind` and `redis` fields, not a nested `options` object: flat is one `jq` path in `run.sh`.
- The null cache moves to #2778: it implements the content-cache interface #2778 defines, and has no meaning without it. #2777 ships the connection factory and a probe instead.

## Global Constraints

- Image `valkey/valkey:8`; the UI and docs say "Redis".
- Env keys: `REDIS_ENABLED` (`1` | `0` | absent), `REDIS_URL` (`redis://redis:6379` when on, empty otherwise), `REDIS_MAXMEMORY` (`256mb` with bundled MySQL, else `64mb`).
- Server flags: `--maxmemory ${REDIS_MAXMEMORY} --maxmemory-policy allkeys-lru --save "" --appendonly no`. No volume. No published port. No `depends_on` on it anywhere.
- Every compose interpolation of a Redis variable uses `:-`, never `:?` (compose resolves the whole file before filtering profiles).
- Redis is never required: an unreachable or absent Redis never fails `/api/health`, a request, `prod-start.sh` or the test suite.
- No Strato-specific code; Strato simply never sets `REDIS_URL`.
- `composer.json` does **not** require `ext-redis` (Strato has none); add it under `suggest`.
- State files only ever gain fields (docker/updater/state.sh contract); `run.sh` passes on only the whitelisted values `add`/`decline`, `update`/`configure`.
- Commits `type(#2777): lower-case summary`, no attribution lines. Gate cadence per CLAUDE.md "Testing".
- Translations in en, de, fr, es (fr/es first-class: loanwords over literal, vous/tú per the glossary).

## Review Focus

1. A planted `request.json` (the inbox is world-writable) with `redis` or `kind` set to anything else, shell metacharacters included → `run.sh` ignores the value, runs a plain update, exports nothing. Test in Task 4.
2. A headless `prod-start.sh` on an undecided install (cron, CI, the in-app update *into* this release) → records nothing and starts no Redis, so About can still ask. Test in Task 1.
3. `prod-configure.sh` on a declined install → defaults to `n`; on an undecided install → defaults to `y`. Test in Task 1.
4. Redis enabled but unreachable (container crashed, OOM) → `prod-start.sh` warns and finishes; `app:redis:check` exits non-zero with a one-line reason; `/api/health` stays 200. Tests in Tasks 3 and 4.
5. A configure request while an update run is under way, or after Redis was already decided → refused with a problem response, never queued. Test in Task 5.

---

### Task 1: Installer, configure and compose service

**Files:**
- Modify: `scripts/lib.sh` (near the Grafana/updater helpers, ~455–650 and ~1795–1910)
- Modify: `scripts/install.sh:195-226`, `scripts/prod-configure.sh:58-63`
- Modify: `docker-compose.prod.yml` (app environment anchor ~17–74; new `redis` service after `loki`/`grafana`)
- Modify: `.env.prod.example`, `docs/docker-production.md` (packages §1, reconfigure §7)
- Create: `scripts/test/configure-redis.test.sh`
- Modify: `.github/workflows/ci.yml` (scripts job, next to `configure-updater.test.sh` at ~416)

**Interfaces:**
- Produces (lib.sh): `prod_uses_redis` (true iff `REDIS_ENABLED` trims to `1`), `redis_choice_recorded` (a `REDIS_ENABLED=` line exists), `use_redis`, `use_no_redis`, `apply_redis_choice <y|n>`, `current_redis_choice` (prints `n` only when `REDIS_ENABLED` is `0`, else `y`), `configure_redis <default>`, `stop_disabled_redis_container`. `prod_compose_profiles` appends `redis` last.
- `use_redis` writes `REDIS_ENABLED=1`, `REDIS_URL=redis://redis:6379`, `REDIS_MAXMEMORY` (`256mb` if `prod_uses_bundled_mysql`, else `64mb`). `use_no_redis` writes `REDIS_ENABLED=0`, `REDIS_URL=''`.
- Compose: service `redis`, profile `redis`, `restart: unless-stopped`, flags from Global Constraints. Anchor gains `REDIS_URL: ${REDIS_URL:-}` and `REDIS_ENABLED: ${REDIS_ENABLED:-}`.

- [ ] **Step 1: Write `scripts/test/configure-redis.test.sh`** on the `configure-grafana.test.sh` harness (canned answer queue, `can_prompt` stub). Cases, each a `fail` with the quoted reason:
  - fresh install, `configure_redis 'y'` + return → `REDIS_ENABLED=1`, `REDIS_URL=redis://redis:6379`
  - SQLite (`DATABASE_URL` set) → `REDIS_MAXMEMORY=64mb`; bundled MySQL (empty `DATABASE_URL`) → `256mb`
  - answer `n` → `REDIS_ENABLED=0`, `REDIS_URL` empty
  - `current_redis_choice`: absent → `y`, `1` → `y`, `0` → `n`
  - `redis_choice_recorded`: false on a fresh file, true after either answer
  - `can_prompt` false, `configure_redis 'y'` → applies `y`
  - profiles: mysql + redis → `mysql,redis`; meilisearch + grafana + updater + redis → `meilisearch,grafana,updater,redis`; redis declined → no `redis`
- [ ] **Step 2: Run it, expect FAIL** — `scripts/test/configure-redis.test.sh` → `prod_uses_redis: command not found` or a FAIL line.
- [ ] **Step 3: Implement the lib.sh helpers** listed under Interfaces, mirroring the Grafana ones. The question text: "Run Redis?" with two `tell` lines saying it caches lists for faster loading, needs about 64 MB (256 MB with MySQL), and that declining keeps everything working from the database.
- [ ] **Step 4: Wire install and configure.** `install.sh`: Q branch calls `use_redis`; the S/M/L branch calls `use_redis` unless `custom_package_chosen`, which calls `configure_redis 'y'`. Headless (package S) therefore lands on Redis on. `prod-configure.sh`: `configure_redis "$(current_redis_choice)"` after the updater question. Add one line to `package_question_follow_up` saying every package includes Redis.
- [ ] **Step 5: Add the compose service and anchor keys**, with a comment block in the style of the meilisearch one (why a profile, why no `depends_on`, why no volume).
- [ ] **Step 6: Document** `REDIS_ENABLED`/`REDIS_URL`/`REDIS_MAXMEMORY` in `.env.prod.example` and the packages/reconfigure sections of `docs/docker-production.md`; add the test to the CI scripts job.
- [ ] **Step 7: Run** `scripts/test/configure-redis.test.sh scripts/test/configure-package.test.sh scripts/test/configure-grafana.test.sh` (each) → all print nothing and exit 0; `shellcheck scripts/lib.sh scripts/install.sh scripts/prod-configure.sh scripts/test/configure-redis.test.sh` → clean; `docker compose -f docker-compose.prod.yml --env-file .env.prod.example config -q` with `COMPOSE_PROFILES=redis` → exit 0.
- [ ] **Step 8: Commit** `feat(#2777): redis install option and compose service`

### Task 2: phpredis in images, Valkey in dev and CI

**Files:**
- Modify: `docker/php/Dockerfile:18` and `:34` (add `redis` to both `install-php-extensions` lines)
- Modify: `docker-compose.yml` (new `redis` service, `valkey/valkey:8`, same flags with `64mb`; `REDIS_URL: "redis://redis:6379"` on php and worker, next to `MEILISEARCH_URL` at :57/:133)
- Modify: `backend/.env` (`REDIS_URL=''` beside `MEILISEARCH_URL`), `backend/composer.json` (`suggest` → `"ext-redis": "Caches list views when REDIS_URL is set"`)
- Modify: `.github/actions/setup-backend/action.yml:16` (add `redis` to extensions)
- Modify: `.github/workflows/ci.yml` backend job: start `valkey/valkey:8` on `6379` when `matrix.database == 'mysql'` (backgrounded like MySQL), and export `REDIS_URL=redis://127.0.0.1:6379` in "Select database DSN" for the MySQL leg only

**Interfaces:**
- Produces: `REDIS_URL` set in dev Docker and the CI MySQL leg, empty natively and on the CI SQLite leg. Task 3's probe test reads it.

- [ ] **Step 1: Make the edits above.**
- [ ] **Step 2: Verify** `docker compose build php && docker compose up -d redis php worker && docker compose exec -T php php -m | grep -x redis` → `redis`; `docker compose exec -T redis valkey-cli config get maxmemory-policy` → `allkeys-lru`.
- [ ] **Step 3: Commit** `build(#2777): phpredis in the php images, valkey in dev and ci`

### Task 3: Backend Redis module

**Files:**
- Create: `backend/src/Service/Operations/Redis/Model/RedisChoice.php`
- Create: `backend/src/Service/Operations/Redis/Factory/RedisConnectionFactory.php`
- Create: `backend/src/Service/Operations/Redis/Exception/RedisNotConfiguredException.php`
- Create: `backend/src/Service/Operations/Redis/RedisProbe.php`, `backend/src/Service/Operations/Redis/RedisInstallation.php`
- Create: `backend/src/Command/RedisCheckCommand.php`
- Modify: `backend/tests/Controller/HealthControllerTest.php`
- Modify: `backend/config/services.yaml` (bind `%env(REDIS_URL)%` and `%env(default::REDIS_ENABLED)%`)
- Test: mirrored paths under `backend/tests/`

**Interfaces:**
- Produces:
  - `enum RedisChoice: string { Undecided = 'undecided'; Enabled = 'enabled'; Declined = 'declined'; public static function fromEnvironment(string $enabled): self }` — `'1'` → Enabled, `'0'` → Declined, anything else (trimmed) → Undecided.
  - `final readonly class RedisConnectionFactory { public function buildConnection(): \Redis }` — from `REDIS_URL` via `RedisAdapter::createConnection()`; throws `RedisNotConfiguredException` when the URL trims to empty.
  - `final readonly class RedisProbe { public function isConfigured(): bool; public function findFailure(): ?string }` — `findFailure()` returns null after a successful `PING`, else the reason (not configured / the `\RedisException` message).
  - `final readonly class RedisInstallation { public function choice(): RedisChoice }` — built from `REDIS_ENABLED`.
  - Command `app:redis:check`: exit 0 and "Redis is reachable." when `findFailure()` is null; exit 0 and "Redis is not configured." when not configured; exit 1 with the reason otherwise.

- [ ] **Step 1: Write failing tests**
  - `RedisChoiceTest`: `fromEnvironment('1')` → Enabled, `'0'` → Declined, `''` → Undecided, `' 1 '` → Enabled, `'yes'` → Undecided.
  - `RedisConnectionFactoryTest::testEmptyUrlThrows` → `RedisNotConfiguredException`.
  - `RedisProbeTest`: unconfigured → `isConfigured()` false and `findFailure()` names "not configured"; `redis://127.0.0.1:1` → non-null failure; `testReachableWhenUrlIsSet` marked `#[RequiresEnvironmentVariable('REDIS_URL')]`-style skip when `REDIS_URL` is empty (native leg), asserts null on the MySQL leg.
  - `RedisCheckCommandTest` (CommandTester): unconfigured → exit 0, output "Redis is not configured."; unreachable URL → exit 1.
  - `HealthControllerTest` gains: with `REDIS_URL=redis://127.0.0.1:1` the health endpoint still answers `Response::HTTP_OK`.
- [ ] **Step 2: Run** `php bin/phpunit tests/Service/Operations/Redis tests/Command/RedisCheckCommandTest.php` → FAIL (classes missing).
- [ ] **Step 3: Implement** the classes per Interfaces.
- [ ] **Step 4: Run** the tests → PASS natively (reachable test skipped); `docker compose exec -T php bin/phpunit tests/Service/Operations/Redis` → PASS including the reachable case. `composer cs` and `composer stan` on the changed files → clean.
- [ ] **Step 5: Commit** `feat(#2777): redis connection factory, probe and check command`

### Task 4: Updater and prod-start carry the decision

**Files:**
- Modify: `docker/updater/run.sh`
- Modify: `scripts/lib.sh` (`offer_redis_if_undecided`, `warn_if_redis_unreachable`)
- Modify: `scripts/prod-start.sh` (call `offer_redis_if_undecided` beside `offer_updater_if_undecided` at :79; `stop_disabled_redis_container` after :96; `warn_if_redis_unreachable` after "Starting the worker")
- Test: `scripts/test/updater.test.sh`, `scripts/test/configure-redis.test.sh`
- Modify: `docs/docker-production.md` "Updating from the app" (~365–405)

**Interfaces:**
- Consumes: Task 1 helpers; Task 3 `app:redis:check`.
- Produces:
  - `run.sh` reads `kind` and `redis` from `${INBOX_DIR}/request.json` with `json_field`. Only `add`/`decline` export `SFR_REDIS_DECISION`. `kind == configure` runs `"${SFR_REPO_ROOT}/scripts/prod-start.sh"`; anything else runs `update.sh` as today. Log, status and exit-code handling stay identical.
  - `offer_redis_if_undecided`: `SFR_REDIS_DECISION=add` → `use_redis`; `decline` → `use_no_redis`; else if `redis_choice_recorded` → nothing; else if `can_prompt` → `configure_redis 'y'`; else → nothing recorded.
  - `warn_if_redis_unreachable`: when `prod_uses_redis`, runs `app:redis:check` in php; on non-zero, `warn` with its output and return 0.

- [ ] **Step 1: Write failing tests.** In `updater.test.sh`, with the existing stub of `update.sh`/`prod-start.sh` recording argv and env into `STUB_LOG`:
  - `{"id":…,"kind":"configure","redis":"add"}` → prod-start ran, update.sh did not, `SFR_REDIS_DECISION=add`
  - `{"id":…,"redis":"decline"}` → update.sh ran with `SFR_REDIS_DECISION=decline`
  - `{"id":…}` → update.sh ran, `SFR_REDIS_DECISION` unset
  - `{"id":…,"kind":"configure; rm -rf /","redis":"$(touch pwned)"}` → update.sh ran, variable unset, no `pwned` file
  In `configure-redis.test.sh`: `offer_redis_if_undecided` with `can_prompt` false on a fresh file → no `REDIS_ENABLED` line; with `SFR_REDIS_DECISION=decline` on a file holding `1` → `0`; with nothing set on a file holding `0` → unchanged.
- [ ] **Step 2: Run** both scripts → FAIL lines.
- [ ] **Step 3: Implement** per Interfaces.
- [ ] **Step 4: Run** both scripts and `shellcheck docker/updater/*.sh scripts/lib.sh scripts/prod-start.sh` → clean.
- [ ] **Step 5: Commit** `feat(#2777): updater and prod-start carry the redis decision`

### Task 5: Self-update API accepts the Redis decision

**Files:**
- Create: `backend/src/Service/Operations/SelfUpdate/Model/UpdateRequestKind.php`, `Model/RedisDecision.php`
- Create: `backend/src/Service/Operations/SelfUpdate/Exception/RedisAlreadyDecidedException.php`
- Modify: `Model/UpdateRequestModel.php`, `Model/SelfUpdateStatusModel.php`, `SelfUpdater.php`
- Modify: `backend/src/Http/Admin/SelfUpdateStatusJson.php`, `backend/src/Http/Problem/ExceptionProblems/SelfUpdateProblems.php`
- Create: `backend/src/Dto/Admin/SelfUpdateRequest.php`
- Modify: `backend/src/Controller/Admin/AdminUpdateController.php`
- Tests: mirrored, plus the controller's functional test

**Interfaces:**
- Consumes: `RedisInstallation::choice(): RedisChoice` (Task 3).
- Produces:
  - `enum UpdateRequestKind: string { Update = 'update'; Configure = 'configure' }`, `enum RedisDecision: string { Add = 'add'; Decline = 'decline' }`
  - `UpdateRequestModel` gains `UpdateRequestKind $kind` and `?RedisDecision $redis`; `toStateFileJson()` adds `kind` always and `redis` only when non-null.
  - `SelfUpdateStatusModel` gains `RedisChoice $redisChoice`; JSON gains `redisChoice: 'undecided'|'enabled'|'declined'`.
  - `SelfUpdater::request(string $requestedBy, ?RedisDecision $redis): void` (existing guards unchanged) and `SelfUpdater::requestConfiguration(string $requestedBy, RedisDecision $redis): void` — same updater-present and not-underway guards (extract them into one private method), no update-available check, throws `RedisAlreadyDecidedException` unless the choice is Undecided. Problem mapping: 409.
  - `POST /api/admin/update` takes an optional body `{"redis":"add"|"decline"}`; `POST /api/admin/update/configuration` (`api_admin_update_configuration`) takes `{"redis":"add"|"decline"}`, required. Both return 202 with the status JSON. `SelfUpdateRequest::toRedisDecision(): ?RedisDecision`; an invalid value is a 422 through the existing validation mapping.

- [ ] **Step 1: Write failing tests.**
  - `UpdateRequestModelTest`: `toStateFileJson()` for Update/null has `kind: "update"` and no `redis` key; for Configure/Add has `kind: "configure"`, `redis: "add"`.
  - `SelfUpdaterTest`: `requestConfiguration` saves a Configure request with the decision; throws `UpdaterUnavailableException` without a fresh heartbeat; `UpdateInProgressException` while running; `RedisAlreadyDecidedException` when Enabled or Declined; does **not** throw `NoUpdateAvailableException` when up to date. `request()` passes its decision into the saved model.
  - `AdminUpdateControllerTest`: `POST /api/admin/update/configuration` `{"redis":"add"}` → 202 and `request.json` holds `"kind":"configure","redis":"add"`; `{"redis":"maybe"}` → 422; non-admin → 403; status JSON carries `redisChoice`.
- [ ] **Step 2: Run** `php bin/phpunit tests/Service/Operations/SelfUpdate tests/Controller/Admin/AdminUpdateControllerTest.php` → FAIL.
- [ ] **Step 3: Implement** per Interfaces.
- [ ] **Step 4: Run** the same → PASS; `composer cs`, `composer stan` on changed files → clean.
- [ ] **Step 5: Commit** `feat(#2777): self-update requests carry the redis decision`

### Task 6: Settings → About offers Redis

**Files:**
- Modify: `frontend/src/app/shared/confirm-dialog/confirm-dialog.component.{ts,html}`, `confirm.service.ts` (+ specs)
- Modify: `frontend/src/app/reader/shell/mark-read-actions.service.ts` (+ spec) — the one `askOrStopAsking` caller
- Modify: `frontend/src/app/admin/admin.models.ts` (`SelfUpdateStatusDto.redisChoice: 'undecided' | 'enabled' | 'declined'`), `admin-api.ts` (`requestUpdate(redis?: RedisDecision)`, `requestConfiguration(redis: RedisDecision)`)
- Modify: `frontend/src/app/settings/admin/about/self-update.component.{ts,html,scss,spec.ts}`
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` (keys under `settings.about.redis.*` and `settings.about.update.addRedis`)

**Interfaces:**
- Consumes: Task 5's endpoints and `redisChoice`.
- Produces:
  - `ConfirmData.offerDontAskAgain?: boolean` becomes `checkbox?: { label: string; checked: boolean }`; `ConfirmOutcome` `'confirmedForGood'` becomes `'confirmedChecked'`. `askOrStopAsking` sets the checkbox with the `dialog.dontAskAgain` label, unchecked. New `askWithCheckbox(data: ConfirmData): Observable<ConfirmOutcome>`.
  - `type RedisDecision = 'add' | 'decline'` in `admin.models.ts`.
  - `SelfUpdateComponent.offersRedis = computed(...)`: `updaterPresent && redisChoice === 'undecided' && !inProgress()`.
  - `startUpdate()`: while `redisChoice === 'undecided'`, opens `askWithCheckbox` with the "Also add Redis" checkbox ticked; `confirmedChecked` → `requestUpdate('add')`, `confirmed` → `requestUpdate('decline')`. Otherwise unchanged.
  - `addRedis()` / `declineRedis()`: each confirms, then `requestConfiguration('add' | 'decline')`, then follows the run like an update (same polling, reload on success).

- [ ] **Step 1: Write failing specs.**
  - confirm dialog: a `checkbox` renders checked when `checked: true`; confirming with it ticked closes `'confirmedChecked'`; `askOrStopAsking` still shows "Don't ask again" unchecked.
  - self-update: with `redisChoice: 'undecided'` and `updaterPresent: true`, the offer block (`data-testid="redis-offer"`) shows; Add → confirm → `requestConfiguration('add')`; Decline → `requestConfiguration('decline')`; hidden when `enabled`, `declined`, `updaterPresent: false`, or a run is in progress. Update with the checkbox ticked → `requestUpdate('add')`, unticked → `requestUpdate('decline')`; with `redisChoice: 'enabled'` → dialog has no checkbox and `requestUpdate()` gets `undefined`.
  - mark-read actions spec still passes with the renamed outcome.
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/shared/confirm-dialog src/app/settings/admin/about src/app/reader/shell/mark-read-actions.service.spec.ts` → FAIL.
- [ ] **Step 3: Implement** per Interfaces; copy (en): offer heading "Faster lists with Redis", body "Redis keeps a copy of your lists in memory so they open faster. It needs about 64 MB of RAM (256 MB with MySQL). The stack restarts briefly.", buttons "Add Redis" / "Not for this instance"; update checkbox "Also add Redis (faster lists, about 64 MB RAM)". Styles through tokens only.
- [ ] **Step 4: Run** the same Jest command → PASS.
- [ ] **Step 5: Commit** `feat(#2777): offer redis on settings about and in the update dialog`
