# Planned tasks on the Queues admin page (#2923)

Status: draft, approach 1, the single table, the rename and the per-run verdict agreed with Lars in conversation
2026-12-14.

## Intent

The Queues page (`/settings/admin/queues`) answers "is the planned work keeping up?", but only from one side: it
counts nine backlogs. The other side, whether each recurring task actually runs as often as planned, is invisible.
On a poll install (Strato) a sweep late in the tick can be called after the window has passed, do nothing and report
normally, so a task can quietly fall behind. As an admin, Lars wants to see in general whether every planned task is
executed when expected.

## Decided behaviour (Lars)

- **One table, one row per planned task.** A row shows the expected interval, when the task last did real work, its
  backlog (waiting, oldest) where it has one, and a status. Today's backlogs move onto the row of the task that drains
  them; a task with two backlogs shows each on a sub-row. A task without a backlog shows "—" in the waiting columns.
- **Trending stories and story AI get backlogs**: due trending builds and day ticks; due stories per AI task.
- **Runs are recorded from both drivers**, so Docker and poll installs show the same table (approach 1 below).
- **Only a run that kept up counts.** A run that did work, or found nothing due, counts. A run that left due work
  untouched because its time ran out, whether it was called past the deadline or its budget never fit one item, is
  a *miss*, and so is a sweep skipped because the refresh aborted. A run cut off by a killed request shows as started
  and never finished.
- One stored row per task, overwritten on every run. No history, charts or alerts: Grafana and Loki keep history.

## Approaches

- (1, picked) **One run record fed from both drivers.** A Scheduler listener records the Docker runs; `MaintenanceTick`
  records each sweep on poll installs. Stored in a table.
- (2) **Scheduler events only.** Least code, but a poll install, the one where tasks fall behind, would show nothing.
- (3) **As 1, stored in a cache pool.** No migration, but a deploy's cache clear wipes the record and the failure
  message.
- Layout: (a, picked) one table per task carrying both the cadence and the backlog; (b) today's table unchanged plus a
  second task table: less rework, but a task appears twice and the reader has to join them.

## Design

### Planned tasks

A `PlannedTask` enum in a new module `Service/Operations/PlannedTask` names every row. Each case knows:

- its expected frequency, the same value as its `#[AsPeriodicTask]` frequency (a test pins the two equal for every
  periodic task in `Service/Operations/Worker`);
- the sweep index (`MaintenanceSweepInterface` tag index) that performs it on a poll install, or none;
- the backlogs (`QueueName` cases) it drains, possibly none.

The rows follow the Scheduler tasks, the finer of the two drivers. Where one sweep does the work of several Scheduler
tasks, the sweep records all of them: the `recommendations` sweep covers starting recommendation runs, starting
profile runs and advancing both. `PurgeFailedMessages` exists only on the Scheduler. The feed refresh is a task of its
own: `RefreshDueFeeds` on the Scheduler, the refresh step of `MaintenanceTick` on a poll install. The tick itself is a
row too (poll installs only), so a cron that stops firing shows as late before anything else.

Backlog owners, to be confirmed while planning: due feeds → refresh; transcripts → transcripts; image verification →
image verification; the three share-enrichment kinds → link cards (`EntryCompletion` drains all three);
recommendation and profile runs → advance runs; failed messages → purge; due trending work → trending; due AI stories
→ story AI.

### Recording

A `planned_task_run` table, one row per task, upserted. It stores: the driver of the last attempt (`scheduler` or
`tick`), when the last attempt started and finished, when the task last kept up and how long that run took, the last
miss (time, reason `no_time_left` or `refresh_aborted`) and the number of misses since the last work, and the last
failure (time, message truncated to a safe length).

- **Verdict.** Every run reports one of three outcomes: `worked` (did at least one item), `nothing_due`, or
  `out_of_time` (due work existed and none of it started for lack of time). The report models the sweeps and the
  Worker tasks already build implement a small interface that gives this verdict; each knows it from its own budget
  check. `worked` and `nothing_due` update "last kept up"; `out_of_time` is a miss with reason `no_time_left`. A run
  that did some items and left the rest is `worked`: its backlog shows the rest.
- **Scheduler.** Each `#[AsPeriodicTask]` class returns its report from `__invoke`. A listener on `PreRunEvent`
  (started), `PostRunEvent` (the verdict from `getResult()`, finished) and `FailureEvent` (failed, finished) maps the
  event's `ServiceCallMessage` service id to its `PlannedTask`. Messages that are not a planned task are ignored.
- **Tick.** `MaintenanceTick` records the refresh, then each sweep: started before it runs, its report's verdict and
  finished after. When the refresh aborts, every skipped sweep's tasks get a miss (`refresh_aborted`). A sweep that
  throws is recorded as a failure.
