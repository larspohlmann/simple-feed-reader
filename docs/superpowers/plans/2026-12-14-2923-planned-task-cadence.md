# Planned Task Cadence Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Turn the admin Queues page into "Background tasks": one row per planned task with its expected interval, when it last kept up, its backlogs and a status, recorded from the Scheduler, the maintenance tick and the external maintenance entry points.

**Architecture:** Every task run yields a `RunVerdict` (worked, nothing due, out of time, failed) from the report it already builds. A recorder in a new `Service/Operations/PlannedTask` module upserts one `planned_task_run` row per task, fed by a Scheduler event listener, by `MaintenanceTick` per sweep, and by the maintenance endpoints and drain command. An overview service joins those rows with the backlogs (`Operations/Queue`, extended by trending and story AI) and computes a status; `GET /api/admin/tasks` serves it to a renamed Angular section.

**Tech Stack:** Symfony 8.1 (Scheduler events, Doctrine ORM/DBAL, migrations on MySQL and SQLite), PHPUnit 12, Angular 20 standalone components with signals, Transloco, Jest.

**Spec:** `docs/superpowers/specs/2026-12-14-2923-planned-task-cadence-design.md`

## Global Constraints

- Both engines are production: the migration and every new query run on MySQL and SQLite; datetimes stored naive UTC.
- CLAUDE.md house rules apply to every task: `final readonly` classes, verb-first method names, no `of…` names, no boolean flag parameters, queries only in `src/Repository`, no HTTP in domain code, `Response::HTTP_*` constants, no comments that restate code, folders by role (`ServiceRoleRule` names the right one if a class lands wrong).
- No new dependency.
- The section is "Background tasks" — de "Hintergrundaufgaben", fr "Tâches de fond", es "Tareas en segundo plano"; path `admin/tasks`, redirect from `admin/queues`; endpoint `GET /api/admin/tasks`. Every new label in en, de, fr and es.
- `MAINTENANCE_TICK_INTERVAL_SECONDS`, default `300`.
- Status thresholds: twice the expected interval, for both Late and Piling up.
- Per task: targeted tests + `composer cs`/`composer stan` on changed files; frontend: the relevant spec in the container (`docker compose exec -T frontend npx jest <path>`). No full legs, no `infection:diff`, no `npm run check` per task (CLAUDE.md "Gate cadence").
- Commits: `type(#2923): lower-case summary`, no attribution lines.
- Every `src` file touched must be PHPMD-clean (`composer md`).

## Review Focus

1. **A sweep handed a zero budget** (tick past its deadline) while due work exists must report `OutOfTime`, not `NothingDue` — the case this whole feature exists for. Pinned per sweep in Tasks 2–4.
2. **An install running both drivers** (worker plus the fallback tick cron) must not flip rows between modes: each row follows its own last driver. Pinned in Task 9 (`test_expected_interval_follows_the_rows_own_driver`).
3. **A task that throws** must still be recorded as failing and the exception must still reach the Scheduler/tick unchanged. Pinned in Task 5 (`test_record_around_rethrows_after_recording_the_failure`).
4. **A killed tick** (request dies mid-sweep) leaves `startedAt > finishedAt`; the page must show it as not finished, not as on time. Pinned in Task 9 (`test_a_run_started_after_its_last_finish_is_not_on_time`).
5. **A failure message longer than the column** (an HTTP error body) must be truncated, not abort the write on MySQL strict mode. Pinned in Task 5 (`test_a_long_failure_message_is_truncated`).

---

### Task 1: Run verdict

**Files:**
- Create: `backend/src/Service/Foundation/RunVerdict/Model/RunVerdict.php`
- Create: `backend/src/Service/Foundation/RunVerdict/VerdictReport/VerdictReportInterface.php` (folder as `ServiceRoleRule` demands)
- Test: `backend/tests/Service/Foundation/RunVerdict/Model/RunVerdictTest.php`

