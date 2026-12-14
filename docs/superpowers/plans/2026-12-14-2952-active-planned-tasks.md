# Run and show only planned tasks in use — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A planned task whose feature nobody uses is hidden on the Background tasks page and does not run, from either driver (Docker worker Scheduler, Strato maintenance tick).

**Architecture:** Each feature module owns a small "in use" check implementing a Foundation interface and naming the planned tasks it covers. `PlannedTaskActivity` (Operations/PlannedTask) collects them and answers `isActive(PlannedTask)`; a task no check names is always active. Three consumers: a Scheduler `PreRunEvent` listener that cancels an inactive task's firing, `MaintenanceTick` which skips a sweep with no active task, and `PlannedTaskOverview` which drops inactive rows.

**Tech Stack:** PHP 8.5, Symfony 8.1 (Scheduler, DI tagged iterators), Doctrine ORM on MySQL and SQLite, PHPUnit 12.

**Spec:** `docs/superpowers/specs/2026-12-14-2952-active-planned-tasks-design.md`

## Global Constraints

- CLAUDE.md is binding: role folders (`ServiceRoleRule`), method verbs (`is…`/`has…` for yes/no), no `Of` names, queries only in `src/Repository`, `final readonly`, no narrating comments, PHPMD-clean touched `src` files, no module cycle (`ServiceModuleCycleRule`).
- One definition of "in use" per feature, shared by the page and both drivers.
- A check counts exactly the accounts its task's sweep would serve (spec, "Same filter as the sweep").
- Every check is one existence query (`LIMIT 1` / `setMaxResults(1)` / `EXISTS`) or an existing method; nothing loops over users in PHP.
- Both engines: tests run on SQLite natively and MySQL in Docker; the perf suite covers every new query.
- A cancelled or skipped firing records no run and no miss for the inactive task; the tick's JSON keeps every sweep key (`idleReport()`).
- No change to the response shape of any endpoint; no frontend change (the page already renders whatever rows the overview returns).

## Review Focus

1. A reader with no `reading_settings` row counts as Trending on → Task 2 test `testTrendingIsInUseForAReaderWithoutSettings`.
2. A sweep that keeps several tasks runs when only one of them is active, and records runs only for the active one → Task 6 test `testAPartlyActiveSweepRunsAndRecordsOnlyItsActiveTasks`.
3. The refresh-aborted tick path records no miss for an inactive sweep → Task 6 test `testAnAbortedRefreshRecordsNoMissForAnInactiveSweep`.
4. A cancelled Scheduler firing leaves no started run behind (listener order) → Task 5 test `testACancelledFiringRecordsNoRun`, through the real dispatcher.
5. The AI SQL twin agrees with `AiReadiness` (model set/cleared, non-LLM kind) → Task 4 test `testTheReadyConnectionQueryAgreesWithAiReadiness`.

---

### Task 1: Activity interface and `PlannedTaskActivity`

