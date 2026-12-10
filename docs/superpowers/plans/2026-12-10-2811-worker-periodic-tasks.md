# Worker tasks as `#[AsPeriodicTask]` classes Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the worker's 22 message/handler pairs and `WorkerSchedule`'s hand-kept list with 22 task classes carrying `#[AsPeriodicTask]`, and drop the Message/Handler roles from the PHPStan role rule.

**Architecture:** Each handler becomes a stateless root service of `Service/Operations/Worker` with a no-argument `__invoke()` and a class-level `#[AsPeriodicTask(frequency: …, schedule: 'worker')]`. Symfony's `AddScheduleMessengerPass` decorates `WorkerSchedule` (still `#[AsSchedule('worker')]`, `stateful()`, `processOnlyLastMissedRun(true)`) and appends one `RecurringMessage` of a `ServiceCallMessage(<class>, '__invoke')` per task.

**Tech Stack:** PHP 8.5, Symfony 8.1 (`symfony/scheduler` 8.1.10, messenger), PHPUnit 12, PHPStan custom rules.

**Spec:** `docs/superpowers/specs/2026-12-10-2811-worker-periodic-tasks-design.md`

## Global Constraints

- No change to any task's body, budget constant, collaborator, log message or cadence.
- Task classes are `final readonly` (`RefreshWarmUp` stays the one stateful class), in `backend/src/Service/Operations/Worker/` root, named exactly as the message they replace.
- Attribute form: `#[AsPeriodicTask(frequency: '<cadence>', schedule: 'worker')]` on the class; `__invoke(): void` takes no parameter.
- CLAUDE.md Clean Code rules apply; no comment unless it clears the CLAUDE.md bar; keep the handler docblocks/constant comments that carry a real *why* (e.g. `RefreshDueFeeds`' budget comment, `PurgeFailedMessages`' class docblock).
- Gate cadence per task: the tests covering touched code + `composer cs` / `composer stan` on changed files. No full legs, no infection, until the branch's final run.
- Subagents: foreground commands only, no background shells, no `until`/`sleep` loops.

### The 22 tasks and their cadences (today's `WorkerSchedule` order)

| Class | Frequency |
|---|---|
| AdvanceRecommendationRuns | `10 seconds` |
| StartDueRecommendationRuns | `5 minutes` |
| RefreshDueFeeds | `5 minutes` |
| PurgeFailedMessages | `1 day` |
| SendDueDigests | `1 hour` |
| SweepSavedSearchMemberships | `1 minute` |
| VerifyPendingImages | `1 minute` |
| StartDueProfileRuns | `5 minutes` |
| CompleteQueuedLinkCards | `1 minute` |
| RefreshProfileImages | `10 minutes` |
| SyncPrivateFeeds | `10 minutes` |
| SwitchHiddenProfileFeeds | `10 minutes` |
| CompleteQueuedTranscripts | `1 minute` |
| RebuildDueTrendingStories | `5 minutes` |
| ResolvePendingLinks | `1 minute` |
| PollSocialNotifications | `5 minutes` |
| RunDueStoryAiTasks | `5 minutes` |
| RefreshYourStreamWords | `5 minutes` |
| SweepYourStream | `1 minute` |
| BackfillMutedTerms | `1 minute` |
| RefreshPlannerStatistics | `1 day` |
| RebuildListPages | `1 minute` |

## Review Focus

1. **A task scheduled twice or not at all** (an `#[AsMessageHandler]` left behind, a class missed): the wiring test pins exactly 22 `ServiceCallMessage` entries as a class→cadence map, and `debug:scheduler worker` lists 22 (Task 1 Step 6).
2. **The checkpoint pool silently reverts to in-process** once `WorkerSchedule` is decorated: the persistent-pool test must read the state from the container's decorated schedule, not from `new WorkerSchedule(...)` (Task 1 Step 1).
3. **The daily entries stop firing across hourly restarts**: the `MessageGenerator` tests run on the decorated schedule, so they cover the attribute tasks, not an empty list (Task 1 Step 1).
4. **The test container lacks the `scheduler.task` tag** the prod container has: the parity test anchors on it (Task 1 Step 1).
5. **`RefreshWarmUp` stops warming up** because `RefreshDueFeeds` is no longer shared across firings: the moved `RefreshDueFeedsTest` keeps its warm-up assertions; the task must stay a plain shared service (no `shared: false`, no `lazy`).

---

### Task 1: The 22 handlers become `#[AsPeriodicTask]` task classes