**Interfaces:**
- Produces: `enum RunVerdict: string { Worked='worked'; NothingDue='nothing_due'; OutOfTime='out_of_time'; Failed='failed' }` implementing `VerdictReportInterface`, with `public static function fromWorkDone(int $items): self` (Worked when > 0, else NothingDue) and `public function keptUp(): bool` (Worked or NothingDue).
- Produces: `interface VerdictReportInterface { public function runVerdict(): RunVerdict; }`. `RunVerdict::runVerdict()` returns `$this`, so a task without a report model can return a verdict directly.

- [ ] **Step 1: Write the failing tests** — `test_work_done_is_worked` (`fromWorkDone(3) === Worked`), `test_no_work_is_nothing_due` (`fromWorkDone(0) === NothingDue`), `test_kept_up_holds_for_worked_and_nothing_due_only` (data provider over all four cases: true, true, false, false), `test_a_verdict_is_its_own_report`.
- [ ] **Step 2: Run** `php bin/phpunit tests/Service/Foundation/RunVerdict` — Expected: FAIL, class not found.
- [ ] **Step 3: Implement** the enum and interface.
- [ ] **Step 4: Run** the same command — Expected: PASS. Then `composer cs` and `composer stan` on the new files.
- [ ] **Step 5: Commit** `feat(#2923): add the run verdict every task report gives`

### Task 2: Verdicts on reports that already know

Report models whose fields already decide the verdict, plus the refresh report. Each implements `VerdictReportInterface`.

**Files (modify, each with its existing test or a new one beside it):**
- `backend/src/Service/Outbound/Mail/Digest/Model/DigestSweepReportModel.php` — Worked if `sent + skippedEmpty > 0`, else NothingDue (no budget: never OutOfTime).
- `backend/src/Service/Curation/Recommendation/Run/Model/ForYouSweepReportModel.php` — `fromWorkDone(startedRuns + advancedRuns + startedProfileRuns + advancedProfileRuns)`.
- `backend/src/Service/Library/Mute/Model/MutedTermBackfillReportModel.php` — `fromWorkDone(termsSwept)`.
- `backend/src/Service/Operations/Maintenance/Model/ListPagesSweepReportModel.php` — OutOfTime if `rebuiltUsers === 0 && deferredUsers > 0`, else `fromWorkDone(rebuiltUsers)` (`prunedChanges` alone is housekeeping, not work).
- `backend/src/Service/Curation/YourStream/Model/YourStreamWordSweepReportModel.php` — OutOfTime if `due > 0 && checked + built + failed === 0`, else `fromWorkDone(checked + built + failed)`.
- `backend/src/Service/Ingestion/Refresh/Model/RefreshReportModel.php` — Failed if `isAborted()`; Worked if busy (another pass holds the lock: feeds are being refreshed) or `fetched + notModified + failed + throttled > 0`; else NothingDue. Never OutOfTime (`BudgetedFeedQueue` always starts the first feed).
- `backend/src/Service/Library/ListCache/Model/ListCacheTickReportModel.php` (the model `ListCacheUpkeep::runTick()` returns; path as found) — same rule as `ListPagesSweepReportModel`.

- [ ] **Step 1: Write the failing tests**, one per model, named `test_<case>_is_<verdict>`: for every model its Worked and NothingDue cases; ListPages/ListCache `test_only_deferred_users_is_out_of_time`; YourStreamWords `test_due_words_untouched_is_out_of_time`; Refresh `test_busy_is_worked`, `test_aborted_is_failed`, `test_an_empty_completed_pass_is_nothing_due`; Digest `test_only_empty_digests_skipped_is_worked`.
- [ ] **Step 2: Run** them — Expected: FAIL, `runVerdict()` undefined.
- [ ] **Step 3: Implement** `runVerdict(): RunVerdict` on each model.
- [ ] **Step 4: Run** — Expected: PASS; cs + stan on the changed files.
- [ ] **Step 5: Commit** `feat(#2923): give the reports that already know their run verdict`

### Task 3: Verdicts the services can tell but the reports drop