**Files:**
- First: `git fetch origin && git merge origin/develop` (brings `PlannedTask::EntryCleanup` from #2951 once merged; if PR #2954 is not merged yet, merge it when it is and before Task 7).
- Create: `backend/src/Service/Foundation/FeatureUse/FeatureUseInterface.php`
- Create: `backend/src/Service/Operations/PlannedTask/PlannedTaskActivity.php`
- Test: `backend/tests/Service/Operations/PlannedTask/PlannedTaskActivityTest.php`

**Interfaces:**
- Produces:
  - `interface FeatureUseInterface` with `#[AutoconfigureTag('app.feature_use')]`:
    - `public function plannedTasks(): array` — `@return non-empty-list<PlannedTask>`, the tasks that only run for this feature.
    - `public function isInUse(): bool`
  - `final readonly class PlannedTaskActivity`, constructor `#[AutowireIterator('app.feature_use')] iterable $features`:
    - `public function isActive(PlannedTask $task): bool` — true when no feature names the task; otherwise true when any feature naming it is in use.

- [ ] **Step 1: Write the failing tests** (unit, with anonymous `FeatureUseInterface` doubles)
  - `testATaskNoFeatureNamesIsActive`: features `[Trending → false]`; `isActive(PlannedTask::Refresh)` is `true`.
  - `testATaskWhoseFeatureIsNotInUseIsInactive`: `[Trending → false]`; `isActive(PlannedTask::Trending)` is `false`.
  - `testATaskWhoseFeatureIsInUseIsActive`: `[Trending → true]`; `isActive(PlannedTask::Trending)` is `true`.
  - `testATaskTwoFeaturesNameIsActiveWhenEitherIsInUse`: `[RecommendationRunsAdvance → false, RecommendationRunsAdvance → true]`; `true`.
  - `testAnUnusedFeatureIsNotAskedAboutOtherTasks`: a double whose `isInUse()` fails the test; `isActive(PlannedTask::Refresh)` is `true`.
  - `testEveryWiredFeatureNamesAtLeastOneTask` (kernel test): every service tagged `app.feature_use` returns a non-empty `plannedTasks()` and no task is `Refresh`, `EntryCleanup`, `FailedMessagePurge` or `MaintenanceTick`.
- [ ] **Step 2: Run, expect FAIL** — `php bin/phpunit tests/Service/Operations/PlannedTask/PlannedTaskActivityTest.php` → class not found.
- [ ] **Step 3: Implement** the interface and service. Ask `isInUse()` lazily (only for features naming the task).
- [ ] **Step 4: Run, expect PASS**; `composer cs`, `composer stan` clean.
- [ ] **Step 5: Commit** `feat(#2952): planned task activity from the features each task serves`

### Task 2: User-setting features — Trending, Your stream, Digests

**Files:**
- Create: `backend/src/Service/Curation/Trending/FeatureUse/TrendingInUse.php` — tasks `[Trending]`
- Create: `backend/src/Service/Curation/YourStream/FeatureUse/YourStreamInUse.php` — tasks `[YourStream, YourStreamWords]`
- Create: `backend/src/Service/Outbound/Mail/Digest/FeatureUse/DigestsInUse.php` — tasks `[Digests]`
- Modify: `backend/src/Repository/UserRepository.php` (add `hasActiveTrendingReader(\DateTimeImmutable $now): bool`, sharing the restriction `activeTrendingReaders()` uses — extract it into a private method both call)
- Modify: the repository behind `YourStreamSettingsDql::restrictToEnabled` users (add `hasAnyEnabled(): bool` there, using `restrictToEnabled` and the same account restriction `SweepYourStream`'s sweep applies)
- Modify: `backend/src/Repository/DigestSettingsRepository.php` (add `hasAnyDigestEnabled(): bool`, same condition as `findWithDigestEnabled()`)
- Test: one test per check under the mirrored `tests/` path, plus repository tests next to existing ones.

**Interfaces:**
- Consumes: `FeatureUseInterface` (Task 1).
- Produces: the three repository methods above.

- [ ] **Step 1: Write the failing tests** (kernel tests seeding real rows)
  - `testTrendingIsNotInUseWithoutAReader`: no users → `false`.
  - `testTrendingIsInUseForAReaderWithoutSettings`: one user logged in today, no `ReadingSettings` row → `true`.
  - `testTrendingIsNotInUseWhenEveryReaderSwitchedItOff`: settings row with `trendingEnabled = false` → `false`.
  - `testTrendingIsNotInUseForAReaderWhoLeftLongAgo`: `lastLoginAt` older than `UserRepository::TRENDING_ACTIVE_DAYS` → `false`.
  - Your stream: on → `true`; off / no settings (whatever `restrictToEnabled` treats as off) → `false`.
  - Digests: `MailCapability::isEnabled()` false → `false` even with a digest on; mail on and one digest on → `true`; mail on, none on → `false`.
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement** checks and repository methods (`setMaxResults(1)`, select the id only).
- [ ] **Step 4: Run, expect PASS**; cs, stan, md clean.
- [ ] **Step 5: Commit** `feat(#2952): Trending, Your stream and digests say whether anyone uses them`

### Task 3: Row-existence features — social, saved searches, muted terms, planner statistics

**Files (each a `FeatureUse/` folder in the module that owns the feature):**
- `SocialAccountsInUse` — tasks `[NotificationPoll, PrivateFeedSync]`; in use when any `SocialAccount` exists (`SocialAccountRepository::hasAny(): bool`). Module: `Service/Social/Social`.
- `LinkCardsInUse` — `[LinkCards]`; `ShareEnrichmentRepository::hasClaimableLinkCards($now)`. Module that owns link cards (`Service/Social/Share` or where `CompleteQueuedLinkCards`' sweep lives).
- `ProfileImagesInUse` — `[ProfileImages]`; any `ProfilePictureSourceInterface::hasDue($now)` (tagged sources, the same ones the sweep uses). Module: `Service/Social/Social`.
- `HiddenProfilesInUse` — `[HiddenProfiles]`; `RefusedProfileSubscriptionRepository::hasSubscriptionOnRefusedBlueskyProfileFeed()`. Module: `Service/Social/Bluesky`.
- `SavedSearchesInUse` — `[SavedSearchMemberships]`; `SavedSearchRepository::hasAny(): bool`. Module: `Service/Library/Search`.
- `MutedTermsInUse` — `[MutedTerms]`; `MutedTermRepository::hasAny(): bool`. Module: `Service/Library/Mute`.
- `PlannerStatisticsInUse` — `[PlannerStatistics]`; `!PlannerStatisticsRepository::isKeptByTheDatabase()`. Module: the one owning `RefreshPlannerStatistics`' sweep.
- Tests: one per check, mirrored path.

Before writing each check, read the task's sweep and confirm the check uses the same filter the sweep uses (Global Constraints). If a sweep filters further (e.g. only active accounts, only connected accounts), the check does too; note any such difference in the report.

**Interfaces:**
- Consumes: `FeatureUseInterface` (Task 1).
- Produces: `hasAny(): bool` on `SocialAccountRepository`, `SavedSearchRepository`, `MutedTermRepository`.

- [ ] **Step 1: Write the failing tests** — per check: empty → `false`; one qualifying row → `true`. Planner statistics: `false` on MySQL, `true` on SQLite (assert against the connection's platform in the test).
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, expect PASS**; cs, stan, md clean.
- [ ] **Step 5: Commit** `feat(#2952): social, saved search, muted term and planner statistics tasks say whether they have work`

### Task 4: AI features — recommendation/profile starts, advance, story titles

**Files:**
- Create in `backend/src/Service/Curation/Recommendation/FeatureUse/`:
  - `RecommendationRunsInUse` — `[RecommendationRunsStart, RecommendationRunsAdvance]`; in use when an active account has a ready AI connection and an auto-generate interval.
  - `ProfileRunsInUse` — `[ProfileRunsStart, RecommendationRunsAdvance]`; ready connection and a profile interval.
  - `ActiveRunsInUse` — `[RecommendationRunsAdvance]`; `RecommendationRunRepository::activeBacklog()` or `ProfileRunRepository::activeBacklog()` reports waiting work.
- Create `backend/src/Service/Curation/StoryAi/FeatureUse/StoryTitlesInUse.php` — `[StoryAi]`; an active Trending reader has a connection ready to write text.
- Create `backend/src/Repository/ReadyAiConnectionDql.php` — static DQL helper, the SQL twin of `AiReadiness`: `restrictToReady(QueryBuilder $qb, string $settingsAlias)` and `restrictToReadyToWriteText(...)`, mirroring `AiProviderSettings::hasModel()` and `RecommendationEngineKind::Llm`.
- Modify: `RecommendationSettingsRepository` (`hasReadyWithAutoGenerateInterval(\DateTimeImmutable $now): bool`, `hasReadyWithProfileInterval(...)`, reusing the existing interval conditions and `ActiveAccountDql` plus `ReadyAiConnectionDql` on the owner's `activeAiProviderSettings`), `UserRepository` (`hasActiveTrendingReaderReadyToWriteText(\DateTimeImmutable $now): bool`, the Trending restriction from Task 2 plus an `EXISTS` over the user's `AiProviderSettings` restricted to ready-to-write-text — this covers both the story override connection and the fallback candidates, which are all the user's own connections).
- Test: per check, and `backend/tests/Repository/ReadyAiConnectionDqlTest.php`.

**Interfaces:**
- Consumes: Task 1 interface; Task 2's shared Trending restriction in `UserRepository`.
- Produces: `ReadyAiConnectionDql::restrictToReady`, `::restrictToReadyToWriteText`.

- [ ] **Step 1: Write the failing tests**
  - `testTheReadyConnectionQueryAgreesWithAiReadiness`: seed connections — no model, model chosen (LLM), model chosen (non-LLM kind), model cleared by `replaceConnection()`; for each, the DQL finds it exactly when `AiReadiness::isReady` is true, and the text variant exactly when `isReadyToWriteText` is true.
  - Recommendation start: interval + ready connection → `true`; interval, no model → `false`; ready connection, no interval → `false`; suspended account → `false`.
  - Profile start: the same four with the profile interval.
  - Advance: in use when either start check is (via `PlannedTaskActivity` over the wired features) or a run is active with no AI connection left → `true`; nothing → `false`.
  - Story titles: Trending reader with an LLM connection that has a model → `true`; Trending off → `false`; only a non-LLM connection → `false`.
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, expect PASS**; cs, stan, md clean.
- [ ] **Step 5: Commit** `feat(#2952): AI tasks say whether anyone has a ready connection`

### Task 5: Scheduler cancels an inactive task's firing

**Files:**
- Create: `backend/src/EventListener/InactivePlannedTaskListener.php` (`…Listener` suffix, folder per `ServiceRoleRule`)
- Test: `backend/tests/EventListener/InactivePlannedTaskListenerTest.php`

**Interfaces:**
- Consumes: `PlannedTaskActivity::isActive` (Task 1), `ScheduledPlannedTasks::findTask(string $serviceId): ?PlannedTask`.
- Produces: `#[AsEventListener(priority: 10)] public function onPreRun(PreRunEvent $event): void` — for a `ServiceCallMessage` whose task is inactive, `$event->shouldCancel(true)`.
- Modify: `backend/src/EventListener/PlannedTaskRunListener.php::onPreRun` — return early when `$event->shouldCancel()` is already true.

- [ ] **Step 1: Write the failing tests** (through the real event dispatcher, not direct invocation — CLAUDE.md "Direct-invocation tests mislead")
  - `testAnInactiveTaskIsCancelled`: activity says Trending inactive; dispatching a `PreRunEvent` for `RebuildDueTrendingStories` leaves `shouldCancel()` true.
  - `testAnActiveTaskRuns`: Trending active → `shouldCancel()` false.
  - `testAMessageWithoutATaskIsLeftAlone`: a non-`ServiceCallMessage` → false.
  - `testACancelledFiringRecordsNoRun`: after the dispatch, no `PlannedTaskRun` row is started for Trending.
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, expect PASS**; also `tests/Service/Operations/Worker/WorkerScheduleWiringTest.php` and `tests/EventListener/PlannedTaskRunListenerTest.php` stay green; cs, stan clean.
- [ ] **Step 5: Commit** `feat(#2952): the worker skips a planned task whose feature nobody uses`

### Task 6: Strato's tick skips inactive sweeps

**Files:**
- Modify: `backend/src/Service/Operations/Maintenance/MaintenanceTick.php` (`sweep()`, `skippedSweeps()`)
- Test: `backend/tests/Service/Operations/Maintenance/MaintenanceTickTest.php` (existing; add cases)

**Interfaces:**
- Consumes: `PlannedTaskActivity::isActive` (Task 1).
- Produces: a private `findActiveTasks(MaintenanceSweepInterface $sweep): list<PlannedTask>`. A sweep with no active task gets `$sweep->idleReport()` and no recorder call; otherwise it runs and `tickRun(...)` gets only the active tasks. The aborted-refresh path records the miss only for active tasks and skips the recorder for a sweep with none.

- [ ] **Step 1: Write the failing tests**
  - `testAnInactiveSweepDoesNotRunAndRecordsNothing`: Trending inactive → `TrendingTickSweep::run` not called, the report holds `trending` = its idle report, no run row for `Trending`.
  - `testAPartlyActiveSweepRunsAndRecordsOnlyItsActiveTasks`: recommendations sweep with only `RecommendationRunsAdvance` active → it runs; run rows exist for Advance only.
  - `testAnAbortedRefreshRecordsNoMissForAnInactiveSweep`: aborted refresh, Trending inactive → no missed row for Trending; active sweeps still get theirs.
  - `testTheTickReportKeepsEverySweepKey`: the report's keys equal the wired sweep names whatever is active.
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run, expect PASS**; also `tests/Controller` maintenance tests; cs, stan, md clean.
- [ ] **Step 5: Commit** `feat(#2952): the maintenance tick skips sweeps whose feature nobody uses`

### Task 7: The page hides inactive tasks; perf coverage

**Files:**
- Modify: `backend/src/Service/Operations/PlannedTask/PlannedTaskOverview.php` (`list()`: skip a task `PlannedTaskActivity::isActive()` rejects, before the existing `isHidden` rule)
- Test: `backend/tests/Service/Operations/PlannedTask/PlannedTaskOverviewTest.php`
- Create: a perf scenario under `backend/tests/Performance/Scenario/` that runs `PlannedTaskActivity::isActive()` for every `PlannedTask` case (background scenario; see `docs/performance-suite.md` §5).
- Modify: `docs/docker-production.md` (the worker section: an unused feature's task neither runs nor shows) — one sentence.

- [ ] **Step 1: Write the failing tests**
  - `testAnInactiveTaskIsHiddenEvenWithWaitingWork`: Trending inactive, a run row and a backlog → no Trending row.
  - `testAnActiveTaskStillShows`: Trending active → row present.
  - `testATaskComingBackIntoUseShowsItsOldRun`: a run row from before, activity now true → row shows that run's `startedAt`.
- [ ] **Step 2: Run, expect FAIL.**
- [ ] **Step 3: Implement**; add the perf scenario; run `composer perf -- --force` and expect it green (no full scan of a large table).
- [ ] **Step 4: Run, expect PASS**; cs, stan, md clean.
- [ ] **Step 5: Commit** `feat(#2952): the Background tasks page lists only tasks in use`
