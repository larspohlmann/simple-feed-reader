# Worker tasks as `#[AsPeriodicTask]` classes (#2811)

## Intent

The worker's 22 schedule entries are each a property-less message class, a handler that calls one service with a
fixed budget and logs its report, and a line in `WorkerSchedule`'s hand-kept list. Symfony's scheduler already
turns a service method into a schedule entry with `#[AsPeriodicTask]`; using it removes the message classes and
the list, and with them the bookkeeping that keeps three places in step.

Non-goals: no change to what any task does, its budget, its cadence or its log line; no change to Strato, which
never consumes the scheduler transport and keeps `MaintenanceTick`; no change to `WorkerRunSweep`,
`RefreshWarmUp` or the drain commands.

## Approaches

- **A. Attribute on the domain services.** About 20 services in 15 modules each gain a no-argument worker method
  carrying the budget, the log line and the attribute (17 of 22 handlers pass a typed budget model, which the
  attribute's `arguments` cannot hold). Closest to the issue's ~400-line estimate, but worker policy scatters over
  the tree and no single place shows the cadences.
- **B. Task classes in the Worker module (chosen by Lars, 2026-12-10).** Each handler becomes a class with a
  class-level `#[AsPeriodicTask(frequency: …, schedule: 'worker')]` and a no-argument `__invoke()`. The 22
  message classes and the list go; the cadences stay in one folder. Saves about 300 lines rather than 640.

## Design

- **Tasks** sit in the Worker module root as stateless `final readonly` services, named for the act the message
  was named for (`RefreshDueFeeds`, `SweepYourStream`, …): the module root is where a stateless service belongs,
  so no new role folder is needed. Each keeps its handler's constants, collaborators, body and log line, and
  carries `#[AsPeriodicTask(frequency: '<the cadence it has today>', schedule: 'worker')]`.
- **`WorkerSchedule`** keeps `#[AsSchedule('worker')]`, `stateful($this->schedulerStateCache)` and
  `processOnlyLastMissedRun(true)` and adds no entry: `AddScheduleMessengerPass` decorates it and appends the
  attribute tasks. Its docblock keeps why `stateful()` is load-bearing and drops the "new entries go last" rule.
- **Ordering.** The pass appends tasks in tag discovery order, so the stored `[time, index]` checkpoint can point
  at a different task once, on the first deploy and whenever a task is added: at most one skipped or duplicated
  catch-up firing per task. Accepted: every task is a stateless sweep.
- **Failures** reach the `failed` transport as `ServiceCallMessage` (service id + `__invoke`). Rows already there
  hold the deleted message classes and can no longer be decoded by `messenger:failed:show`; `PurgeFailedMessages`
  deletes by SQL and removes them within 30 days. Post-mortem data only; no migration.
- **Deleted:** `Worker/Message/` and `Worker/Handler/`.

## Tests

- `WorkerScheduleWiringTest` pins the container's `worker` schedule as a set, not a sequence: exactly 22 entries,
  each a `ServiceCallMessage` to `__invoke` on the expected task class, with today's cadence. The persistent-pool
  test stays. `testTheListPageRebuildIsScheduledLast` pinned the append-only rule and goes with it. The two
  `MessageGenerator` tests (daily entry across hourly restarts, one catch-up firing after downtime) built
  `new WorkerSchedule($pool)`, which now holds no entry; they run on the container's decorated `worker` schedule
  with their own `ArrayAdapter` pool, and match `ServiceCallMessage`s to `PurgeFailedMessages` and
  `AdvanceRecommendationRuns` instead of message classes.
- The 22 handler tests move to the task classes, assertions unchanged.
- `TestContainerTagParityTest` anchors on a task's `scheduler.task` tag instead of `messenger.message_handler`.

## Docs and rules

- CLAUDE.md's role-suffix sentence and `docs/architecture.md` §10 "Messaging" drop the handler and
  `Worker/Message/` rules and say a worker task is a root service with `#[AsPeriodicTask]`.
- `ServiceRoleNames::MESSAGE`/`HANDLER` and the `handlerName` check in `ServiceRoleRule` lose their only subject.
  They are removed, with their `ServiceRoleRuleTest` cases (Lars, 2026-12-10).

## Framework check

**Installed:** using `symfony/scheduler` 8.1's `#[AsPeriodicTask]` and `AddScheduleMessengerPass`, which appends
attribute tasks to the existing `#[AsSchedule('worker')]` provider so `stateful()` and `processOnlyLastMissedRun`
stay; `RecurringMessage`/`ServiceCallMessage` replace our message classes. `#[AsCronTask]` does not fit: every
entry is an interval.
**Not installed:** nothing applies; the scheduler and messenger already cover it.
