# Maintenance tick: further refresh passes while feeds stay due — implementation plan (#3341)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or
> superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A `POST /maintenance/tick` that finds more feeds due than one pass takes runs further refresh passes until
half of its window is spent, so a tick-driven install catches up after an outage in a few ticks instead of hours.

**Architecture:** A new service `RefreshCatchUp` in `Service/Ingestion/Refresh` runs `RefreshRunnerInterface::run()`
pass after pass and adds the reports up with a new `RefreshReportModel::plus()`. `MaintenanceTick` calls it in place
of its single `RefreshRunner::run()` and hands it the half-window mark. Nothing else calls it.

**Tech stack:** PHP 8.5, Symfony 8.1, Doctrine ORM, PHPUnit 12. All paths below are under `backend/` unless they start
with `docs/`.

**Spec:** GitHub issue #3341 (`gh issue view 3341`). There is no spec file; the issue's "Proposal" is the contract.

## Global constraints

- One pass stays what it is today: `RefreshRequestModel::allDue(MaintenanceTick::REFRESH_BUDGET_SECONDS)` (20 s) with
  `RefreshRequestModel::DEFAULT_BATCH_LIMIT` (50). Neither number changes.
- `POST /maintenance/refresh`, `app:feeds:refresh` and the worker's `RefreshDueFeeds` keep their single pass.
- The refresh's share of the tick window is half: `intdiv($tickWindowSeconds, 2)` seconds from the tick's start.
- No new dependency, no migration, no change to the tick's JSON keys.
- CLAUDE.md "PHP code style" applies: verb-first method names from its table, `final readonly`, no abbreviations, no
  comment unless a reader would get the code wrong without it, `Response::HTTP_*` never a literal.
- No edits under `deploy/strato/`, `tests/PhpStan/` or to PHPMD/PHPStan configuration.
- Per task: run the test files the task names plus `composer cs` and `composer stan` on the changed files, natively
  from `backend/` (`php bin/phpunit <file>`). No full suite, no `composer infection:*`, no `composer md` loop inside a
  task; the branch's gate run comes once after the final review. Foreground commands only, no background shells.
- Commits: `type(#3341): lower-case summary`, no attribution lines.

## Review focus

1. **`remaining` that never falls.** A pass can come back `partial` without having handled a single feed. The loop
   must end there and not spin until the deadline (with a mock clock it would never end). Test in Task 2.
2. **Another sweep takes the lock between two passes.** The later pass answers `busy` with every counter at zero. The
   tick must report what the earlier passes did, not "busy". Test in Task 2.
3. **Persistence fails in a later pass.** The summed report must be `aborted`, so the tick still skips its sweeps on
   the closed EntityManager. Tests in Tasks 1 and 2.
4. **A window too short for a second pass** (the committed default, 25 s). Exactly one pass runs, as today, even
   though the half-window mark lies before the pass's own budget ends. Tests in Tasks 2 and 3.
5. **A feed the budget skipped in one pass and a later pass fetched.** It is one feed, so `total` must not count it
   twice. Test in Task 1.

---

### Task 1: `RefreshReportModel` adds up

**Files:**
- Modify: `src/Service/Ingestion/Refresh/Model/RefreshReportModel.php`
- Modify: `src/Service/Ingestion/Refresh/TrackedRefreshRunner.php` (drop `computeHandled()`, call `handled()`)
- Test: `tests/Service/Ingestion/Refresh/Model/RefreshReportModelTest.php`

**Interfaces:**
- Produces: `RefreshReportModel::handled(): int`, the feeds whose turn a pass ended:
  `fetched + notModified + failed + throttled`. `runVerdict()` and `TrackedRefreshRunner` use it; that sum exists
  twice today and Task 2 would be the third copy.
- Produces: `#[\NoDiscard] RefreshReportModel::plus(self $later): self`, this report followed by a later pass.

`plus()` is pinned as:

| Field | Value |
|---|---|
| `status`, `remaining`, `skippedForBudget` | the later pass's |
| `fetched`, `notModified`, `failed`, `throttled`, `pruned` | the sum |
| `total` | `$this->total - $this->skippedForBudget + $later->total` |

- [ ] **Step 1: Write the failing tests**

