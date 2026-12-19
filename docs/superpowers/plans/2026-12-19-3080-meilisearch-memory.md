# Meilisearch memory caps and index rebuild on upgrade (#3080) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Cut the Meilisearch container's memory: cap it, upgrade v1.13 → v1.60.2, rebuild the index on upgrade instead of converting it, and compact the index after every reindex.

**Architecture:** Both compose files pin `getmeili/meilisearch:v1.60.2` and cap indexing memory and container memory. The start paths that existing installs run (`scripts/prod-start.sh`, the dev branch of `scripts/update.sh`) compare the index's format version, read from `data.ms/VERSION` in the `meili-data` volume, with the image's version. On a major.minor mismatch they remove the container, delete `data.ms`, start the stack, and run `app:search:reindex` after migrations. Nothing is converted in place, because the index can be rebuilt from the database. `app:search:reindex` ends with `POST /indexes/entries/compact` (available since v1.23, no feature flag).

**Tech Stack:** Bash (scripts/lib.sh helpers, stubbed-compose unit tests), Symfony 8.1 / PHP 8.5, Meilisearch v1.60.2 over plain JSON (`MeilisearchIndex`).

**Spec:** issue #3080 and the decisions recorded in it. No separate spec: the design was settled in the issue thread and chat.

## Global Constraints