- **Killed request.** Nothing extra: a started time later than the finished time is a run that never finished.
- **Refresh outcomes** (my call): `busy` (another refresh holds the lock) is work, since feeds are being refreshed;
  `aborted` is a failure on the refresh row, on both drivers, although `RefreshDueFeeds` does not throw for it.
- **Other entry points** (Lars: no extra code for poll installs where avoidable): only the Scheduler and
  `MaintenanceTick` record. An install whose cron calls `/maintenance/refresh` or the drains instead of the tick shows
  those tasks as late.

### Expected interval and status

- **Per row, not per install** (my call): one install can run both drivers (`docs/docker-production.md` documents a
  tick cron as the fallback for a stopped worker), so each row uses the driver of its own last attempt. A task only
  one driver performs (the purge task: Scheduler; the tick row: tick) is hidden when that driver has made no attempt
  on any row within a day; every other task shows, a never-run one as late.
- Expected interval: the task's frequency when its last attempt came from the Scheduler; otherwise the larger of the
  frequency and the tick interval, a new setting `MAINTENANCE_TICK_INTERVAL_SECONDS` (default 300, matching the
  Strato cron).
- **Oldest waiting for the new backlogs** (my call): the moment the work became due. For trending, the window's last
  update plus its rebuild interval (a day tick: the first news since the last tick); for story AI, the time the
  story's task became due. Story AI shows one sub-row per `StoryAiTaskInterface` implementation, each a new
  `QueueName` case.
- Status, first match wins:
  - **Failing**: the last attempt failed.
  - **Late**: no run that kept up within the late limit, max(2 × expected, expected + 300 s) (a serial worker runs
    short tasks behind long ones). A never-run task is late once recording began (the earliest `startedAt` of any
    row) longer ago than that limit; with no rows nothing is late. The row says how many misses happened since the
    last work and the last miss reason.
  - **Piling up**: a backlog's oldest waiting item is older than the same late limit; failed messages (kept 30 days),
    active recommendation/profile runs (in progress, not waiting) and AppView/self-thread enrichments (waiting for their
    post by design) still show their backlog but never pile up.
  - **On time** otherwise.

### Endpoint and page

**Renamed to match** (Lars asked; names are my proposal): the section becomes "Background tasks" (de
"Hintergrundaufgaben", fr "Tâches de fond", es "Tareas en segundo plano"), path `admin/tasks` with a redirect from
`admin/queues`, endpoint `GET /api/admin/tasks`. The component and translation keys move with it.

The endpoint returns a list of tasks, each with its expected interval in seconds, the recorded
times, misses, failure, status and its backlogs (`queue`, `waiting`, `oldestQueuedAt`). Rows come in `PlannedTask`
order; the status is computed in the service, the response is shaped by a `src/Http/Admin` mapper. Admin-only, so the
iOS client is not affected; it stays JSON in, problem JSON out.

The section renders the single table: task, expected, last kept up, waiting, oldest, status. Late, failing
and piling-up rows are marked; the failure message and the miss count show on the row (wording and the exact
treatment are left to the builder within `docs/design-language.md`). All labels in en, de, fr and es.

### Cost

The trending and story AI backlogs are worked out in PHP over the active trending readers, more than the current
`COUNT`/`MIN` queries. Fine for an admin page loaded by hand; measure it on a Strato copy and on ganesh's SQLite
before calling it done. The run record adds two small writes per run; the busiest task runs every 10 seconds.

## Framework check

**Installed:** Symfony Scheduler 8.1 — using its `PreRunEvent`, `PostRunEvent` and `FailureEvent` (with the
`ServiceCallMessage` `#[AsPeriodicTask]` produces) to record Docker runs; the Scheduler's own stateful cache only
keeps the last trigger time per schedule, not per task, and has no failures or misses, so it cannot be the record.
Doctrine ORM for the table, Symfony Cache considered for the record and rejected (approach 3). Messenger's failure
transport is already a backlog row.
**Not installed:** nothing found that reports per-task cadence across a scheduler and an external cron; monitoring
bundles (cron health checks, Sentry crons) push to outside services, which a self-hosted install should not need.

## Left to the builder

- Names of the module's services, the listener and the verdict interface; whether the backlog lookup stays in
  `Operations/Queue` and the new module composes it (no module cycle either way).
- The truncation length of the failure message and the exact column types, within both engines.
- The table's visual treatment of statuses and sub-rows, following `docs/design-language.md`.
- How the trending and story AI services expose their due-work counts without duplicating their selection logic.