```php
public function testHandledCountsEveryFeedWhoseTurnEnded(): void
{
    self::assertSame(10, RefreshReportModel::finished(12, 4, 3, 2, 1, 2, 2, 0)->handled());
}

public function testALaterPassAddsItsCountersAndDecidesStatusAndRemaining(): void
{
    $first = RefreshReportModel::finished(50, 30, 10, 3, 2, 5, 40, 7);
    $later = RefreshReportModel::finished(40, 25, 12, 2, 1, 0, 0, 0);

    $sum = $first->plus($later);

    self::assertSame(RefreshReportModel::STATUS_COMPLETED, $sum->status);
    self::assertSame(85, $sum->total);
    self::assertSame(55, $sum->fetched);
    self::assertSame(22, $sum->notModified);
    self::assertSame(5, $sum->failed);
    self::assertSame(3, $sum->throttled);
    self::assertSame(0, $sum->skippedForBudget);
    self::assertSame(0, $sum->remaining);
    self::assertSame(7, $sum->pruned);
}

public function testALaterPassThatLeavesFeedsDueKeepsTheSumPartial(): void
{
    $sum = RefreshReportModel::finished(50, 50, 0, 0, 0, 0, 60, 0)
        ->plus(RefreshReportModel::finished(50, 44, 0, 0, 0, 6, 16, 0));

    self::assertSame(RefreshReportModel::STATUS_PARTIAL, $sum->status);
    self::assertSame(6, $sum->skippedForBudget);
    self::assertSame(16, $sum->remaining);
}

public function testAnAbortedLaterPassMakesTheSumAborted(): void
{
    $sum = RefreshReportModel::finished(50, 50, 0, 0, 0, 0, 60, 0)
        ->plus(RefreshReportModel::aborted(50, 10, 0, 0, 0, 40));

    self::assertTrue($sum->isAborted());
    self::assertSame(60, $sum->fetched);
    self::assertSame(40, $sum->remaining);
    self::assertSame(RunVerdict::Failed, $sum->runVerdict());
}
```

- [ ] **Step 2: Run them and see them fail**

Run: `php bin/phpunit tests/Service/Ingestion/Refresh/Model/RefreshReportModelTest.php`
Expected: 4 errors, "Call to undefined method … handled()" / "… plus()".

- [ ] **Step 3: Implement `handled()` and `plus()`; make `runVerdict()` and `TrackedRefreshRunner::run()` use
  `handled()`, and delete `TrackedRefreshRunner::computeHandled()`**

Move the sentence of `computeHandled()`'s docblock that says budget-deferred feeds are absent on purpose onto
`handled()`, in one line.

- [ ] **Step 4: Run the tests**

Run: `php bin/phpunit tests/Service/Ingestion/Refresh/Model/RefreshReportModelTest.php tests/Service/Ingestion/Refresh/TrackedRefreshRunnerTest.php`
Expected: OK. Then `composer cs` and `composer stan`.

- [ ] **Step 5: Commit**

```bash
git add src/Service/Ingestion/Refresh tests/Service/Ingestion/Refresh/Model/RefreshReportModelTest.php
git commit -m "feat(#3341): a refresh report adds a later pass to itself"
```

---

### Task 2: `RefreshCatchUp`

**Files:**
- Create: `src/Service/Ingestion/Refresh/RefreshCatchUp.php`
- Test: `tests/Service/Ingestion/Refresh/RefreshCatchUpTest.php`

**Interfaces:**
- Consumes: `RefreshReportModel::handled()` and `::plus()` from Task 1; `RefreshRunnerInterface::run()`;
  `RefreshRequestModel::allDue(int)` and `->withoutPruning()`.
- Produces:

```php
final readonly class RefreshCatchUp
{
    public function __construct(
        private RefreshRunnerInterface $refreshRunner,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock, // Psr\Clock\ClockInterface
    ) {
    }

    public function runUntil(\DateTimeImmutable $deadline, int $passBudgetSeconds): RefreshReportModel
}
```

Rules `runUntil()` follows, each pinned by a test below:

1. The first pass always runs: `allDue($passBudgetSeconds)`, pruning on.
2. A further pass runs only while the pass before it is `STATUS_PARTIAL`, has `handled() > 0`, and
   `now + $passBudgetSeconds <= $deadline` (a whole pass fits).
3. A further pass is the same request `->withoutPruning()`.
4. Before every further pass the EntityManager is cleared, as `LinkCardDrain` does between its passes: a web worker
   on shared hosting gets about 200 MB, and four passes of new entries would otherwise stay managed.