**Files:**
- `backend/src/Service/Outbound/Image/ImageVerificationSweep.php` + `Model/ImageVerificationReportModel.php` — add `int $skippedForTime` (entries loaded but not processed because the deadline passed, the `break` near l.40). Verdict: OutOfTime if nothing processed and `skippedForTime > 0`, else `fromWorkDone(measured + kept + dropped + retried)`.
- `backend/src/Service/Curation/Trending/TrendingRebuild.php` + `Model/TrendingRebuildReportModel.php` — add `int $skippedForTime`, counted where `$mayStart(...)` refuses a build or tick (l.66 and l.87). A busy-lock skip is not time. Verdict: OutOfTime if no builds and no ticks and `skippedForTime > 0`, else `fromWorkDone(count(builds) + count(ticks))`.
- `backend/src/Service/Operations/Maintenance/Model/PlannerStatisticsRefresh.php` — new case `SkippedForTime`, returned by `PlannerStatisticsTickSweep` from its `!fitsBefore` branch (reaching it means not refreshed today). Verdict: Refreshed → Worked, Skipped → NothingDue, SkippedForTime → OutOfTime, Failed → Failed.
- `backend/src/Service/Library/Search/Membership/MarkGroupWalker.php`, `Pass/SweepTally.php`, `Model/MarkGroupWalkReportModel.php`, `Model/SavedSearchMembershipSweepReportModel.php`, `backend/src/Service/Curation/YourStream/Model/YourStreamSweepReportModel.php` — add `bool $stoppedForTime` set only at the deadline check (l.71), not on a chunk failure. Verdict: OutOfTime if `stoppedForTime` and `entriesScanned === 0`; Worked if `entriesScanned > 0` or (`caughtUp` and swept > 0); NothingDue if swept is 0 and `caughtUp`.

- [ ] **Step 1: Write the failing tests** — service-level, using the existing tests' fixtures and a frozen clock: `test_a_deadline_already_passed_with_pending_images_is_out_of_time`; `test_due_trending_work_refused_for_time_is_out_of_time` (deadline in the past, one due window); `test_a_busy_lock_skip_is_not_out_of_time`; `test_no_time_to_analyze_is_skipped_for_time` on `PlannerStatisticsTickSweep`; `test_the_walker_stopped_by_the_deadline_is_out_of_time` and `test_a_failed_first_chunk_is_not_out_of_time` for both saved searches and your stream; plus the Worked/NothingDue case for each model.
- [ ] **Step 2: Run** them — Expected: FAIL.
- [ ] **Step 3: Implement** the fields and `runVerdict()`; every existing `none()` gets the new field's zero value, and existing callers of `PlannerStatisticsRefresh` that `match` on it get the new case.
- [ ] **Step 4: Run** those tests plus the modules' existing tests — Expected: PASS; cs + stan.
- [ ] **Step 5: Commit** `feat(#2923): report when due work waited for time in the sweeps that know it`

### Task 4: Verdicts for sweeps that stop before looking

These sweeps return `none()` on an empty budget before their due query, so an empty run cannot tell "nothing due" from "no time". Rule for all of them: **on an empty budget, ask the repository whether any due item exists; return the report's `outOfTime()` if so, `none()` otherwise.** The existence query runs only on an empty budget.

**Files (per module: the sweep, its report model with `public static function outOfTime(): self` and `runVerdict()`, and the repository method `hasDue…(): bool` — EXISTS/`LIMIT 1`, same filters as the due query):**
- `Service/Content/LinkCard/LinkCardSweep.php` (l.23) — Worked if `completed > 0` (a lost claim does no work).
- `Service/Content/LinkResolution/LinkResolutionSweep.php` — empty budget is `links === 0` before `findDuePending`. Worked if `considered > 0`.
- `Service/Content/Transcript/TranscriptSweep.php` (l.24) — Worked if `claimed > 0`.
- `Service/Social/Bluesky/HiddenProfileSwitchSweep.php` (l.46) — empty budget before page reads; a paused cursor stays NothingDue. Worked if `!isIdle()`.
- `Service/Social/Notification/NotificationPollSweep.php` (l.34) — Worked if `accounts > 0` (pruning alone is not work).
- `Service/Social/Social/PrivateFeedSyncSweep.php` (l.33) — Worked if `checked > 0`.
- `Service/Social/Social/ProfileImageSweep.php` (l.31) — throttled stays NothingDue; Worked if `checked > 0`.
- `Service/Curation/StoryAi/StoryAiSweep.php` — out of time when a due story is known and not started (the generator stop, l.80) or when the reader loop stops at l.43 and the next reader has a due story (`StoryAiTaskInterface::dueStoryIds` for that reader); a rate-limit stop is not time. Report gains `bool $stoppedForTime`. Worked if `usable + unusable + failed > 0`.
- `Service/Content/LinkCard/…LinkCardDrain` report (the model `/maintenance/link-cards/drain` returns) — `fromWorkDone(<its completed count>)`.