**Files:**
- Create: `backend/src/Service/Operations/Worker/<Class>.php` for each of the 22 classes in the table
- Delete: `backend/src/Service/Operations/Worker/Message/` and `backend/src/Service/Operations/Worker/Handler/` (all 44 files)
- Modify: `backend/src/Service/Operations/Worker/WorkerSchedule.php`
- Move/rename: `backend/tests/Service/Operations/Worker/<Class>HandlerTest.php` → `<Class>Test.php` (21 files) and `backend/tests/Service/Operations/Worker/Handler/RebuildListPagesHandlerTest.php` → `backend/tests/Service/Operations/Worker/RebuildListPagesTest.php`
- Modify: `backend/tests/Service/Operations/Worker/WorkerScheduleWiringTest.php`
- Modify: `backend/tests/DependencyInjection/TestContainerTagParityTest.php`
- Modify: `docs/docker-production.md:482` ("fed by `…\WorkerSchedule`" → "fed by the `#[AsPeriodicTask]` task classes in `App\Service\Operations\Worker`")

**Interfaces:**
- Produces: `App\Service\Operations\Worker\<Class>` (each `final readonly`, `public function __invoke(): void`), constructor parameters identical to its former handler's.
- `WorkerSchedule::getSchedule(): Schedule` returns `new Schedule()->stateful($this->schedulerStateCache)->processOnlyLastMissedRun(true)` with no `add()`.

- [ ] **Step 1: Rewrite `WorkerScheduleWiringTest` against the decorated schedule**