5. A further pass that answers `STATUS_BUSY` ends the loop and is left out of the sum.
6. Every other further pass is added with `plus()`; the loop then goes on by rule 2 with that pass.

- [ ] **Step 1: Write the failing tests**

The test is a plain `TestCase` with `FakeRefreshRunner` (`tests/Service/Ingestion/Refresh/FakeRefreshRunner.php`,
one prepared report per call, records `->requests`), a `Symfony\Component\Clock\MockClock` at
`2026-12-29 12:00:00` UTC, and an `EntityManagerInterface` mock for the `clear()` count. The fake runner does not
move the clock, so "a pass no longer fits" is set up through the deadline. Private helpers: `partial(int $handled =
50, int $remaining = 60)` returning `RefreshReportModel::finished(50, $handled, 0, 0, 0, 0, $remaining, 0)` and
`completed()` returning `RefreshReportModel::finished(10, 10, 0, 0, 0, 0, 0, 0)`.

| Test | Prepared passes | Deadline | Asserts |
|---|---|---|---|
| `testOneCompletedPassIsTheWholeRefresh` | completed | +75 s | 1 request; it prunes and has `budgetSeconds` 20; `clear()` never; report equals the pass |
| `testFurtherPassesRunWhileFeedsStayDue` | partial, partial, completed | +75 s | 3 requests; `fetched` 110; status completed; `clear()` exactly twice |
| `testOnlyTheFirstPassPrunes` | partial, completed | +75 s | `requests[0]->prune` true, `requests[1]->prune` false |
| `testAFurtherPassMustFitWholeBeforeTheDeadline` | partial | +19 s | 1 request; status partial; remaining 60 |
| `testAFurtherPassThatEndsOnTheDeadlineStillRuns` | partial, completed | +20 s | 2 requests |
| `testTheFirstPassRunsEvenPastTheDeadline` | completed | −1 s | 1 request |
| `testAPassThatHandledNothingEndsTheCatchUp` | partial, `partial(0, 60)` | +75 s | 2 requests (a third would throw the fake's `LogicException`); remaining 60 |
| `testABusyLaterPassLeavesTheEarlierWorkStanding` | partial, `RefreshReportModel::busy()` | +75 s | 2 requests; report equals the first pass (`assertEquals`) |
| `testAnAbortedLaterPassAbortsTheRefresh` | partial, `RefreshReportModel::aborted(50, 10, 0, 0, 0, 40)` | +75 s | 2 requests; `isAborted()`; `fetched` 60 |

Every test calls `runUntil($clock->now()->modify('<deadline>'), 20)`. Use `$this->exactly(2)` / `$this->never()`
on the mock (`InvocationMatchersOnThisRule`).

- [ ] **Step 2: Run them and see them fail**

Run: `php bin/phpunit tests/Service/Ingestion/Refresh/RefreshCatchUpTest.php`
Expected: errors, "Class App\Service\Ingestion\Refresh\RefreshCatchUp not found".

- [ ] **Step 3: Implement `RefreshCatchUp`**

One class docblock line saying what it is for (passes back to back while feeds stay due; the first always runs).
Autowiring needs no `services.yaml` entry: `RefreshRunnerInterface` is aliased there already.

- [ ] **Step 4: Run the tests**

Run: `php bin/phpunit tests/Service/Ingestion/Refresh/RefreshCatchUpTest.php`
Expected: OK (9 tests). Then `composer cs` and `composer stan`; `ServiceRoleRule` must accept the class in the
module root.

- [ ] **Step 5: Commit**

```bash
git add src/Service/Ingestion/Refresh/RefreshCatchUp.php tests/Service/Ingestion/Refresh/RefreshCatchUpTest.php
git commit -m "feat(#3341): refresh passes back to back while feeds stay due"
```

---

### Task 3: The tick catches up

**Files:**
- Modify: `src/Service/Operations/Maintenance/MaintenanceTick.php`
- Modify: `tests/Service/Operations/Maintenance/MaintenanceTickTest.php`
- Modify: `.env` (the comment above `MAINTENANCE_TICK_SECONDS`)
- Modify: `docs/for-you-scheduling.md` (section "One call for everything")

**Interfaces:**
- Consumes: `RefreshCatchUp::runUntil(\DateTimeImmutable $deadline, int $passBudgetSeconds): RefreshReportModel`.
- Produces: `MaintenanceTick::__construct()` takes `RefreshCatchUp $refreshCatchUp` where it took
  `RefreshRunner $refreshRunner`; every other parameter and its order stay. `REFRESH_BUDGET_SECONDS` stays public
  (`MaintenanceController::refresh()` uses it).

- [ ] **Step 1: Write the failing tests**

Add to `MaintenanceTickTest`, built like `profilePicturesCheckedByATickWhoseRefreshTakes()`: a `MockClock`, one
subscriber, 51 feeds `https://catch-up.example.com/feed-<n>` each due an hour ago with a subscription, a
`StubPassFetcher($clock)` that returns an empty RSS body for each, a runner from `RefreshRunners::fromContainer(...)`,
and a tick from `tickOver()` with no sweeps and the window as a new parameter of that helper.

```php
public function testATickWithALongWindowRunsAFurtherPassForTheFeedsOnePassLeft(): void
{
    // window 150
    self::assertCount(51, $passes->fetchedUrls());
    self::assertSame(RefreshReportModel::STATUS_COMPLETED, $report->refresh->status);
    self::assertSame(51, $report->refresh->total);
    self::assertSame(0, $report->refresh->remaining);
}

public function testATickWithTheDefaultWindowKeepsToOnePass(): void
{
    // window 25
    self::assertCount(50, $passes->fetchedUrls());
    self::assertSame(RefreshReportModel::STATUS_PARTIAL, $report->refresh->status);
    self::assertSame(1, $report->refresh->remaining);
}

public function testTheRefreshStopsCatchingUpAtHalfTheWindow(): void
{
    // window 60, 101 feeds, $passes->secondsPerFetch = 1 with the stub's concurrency of 8:
    // a pass of 50 feeds is 7 waves = 7 s, so passes start at 0 s and 7 s (7 + 20 <= 30) and not at 14 s.
    self::assertCount(100, $passes->fetchedUrls());
    self::assertSame(RefreshReportModel::STATUS_PARTIAL, $report->refresh->status);
    self::assertSame(1, $report->refresh->remaining);
}
```

The one-second waves stay inside a pass's budget: `BudgetedFeedQueue` starts feeds only while 10 s of the 20 s are
left, and the last wave starts at 6 s.

Every existing construction of `MaintenanceTick` in this file (`tickWith()`, `tickOver()`, `tickAround()`) wraps its
runner: `new RefreshCatchUp($refreshRunner, $this->entityManager, $clock)`.

- [ ] **Step 2: Run them and see them fail**

Run: `php bin/phpunit tests/Service/Operations/Maintenance/MaintenanceTickTest.php`
Expected: the long-window test fails with 50 fetched URLs where 51 are expected (after the constructor change
compiles); the default-window test passes already and must keep passing.

- [ ] **Step 3: Wire `MaintenanceTick`**

`runTick()` takes the clock once, derives the tick deadline (`+$tickWindowSeconds`) and the refresh deadline
(`+intdiv($tickWindowSeconds, 2)`) from that one instant, and records
`$this->refreshCatchUp->runUntil($refreshDeadline, self::REFRESH_BUDGET_SECONDS)` under `PlannedTask::Refresh`.
Update the class docblock's first sentence so it says the refresh may take several passes within half the window.

- [ ] **Step 4: Run the tests**

Run: `php bin/phpunit tests/Service/Operations/Maintenance tests/Controller/MaintenanceControllerTest.php`
(use the controller test's real path if it differs: `grep -rl maintenance_tick tests/Controller`).
Expected: OK. Then `composer cs`, `composer stan`, and `composer md` once for the three touched `src` files.

- [ ] **Step 5: Document**

- `.env`: extend the comment above `MAINTENANCE_TICK_SECONDS` by one line: half of the window is the refresh's, for
  further passes while feeds stay due (#3341).
- `docs/for-you-scheduling.md`, "One call for everything": after the paragraph that starts "It refreshes all due
  feeds", add two sentences: one pass takes up to 50 due feeds; while more stay due the tick runs further passes
  until half of `MAINTENANCE_TICK_SECONDS` is spent, so a window of 80 s or more lets an install catch up after its
  cron was away. The `refresh` report then adds the passes up.

- [ ] **Step 6: Commit**

```bash
git add src/Service/Operations/Maintenance/MaintenanceTick.php tests/Service/Operations/Maintenance/MaintenanceTickTest.php .env ../docs/for-you-scheduling.md
git commit -m "feat(#3341): the tick runs further refresh passes within half its window"
```