- [ ] **Step 1: Write the failing tests** — for each sweep: `test_an_empty_budget_with_due_work_is_out_of_time`, `test_an_empty_budget_with_nothing_due_is_nothing_due`, `test_a_completed_item_is_worked`; repository tests `test_has_due_…_on_both_engines` for each new existence query (the native leg covers SQLite; add each test to the MySQL leg's run in Step 4).
- [ ] **Step 2: Run** them — Expected: FAIL.
- [ ] **Step 3: Implement.** Split into one commit per group (Content, Social, Curation) if the diff grows past ~400 lines.
- [ ] **Step 4: Run** the tests natively and `docker compose exec php php bin/phpunit <the repository tests>` — Expected: PASS on both; cs + stan.
- [ ] **Step 5: Commit** `feat(#2923): tell an empty budget from nothing due in the budgeted sweeps`

### Task 5: Planned tasks and the run record

**Files:**
- Create: `backend/src/Enum/PlannedTask.php`, `backend/src/Enum/PlannedTaskDriver.php`, `backend/src/Enum/PlannedTaskMissReason.php`
- Create: `backend/src/Entity/PlannedTaskRun.php`, `backend/src/Repository/PlannedTaskRunRepository.php`
- Create: `backend/migrations/Version20261214120000.php`
- Create: `backend/src/Service/Operations/PlannedTask/PlannedTaskRecorder.php`, `…/Model/PlannedRunModel.php`
- Test: `backend/tests/Enum/PlannedTaskTest.php`, `backend/tests/Repository/PlannedTaskRunRepositoryTest.php`, `backend/tests/Service/Operations/PlannedTask/PlannedTaskRecorderTest.php`

**Interfaces:**
- Produces: `enum PlannedTask: string` with these cases and `public function frequencySeconds(): int`:
  `refresh` 300, `digests` 3600, `recommendation_runs_start` 300, `profile_runs_start` 300, `recommendation_runs_advance` 10, `image_verification` 60, `link_cards` 60, `link_resolutions` 60, `transcripts` 60, `profile_images` 600, `hidden_profiles` 600, `saved_search_memberships` 60, `your_stream` 60, `muted_terms` 60, `private_feed_sync` 600, `notification_poll` 300, `trending` 300, `your_stream_words` 300, `story_ai` 300, `planner_statistics` 86400, `list_pages` 60, `failed_message_purge` 86400, `maintenance_tick` 0 (its interval is the setting). Plus `public function isSchedulerOnly(): bool` (`failed_message_purge`) and `public function isTickOnly(): bool` (`maintenance_tick`).
- Produces: `enum PlannedTaskDriver: string { Scheduler='scheduler'; Tick='tick'; External='external' }`, `enum PlannedTaskMissReason: string { NoTimeLeft='no_time_left'; RefreshAborted='refresh_aborted' }`.
- Produces: `final readonly class PlannedRunModel { __construct(public PlannedTaskDriver $driver, public array $tasks /* list<PlannedTask> */) }`.
- Produces on `PlannedTaskRecorder`:
  - `recordStarted(PlannedRunModel $run): void`
  - `recordFinished(PlannedRunModel $run, VerdictReportInterface $report): void` — kept up (Worked/NothingDue): sets keptUpAt, keptUpMillis (from startedAt), resets misses; OutOfTime: a miss `no_time_left`; Failed: a failure with message `'reported failure'`; always sets finishedAt.
  - `recordFailure(PlannedRunModel $run, \Throwable $exception): void` — failedAt, failureMessage (truncated to 500), finishedAt.
  - `recordMissed(PlannedRunModel $run, PlannedTaskMissReason $reason): void`
  - `recordAround(PlannedRunModel $run, \Closure $work): VerdictReportInterface` — started, runs `$work`, finished or failure + rethrow; returns the report.
- Produces on the repository: `findAll(): array<string, PlannedTaskRun>` keyed by task value, and the writes the recorder needs (one upsert per call; `saveRun(PlannedTaskRun)` is enough if the entity is loaded-or-created by the recorder).
- Table `planned_task_run`: `task VARCHAR(48) PK`, `driver VARCHAR(16) NOT NULL`, `started_at`, `finished_at`, `kept_up_at` DATETIME NULL, `kept_up_millis INT NULL`, `missed_at DATETIME NULL`, `miss_reason VARCHAR(24) NULL`, `misses_since_kept_up INT NOT NULL DEFAULT 0`, `failed_at DATETIME NULL`, `failure_message VARCHAR(500) NULL`. Migration follows the both-engines pattern of `Version20261214100000` (skipIf when the table exists, `isTransactional()` false on MySQL).

- [ ] **Step 1: Write the failing tests** — `PlannedTaskTest::test_only_the_purge_is_scheduler_only_and_only_the_tick_is_tick_only`; recorder tests with a `MockClock`: `test_a_kept_up_run_sets_kept_up_and_resets_misses`, `test_out_of_time_counts_a_miss_and_keeps_kept_up`, `test_record_around_rethrows_after_recording_the_failure`, `test_a_long_failure_message_is_truncated` (600 chars → 500), `test_one_run_records_every_task_it_names`, `test_the_driver_is_the_last_attempts`; repository `test_a_run_round_trips`.
- [ ] **Step 2: Run** them — Expected: FAIL.
- [ ] **Step 3: Implement** enums, entity, repository, migration, model, recorder.
- [ ] **Step 4: Run** tests natively and on MySQL (`docker compose exec php php bin/phpunit tests/Repository/PlannedTaskRunRepositoryTest.php`); migrate from empty on both (`bin/console doctrine:migrations:migrate -n` against a scratch SQLite file and the Docker MySQL `feedreader_test…` db), then `doctrine:schema:validate`. Migrate the dev database (`docker compose exec php bin/console doctrine:migrations:migrate -n`). Expected: all green, schema in sync.
- [ ] **Step 5: Commit** `feat(#2923): record each planned task's last run`

### Task 6: Scheduler runs recorded

**Files:**
- Modify: every `#[AsPeriodicTask]` class in `backend/src/Service/Operations/Worker/` — `__invoke(): VerdictReportInterface`, returning the report it logs today. The void ones return: `PurgeFailedMessages` → `RunVerdict::fromWorkDone(<deleted rows>)` (make `FailedMessageRepository::deleteFailedBefore` return the affected count; a missing table returns 0); `RebuildListPages` → the `ListCacheTickReportModel`; `RefreshPlannerStatistics` → NothingDue when `isKeptByTheDatabase()`, else Worked; `StartDueProfileRuns`/`StartDueRecommendationRuns` → `fromWorkDone(<started>)`; `AdvanceRecommendationRuns` → `fromWorkDone(<attempted runs>)`.
- Create: `backend/src/Service/Operations/PlannedTask/ScheduledPlannedTasks.php` — `public function findTask(string $serviceId): ?PlannedTask`, a `match` over the 22 Worker `::class` names.
- Create: `backend/src/EventListener/PlannedTaskRunListener.php` — `#[AsEventListener]` on `PreRunEvent` (recordStarted), `PostRunEvent` (recordFinished with `getResult()`; a result that is not a `VerdictReportInterface` is a programming error: throw `\LogicException`), `FailureEvent` (recordFailure with `getError()`). Ignores messages that are not a `ServiceCallMessage` or map to no task. Driver `Scheduler`.
- Test: `backend/tests/EventListener/PlannedTaskRunListenerTest.php` (functional: dispatch through the real dispatcher, per CLAUDE.md "direct-invocation tests mislead"), `backend/tests/Service/Operations/PlannedTask/ScheduledPlannedTasksTest.php`, the Worker tasks' existing tests updated for the return value.

- [ ] **Step 1: Write the failing tests** — `test_every_periodic_task_maps_to_a_planned_task` (scan the Worker folder for `#[AsPeriodicTask]`, each `findTask()` non-null, no two map to the same task); `test_every_periodic_task_frequency_matches_its_planned_task` (parse the attribute's `frequency` with `\DateInterval::createFromDateString`, compare with `frequencySeconds()`); listener: `test_a_finished_run_records_its_verdict`, `test_a_failed_run_records_the_error`, `test_an_unmapped_message_is_ignored`; one test per formerly void task asserting its verdict.
- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — Expected: PASS. Then restart the worker (`docker compose restart worker`), wait one minute, and check `planned_task_run` in the dev database has rows with driver `scheduler`. Scan today's dev log for errors.
- [ ] **Step 5: Commit** `feat(#2923): record scheduler runs of the planned tasks`

### Task 7: Tick and external runs recorded

**Files:**
- Modify: `backend/src/Service/Operations/Maintenance/MaintenanceSweep/MaintenanceSweepInterface.php` — add `public function plannedTasks(): array` (`list<PlannedTask>`); each `*TickSweep` returns its task(s) (`recommendations` → the three recommendation/profile tasks; on a poll install they share the sweep's verdict). Narrow `run()`'s return type to `VerdictReportInterface`.
- Modify: `backend/src/Service/Operations/Maintenance/MaintenanceTick.php` — `recordAround` the whole tick as `maintenance_tick` (Worked when it completes), the refresh as `refresh`, and each sweep as its tasks, driver `Tick`; on an aborted refresh every sweep's tasks get `recordMissed(RefreshAborted)` instead of running.
- Modify: `backend/src/Controller/MaintenanceController.php` — `refresh`, `sweepRecommendations`, `drainLinkCards` go through `recordAround` with driver `External` (`tick` already records inside `MaintenanceTick`). Keep the actions thin: the closure is a single delegation.
- Modify: `backend/src/Command/RecommendationDrainCommand.php` — same, driver `External`, the three recommendation tasks.
- Test: `backend/tests/Service/Operations/Maintenance/MaintenanceTickTest.php`, `backend/tests/Controller/MaintenanceControllerTest.php`, the command test.

- [ ] **Step 1: Write the failing tests** — `test_each_sweep_records_its_tasks`, `test_an_aborted_refresh_records_a_miss_for_every_sweep`, `test_a_throwing_sweep_is_recorded_and_rethrown`, `test_the_tick_records_itself`, `test_every_tick_sweep_names_at_least_one_planned_task` (and together they cover every `PlannedTask` except `failed_message_purge`); controller: `test_the_refresh_endpoint_records_an_external_run`; command: `test_the_drain_records_an_external_run`.
- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — Expected: PASS; cs + stan + md on the changed files.
- [ ] **Step 5: Commit** `feat(#2923): record tick and external runs of the planned tasks`

### Task 8: Trending and story AI backlogs

**Files:**
- Create: `backend/src/Service/Curation/Trending/Model/DueWorkModel.php` (`int $count`, `?\DateTimeImmutable $oldestDueSince`) — also used by story AI (StoryAi already depends on Trending's module; if not, put it where `ServiceModuleCycleRule` allows).
- Modify: `TrendingRebuild` — `public function findDueWork(): DueWorkModel` from `collectDueWork($now)`: count builds + ticks; a build is due since `builtAt + window->rebuildIntervalSeconds()` (never built: no time); a tick is due since its window's `updatedAt`. Oldest is the minimum.
- Modify: `StoryAiSweep` — `public function findDueWork(): DueWorkModel` over active trending readers and their tasks' `dueStoryIds`; the oldest-due time comes from a repository method beside `findStoriesDueForTitle` returning the earliest moment one of those stories became due by the task's own cutoffs (builder picks the column and states it in the commit body).
- Modify: `backend/src/Service/Operations/Queue/Model/QueueName.php` (+ `TrendingBuilds = 'trending_builds'`, `StoryTitles = 'story_titles'`), `QueueBacklogModel` (+ `public static function counted(int $waiting, ?\DateTimeImmutable $oldestQueuedAt): self`), `QueueDepths::loadBacklog`.
- Test: `TrendingRebuildTest`, `StoryAiSweepTest`, `QueueDepthsTest`.

- [ ] **Step 1: Write the failing tests** — `test_due_work_counts_due_builds_and_ticks`, `test_a_build_is_due_since_its_last_build_plus_the_interval`, `test_nothing_due_is_an_empty_backlog`, `test_due_story_titles_are_counted`, `test_the_new_queues_are_listed`.
- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** natively and the repository test on MySQL — Expected: PASS; stan reports no module cycle.
- [ ] **Step 5: Commit** `feat(#2923): count due trending builds and story titles as backlogs`

### Task 9: Task overview and status

**Files:**
- Create: `backend/src/Service/Operations/PlannedTask/PlannedTaskOverview.php` — `public function list(): array` (`list<PlannedTaskStatusModel>`), in `PlannedTask::cases()` order.
- Create: `…/Model/PlannedTaskStatusModel.php` (task, the stored run or null, `int $expectedSeconds`, `PlannedTaskStatus $status`, `list<QueueDepthModel> $backlogs`), `…/Model/PlannedTaskStatus.php` (`OnTime='on_time'`, `Late='late'`, `PilingUp='piling_up'`, `Failing='failing'`).
- Create: `…/PlannedTaskBacklogs.php` — `public function findQueues(PlannedTask $task): array` (`list<QueueName>`): refresh → DueFeeds; transcripts → Transcripts; image_verification → ImageVerification; link_cards → the three ShareEnrichment queues; recommendation_runs_advance → RecommendationRuns, ProfileRuns; failed_message_purge → FailedMessages; trending → TrendingBuilds; story_ai → StoryTitles. Every `QueueName` appears exactly once.
- Modify: `backend/config/services.yaml` + `backend/.env` — `maintenance_tick_interval_seconds: '%env(int:MAINTENANCE_TICK_INTERVAL_SECONDS)%'`, `.env` default `300`, bound to the overview.
- Test: `backend/tests/Service/Operations/PlannedTask/PlannedTaskOverviewTest.php`, `PlannedTaskBacklogsTest.php`.

Rules (spec "Expected interval and status"), with `now` from the clock:
- Expected seconds: `frequencySeconds()` when the row's driver is Scheduler; otherwise `max(frequencySeconds(), tickInterval)`; a row never run uses the install's driver of the most recent attempt (tick interval if none).
- Hidden: a scheduler-only task when no row has a Scheduler attempt in the last 24 h; a tick-only task when no row has a Tick attempt in the last 24 h.
- Status, first match wins: Failing (`failedAt` ≥ the last `startedAt`); Late (no `keptUpAt`, or `now - keptUpAt > 2 × expected`, or `startedAt > finishedAt` and `now - startedAt > 2 × expected`); PilingUp (any backlog's `oldestQueuedAt` older than `2 × expected`); OnTime.

- [ ] **Step 1: Write the failing tests** — `test_every_queue_belongs_to_exactly_one_task`; overview with `MockClock` and an in-memory row set: `test_a_recent_kept_up_run_is_on_time`, `test_no_kept_up_run_in_twice_the_interval_is_late`, `test_a_never_run_task_is_late`, `test_a_failed_last_attempt_is_failing`, `test_a_failure_before_a_later_kept_up_run_is_not_failing`, `test_an_old_backlog_is_piling_up`, `test_a_run_started_after_its_last_finish_is_not_on_time`, `test_expected_interval_follows_the_rows_own_driver` (tick row: `max(60, 300)` = 300; scheduler row: 60), `test_the_purge_task_is_hidden_without_scheduler_runs`, `test_the_tick_row_is_hidden_without_tick_runs`.
- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Implement.** The overview depends on a consumer-owned interface for the rows if the repository is hard to double (see `PersistenceClassesAreFinalRule`).
- [ ] **Step 4: Run** — Expected: PASS; cs + stan + md.
- [ ] **Step 5: Commit** `feat(#2923): tell whether each planned task keeps up`

### Task 10: Endpoint

**Files:**
- Rename: `backend/src/Controller/Admin/AdminQueueController.php` → `AdminTaskController.php`, route `/api/admin/tasks`, name `api_admin_tasks`, delegating to `PlannedTaskOverview::list()`.
- Replace: `backend/src/Http/Admin/QueueDepthsJson.php` → `PlannedTasksJson.php`.
- Rename/rewrite: `backend/tests/Controller/Admin/AdminQueueControllerTest.php` → `AdminTaskControllerTest.php`.

Response: `{ "tasks": [ { "task", "status", "expectedSeconds", "driver" (null when never run), "startedAt", "finishedAt", "keptUpAt", "keptUpMillis", "missedAt", "missReason", "missesSinceKeptUp", "failedAt", "failureMessage", "backlogs": [ { "queue", "waiting", "oldestQueuedAt" } ] } ] }`, times as `DATE_ATOM` UTC or null.

- [ ] **Step 1: Write the failing tests** — `test_an_admin_gets_every_visible_task_with_its_status_and_backlogs`, `test_a_reader_is_forbidden` (`Response::HTTP_FORBIDDEN`), `test_the_old_queues_route_is_gone` (`Response::HTTP_NOT_FOUND`).
- [ ] **Step 2: Run** — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** — Expected: PASS; cs + stan.
- [ ] **Step 5: Commit** `feat(#2923): serve the planned tasks at /api/admin/tasks`

### Task 11: Background tasks section

**Files:**
- Move: `frontend/src/app/settings/admin/queues/` → `frontend/src/app/settings/admin/tasks/tasks-section.component.{ts,html,scss,spec.ts}` (`TasksSectionComponent`, selector `app-tasks-section`).
- Modify: `frontend/src/app/admin/admin-api.ts` (`tasks(): Observable<{ tasks: PlannedTaskDto[] }>` on `/api/admin/tasks`), `frontend/src/app/admin/admin.models.ts` (`PlannedTaskDto`, `TaskBacklogDto` replacing `QueueDepthDto`), `frontend/src/app/settings/settings-sections.ts` (`admin/tasks`, `settings.tasks.title`), `frontend/src/app/settings/settings.routes.ts` (route `admin/tasks` + `{ path: 'admin/queues', redirectTo: 'admin/tasks', pathMatch: 'full' }`).
- Modify: `frontend/public/i18n/{en,de,fr,es}.json` — move `settings.queues` to `settings.tasks`: title, refresh, loading, column headers (task, expected, last kept up, waiting, oldest, status), `name.<task>` for all 23 tasks, `queue.<queue>` for all 11 queues, `status.<status>`, miss reasons, "never", "not finished", "every {{interval}}".

Table: one row per task in server order; a task with backlogs shows its first backlog in the row and each further one on a sub-row (queue name indented, task cells empty); no backlog → "—". Expected shown as a duration ("every 5 min", "daily"); last kept up via the existing `relativeTime`; status as text, with Late/Failing/Piling up marked using existing status tokens from `docs/design-language.md`; the failure message and "missed N× (reason)" shown under the status. No hex colours or raw px.

- [ ] **Step 1: Write the failing spec** — `renders one row per task in server order`, `shows each further backlog on a sub-row`, `shows a dash for a task without backlog`, `marks a late task and shows its misses and reason`, `shows the failure message of a failing task`, `shows not finished for a run started after its last finish`; route spec: `redirects admin/queues to admin/tasks`.
- [ ] **Step 2: Run** `docker compose exec -T frontend npx jest src/app/settings/admin/tasks` — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the spec — Expected: PASS. Live check on http://localhost:4200/settings/admin/tasks in the built-in browser: the old path redirects, rows render with real recorded data, every language shows translated labels.
- [ ] **Step 5: Commit** `feat(#2923): show planned tasks as background tasks in the admin settings`

### Task 12: Docs

**Files:**
- Modify: `docs/strato-deploy.md` or the deploy doc that lists `MAINTENANCE_TICK_SECONDS` (find with `grep -rl MAINTENANCE_TICK_SECONDS docs`) — add `MAINTENANCE_TICK_INTERVAL_SECONDS`: the cron interval, default 300, used only to judge lateness.
- [ ] **Step 1:** Add the line beside `MAINTENANCE_TICK_SECONDS` in every doc that documents it.
- [ ] **Step 2: Commit** `docs(#2923): document the tick interval setting`