Fetch the worker schedule as `self::getContainer()->get(WorkerSchedule::class)` and assert it is a `Symfony\Component\Scheduler\Schedule` (the pass's decorator takes the id; if it does not, use `scheduler.provider.worker` and say so in the report). Helper `taskOf(RecurringMessage): string` reads the first message from the provider, asserts `ServiceCallMessage`, asserts `'__invoke' === getMethod()` and `[] === getArguments()`, and returns `getServiceId()`.

- `testTheWorkerScheduleCarriesExactlyTheDecidedEntries`: build `array<class-string, string>` of `taskOf($recurring) => (string) $recurring->getTrigger()`, `ksort` it, and `assertSame` the table above (keys `AdvanceRecommendationRuns::class` …, values `'every 10 seconds'`, `'every 5 minutes'`, …, ksorted); also `assertCount(22, $recurringMessages)` so a duplicate class cannot hide behind the map.
- Delete `testTheListPageRebuildIsScheduledLast`.
- `testTheScheduleKeepsItsCheckpointsInAPersistentPool`: `assertSame(getContainer()->get('scheduler.state.cache'), $schedule->getState())`.
- `testTheDailyEntryFiresAcrossHourlyConsumerRestarts` and `testDowntimeIsCaughtUpWithOneFiringPerEntryRatherThanEveryMissedOne`: boot the kernel, take the container's schedule, call `->stateful(new ArrayAdapter())` once, and give each `new MessageGenerator($schedule, 'worker', $clock)`. Count messages with `$message instanceof ServiceCallMessage && PurgeFailedMessages::class === $message->getServiceId()` (expect `1`) and `AdvanceRecommendationRuns::class` (expect `assertCount(1, …)`), respectively.

In `TestContainerTagParityTest`, anchor on `assertContains('scheduler.task', $production[RefreshDueFeeds::class] ?? [])`.

- [ ] **Step 2: Run both tests to verify they fail**

Run (from `backend/`): `php bin/phpunit tests/Service/Operations/Worker/WorkerScheduleWiringTest.php tests/DependencyInjection/TestContainerTagParityTest.php`
Expected: FAIL (class `App\Service\Operations\Worker\RefreshDueFeeds` not found, or entries are messages, not `ServiceCallMessage`).

- [ ] **Step 3: Create the 22 task classes and delete Message/ and Handler/**

For each row of the table: the former `<Class>Handler` body moves into `App\Service\Operations\Worker\<Class>`, with `#[AsMessageHandler]` replaced by `#[AsPeriodicTask(frequency: '<frequency>', schedule: 'worker')]` and `__invoke(<Class> $message)` by `__invoke()`. Use `git mv` from the handler file so history follows. Then `git rm` the 22 message classes.

- [ ] **Step 4: Empty `WorkerSchedule`'s list**

Remove every `->add(...)` and the message imports. Its docblock keeps the `stateful()` sentence (hourly restart, pool outlives `var/cache/prod`) and the "one catch-up firing suffices" sentence reworded for tasks ("Every task is a stateless sweep, so one catch-up firing suffices"); drop "New entries go last …". Add one line on the class docblock that its entries are the `#[AsPeriodicTask]` classes in this module, appended by Symfony.

- [ ] **Step 5: Move the 22 handler tests**

`git mv` each to `tests/Service/Operations/Worker/<Class>Test.php` (class `<Class>Test`, namespace `App\Tests\Service\Operations\Worker`), invoke as `(new <Class>(...))()`, drop the message import, and rename test methods and locals that say "handler" to "task" (`testTheHandlerSweepsAndLogsTheReport` → `testTheTaskSweepsAndLogsTheReport`). Assertions unchanged. Update the email-like fixtures only if they contain "handler" *and* nothing else depends on the literal.

- [ ] **Step 6: Run the worker tests, the parity test and the scheduler listing**

Run (from `backend/`): `php bin/phpunit tests/Service/Operations/Worker tests/DependencyInjection/TestContainerTagParityTest.php`
Expected: OK, no failures.
Run: `bin/console cache:clear && bin/console debug:scheduler worker`
Expected: 22 rows, each `Symfony\Component\Scheduler\Messenger\ServiceCallMessage` to one task class, cadences as in the table.
Run: `grep -rn 'Worker\\\\Message\|Worker\\\\Handler' src tests config` → no output.

- [ ] **Step 7: Lint the changed files**

Run: `composer cs` and `bin/console cache:warmup && composer stan` (expect no errors). `composer md` on `src/Service/Operations/Worker` must stay clean.

- [ ] **Step 8: Commit**

```bash
git add -A backend/src/Service/Operations/Worker backend/tests/Service/Operations/Worker backend/tests/DependencyInjection/TestContainerTagParityTest.php docs/docker-production.md
git commit -m "refactor(#2811): worker tasks are #[AsPeriodicTask] classes"
```

---

### Task 2: The role rule and the docs drop Message and Handler

**Files:**
- Modify: `backend/tests/PhpStan/ServiceRoleNames.php` (remove `MESSAGE`, `HANDLER` and their entries in the role list)
- Modify: `backend/tests/PhpStan/MessagingNames.php` → rename to `backend/tests/PhpStan/ListenerNames.php` (listener check only; drop `handlerViolation`, `invokedMessageOf`); update its registration in `backend/tests/PhpStan/ServiceRoleRule.php`
- Modify: `backend/tests/PhpStan/ServiceRoleCheck.php` (remove `HandlerName`)
- Modify: `backend/tests/PhpStan/ServiceShapes.php:13` (`SERVICE_ROLES = [null, ServiceRoleNames::FACTORY]`), `backend/tests/PhpStan/RootPlacement.php:14`, `backend/tests/PhpStan/NoCollaboratorDefaultRule.php:19,37` (drop `MESSAGE` and "messages" from the docblock)
- Modify: `backend/tests/PhpStan/data/service-role-fixtures.php` (remove the `Shop\Message\RestockShelves` and `Shop\Handler\RestockHandler` fixtures)
- Modify: `backend/tests/PhpStan/ServiceRoleRuleTest.php` (remove the `handlerName` expectation; shift the line numbers of later expectations)
- Modify: `CLAUDE.md:103-104` (drop ", and a worker handler is its message's name plus `Handler` (#1202)"), `docs/architecture.md:348-350` ("Messaging": drop the handler and `Worker/Message/` clauses; add "a worker task is a root service of `Operations/Worker` carrying `#[AsPeriodicTask(…, schedule: 'worker')]`, named for its act")

**Interfaces:**
- Consumes: Task 1 (no `Message/` or `Handler/` folder left in `src`).
- Produces: `App\Tests\PhpStan\ListenerNames implements ServiceRoleChecker`.

- [ ] **Step 1: Remove the `handlerName` fixtures and expectation**

Delete the `Shop\Message\RestockShelves` and `Shop\Handler\RestockHandler` fixtures and the `handlerName` expectation; move the line numbers of the later expectations by the lines removed.

- [ ] **Step 2: Remove the roles and the check**

Apply the source changes listed under Files.

- [ ] **Step 3: Update CLAUDE.md and docs/architecture.md**

As listed under Files.

- [ ] **Step 4: Run the PHPStan rule tests and stan**

Run: `php bin/phpunit tests/PhpStan` → OK.
Run: `composer cs` and `composer stan` → no errors (the whole tree, since the rule changed).

- [ ] **Step 5: Commit**

```bash
git add -A backend/tests/PhpStan CLAUDE.md docs/architecture.md
git commit -m "refactor(#2811): the role rule and the docs drop the message and handler roles"
```
