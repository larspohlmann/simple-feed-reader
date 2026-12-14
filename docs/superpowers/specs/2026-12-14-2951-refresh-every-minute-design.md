# Worker refresh every minute (#2951)

## Why

The Docker worker's refresh (`RefreshDueFeeds`) takes one batch of at most 50 due feeds per firing, every
5 minutes: at most 600 feeds an hour, however fast the host is. On the dev stack (944 feeds) every firing hit the
cap after 2–22 s of its 120 s budget, the runner's `remaining` climbed from 128 to 276 within an hour, and the
Background tasks page (#2923) showed the refresh as piling up.

## Approaches

- **A — batches within the budget:** one firing takes batches of 50 until its budget runs out or nothing is due.
  Scales with the host, reaches Strato's tick too, but changes the shared `RefreshRunner` and asks a decision for
  the per-user endpoint.
- **B — fire every minute (chosen by Lars):** the same one-batch firing, five times as often. A schedule change;
  Strato's cron-driven tick is untouched.
- **C — raise the batch cap:** brings back the larger burst #1419 removed. Ruled out.

## Design

- `RefreshDueFeeds` runs `#[AsPeriodicTask(frequency: '1 minute', schedule: 'worker')]`.
- A firing still takes at most `RefreshRequestModel::DEFAULT_BATCH_LIMIT` (50) feeds, and a fresh worker's first two
  firings still take 10 and 25 (`RefreshWarmUp`, #1419); the ramp now spans two minutes instead of ten.
- The 120 s budget stays. `WorkerSchedule` sets `processOnlyLastMissedRun(true)`, so a firing that overruns its
  minute is followed by one catch-up firing, not one per missed minute; the run lock keeps firings from overlapping.
- Favicon resolution and `remaining` run each minute. Orphan reclaim, subscription history and the entry prune
  include full-table statements, too costly on SQLite every minute: the worker refresh asks `withoutPruning()`, and a
  new `CleanUpEntries` worker task (`PlannedTask::EntryCleanup`, Scheduler-only) runs them every 5 minutes under the
  same `feed-refresh` lock, skipping a firing while a refresh holds it. Strato's tick and `app:refresh` still prune
  inside their refresh.
- The Background tasks page reads the interval from `PlannedTask::frequencySeconds()`, which
  `ScheduledPlannedTasksTest` keeps in step with the attribute: `Refresh` moves to 60 s. A Scheduler-driven refresh
  then shows `every minute` and is late after `max(2 × 60, 60 + 300)` = 360 s. A tick-driven refresh (Strato) keeps
  `max(60, MAINTENANCE_TICK_INTERVAL_SECONDS)` = 300 s, as before.
- Docs: the cadence sentence in `docs/docker-production.md` and the `RefreshDueFeeds` docblock.

## Non-goals

Strato's maintenance tick, the per-user and per-feed refresh endpoints, the batch cap and the warm-up are unchanged.

## Framework check

**Installed:** Symfony Scheduler — using its `#[AsPeriodicTask]` frequency and the schedule's existing
`processOnlyLastMissedRun(true)`; no new mechanism.
**Not installed:** nothing applies; the change is a schedule setting.
