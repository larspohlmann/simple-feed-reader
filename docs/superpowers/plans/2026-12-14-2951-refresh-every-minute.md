# Worker Refresh Every Minute Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The Docker worker sweeps due feeds every minute instead of every five, so its throughput rises from 600 to
3,000 feeds an hour without a larger burst.

**Architecture:** A schedule change on `RefreshDueFeeds`, mirrored in `PlannedTask::frequencySeconds()` (which the
Background tasks page reads and `ScheduledPlannedTasksTest` keeps in step with the attribute). Batch cap, warm-up,
budget, Strato's tick and the user endpoints are untouched.

**Tech Stack:** Symfony 8.1 Scheduler (`#[AsPeriodicTask]`), PHPUnit 12.

**Spec:** `docs/superpowers/specs/2026-12-14-2951-refresh-every-minute-design.md`

## Global Constraints

- Frequency string exactly `'1 minute'` on `RefreshDueFeeds` (`schedule: 'worker'` unchanged).
- `PlannedTask::Refresh->frequencySeconds()` is `60`.
- `RefreshDueFeeds::BUDGET_SECONDS` stays `120`; `RefreshRequestModel::DEFAULT_BATCH_LIMIT` stays `50`;
  `RefreshWarmUp` batches stay `[10, 25]`.
- A Scheduler-driven refresh is late after 360 s (`max(2 × 60, 60 + 300)`); a tick-driven refresh keeps an expected
  interval of `max(60, tickIntervalSeconds)` = 300 s.
- Follow CLAUDE.md: no new comments unless a future reader would get the code wrong without them; delete on sight.

## Review Focus

1. A firing that overruns its minute on a slow host: the next generator yields one catch-up refresh, not one per
   missed minute (`processOnlyLastMissedRun(true)`) — pinned in Task 1, Step 1.
2. Strato (tick driver): the refresh row keeps 300 s and is not judged against one minute — pinned in Task 1, Step 1.
3. The page's late limit for a Scheduler-driven refresh moves to 360 s — pinned at 359 s / 361 s in Task 1, Step 1.
4. Overview tests that used `Refresh` to stand for "a five-minute task" keep their intent on a task that stays at
   300 s (`Trending`) — Task 1, Step 3.
5. A fresh worker's warm-up (10, then 25) still applies at the new cadence — already pinned by
   `RefreshDueFeedsTest::testAFreshWorkersFirstFiringTakesOnlyTheWarmUpBatch`; no change.

---

### Task 1: Fire the worker refresh every minute

**Files:**
- Modify: `backend/src/Service/Operations/Worker/RefreshDueFeeds.php` (attribute; the `BUDGET_SECONDS` docblock says
  "the next five-minute firing" — make it "the next firing")
- Modify: `backend/src/Enum/PlannedTask.php` (`frequencySeconds()`: move `self::Refresh` into the `=> 60` arm)
- Modify: `docs/docker-production.md:484` ("sweeps due feeds every 5 minutes" → "sweeps due feeds every minute")
- Test: `backend/tests/Service/Operations/Worker/WorkerScheduleWiringTest.php`
- Test: `backend/tests/Service/Operations/PlannedTask/PlannedTaskOverviewTest.php`
- Test: `backend/tests/Enum/PlannedTaskTest.php`

**Interfaces:**
- Consumes: nothing new.
- Produces: `PlannedTask::Refresh->frequencySeconds() === 60`.

- [ ] **Step 1: Write the failing tests**

`WorkerScheduleWiringTest::testTheWorkerScheduleCarriesTheDecidedTasksInAPersistentPool`: expect
`RefreshDueFeeds::class => 'every 1 minute'`.

New in `WorkerScheduleWiringTest`, through the real `MessageGenerator` like `testTheDailyEntryFiresAcrossHourlyConsumerRestarts`:

```php
public function testARefreshFiringThatOverrunsItsMinuteIsFollowedByOneCatchUp(): void
{
    // stateful(new ArrayAdapter()), MockClock('2026-08-07 00:00:00'); drain one generator, then
    // $clock->modify('+3 minutes 30 seconds') and drain a fresh generator over the same schedule.
    self::assertSame(1, $refreshesInSecondGeneration);
}
```

`PlannedTaskTest`: `self::assertSame(60, PlannedTask::Refresh->frequencySeconds());`

`PlannedTaskOverviewTest`, new:
- `testASchedulerDrivenRefreshIsOnTimeAt359Seconds` — kept up `-359 seconds` → `OnTime`, `expectedSeconds` 60.
- `testASchedulerDrivenRefreshIsLateAt361Seconds` — kept up `-361 seconds` → `Late`.
- `testATickDrivenRefreshKeepsTheTickInterval` — a `Refresh` run with driver `PlannedTaskDriver::Tick` →
  `expectedSeconds` 300 (the fixture's tick interval), kept up `-361 seconds` → `OnTime`.

- [ ] **Step 2: Run them to verify they fail**

Run: `php bin/phpunit tests/Service/Operations/Worker/WorkerScheduleWiringTest.php tests/Enum/PlannedTaskTest.php tests/Service/Operations/PlannedTask/PlannedTaskOverviewTest.php`
Expected: the wiring cadence, `PlannedTaskTest` and the 361 s case FAIL (refresh is still 300 s); the overrun and
tick cases may already pass — they pin behaviour the change relies on.

- [ ] **Step 3: Implement**

Change the attribute to `frequency: '1 minute'`, move `self::Refresh` to the 60 s arm, fix the docblock and the doc
sentence. In `PlannedTaskOverviewTest`, the existing tests that use `Refresh` as a generic five-minute task
(`testARecentKeptUpRunIsOnTime` at `-100 seconds`, `testNoKeptUpRunInTwiceTheIntervalIsLate` at `-601 seconds`, and
any piling-up case whose limit assumes 300 s) switch to `PlannedTask::Trending`, keeping their values; tests that use
a `Refresh` row only to mark when recording began stay as they are.

- [ ] **Step 4: Run the tests to verify they pass**

Run: `php bin/phpunit tests/Service/Operations/Worker tests/Enum/PlannedTaskTest.php tests/Service/Operations/PlannedTask tests/Http/Admin/PlannedTasksJsonTest.php tests/Controller/Admin/AdminTaskControllerTest.php tests/Service/Operations/Maintenance`
Expected: PASS. Then `composer cs` and `composer stan` on the changed files.

- [ ] **Step 5: Commit**

```bash
git add backend/src/Service/Operations/Worker/RefreshDueFeeds.php backend/src/Enum/PlannedTask.php docs/docker-production.md backend/tests/Service/Operations/Worker/WorkerScheduleWiringTest.php backend/tests/Service/Operations/PlannedTask/PlannedTaskOverviewTest.php backend/tests/Enum/PlannedTaskTest.php
git commit -m "feat(#2951): sweep due feeds every minute in the worker"
```

### Task 2: Measure firings on the dev stack

No code. The controller runs this after Task 1, in the main checkout that runs the Docker stack.

- [ ] **Step 1:** `docker compose restart worker`; note the UTC time.
- [ ] **Step 2:** After 10 minutes, read the worker's `Worker refresh sweep finished.` lines since the restart
  (`total`, `remaining`) and `planned_task_run` for `refresh` (`kept_up_millis`).
- [ ] **Step 3:** Pass when firings come every minute, the first two take 10 and 25 feeds, `remaining` falls while
  feeds are due, and a firing with nothing due keeps up in under 5 s. Record the numbers for the PR body; a firing
  that misses this goes back to Lars before the PR.