- Image tag `getmeili/meilisearch:v1.60.2` in `docker-compose.yml` and `docker-compose.prod.yml`, pinned to the patch.
- `MEILI_MAX_INDEXING_MEMORY: "512Mb"` in both compose files.
- Container `mem_limit` is set from the measured peak in Task 4, never guessed. 1 GB is known too tight: v1.13 was OOM-killed at startup under it.
- No `MEILI_UPGRADE_DB` / dumpless upgrade anywhere.
- `proximityPrecision` stays at its default (`byWord`): `byAttribute` makes phrase search match words that are not adjacent (probed, #3080).
- The version compare is major.minor only (`1.13.3` vs `v1.13` → equal).
- Shell: shellcheck-clean (`shellcheck scripts/*.sh scripts/test/*.sh`). PHP: CLAUDE.md conventions, PHPMD-clean files.

## Review Focus

- **Fresh install, empty volume (no `data.ms/VERSION`):** the helper must report "not outdated". No clear, no reindex, and no error from the failing `cat`. Pinned in Task 2.
- **Search engine disabled in prod (`MEILISEARCH_URL` empty):** prod-start must not run the meilisearch image at all; with the profile off, `config --images meilisearch` names nothing. Pinned in Task 3 by gating on `prod_uses_search_engine`.
- **Reindex fails after a clear (engine slow to come up):** the start must finish with a warning that names the command to rerun, not `die`. The app falls back to database search meanwhile. Pinned in Task 2.
- **Same minor, newer patch (`1.60.2` index, `v1.60.3` image):** not outdated. Pinned in Task 2.
- **Rerun after a successful rebuild:** the volume now says `1.60.2`, so a second `prod-start.sh` clears nothing. Covered by the same-version test in Task 2.

---

### Task 1: compact() after every reindex

**Files:**
- Modify: `backend/src/Service/Library/Search/Index/SearchIndexWriter/SearchIndexWriterInterface.php`
- Modify: `backend/src/Service/Library/Search/Index/SearchIndexReader/MeilisearchIndex.php`
- Modify: `backend/src/Command/SearchReindexCommand.php`
- Modify: `backend/tests/Service/Library/Search/RecordingSearchIndexWriter.php`
- Test: `backend/tests/Service/Library/Search/Index/SearchIndexReader/MeilisearchIndexTest.php`, `backend/tests/Command/SearchReindexCommandTest.php`
- Docs: `docs/meilisearch-wire-format.md` (a `POST /indexes/entries/compact` section: 202 enqueued, runs after the queued document tasks, searches keep answering, writes wait, needs about the index's size in free disk)

**Interfaces:**
- Produces: `SearchIndexWriterInterface::compact(): void` (`@throws SearchEngineUnavailableException`); a no-op when no engine is configured, like every write.

- [ ] **Step 1: Write the failing tests**
  - `MeilisearchIndexTest::testCompactPostsToTheIndexCompactEndpoint`: captured method `POST`, URL `self::BASE_URL . '/indexes/entries/compact'`.
  - `MeilisearchIndexTest::testCompactIsANoOpWithoutAConfiguredEngine`: no request is sent (same shape as the existing unconfigured-write test).
  - `SearchReindexCommandTest`: `testConfiguresAndClearsBeforeIndexing` expects `['configure', 'clear', 'upsert', 'compact']`; `testBatchesAcrossMoreThanOneRoundTrip` expects `[..., 'upsert', 'upsert', 'upsert', 'compact']`.
  - `SearchReindexCommandTest::testCompactsEvenWhenThereIsNothingToIndex`: an empty table gives `['configure', 'clear', 'compact']`.
- [ ] **Step 2: Run them, expect FAIL** — `php bin/phpunit --filter 'MeilisearchIndexTest|SearchReindexCommandTest'`
- [ ] **Step 3: Implement** `compact()` in `MeilisearchIndex` (`$this->write('POST', '/indexes/' . self::INDEX . '/compact')`) and in `RecordingSearchIndexWriter` (records `'compact'`, honours `$failure`). Call it in `SearchReindexCommand::rebuild()` right after `indexEveryBatch()`.
- [ ] **Step 4: Run them, expect PASS**, then `composer cs` and `composer stan` on the changed files.
- [ ] **Step 5: Commit** — `feat(#3080): app:search:reindex compacts the index it rebuilt`

### Task 2: lib.sh helpers that clear an outdated index and rebuild it

**Files:**
- Modify: `scripts/lib.sh` (next to `refresh_images`)
- Create: `scripts/test/search-index-rebuild.test.sh` (stubbed compose function recording calls, modelled on `update-pulls-base-images.test.sh`)

**Interfaces:**
- Produces (each takes the compose function, `compose` or `prod_compose`, first):
  - `meilisearch_minor_version <text>` → prints `MAJOR.MINOR` from `1.13.3` or `getmeili/meilisearch:v1.60.2`; prints nothing when there is no version in it.
  - `search_index_outdated <compose-fn>` → exit 0 when the volume holds an index whose major.minor differs from the image's. Reads the image from `"$fn" config --images meilisearch` and the index from `"$fn" run --rm --no-deps -T --entrypoint cat meilisearch /meili_data/data.ms/VERSION` (stderr discarded, so a failed `cat` reads as "no index").
  - `clear_outdated_search_index <compose-fn>` → when outdated: `"$fn" rm -sf meilisearch`, then `"$fn" run --rm --no-deps -T --entrypoint rm meilisearch -rf /meili_data/data.ms`, then `say` one line naming both versions, and return 0. Otherwise it returns 1 and runs neither.
  - `rebuild_search_index <compose-fn> [exec args...]` → `run_step 'Rebuilding the search index' "$fn" exec -T "$@" php bin/console app:search:reindex`; on failure, `warn` that search answers from the database until `app:search:reindex` is rerun, naming the full command, and return 0.

- [ ] **Step 1: Write the failing test** `scripts/test/search-index-rebuild.test.sh`, where the stub answers `config --images` and `run … cat` from variables:
  - `meilisearch_minor_version 1.13.3` = `1.13`; `getmeili/meilisearch:v1.60.2` = `1.60`; `latest` = empty.
  - index `1.13.3`, image `v1.60.2`: `clear_outdated_search_index` returns 0, and calls contain `rm -sf meilisearch` and a `run … rm -rf /meili_data/data.ms` in that order.
  - index `1.60.2`, image `v1.60.3`: returns 1, and no `rm` call.
  - `cat` fails (empty volume): returns 1, no `rm` call.
  - `rebuild_search_index` with the stub failing `exec`: returns 0, and the output names `app:search:reindex`.
- [ ] **Step 2: Run it, expect FAIL** — `scripts/test/search-index-rebuild.test.sh`
- [ ] **Step 3: Implement the four helpers** with the signatures above.
- [ ] **Step 4: Run it, expect PASS**, plus `shellcheck scripts/lib.sh scripts/test/search-index-rebuild.test.sh`.
- [ ] **Step 5: Commit** — `feat(#3080): helpers that clear an index the new Meilisearch cannot open and rebuild it`

### Task 3: wire the rebuild into the start paths, bump the image, cap memory

**Files:**
- Modify: `scripts/prod-start.sh`: after `prepare_prod_images` and before `up_holding_worker`, run `clear_outdated_search_index prod_compose` only when `prod_uses_search_engine`, and remember the result. After the "schema is up to date" step and before the list-cache warm, run `rebuild_search_index prod_compose -u www-data` when it cleared. Reword the "never deletes data" lines in the header and the usage text: the search index, rebuilt from the database, is the one exception.
- Modify: `scripts/update.sh` (dev branch): the same pair with `compose`, the clear before `up_holding_worker compose --build`, the rebuild after the migrations.
- Modify: `docker-compose.yml`, `docker-compose.prod.yml`: image `getmeili/meilisearch:v1.60.2`, env `MEILI_MAX_INDEXING_MEMORY: "512Mb"`. `mem_limit` follows in Task 4.
- Modify: `docs/docker-production.md`: an upgrade that changes the Meilisearch version rebuilds the index; search answers from the database until the engine has indexed again.

- [ ] **Step 1:** Make the edits above.
- [ ] **Step 2: Verify** — `shellcheck scripts/*.sh scripts/test/*.sh`, `scripts/test/search-index-rebuild.test.sh`, and `docker compose config --images meilisearch` prints `getmeili/meilisearch:v1.60.2`.
- [ ] **Step 3: Commit** — `feat(#3080): upgrade Meilisearch to v1.60.2 and rebuild its index on update`

### Task 4: upgrade the dev stack the way an install does, measure, set mem_limit

Run by the controller, not a subagent: it drives the shared Docker stack.

- [ ] **Step 1:** Push the branch, then run `scripts/update.sh --ref feature/3080-meilisearch-memory` from the main checkout. Expect "Rebuilding the search index" with `Reindexed N entries`, where N matches the entry count.
- [ ] **Step 2:** Once `GET /tasks?statuses=enqueued,processing` is empty, read `memory.peak` and `memory.stat` (`anon`, `file`) from the container's cgroup, plus `/stats` (`databaseSize`, `usedDatabaseSize`). Record them in the PR.
- [ ] **Step 3:** Set `mem_limit` in both compose files to the measured peak `anon` plus at least 50 % headroom, rounded up to the next 256 MB. Rerun `scripts/update.sh --ref …`; expect no rebuild (same version), and `memory.events` shows `oom_kill 0` after a search round.
- [ ] **Step 4:** Live search check against the rebuilt index: a phrase query, whole-word terms, a feed filter and a cursor page give the same ids as the database engine for the same query (the reader search UI, with Meilisearch on and off).
- [ ] **Step 5: Commit** — `feat(#3080): cap the Meilisearch container at the measured peak`

### Task 5: the rebuild runs in the worker, through a Messenger queue

Added after Task 4's dev upgrade (decided with Lars): an update triggered from the web UI must not wait for the reindex. On the dev install, 172k entries held the update status and the worker for about 2 minutes, and a 1M-entry install would take about 12. The run also showed that Meilisearch runs a compaction task ahead of the document tasks queued before it: the compaction at the end of the reindex ran with about 1,000 batches still pending, and the index regrew to 6.3 GB (2.56 GB used). A compaction after indexing had settled took it from 5.9 to 2.4 GiB, and the container from 4.47 GiB to 568 MiB.

**Files:**
- Create: `backend/src/Message/RebuildSearchIndex.php`: an empty `final readonly class`, the queued command. `src/Message/` sits beside `src/Event/` (past-tense facts) and holds imperative messages for the worker.
- Create: `backend/src/Service/Library/Search/SearchIndexRebuild.php`: the rebuild that `SearchReindexCommand::rebuild()`/`indexEveryBatch()` do today, moved out of the command so the command and the handler share it.
- Create: `backend/src/Service/Operations/Worker/RebuildSearchIndexInWorker.php`: `#[AsMessageHandler]`, `__invoke(RebuildSearchIndex $message): void` calls the rebuild.
- Modify: `SearchIndexWriterInterface` and `MeilisearchIndex` (`awaitQueuedWrites()`), `RecordingSearchIndexWriter`, the anonymous writer in `ArrivedEntriesTest`.
- Modify: `backend/src/Command/SearchReindexCommand.php`: thin. Without options it runs `SearchIndexRebuild` in the foreground and prints today's output. `--in-background` dispatches `RebuildSearchIndex` and prints one line saying the worker will rebuild the index.
- Modify: `backend/config/packages/messenger.yaml`: a transport `search_rebuild: 'doctrine://default?queue_name=search_rebuild'` with `retry_strategy: {max_retries: 3, delay: 60000, multiplier: 2}`, routing `App\Message\RebuildSearchIndex: search_rebuild`, and `when@test` setting that transport to `in-memory://`. Update the transport comment, which today says only schedule messages are held.
- Modify: `docker-compose.yml`, `docker-compose.prod.yml`: the worker consumes `scheduler_worker search_rebuild`.
- Modify: `scripts/lib.sh` `rebuild_pending_search_index`: run `app:search:reindex --in-background`, change the step label to "Queueing the search index rebuild for the worker", and remove the marker after the dispatch succeeds. Update `scripts/test/search-index-rebuild.test.sh`.
- Docs: `docs/docker-production.md` (after an upgrade the worker rebuilds the index in the background, and search returns partial results until it finishes), `docs/meilisearch-wire-format.md` (`GET /tasks?indexUids=entries&statuses=enqueued,processing&limit=1` and why compaction waits for it), `docs/architecture.md` §10 Messaging (one clause about `src/Message/` and handlers as root services named for their act).

**Interfaces:**
- `SearchIndexWriterInterface::awaitQueuedWrites(): void`, `@throws SearchEngineUnavailableException`. It polls the task route above every 5 seconds (`ClockInterface::sleep`, MockClock in tests) until `total` is 0, and throws `SearchEngineUnavailableException` after 2 hours. It is a no-op when the engine is unconfigured.
- `SearchIndexRebuild::rebuild(): SearchIndexRebuildModel`, `@throws SearchEngineUnavailableException`. It runs configure, clear, every batch, `awaitQueuedWrites()`, `compact()`, then resets the saved-search marks. It returns a model with `indexedCount` and `resetMarkCount`. The command prints these as today, with a per-batch progress line only in the foreground run. If the per-batch line needs a callback, pass it as a `\Closure(int): void` argument.
- `RebuildSearchIndexInWorker` lets `SearchEngineUnavailableException` propagate, so Messenger retries the message, and after the retries it lands in `failed`.

- [ ] **Step 1: Write the failing tests**
  - `MeilisearchIndexTest::testAwaitQueuedWritesPollsUntilNoTaskIsLeft`: the mock responses `{"total":2}` then `{"total":0}` produce two GETs to `/tasks?indexUids=entries&statuses=enqueued,processing&limit=1` and one 5-second clock sleep.
  - `MeilisearchIndexTest::testAwaitQueuedWritesGivesUpAfterTwoHours`: always `{"total":1}` throws `SearchEngineUnavailableException`.
  - `SearchIndexRebuildTest`: the writer calls are `['configure', 'clear', 'upsert', 'awaitQueuedWrites', 'compact']`, and the marks are reset.
  - `SearchReindexCommandTest::testInBackgroundQueuesARebuildAndTouchesNoIndex`: the `in-memory://` transport holds one `RebuildSearchIndex`, and the writer has no calls. The existing command tests keep passing, with their expected call lists gaining `awaitQueuedWrites` before `compact`.
  - `RebuildSearchIndexInWorkerTest`: a dispatched message, handled through the real bus (`messenger:consume`-free, e.g. the in-memory transport's `get()` plus the handler, or `Messenger` test helpers), performs the rebuild. A failing writer makes the handler throw. Back this with the functional wiring check that the handler is registered for the message (`debug:messenger` or a container assertion).
  - Shell: `rebuild_pending_search_index` runs `app:search:reindex --in-background` and still removes the marker only after success.
- [ ] **Step 2: Run them, expect FAIL.**
- [ ] **Step 3: Implement** the files above.
- [ ] **Step 4: Run them, expect PASS**, plus cs/stan/md on the changed files, `bin/console debug:messenger` (shows the handler under the bus), `bin/console lint:container`, `shellcheck scripts/*.sh scripts/test/*.sh`, and `bash scripts/test/search-index-rebuild.test.sh`.
- [ ] **Step 5: Commit**: `feat(#3080): the worker rebuilds the search index from a queue, and compacts it once indexing has settled`
