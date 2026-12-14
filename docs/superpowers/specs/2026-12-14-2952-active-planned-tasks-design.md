# Run and show only planned tasks whose feature is in use (#2952)

## Why

The admin Background tasks page lists every planned task, and the worker fires every one, even when nobody uses
the feature behind it: with no AI connection the recommendation and story-title rows still show, and still run.
Each such firing queries for work, finds none and records a kept-up run; story titles loops over every reader to
find that out. Trending ran for readers who had it switched off before (#2913, #2919). Lars: "only show rows which
are active" and "make sure that planned tasks only run when the feature is active".

## Goals

- A planned task whose feature nobody uses is hidden on the Background tasks page and does not run: not from the
  Docker worker's schedule, not from Strato's maintenance tick.
- One definition of "in use" per feature, shared by the page and both drivers, so they cannot disagree.
- When the feature comes back into use, the task shows and runs again without a restart.

## Non-goals

- No admin switches: "in use" is read from data the app already keeps (connections, settings, rows).
- No change to how a running task picks its per-user work (the per-reader Trending checks of #2913 stay).
- Tasks without a feature keep running and showing as today.

## Approaches

- **A — one activity check per task, used by the page, a Scheduler pre-run listener and the tick (chosen by Lars).**
- B — hide rows by heuristic (never kept up, nothing waiting): cheaper, but guesses and stops nothing from running.
- C — build the worker's schedule from feature state at start-up: stale until the next restart.

## Design

**"In use", per task.** At least one active account (`ActiveAccountDql`: status active, trial not expired) uses the
feature:

| Feature | Tasks | In use when |
|---|---|---|
| AI | Start recommendation runs | an active user has a ready AI connection (`AiReadiness::isReady`) and an auto-generate interval |
| AI | Start profile runs | an active user has a ready AI connection and a profile interval |
| AI | Advance recommendation runs | either start task is in use, or a recommendation or profile run is active |
| AI text | Story titles | an active Trending reader has a text-capable connection (`AiReadiness::isReadyToWriteText`, or a story override connection) |
| Trending | Trending | an active user has Trending on (on by default) |
| Your stream | Your stream, Your stream words | an active user has Your stream on |
| Digests | Digests | `MailCapability::isEnabled()` and a user has digests on |
| Social accounts | Notification check, Private feed sync | any social account is connected |
| Social feeds | Link cards, Profile images, Hidden profiles | the feature's existing "anything due" check (`hasClaimableLinkCards`, the profile-picture sources' `hasDue`, `hasSubscriptionOnRefusedBlueskyProfileFeed`) |
| Saved searches / mutes | Saved search matches, Muted terms | any saved search / muted term exists |
| MySQL | Planner statistics | never on MySQL (`isKeptByTheDatabase()`) |
| Always | Feed refresh, Old entry cleanup, Image verification, Short link resolution, Transcripts, List pages, failed-message purge, the tick | always |

Each check is one cheap existence query (`LIMIT 1` / `EXISTS`) in `src/Repository`, or an existing method; none
loops over users in PHP. Both engines: each new query gets a perf-suite case.

**Where it lives.** Each feature module owns its check: a class implementing a small interface in
`Service/Foundation` (the lowest group, so no module cycle), tagged and keyed by `App\Enum\PlannedTask`. A
`PlannedTaskActivity` service in `Service/Operations/PlannedTask` answers `isActive(PlannedTask)`: a task with no
check is always active.

**Scheduler.** A listener on Symfony Scheduler's `PreRunEvent` maps the message to its task
(`ScheduledPlannedTasks::findTask`) and calls `shouldCancel(true)` for an inactive one; Symfony then rejects the
message without handling it. It runs before `PlannedTaskRunListener::onPreRun` (higher priority), and that listener
records nothing for a cancelled event. The cancelling listener records a finished nothing-due run for the task
(one upsert, never a started run or a miss), so a task that comes back into use is on time, not Late.

**Strato's tick.** `MaintenanceTick` skips a sweep none of whose `plannedTasks()` is active: it does not run it and
records a finished nothing-due run for its tasks, like the Scheduler path.

**Page.** `PlannedTaskOverview` drops inactive tasks, whatever their backlog. A task that later comes back into use
shows again with the idle run its last firing recorded.

**Settled details** (each marked as Claude's call, from the builder check):

- *Same filter as the sweep (call).* A check counts exactly the accounts its task's sweep would serve: where the
  sweep restricts to active accounts, so does the check; where it does not (e.g. saved searches, social accounts,
  the social-feed "anything due" checks), neither does the check. A task is never hidden while its sweep could find
  work, and never shown when it could not.
- *Reuse the existing restrictions (answered by the code).* Trending: the restriction behind
  `UserRepository::activeTrendingReaders` (Trending on, or no settings row, which means on). Your stream:
  `YourStreamSettingsDql::restrictToEnabled`. Digests: the condition behind
  `DigestSettingsRepository::findWithDigestEnabled`. Intervals: the conditions behind
  `RecommendationSettingsRepository::findWithAutoGenerateInterval` / `findWithProfileInterval`. Active runs: what
  `RecommendationRunRepository::activeBacklog()` / `ProfileRunRepository::activeBacklog()` count. Where a
  condition is today only a PHP predicate (`AiReadiness::isReady`, `isReadyToWriteText`), the repository gets the
  DQL equivalent next to the existing restrictions and a test pins it against `AiReadiness` on the same fixtures,
  so the two cannot drift (call).
- *Story titles embeds the Trending condition (call).* Its query applies the shared Trending restriction and the
  text-capable connection in one query; it shares the DQL helper, not the Trending check class, so no feature
  module depends on another.
- *Tick, skipped sweep (call).* An inactive sweep reports its `idleReport()`, so the tick's JSON keeps its shape
  (iOS client, e2e), and records a finished nothing-due run for its tasks, never a started run or a miss. On the
  refresh-aborted path, which records a miss for every active sweep, an inactive sweep's tasks get nothing.
- *Tick, partly active sweep (call).* A sweep that keeps up several tasks runs when any of them is active and
  records its run for its active tasks and a finished nothing-due run for its inactive ones.

## Framework check

**Installed:** Symfony Scheduler — using `PreRunEvent::shouldCancel()`, which rejects the scheduled message before
its handler runs; listener order through event-listener priority. Symfony DI tagged locators (`#[AutowireLocator]`
keyed by the enum) for the per-feature checks, as the house already does for strategies.
**Not installed:** nothing applies; the checks are queries over data the app keeps.

## Left to the builder

The exact query per check (within the table's meaning), class and method names per CLAUDE.md, where each check's
class sits inside its module, and the test split.
